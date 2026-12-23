<?php

namespace App\Crm\Claude;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * UN APPEL À CLAUDE, AVEC SES ARRÊTS (V3-17) — autour de `ClientClaude`,
 * `BudgetClaude` et `RotationCles`, qui ne changent pas. Une instance par
 * EXÉCUTION (le plafond d'exécution est tenu par `BudgetClaude`).
 *
 *  - le coût maximal est réservé avant l'envoi, schéma compris (`ClientClaude`
 *    n'estime que la consigne), sous le plafond mensuel de l'espace aussi ;
 *  - la réservation est GARDÉE quand on ne sait pas ce qui a été facturé :
 *    coupure après l'envoi, 5xx, réponse 200 sans décompte de jetons ;
 *  - 429 ou surcharge : 60 s de pause et nouvel essai ; au deuxième, arrêt (5) ;
 *  - recherche web indisponible chez Claude : arrêt (5), la fiche n'a pas été
 *    cherchée ;
 *  - `$avantEnvoi` est joué juste avant CHAQUE envoi, après la réservation : s'il
 *    lève `FicheRetiree`, rien ne part et la réservation est rendue ;
 *  - sortie illisible : null, la fiche est finie ; à la troisième de suite, arrêt
 *    (5), car c'est alors le format qui ne va plus ;
 *  - budget : arrêt 3 ; autre erreur API ou réseau : 5 ; plus aucune clé : 6.
 *
 * À appeler HORS transaction (voir `BudgetClaude`). Au journal et dans
 * `llm_usage` : l'alias de la clé, jamais la clé, ni la consigne, ni la réponse.
 */
final class AppelClaude
{
    public const PAUSE_S = 60;

    private const ILLISIBLES_MAX = 3;

    private int $pauses = 0;

    private int $illisibles = 0;

    /** @var array<string, array{cout: int, entree: int, sortie: int, recherches: int, alias: array<string, true>}> poste => à inscrire */
    private array $journal = [];

    /** @param  Closure(): bool  $arreter  arrêt demandé (signal, heure, disque) */
    public function __construct(
        private readonly string $workspaceId,
        private readonly BudgetClaude $budget,
        private readonly RotationCles $rotation,
        private readonly Closure $arreter,
    ) {}

    /** Coût maximal d'un appel, en micro-dollars : l'estimation affichée par `--dry-run`. */
    public static function coutMaximal(string $poste, int $longueurConsigne, string $schema): int
    {
        $modele = (string) config('services.anthropic.modele');
        $recherche = $poste === BudgetClaude::POSTE_RECHERCHE_WEB;

        return PrixClaude::coutMaximal(intdiv($longueurConsigne, 3) + 1 + ($recherche ? 50_000 : 0), ClientClaude::jetonsSortie($poste), $recherche ? 1 : 0, $modele)
            + self::marge($schema);
    }

    /**
     * La réponse, ou null si elle est illisible (payée, rien à en tirer).
     *
     * @param  array<string, mixed>  $schema
     * @param  (Closure(): void)|null  $avantEnvoi
     * @return array<string, mixed>|null
     *
     * @throws ArretClaude
     * @throws FicheRetiree
     */
    public function interroger(string $poste, string $consigne, array $schema, ?Closure $avantEnvoi = null): ?array
    {
        if ($this->illisibles >= self::ILLISIBLES_MAX) {
            throw new ArretClaude('Réponses illisibles à la suite : le format de réponse est à vérifier.', ArretClaude::API);
        }
        while (true) {
            try {
                $donnees = $this->appeler($poste, $consigne, $schema, $avantEnvoi);
                $this->illisibles = 0;

                return $donnees;
            } catch (ErreurClaude $e) {
                match ($e->type) {
                    ErreurClaude::BUDGET => throw new ArretClaude('Budget Claude atteint.', ArretClaude::BUDGET),
                    ErreurClaude::AUCUNE_CLE, ErreurClaude::TOUTES_EPUISEES => throw new ArretClaude('Plus aucune clé Claude utilisable.', ArretClaude::PLUS_DE_CLE),
                    ErreurClaude::PAUSE, ErreurClaude::SORTIE_INVALIDE => null,
                    ErreurClaude::PAYANT_INACTIF => throw new ArretClaude('Interrupteur payant éteint.', ArretClaude::API),
                    default => throw new ArretClaude("Erreur de l'API Claude ({$e->type}, statut {$e->getCode()}).", ArretClaude::API, true),
                };
                if ($e->type !== ErreurClaude::PAUSE) {
                    $this->illisibles++;

                    return null;
                }
                if (++$this->pauses >= 2) {
                    throw new ArretClaude('Débit refusé par l\'API Claude pour la deuxième fois.', ArretClaude::API);
                }
                Sleep::sleep(self::PAUSE_S);
                if (($this->arreter)()) {
                    throw new ArretClaude('Arrêt demandé pendant la pause.', 0);
                }
            }
        }
    }

    /** UNE ligne `llm_usage` pour tout ce que le poste a dépensé depuis la dernière. */
    public function journaliser(string $poste, string $cas): void
    {
        $j = $this->journal[$poste] ?? null;
        unset($this->journal[$poste]);
        if ($j === null) {
            return;
        }
        DB::table('llm_usage')->insert([
            'workspace_id' => $this->workspaceId, 'use_case_slug' => $cas, 'provider' => 'anthropic', 'model' => (string) config('services.anthropic.modele'),
            'tokens_input' => $j['entree'], 'tokens_output' => $j['sortie'],
            // Un dollar compté comme un euro : surestimation prudente, comme `ClassementLlm`.
            'cost_eur' => $j['cout'] / 1_000_000, 'cout_usd_micro' => $j['cout'], 'recherches_web' => $j['recherches'],
            'cle_alias' => implode(',', array_keys($j['alias'])) ?: null, 'poste' => $poste, 'created_at' => Carbon::now('UTC')->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  (Closure(): void)|null  $avantEnvoi
     * @return array<string, mixed>
     */
    private function appeler(string $poste, string $consigne, array $schema, ?Closure $avantEnvoi): array
    {
        $marge = self::marge((string) json_encode($schema));
        $jour = $regle = $reponse = $erreur = $retiree = null;
        $reserve = 0;
        $client = new ClientClaude(
            $this->rotation,
            function (string $poste, int $micro) use ($marge, &$reserve, &$jour): bool {
                $reserve = $micro + $marge;
                $jour = $this->moisPermet($reserve) ? $this->budget->reserver($poste, $reserve) : null;

                return $jour !== null;
            },
            // Réglé APRÈS l'appel, quand on sait pourquoi il s'est terminé. Les jetons ne sont transmis que pour une réponse 200.
            static function (string $poste, int $reserve, int $reel, ?int $entree = null, ?int $sortie = null) use (&$regle): void {
                $regle = ['reel' => $reel, 'entree' => $entree, 'sortie' => $sortie];
            },
            $avantEnvoi,
        );
        try {
            $reponse = $client->appeler($poste, $consigne, $schema);
        } catch (ErreurClaude $e) {
            $erreur = $e;
        } catch (FicheRetiree $e) {
            $retiree = $e;
        } catch (Throwable $e) {
            // La classe seule : le message d'une erreur HTTP peut citer la requête.
            Log::error('Claude : appel interrompu.', ['exception' => $e::class]);
            $erreur = new ErreurClaude(ErreurClaude::RESEAU, 'Claude : appel interrompu.');
        }
        if ($jour !== null) {
            $inconnu = $regle === null
                || ($regle['entree'] !== null && $regle['entree'] + (int) $regle['sortie'] === 0)
                || ($erreur?->type === ErreurClaude::API && $erreur->getCode() >= 500);
            $this->budget->ajuster($poste, $jour, $reserve, $inconnu ? null : $regle['reel']);
            $this->noter(
                $poste,
                $inconnu ? $reserve : $regle['reel'],
                (int) ($regle['entree'] ?? 0),
                (int) ($regle['sortie'] ?? 0),
                (int) ($reponse['recherches'] ?? 0),
                $reponse['alias'] ?? $erreur?->alias,
            );
        }

        return $reponse['donnees'] ?? throw $retiree ?? $erreur ?? new ErreurClaude(ErreurClaude::RESEAU, 'Claude : aucune réponse.');
    }

    private function noter(string $poste, int $cout, int $entree, int $sortie, int $recherches, ?string $alias): void
    {
        if ($cout <= 0) {
            return;
        }
        $j = $this->journal[$poste] ?? ['cout' => 0, 'entree' => 0, 'sortie' => 0, 'recherches' => 0, 'alias' => []];
        $this->journal[$poste] = [
            'cout' => $j['cout'] + $cout, 'entree' => $j['entree'] + $entree, 'sortie' => $j['sortie'] + $sortie, 'recherches' => $j['recherches'] + $recherches,
            'alias' => $j['alias'] + ($alias === null ? [] : [$alias => true]),
        ];
    }

    /** Le schéma, compté en entrée par Claude, et son enrobage. */
    private static function marge(string $schema): int
    {
        return PrixClaude::coutMaximal(intdiv(strlen($schema), 3) + 501, 0, 0, (string) config('services.anthropic.modele'));
    }

    /**
     * Le plafond mensuel de l'espace (`cost_cap_eur`), même règle que
     * `ClassementLlm` : au-delà, `LLMRouterService` couperait les autres usages
     * de l'IA. 0 = fermé. Ce qui n'est pas encore inscrit compte aussi.
     */
    private function moisPermet(int $micro): bool
    {
        $depense = (float) DB::table('llm_usage')->where('workspace_id', $this->workspaceId)
            ->where('created_at', '>=', Carbon::now('UTC')->startOfMonth()->toIso8601String())->sum('cost_eur');
        $enCours = array_sum(array_column($this->journal, 'cout'));

        return $depense + ($enCours + $micro) / 1_000_000
            <= (float) DB::table('workspaces')->where('id', $this->workspaceId)->whereNull('deleted_at')->value('cost_cap_eur');
    }
}
