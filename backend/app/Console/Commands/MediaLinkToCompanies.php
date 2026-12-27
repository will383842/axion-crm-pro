<?php

namespace App\Console\Commands;

use App\Console\Concerns\BorneLaDuree;
use App\Console\Concerns\ParcourtLesEspaces;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Presse\QualificationPresse;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Rattachement SÛR des médias AUTONOMES (company_id IS NULL) à leur entreprise
 * éditrice, dans la base des ~4,3M companies.
 *
 * Beaucoup de médias (titres CPPAP, agences, blogs, portails) existent sans
 * company_id : ils ont été créés depuis un registre presse, pas depuis companies.
 * Or nombre d'entre eux SONT édités par une société présente dans la base. Les
 * rattacher permet ensuite à `media:sync-from-companies` de leur faire hériter
 * site/email/téléphone — sans jamais réinventer la donnée.
 *
 * ⚠️ ZÉRO faux lien : on ne rattache QUE sur correspondance CERTAINE.
 *   (a) SIREN exact — media.siren = companies.siren (même workspace). La contrainte
 *       UNIQUE(workspace_id, siren) garantit l'unicité → aucune ambiguïté.
 *   (b) Nom exact UNIQUE — normalize_name(publisher||name) = denomination_normalized,
 *       MAIS uniquement si EXACTEMENT UNE company porte ce nom normalisé dans le
 *       workspace (garde-fou `HAVING count(*) = 1`). 0 ou >1 match → on NE rattache PAS.
 *
 * On réutilise la MÊME normalisation que la colonne générée
 * `companies.denomination_normalized` : la fonction SQL IMMUTABLE `normalize_name()`
 * (cf. migration 2026_05_16_000001) appliquée directement en base → normalisation
 * strictement identique côté media et côté companies (pas de dérive PHP↔SQL).
 *
 * Ne touche QUE `company_id` (l'héritage des contacts est délégué à
 * `media:sync-from-companies`). Idempotent : ne retraite que company_id IS NULL.
 * Requêtes ENSEMBLISTES et indexées ; l'étape (b) va par lots de médias (cf. `parNom`), chaque étape est bornée par `--delai`.
 *
 * `--dry-run` compte matchés SIREN / matchés nom-unique / ambigus / sans match.
 *
 * ── Les médias portés par une fiche PROVISOIRE `media:<id>` (2026-09-30) ──
 * L'harmonisation de la presse donne une fiche (`foreign_id` = `media:<id>`)
 * aux titres qui n'en avaient pas. Quand le SIREN d'un de ces titres (posé
 * par un registre officiel seulement : CPPAP, SPEL, agences, Sirene) désigne
 * la fiche d'un éditeur, la commande NE FUSIONNE RIEN (décision du
 * coordinateur, relecture de #264) : la paire (fiche de l'éditeur ↔ fiche
 * provisoire) est DÉPOSÉE dans la file « Doublons à vérifier » (#260), motif
 * `presse_titre_editeur`, jamais `fusion_auto`. Un humain décide ; une fusion
 * passe ensuite par les règles de #260. Une paire déjà écartée (« ce ne sont
 * pas des doublons »), déjà en file, ou dont une fusion a eu lieu (même
 * annulée) n'est JAMAIS redéposée. Une fiche provisoire dont les titres
 * désignent PLUSIEURS éditeurs n'est pas déposée (comptée).
 *
 * ── Pouvoir annuler un mauvais rattachement ──
 * Chaque lien posé est journalisé dans `business_events` (ajout seul, jamais purgé ; les fichiers de journal, eux,
 * s'effacent au bout de `LOG_DAILY_DAYS` = 14 jours) : identifiants du média et de l'entreprise, méthode, rien d'autre.
 * Lien et trace sont écrits dans la MÊME transaction : pas de trace, pas de lien.
 */
class MediaLinkToCompanies extends Command
{
    use BorneLaDuree, ParcourtLesEspaces;

    public const EVENEMENT_RATTACHEMENT = 'media.entreprise.rattachee';

    /** Liens par ligne du journal, au plus. */
    public const LIENS_PAR_LIGNE = 200;

    /** Médias cherchés par nom en une instruction, au plus. */
    public const LOT_NOMS = 500;

    protected $signature = 'media:link-to-companies {--dry-run : Compte les rattachements sans écrire en base}
        {--limit=0 : Par espace, maximum de rattachements par SIREN, puis par nom, puis de paires déposées (0 = illimité)}
        {--delai=300 : Durée maximale de chaque étape, en secondes : au-delà, elle est annulée et la commande sort en erreur}
        {--delai-total=3600 : Durée totale, en secondes : au-delà, aucun autre espace n\'est commencé et la commande sort en erreur}';

    protected $description = 'Rattache les médias autonomes à leur entreprise éditrice (SIREN exact ou nom exact UNIQUE).';

    public function handle(): int
    {
        $total = max(1, (int) $this->option('delai-total'));
        $fin = microtime(true) + $total;

        return $this->dansChaqueEspaceActif(function (string $espace) use ($total, $fin): int {
            if (microtime(true) >= $fin) {
                $message = "media:link-to-companies : durée totale de {$total} s atteinte, un espace n'a pas été traité. Ce qui était déjà validé reste.";
                $this->error('✗ ' . $message);
                Log::error($message, ['workspace_id' => $espace]);

                return self::FAILURE;
            }

            return $this->direLeDepassement(fn (): int => $this->option('dry-run')
                ? $this->etapeBornee(fn (Closure $borner): int => $this->reportDryRun($espace, $borner))
                : $this->rattacher($espace));
        });
    }

    private function rattacher(string $espace): int
    {
        $limite = max(0, (int) $this->option('limit')) ?: null; // LIMIT NULL = sans borne

        // (a) SIREN exact — match unique garanti par UNIQUE(workspace_id, siren).
        $bySiren = $this->poserEtJournaliser($espace, 'siren', static fn (): array => DB::select(<<<'SQL'
            UPDATE media m
            SET company_id = c.id,
                updated_at = now()
            FROM (
                SELECT m1.id AS media_id, c1.id
                FROM media m1
                JOIN companies c1 ON c1.siren = m1.siren AND c1.workspace_id = m1.workspace_id AND c1.deleted_at IS NULL
                WHERE m1.workspace_id = ?
                  AND m1.company_id IS NULL
                  AND m1.deleted_at IS NULL
                ORDER BY m1.id
                LIMIT ?::bigint
            ) c
            WHERE m.id = c.media_id AND m.company_id IS NULL
            RETURNING m.id AS media, m.company_id AS entreprise
        SQL, [$espace, $limite]));

        // (b) Nom exact UNIQUE.
        $byName = $this->poserEtJournaliser($espace, 'nom', fn (Closure $borner): array => $this->parNom($espace, $limite, $borner));

        [$deposees, $ambigues] = $this->etapeBornee(fn (Closure $borner): array => $this->deposerPairesTitreEditeur($espace, false, $borner, $limite));

        $this->info("✓ Rattachement média→entreprise : {$bySiren} par SIREN exact, {$byName} par nom exact unique ; {$deposees} paire(s) titre ↔ éditeur déposée(s) dans « Doublons à vérifier » ({$ambigues} ambiguë(s), non déposée(s)).");

        return self::SUCCESS;
    }

    /**
     * Les médias autonomes dont le nom normalisé est porté par EXACTEMENT une entreprise vivante de l'espace.
     *
     * Une seule requête pour tous les noms ne finissait pas (27/12, plus de 7 h) : sous la RLS, l'espace est estimé à 0,5 % de ses
     * lignes, et `normalize_name` (non « leakproof ») ne peut pas servir de condition d'index. PostgreSQL choisissait une boucle
     * imbriquée qui recalculait le nom normalisé pour chaque couple (média, nom d'entreprise). Ici, par lots :
     *   - `lot` MATERIALIZED : le nom est calculé une fois par média, puis comparé comme une simple valeur, donc par l'index
     *     `idx_companies_denom_btree`. Ne pas retirer MATERIALIZED : la fonction redescendrait dans la comparaison ;
     *   - `LIMIT 2` : deux porteuses suffisent à dire qu'un nom est ambigu, même s'il est porté par 100 000 fiches.
     * L'unicité est vérifiée dans l'instruction qui écrit. Un média que son SIREN désigne (en attente si `--limit`) n'est
     * jamais pris par son nom.
     *
     * @param  Closure(): void  $borner
     * @return array<int, \stdClass> liens écrits
     */
    private function parNom(string $espace, ?int $limite, Closure $borner): array
    {
        $ids = DB::table('media')->where('workspace_id', $espace)->whereNull('company_id')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();
        $liens = [];
        foreach (array_chunk($ids, self::LOT_NOMS) as $lot) {
            $reste = $limite === null ? null : $limite - count($liens);
            if ($reste === 0) {
                break;
            }
            $borner();
            array_push($liens, ...DB::select(<<<'SQL'
                WITH lot AS MATERIALIZED (
                    SELECT m1.id, m1.siren, normalize_name(COALESCE(NULLIF(m1.publisher, ''), m1.name)) AS norm
                    FROM media m1
                    WHERE m1.id = ANY(?::bigint[])
                      AND m1.workspace_id = ?
                      AND m1.company_id IS NULL
                      AND m1.deleted_at IS NULL
                )
                UPDATE media m
                SET company_id = x.company_id,
                    updated_at = now()
                FROM (
                    SELECT lot.id, u.company_id
                    FROM lot
                    CROSS JOIN LATERAL (
                        SELECT min(h.id) AS company_id
                        FROM (
                            SELECT c.id
                            FROM companies c
                            WHERE c.workspace_id = ? AND c.denomination_normalized = lot.norm AND c.deleted_at IS NULL
                            LIMIT 2
                        ) h
                        HAVING count(*) = 1
                    ) u
                    WHERE lot.norm <> ''
                      AND NOT EXISTS (SELECT 1 FROM companies s WHERE s.workspace_id = ? AND s.siren = lot.siren AND s.deleted_at IS NULL)
                    ORDER BY lot.id
                    LIMIT ?::bigint
                ) x
                WHERE m.id = x.id AND m.company_id IS NULL
                RETURNING m.id AS media, m.company_id AS entreprise
            SQL, ['{' . implode(',', $lot) . '}', $espace, $espace, $espace, $reste]));
        }

        return $liens;
    }

    /**
     * Pose les liens et journalise les seules lignes rendues (`RETURNING`), donc réellement écrites, dans la même transaction.
     *
     * @param  Closure(Closure(): void): array<int, \stdClass>  $poser
     * @return int nombre de liens posés
     */
    private function poserEtJournaliser(string $espace, string $methode, Closure $poser): int
    {
        return $this->etapeBornee(static function (Closure $borner) use ($espace, $methode, $poser): int {
            $liens = array_map(
                static fn (\stdClass $l): array => ['media' => (int) $l->media, 'entreprise' => (int) $l->entreprise],
                $poser($borner),
            );
            foreach (array_chunk($liens, self::LIENS_PAR_LIGNE) as $paquet) {
                $borner();
                DB::table('business_events')->insert([
                    'workspace_id' => $espace,
                    'action' => self::EVENEMENT_RATTACHEMENT,
                    'resource_type' => 'media',
                    'context' => json_encode(['methode' => $methode, 'liens' => $paquet], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }

            return count($liens);
        });
    }

    /**
     * Les fiches PROVISOIRES `media:<id>` dont un titre porte le SIREN d'une
     * fiche d'éditeur vivante : la paire va dans la file de vérification des
     * doublons — jamais fusionnée ici.
     *
     * @param  Closure(): void  $borner
     * @return array{0: int, 1: int} paires déposées (ou à déposer, à blanc), ambiguës
     */
    private function deposerPairesTitreEditeur(string $espace, bool $aBlanc, Closure $borner, ?int $limite = null): array
    {
        $paires = DB::select(
            "SELECT f.workspace_id, f.id AS provisoire, array_agg(DISTINCT c.id) AS editeurs
               FROM media m
               JOIN companies f ON f.id = m.company_id AND f.deleted_at IS NULL
                               AND f.foreign_id LIKE '" . QualificationPresse::PREFIXE_ANCRE_MEDIA . "%'
               JOIN companies c ON c.siren = m.siren AND c.workspace_id = m.workspace_id
                               AND c.deleted_at IS NULL AND c.id <> f.id
              WHERE m.workspace_id = ? AND m.deleted_at IS NULL AND m.siren IS NOT NULL
              GROUP BY f.workspace_id, f.id
              ORDER BY f.id",
            [$espace],
        );

        $deposees = 0;
        $ambigues = 0;
        foreach ($paires as $p) {
            if ($limite !== null && $deposees >= $limite) {
                break;
            }
            $editeurs = array_values(array_filter(array_map('intval', explode(',', trim((string) $p->editeurs, '{}')))));
            if (count($editeurs) !== 1) {
                $ambigues++;

                continue;
            }
            $borner();
            $ws = (string) $p->workspace_id;
            $editeur = $editeurs[0];
            $provisoire = (int) $p->provisoire;
            // Jamais redéposée : une paire déjà en file ou traitée (écartée,
            // fusionnée), dans un sens ou dans l'autre, ou déjà fusionnée —
            // même si la fusion a été annulée.
            $connue = DB::table('duplicate_flags')->where('workspace_id', $ws)->where('entity_type', 'company')
                ->where(static fn ($q) => $q
                    ->where(static fn ($x) => $x->where('entity_a_id', $editeur)->where('entity_b_id', $provisoire))
                    ->orWhere(static fn ($x) => $x->where('entity_a_id', $provisoire)->where('entity_b_id', $editeur)))
                ->exists()
                || DB::table('fusions_fiches')->where('workspace_id', $ws)
                    ->where(static fn ($q) => $q
                        ->where(static fn ($x) => $x->where('garde_id', $editeur)->where('absorbee_id', $provisoire))
                        ->orWhere(static fn ($x) => $x->where('garde_id', $provisoire)->where('absorbee_id', $editeur)))
                    ->exists();
            if ($connue) {
                continue;
            }
            if (! $aBlanc) {
                DB::table('duplicate_flags')->insert([
                    'workspace_id' => $ws,
                    'entity_type' => 'company',
                    'entity_a_id' => $editeur,
                    'entity_b_id' => $provisoire,
                    'similarity' => Rapprochement::score(Rapprochement::PRESSE_TITRE_EDITEUR),
                    'motif' => Rapprochement::PRESSE_TITRE_EDITEUR,
                    'fusion_auto' => false,
                    'detected_at' => now(),
                ]);
            }
            $deposees++;
        }

        return [$deposees, $ambigues];
    }

    /**
     * Compte, sans écrire, les 4 catégories : SIREN / nom-unique / ambigus / sans match.
     * Reproduit la logique séquentielle réelle (SIREN d'abord, nom sur le reliquat).
     *
     * @param  Closure(): void  $borner
     */
    private function reportDryRun(string $espace, Closure $borner): int
    {
        $this->warn("DRY-RUN : aucune écriture en base (espace {$espace}).");

        $total = (int) DB::table('media')
            ->where('workspace_id', $espace)
            ->whereNull('company_id')
            ->whereNull('deleted_at')
            ->count();

        // (a) médias qui matcheraient par SIREN exact (unique par contrainte).
        $bySiren = (int) DB::table('media as m')
            ->where('m.workspace_id', $espace)
            ->whereNull('m.company_id')
            ->whereNull('m.deleted_at')
            ->whereNotNull('m.siren')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('companies as c')
                    ->whereColumn('c.siren', 'm.siren')
                    ->whereColumn('c.workspace_id', 'm.workspace_id')
                    ->whereNull('c.deleted_at');
            })
            ->count();

        // (b) sur le RELIQUAT (non matché par SIREN), ventilation nom-unique / ambigu.
        //     `cand` = médias autonomes non-SIREN, avec leur nom normalisé.
        //     `grp`  = companies groupées par nom normalisé (count par workspace).
        $row = DB::selectOne(<<<'SQL'
            WITH cand AS (
                SELECT m.workspace_id,
                       normalize_name(COALESCE(NULLIF(m.publisher, ''), m.name)) AS norm
                FROM media m
                WHERE m.workspace_id = ?
                  AND m.company_id IS NULL
                  AND m.deleted_at IS NULL
                  AND NOT (
                      m.siren IS NOT NULL AND EXISTS (
                          SELECT 1 FROM companies c
                          WHERE c.siren = m.siren
                            AND c.workspace_id = m.workspace_id
                            AND c.deleted_at IS NULL
                      )
                  )
            ),
            grp AS (
                SELECT c.workspace_id, c.denomination_normalized AS norm, count(*) AS n
                FROM companies c
                WHERE c.workspace_id = ?
                  AND c.deleted_at IS NULL
                  AND c.denomination_normalized <> ''
                  AND c.denomination_normalized IN (SELECT norm FROM cand WHERE norm <> '')
                GROUP BY c.workspace_id, c.denomination_normalized
            )
            SELECT
                count(*) FILTER (WHERE g.n = 1)              AS unique_match,
                count(*) FILTER (WHERE g.n > 1)              AS ambiguous,
                count(*) FILTER (WHERE g.n IS NULL)          AS no_match
            FROM cand
            LEFT JOIN grp g ON g.workspace_id = cand.workspace_id AND g.norm = cand.norm
            WHERE cand.norm <> ''
        SQL, [$espace, $espace]);

        $uniqueMatch = (int) ($row->unique_match ?? 0);
        $ambiguous = (int) ($row->ambiguous ?? 0);
        $noMatch = (int) ($row->no_match ?? 0);

        $this->info("→ {$total} médias autonomes.");
        $this->line("   • SIREN exact         : {$bySiren}");
        $this->line("   • Nom exact UNIQUE     : {$uniqueMatch}  (seraient rattachés)");
        $this->line("   • Nom AMBIGU (>1)      : {$ambiguous}  (NON rattachés, garde-fou)");
        $this->line("   • Sans correspondance  : {$noMatch}");
        [$aDeposer, $ambigues] = $this->deposerPairesTitreEditeur($espace, true, $borner);
        $this->line("   • Paires titre ↔ éditeur à déposer dans « Doublons à vérifier » : {$aDeposer} ({$ambigues} ambiguë(s), non déposées)");

        return self::SUCCESS;
    }
}
