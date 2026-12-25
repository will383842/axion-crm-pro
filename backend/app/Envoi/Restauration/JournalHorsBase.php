<?php

namespace App\Envoi\Restauration;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Journal HORS BASE, en ajout seul, de ce qu'une restauration ferait oublier : les départs (notés AVANT le réseau) et les oppositions.
 * Une ligne = un objet JSON chiffré (`APP_KEY`) : aucune empreinte ni aucun numéro lisible dans le fichier.
 *  - Départ non noté = message non envoyé (`noter` lève).
 *  - Opposition non notée = opposition quand même enregistrée en base, alerte critique : un refus n'est jamais bloqué.
 * Les insertions sont captées à la source (`capter`, sur toutes les requêtes) : toute nouvelle voie d'opposition est couverte d'office.
 */
final class JournalHorsBase
{
    public const FICHIER = 'journal.chiffre';

    /** Les liens aussi : sans eux, un clic fait APRÈS la restauration sur un message parti avant elle serait refusé. */
    public const TABLES = ['opt_out', 'email_suppressions', 'envoi_oppositions', 'envoi_oppositions_registre', 'envoi_liens_desinscription'];

    private static int $muet = 0;

    public function __construct(private readonly string $dossier) {}

    /**
     * Rien n'est noté pendant $f : rejeu du journal lui-même, essai à blanc.
     *
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     */
    public static function sansNoter(Closure $f): mixed
    {
        self::$muet++;
        try {
            return $f();
        } finally {
            self::$muet--;
        }
    }

    public function existe(): bool
    {
        return is_file($this->chemin());
    }

    /** @param  array<string, mixed>  $donnees */
    public function noter(string $type, array $donnees = []): void
    {
        if (self::$muet > 0) {
            return;
        }
        is_dir($this->dossier) || @mkdir($this->dossier, 0700, true);
        $f = @fopen($this->chemin(), 'a+b');
        if ($f === false) {
            throw new RuntimeException('Journal hors base impossible à ouvrir.');
        }
        try {
            if (! flock($f, LOCK_EX)) {
                throw new RuntimeException('Journal hors base verrouillé.');
            }
            $texte = $this->ligne($type, $donnees);
            if ((fstat($f)['size'] ?? 0) === 0) {
                chmod($this->chemin(), 0600);
                $texte = $this->ligne('debut', []) . $texte;
            } else {
                fseek($f, -1, SEEK_END);
                $texte = (fgetc($f) === "\n" ? '' : "\n") . $texte; // ligne coupée par une panne : elle seule est perdue
            }
            if (fwrite($f, $texte) !== strlen($texte) || ! fflush($f) || ! fsync($f)) {
                throw new RuntimeException('Journal hors base impossible à écrire.');
            }
        } finally {
            fclose($f);
        }
    }

    /**
     * Photo de ce que le temps A a validé pour ce départ, prise juste avant l'appel du serveur.
     *
     * @return string numéro de la tentative, à rendre à `noterRefus` si le serveur refuse pour de bon
     */
    public function noterDepart(string $ws, string $cle, \stdClass $ins, int $rang): string
    {
        $tentative = bin2hex(random_bytes(8));
        $ligne = static fn (string $table, string $colonne, string $valeur): ?array => ($l = DB::table($table)->where('workspace_id', $ws)->where($colonne, $valeur)
            ->when($table === 'envoi_messages', fn ($q) => $q->where('etape', $rang))->first()) === null ? null : (array) $l;
        $this->noter('depart', [
            'tentative' => $tentative, 'ws' => $ws, 'cle' => $cle, 'rang' => $rang, 'empreinte' => trim((string) $ins->empreinte_adresse),
            'inscription' => array_intersect_key((array) $ins, array_flip(['id', 'workspace_id', 'sequence_id', 'contact_id', 'entreprise_id'])),
            'injection' => $ligne('envoi_injections_locales', 'cle_idempotence', $cle),
            'message' => $ligne('envoi_messages', 'inscription_id', (string) $ins->id),
            'depart' => $ligne('envoi_departs', 'cle_depart', $cle),
        ]);

        return $tentative;
    }

    /** Refus CERTAIN : cette tentative n'est pas partie. Ne lève jamais : au pire, le message est tenu pour parti après une restauration. */
    public function noterRefus(string $tentative): void
    {
        try {
            $this->noter('refus', ['tentative' => $tentative]);
        } catch (Throwable $e) {
            Log::critical('envoi.journal hors base : refus non noté.', ['erreur' => $e::class]);
        }
    }

    /** Écouteur de toutes les requêtes : note les lignes insérées dans TABLES. Ne lève jamais. */
    public function capter(QueryExecuted $q): void
    {
        if (self::$muet > 0 || preg_match('/^insert into "?(\w+)"?/i', $q->sql, $m) !== 1 || ! in_array($m[1], self::TABLES, true)) {
            return;
        }
        try {
            // Seule forme admise : des colonnes nommées, puis uniquement des « ? ». Toute autre se voit (alerte), jamais notée de travers.
            $reconnue = preg_match('/^insert into "?\w+"? \(([^)]*)\)\s+values\s+/i', $q->sql, $tete) === 1;
            $colonnes = array_map(static fn (string $c): string => trim($c, ' "'), explode(',', $tete[1] ?? ''));
            $reste = substr($q->sql, strlen($tete[0] ?? ''));
            $suite = substr($reste, strspn($reste, '(?), '));
            if (! $reconnue || preg_match('/^(on conflict|returning|$)/i', $suite) !== 1 || substr_count($reste, '?') !== count($q->bindings) || count($q->bindings) % count($colonnes) !== 0) {
                throw new RuntimeException('Insertion non reconnue.');
            }
            $valeurs = array_map(static fn (mixed $v): mixed => $v instanceof DateTimeInterface ? $v->format('Y-m-d\TH:i:s.uP') : $v, array_values($q->bindings));
            foreach (array_chunk($valeurs, count($colonnes)) as $ligne) {
                $this->noter('ligne', ['table' => $m[1], 'ligne' => array_combine($colonnes, $ligne)]);
            }
        } catch (Throwable $e) {
            Log::critical('envoi.journal hors base : une opposition est en base mais pas dans le journal, une restauration la perdrait.', ['table' => $m[1], 'erreur' => $e::class]);
        }
    }

    /**
     * Lit tout le journal, dans l'ordre.
     *
     * @param  Closure(string, array<string, mixed>, DateTimeImmutable): void  $f  type, données, date
     * @return int lignes illisibles
     */
    public function lire(Closure $f): int
    {
        $flux = $this->existe() ? fopen($this->chemin(), 'rb') : false;
        if ($flux === false) {
            return 0;
        }
        $illisibles = 0;
        try {
            while (($brut = fgets($flux)) !== false) {
                try {
                    $l = json_decode(Crypt::decryptString(trim($brut)), true, 16, JSON_THROW_ON_ERROR);
                    [$type, $donnees, $le] = [(string) $l['t'], (array) $l['d'], new DateTimeImmutable((string) $l['le'])];
                } catch (Throwable) {
                    $illisibles++;

                    continue;
                }
                $f($type, $donnees, $le);
            }
        } finally {
            fclose($flux);
        }

        return $illisibles;
    }

    /** @param  array<string, mixed>  $donnees */
    private function ligne(string $type, array $donnees): string
    {
        return Crypt::encryptString(json_encode(['t' => $type, 'le' => now()->format('c'), 'd' => $donnees], JSON_THROW_ON_ERROR)) . "\n";
    }

    private function chemin(): string
    {
        return $this->dossier . '/' . self::FICHIER;
    }
}
