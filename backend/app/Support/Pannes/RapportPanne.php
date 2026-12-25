<?php

namespace App\Support\Pannes;

use App\Exceptions\ErreurDeLaBase;
use App\Support\TracePanne;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use WeakMap;

/**
 * Le rapport global d'une panne (`report()`, exception non attrapée) : {@see TracePanne}, la requête SANS ses valeurs, et ce qui tournait
 * (route, commande, tâche). Jamais un message, sauf s'il est fixe par construction. Ne lève jamais et ne se tait jamais : si le journal
 * refuse d'écrire, la panne part sur la sortie d'erreur de PHP.
 */
final class RapportPanne
{
    private const LONGUEUR_REQUETE = 600;

    /** @var array<string, string> tâches de file en cours, la plus profonde en dernier */
    private static array $taches = [];

    /** @var WeakMap<Throwable, array<string, mixed>>|null ce qui tournait quand la panne est sortie : elle n'est signalée qu'après */
    private static ?WeakMap $origines = null;

    /** @param  array<string, mixed>  $contexte  identifiants techniques seulement */
    public static function journaliser(Throwable $e, string $titre = 'Panne', array $contexte = []): void
    {
        $trace = self::trace($e);
        $titre .= " : {$trace['exception']} ({$trace['code']}), {$trace['lieu']}";
        try {
            Log::error($titre, $contexte + $trace + self::contexte($e));
        } catch (Throwable $echec) {
            error_log($titre . ' | journal impossible : ' . json_encode(['panne' => $trace, 'journal' => self::trace($echec)] + $contexte, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    /** @return array<string, mixed>&array{exception: string, code: string, lieu: string} */
    public static function trace(Throwable $e): array
    {
        try {
            $trace = TracePanne::de($e);
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $trace += match (true) {
                    $cause instanceof QueryException => array_filter(['requete' => self::sansValeurs($cause->getSql())]),
                    $cause instanceof ErreurDeLaBase => ['message' => $cause->getMessage()],
                    $cause instanceof FatalError => array_filter(['raison' => self::raison($cause)]),
                    default => [],
                };
            }

            return $trace;
        } catch (Throwable $echec) { // le repère lui-même a échoué : le strict nécessaire, qui ne peut pas lever
            return ['exception' => explode("\0", $e::class)[0], 'code' => '', 'lieu' => basename($e->getFile()) . ':' . $e->getLine(), 'repere' => $echec::class];
        }
    }

    /** Mémoire ou durée épuisée : un mot fixe, tiré du début du message de PHP, qui n'est jamais recopié. */
    private static function raison(FatalError $panne): ?string
    {
        return match (1) {
            preg_match('/^(?:Allowed memory size|Out of memory)\b/', $panne->getMessage()) => 'memoire',
            preg_match('/^Maximum execution time\b/', $panne->getMessage()) => 'duree',
            default => null,
        };
    }

    /** La requête, sans commentaire ni valeur écrite en dur. Null si une barre oblique inverse rend la lecture des textes incertaine. */
    public static function sansValeurs(string $sql): ?string
    {
        if (str_contains($sql, '\\')) {
            return null;
        }
        $sql = preg_replace_callback(
            '/--[^\n]*|\/\*.*?(?:\*\/|$)|\$(\w*)\$.*?(?:\$\1\$|$)|\'(?:[^\']|\'\')*+(?:\'|$)|"[^"]*"|\b\d{5,}\b/sD',
            static fn (array $m): string => match (true) {
                $m[0][0] === '"' => $m[0],
                str_starts_with($m[0], '--'), str_starts_with($m[0], '/*') => ' ',
                default => '?',
            },
            $sql,
        );

        return $sql === null ? null : mb_substr(trim((string) preg_replace('/\s+/', ' ', $sql)), 0, self::LONGUEUR_REQUETE);
    }

    public static function tacheCommencee(string $connexion, Job $tache): void
    {
        self::$taches = ($connexion === 'sync' ? self::$taches : []) + [self::cle($tache) => class_basename($tache->resolveName()) . ' ' . $tache->uuid()];
    }

    public static function tacheFinie(Job $tache, ?Throwable $e = null): void
    {
        if ($e !== null) {
            self::retenir($e, ['tache' => self::$taches[self::cle($tache)] ?? null]);
        }
        unset(self::$taches[self::cle($tache)]);
    }

    public static function planifieeEchouee(ScheduledTaskFailed $evenement): void
    {
        $prevue = $evenement->task;
        $nom = $prevue->description ?? (preg_match('/artisan[\'"]?\s+([a-z][\w:-]*)/i', (string) $prevue->command, $m) === 1 ? $m[1] : 'sans nom');
        self::retenir($evenement->exception, ['planifiee' => $nom, 'sortie' => $prevue->exitCode]);
    }

    /** @param  array<string, mixed>  $origine */
    private static function retenir(Throwable $e, array $origine): void
    {
        self::$origines ??= new WeakMap;
        self::$origines[$e] = (self::$origines[$e] ?? []) + array_filter($origine, static fn (mixed $v): bool => $v !== null);
    }

    private static function cle(Job $tache): string
    {
        return $tache->uuid() ?? (string) spl_object_id($tache);
    }

    /** @return array<string, mixed> ce qui tournait : jamais l'adresse exacte, jamais un argument */
    private static function contexte(Throwable $e): array
    {
        $contexte = self::$origines[$e] ?? [];
        try {
            $commande = app()->runningInConsole() ? ($_SERVER['argv'][1] ?? null) : null;
            $route = request()->route();
            $requete = request()->headers->get('X-Request-Id');
            $contexte += [
                'route' => $route === null ? null : request()->method() . ' ' . $route->uri(),
                'requete_id' => is_string($requete) && preg_match('/^[0-9a-f-]{32,36}$/iD', $requete) === 1 ? $requete : null, // il vient de l'appelant : un identifiant, ou rien
                'commande' => is_string($commande) && preg_match('/^[a-z][\w-]*(:[\w-]+)*$/iD', $commande) === 1 ? $commande : null,
                'tache' => self::$taches === [] ? null : end(self::$taches),
            ];
        } catch (Throwable) {
            // Le contexte aide ; son absence n'empêche pas le rapport.
        }
        try {
            $contexte += ['userId' => Auth::id()]; // à part : il se lit en base, et la base est peut-être la panne
        } catch (Throwable) {
            // Sans l'utilisateur, le reste est gardé.
        }

        return array_filter($contexte, static fn (mixed $v): bool => $v !== null);
    }
}
