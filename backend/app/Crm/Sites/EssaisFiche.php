<?php

namespace App\Crm\Sites;

use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\FicheRetiree;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LES ESSAIS MANQUÉS D'UNE FICHE, pour une étape payante (V3-17) : une fiche qui
 * provoque toujours une coupure, un 400, ou dont le site est toujours en panne
 * ne bloque ni la tête de la file, ni la réserve à chaque lancement.
 *
 *  - l'essai est compté AVANT l'envoi : un arrêt brutal le laisse compté ;
 *  - une fiche déjà essayée passe après les autres ;
 *  - après `MAX` essais, elle est au REPOS `REPOS_JOURS` jours, puis reprise.
 *    Jamais jugée pour autant : son marqueur d'étape ne bouge pas ;
 *  - une panne de site compte une fois par jour : une coupure de réseau d'une
 *    journée ne met personne au repos ;
 *  - `PANNES_MAX` fiches de suite sans une seule page lue : le réseau est en
 *    cause, l'étape s'arrête. Une fiche DÉJÀ connue en panne n'est pas comptée
 *    dans la série : elle n'apprend rien sur le réseau, et dix sites morts
 *    arrêteraient sinon chaque lancement au même endroit.
 *
 * Compteur dans `metadata.essais_claude_<poste>` {n, le} (étape gratuite :
 * `PerimetreEnrichissement::PANNES`), retiré quand la fiche est finie. Une instance par exécution.
 */
final class EssaisFiche
{
    public const MAX = 3;

    public const REPOS_JOURS = 30;

    public const PANNES_MAX = 10;

    /** L'étape gratuite (`crm:entreprises:chercher-site-sans-site`) : elle ne compte que ses pannes. */
    public const POSTE_GRATUIT = 'gratuite';

    private int $pannesDeSuite = 0;

    /** Fiche dont l'essai en cours est écrit. */
    private ?int $enCours = null;

    public function __construct(
        private readonly string $workspaceId,
        private readonly string $poste,
        private readonly FicheEnvoyable $fiches,
    ) {}

    public static function cle(string $poste): string
    {
        // L'étape gratuite a son propre compteur, déjà en ligne : un seul pour les deux.
        return $poste === self::POSTE_GRATUIT ? PerimetreEnrichissement::PANNES : 'essais_claude_' . str_replace('-', '_', $poste);
    }

    /** Le nombre d'essais manqués, pour le tri (table `companies c`). */
    public static function nombreSql(string $poste): string
    {
        return "COALESCE((c.metadata -> '" . self::cle($poste) . "' ->> 'n')::int, 0)";
    }

    /** La fiche n'est pas au repos. */
    public static function permisSql(string $poste): string
    {
        $limite = Carbon::now(VerificationSite::FUSEAU)->subDays(self::REPOS_JOURS)->toDateString();

        return '(' . self::nombreSql($poste) . ' < ' . self::MAX . " OR COALESCE(c.metadata -> '" . self::cle($poste) . "' ->> 'le', '') <= '{$limite}')";
    }

    /**
     * À passer à `AppelClaude::interroger()` : joué juste avant CHAQUE envoi (nouvel essai après un 429 et bascule de clé compris).
     * L'opposition y est relue sous verrou, et l'essai compté dans la même transaction.
     *
     * @return Closure(): void lève `FicheRetiree` si la fiche ne peut plus partir
     */
    public function avantEnvoi(stdClass $f): Closure
    {
        [$n] = $this->lire($f);

        return function () use ($f, $n): void {
            if ($this->ecrire((int) $f->id, ['n' => $n + 1, 'le' => self::aujourdhui()]) === 0) {
                throw new FicheRetiree('Fiche retirée juste avant l\'envoi.');
            }
            $this->enCours = (int) $f->id;
        };
    }

    /** L'arrêt ne vient pas de la fiche (budget, clés, débit) : l'essai n'est pas compté. */
    public function rendre(stdClass $f): void
    {
        if ($this->enCours === (int) $f->id) {
            [$n, $le] = $this->lire($f);
            $this->ecrire((int) $f->id, $n === 0 ? null : ['n' => $n, 'le' => $le]);
            $this->enCours = null;
        }
    }

    /**
     * Le site de la fiche n'a pas pu être lu.
     *
     * @param  bool  $rienLu  aucune page n'a répondu
     * @param  bool  $payee  la fiche vient d'être envoyée : ses essais repartent de zéro
     *
     * @throws ArretClaude à la `PANNES_MAX`e fiche de suite
     */
    public function panne(stdClass $f, bool $rienLu, bool $payee = false): void
    {
        [$n, $le] = $payee ? [0, null] : $this->lire($f);
        if ($le !== self::aujourdhui()) {
            $this->ecrire((int) $f->id, ['n' => $n + 1, 'le' => self::aujourdhui()]);
        }
        $this->pannesDeSuite = $rienLu ? $this->pannesDeSuite + (int) ($n === 0) : 0;
        if ($this->pannesDeSuite >= self::PANNES_MAX) {
            throw new ArretClaude(self::PANNES_MAX . ' sites de suite en panne, le réseau est en cause. Aucune de ces fiches n\'est marquée : relancer plus tard.', ArretClaude::PANNES);
        }
    }

    /**
     * Les pannes de l'étape gratuite, une fois par jour et par fiche. À jouer dans la transaction du paquet, oppositions relues.
     *
     * @param  list<int>  $ids
     */
    public static function compterPannesGratuites(string $workspaceId, array $ids): void
    {
        $cle = self::cle(self::POSTE_GRATUIT);
        $ids === [] || DB::update(
            "UPDATE companies AS c SET metadata = (CASE WHEN jsonb_typeof(c.metadata) = 'object' THEN c.metadata ELSE '{}'::jsonb END)
                    || jsonb_build_object('{$cle}', jsonb_build_object('n', " . self::nombreSql(self::POSTE_GRATUIT) . " + 1, 'le', ?::text))
              WHERE c.workspace_id = ? AND c.deleted_at IS NULL AND c.id = ANY(?::bigint[]) AND COALESCE(c.metadata -> '{$cle}' ->> 'le', '') <> ?",
            [self::aujourdhui(), $workspaceId, PerimetreEnrichissement::liste($ids), self::aujourdhui()],
        );
    }

    /** Une page a répondu : le réseau va bien. */
    public function lu(): void
    {
        $this->pannesDeSuite = 0;
    }

    /** @return array{int, ?string} */
    private function lire(stdClass $f): array
    {
        $essais = json_decode((string) $f->metadata, true)[self::cle($this->poste)] ?? [];

        return [(int) ($essais['n'] ?? 0), isset($essais['le']) ? (string) $essais['le'] : null];
    }

    /** @param  array{n: int, le: ?string}|null  $essais  null : retirer le compteur */
    private function ecrire(int $id, ?array $essais): int
    {
        return $this->fiches->sousVerrou($this->workspaceId, $id, function () use ($id, $essais): int {
            DB::statement("SET LOCAL app.conserver_updated_at = 'on'");

            return DB::update(
                "UPDATE companies SET metadata = (CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END - ?::text) || ?::jsonb WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL",
                [self::cle($this->poste), $essais === null ? '{}' : json_encode([self::cle($this->poste) => $essais], JSON_THROW_ON_ERROR), $id, $this->workspaceId],
            );
        });
    }

    private static function aujourdhui(): string
    {
        return Carbon::now(VerificationSite::FUSEAU)->toDateString();
    }
}
