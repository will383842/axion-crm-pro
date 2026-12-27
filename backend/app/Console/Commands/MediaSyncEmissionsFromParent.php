<?php

namespace App\Console\Commands;

use App\Console\Concerns\BorneLaDuree;
use App\Console\Concerns\ParcourtLesEspaces;
use App\Crm\Medias\MediasOpposes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Héritage ÉMISSION → CHAÎNE parente.
 *
 * Une émission TV/radio (media_type='tv_emission', rattachée via parent_media_id
 * à sa chaîne) n'a en général ni email, ni site, ni téléphone propres : ces infos
 * appartiennent à la RÉDACTION de la chaîne diffuseuse. Plutôt que d'inventer ou
 * de scraper à part, l'émission HÉRITE de sa chaîne parente — exactement comme un
 * média rattaché à une entreprise hérite de son entreprise (media:sync-from-companies).
 *
 *  - email   ← chaîne parente si l'émission n'en a pas encore
 *  - website ← chaîne parente si l'émission n'en a pas encore
 *  - phone   ← chaîne parente si l'émission n'en a pas encore
 *
 * ⚠️ N'ÉCRASE JAMAIS un champ déjà rempli sur l'émission (COALESCE + NULLIF) et
 * n'agit que si la chaîne parente porte réellement l'info (parent non-null). Le
 * garde-fou `IS DISTINCT FROM` rend la commande IDEMPOTENTE (un 2e run n'écrit rien).
 *
 * `--dry-run` compte les héritages potentiels sans écrire.
 */
class MediaSyncEmissionsFromParent extends Command
{
    use BorneLaDuree, ParcourtLesEspaces;

    protected $signature = 'media:sync-emissions-from-parent {--dry-run : Compte les héritages sans écrire en base}
        {--delai=900 : Durée maximale de chaque instruction SQL, en secondes : au-delà, la commande sort en erreur}';

    protected $description = 'Fait hériter les émissions TV/radio (email/site/tél) de leur chaîne parente (anti-divergence).';

    public function handle(): int
    {
        return $this->dansChaqueEspaceActif(fn (string $espace): int => $this->sessionBornee(fn (): int => $this->heriter($espace)));
    }

    private function heriter(string $espace): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // L'émission, sa chaîne ou leurs fiches opposées (SIREN, adresse, numéro) : rien n'est hérité.
        $manque = implode(' OR ', array_map(static fn (string $c): string => "(COALESCE(m.{$c}, '') = '' AND p.{$c} <> '')", ['email', 'website', 'phone']));
        $porteurs = ['m' => 'email', 'p' => 'email', 'cm' => 'email_generic', 'cp' => 'email_generic'];
        $de = 'FROM media m JOIN media p ON p.id = m.parent_media_id LEFT JOIN companies cm ON cm.id = m.company_id LEFT JOIN companies cp ON cp.id = p.company_id';
        $candidates = "{$de} WHERE m.workspace_id = ? AND m.media_type = 'tv_emission' AND m.deleted_at IS NULL AND ({$manque})";
        $libre = MediasOpposes::clause('m.workspace_id', ['m.siren', 'p.siren'], ['m.company_id', 'p.company_id']);

        if ($dryRun) {
            $this->warn('DRY-RUN : aucune écriture en base.');
            [$opposees, $fermees] = MediasOpposes::identifiants($espace, 'm.id', $porteurs, $candidates, [$espace], 'p');
            $exclus = MediasOpposes::tableau($opposees);
            $libre .= ' AND m.id <> ALL(?::bigint[])';

            $emails = $this->countInheritable($espace, 'email', $libre, MediasOpposes::tableau([...$opposees, ...$fermees]));
            $sites = $this->countInheritable($espace, 'website', $libre, $exclus);
            $phones = $this->countInheritable($espace, 'phone', $libre, $exclus);

            $this->info("→ Hériteraient : {$emails} emails, {$sites} sites, {$phones} téléphones, " . count($opposees) . ' écartées (opposition).');

            return self::SUCCESS;
        }
        $libre .= ' AND m.id = ANY(?::bigint[])';

        // Email : hérité uniquement si l'émission n'en a pas et que la chaîne en a un.
        $email = <<<SQL
            UPDATE media m
            SET email = COALESCE(NULLIF(m.email, ''), p.email),
                enrich_status = 'enriched',
                enriched_at = COALESCE(m.enriched_at, now()),
                updated_at = now()
            FROM media p
            WHERE m.workspace_id = ? AND m.media_type = 'tv_emission'
              AND m.parent_media_id = p.id
              AND m.deleted_at IS NULL
              AND (m.email IS NULL OR m.email = '')
              AND p.email IS NOT NULL AND p.email <> ''
              AND m.email IS DISTINCT FROM p.email
              AND {$libre}
        SQL;

        // Site web : hérité uniquement si l'émission n'en a pas et que la chaîne en a un.
        $site = <<<SQL
            UPDATE media m
            SET website = COALESCE(NULLIF(m.website, ''), p.website),
                website_status = COALESCE(m.website_status, p.website_status, 'found'),
                website_method = COALESCE(m.website_method, 'parent-sync'),
                enrich_status = 'enriched',
                enriched_at = COALESCE(m.enriched_at, now()),
                updated_at = now()
            FROM media p
            WHERE m.workspace_id = ? AND m.media_type = 'tv_emission'
              AND m.parent_media_id = p.id
              AND m.deleted_at IS NULL
              AND (m.website IS NULL OR m.website = '')
              AND p.website IS NOT NULL AND p.website <> ''
              AND m.website IS DISTINCT FROM p.website
              AND {$libre}
        SQL;

        // Téléphone : hérité uniquement si l'émission n'en a pas et que la chaîne en a un.
        $phone = <<<SQL
            UPDATE media m
            SET phone = COALESCE(NULLIF(m.phone, ''), p.phone),
                updated_at = now()
            FROM media p
            WHERE m.workspace_id = ? AND m.media_type = 'tv_emission'
              AND m.parent_media_id = p.id
              AND m.deleted_at IS NULL
              AND (m.phone IS NULL OR m.phone = '')
              AND p.phone IS NOT NULL AND p.phone <> ''
              AND m.phone IS DISTINCT FROM p.phone
              AND {$libre}
        SQL;

        [$opposees, $lignes] = MediasOpposes::ecrireParLots(
            $espace,
            'm.id',
            $porteurs,
            $candidates,
            [$espace],
            $de,
            static fn (string $permises, string $fermees): array => array_map(
                static fn (string $sql): int => DB::affectingStatement($sql, [$espace, $permises]),
                [MediasOpposes::sansAdresseFermee($email, 'm.id', 'p.email', $fermees), $site, $phone],
            ),
            'p',
        );
        [$emailSynced, $siteSynced, $phoneSynced] = $lignes + [0, 0, 0];

        $this->info("✓ Héritage émission←chaîne : {$emailSynced} emails, {$siteSynced} sites, {$phoneSynced} téléphones hérités, " . count($opposees) . ' écartées (opposition).');

        return self::SUCCESS;
    }

    /**
     * Compte (dry-run) les émissions qui hériteraient de la colonne donnée,
     * sans rien écrire. Miroir exact des conditions de l'UPDATE.
     */
    private function countInheritable(string $espace, string $column, string $libre, string $exclus): int
    {
        return (int) DB::table('media as m')
            ->join('media as p', 'm.parent_media_id', '=', 'p.id')
            ->where('m.workspace_id', $espace)
            ->where('m.media_type', 'tv_emission')
            ->whereNull('m.deleted_at')
            ->where(function ($q) use ($column) {
                $q->whereNull("m.{$column}")->orWhere("m.{$column}", '');
            })
            ->whereNotNull("p.{$column}")
            ->where("p.{$column}", '<>', '')
            ->whereRaw($libre, [$exclus])
            ->count();
    }
}
