<?php

namespace App\Console\Commands;

use App\Console\Concerns\BorneLaDuree;
use App\Console\Concerns\ParcourtLesEspaces;
use App\Crm\Medias\MediasOpposes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Synchronise les médias LIÉS à une entreprise depuis leur entreprise
 * (source de vérité pour les infos d'entreprise). Évite la divergence entre
 * l'enrichissement « entreprise » et l'enrichissement « média » du MÊME entité :
 * un média rattaché à une company n'invente rien, il HÉRITE.
 *
 *  - website : HÉRITÉ seulement quand il manque ; un site déjà présent n'est jamais remplacé (relecture de #1057 :
 *    un média rattaché par son nom ou son SIREN perdait son propre site, sans trace). Seule exception : un média
 *    extrait de sa fiche (`naf-extract`), qui en reste le miroir ;
 *  - email / phone : hérités si le média ne les a pas encore.
 *
 * 🔴 2026-09-30 (relecture de #264) — l'harmonisation de la presse donne un
 * `company_id` aux titres autonomes (fiche provisoire `media:<id>`) et aux
 * lignes des listes de diffusion (source `liste-presse`) : leur site propre
 * (celui du titre) aurait été remplacé chaque nuit par celui de la fiche, sans
 * trace. Rien ne doit être perdu : pour ceux-là, le site n'est qu'HÉRITÉ quand
 * il manque (même règle que `media:sync-emissions-from-parent`).
 *
 * Une ÉMISSION portée par la fiche de sa CHAÎNE (même `company_id` que son
 * média parent) n'hérite de RIEN : les coordonnées de la chaîne ne sont pas
 * celles de l'émission.
 *
 * Idempotent (ne met à jour que ce qui diffère). Les médias AUTONOMES (sans
 * company_id : titres CPPAP, agences) ne sont pas touchés — ils s'enrichissent
 * seuls via media:find-websites.
 */
class MediaSyncFromCompanies extends Command
{
    use BorneLaDuree, ParcourtLesEspaces;

    protected $signature = 'media:sync-from-companies {--delai=900 : Durée maximale de chaque instruction SQL, en secondes : au-delà, la commande sort en erreur}';

    protected $description = 'Aligne les médias liés à une entreprise sur les infos de leur entreprise (anti-divergence).';

    public function handle(): int
    {
        return $this->dansChaqueEspaceActif(fn (string $espace): int => $this->sessionBornee(fn (): int => $this->aligner($espace)));
    }

    private function aligner(string $espace): int
    {
        $siteAHeriter = <<<'SQL'
            (c.website IS NOT NULL AND m.website IS DISTINCT FROM c.website AND (
                NULLIF(m.website, '') IS NULL
                OR (m.source = 'naf-extract' AND COALESCE(c.foreign_id, '') NOT LIKE 'media:%')
            ))
        SQL;
        $contactAHeriter = '((m.email IS NULL AND c.email_generic IS NOT NULL) OR (m.phone IS NULL AND c.phone IS NOT NULL))';
        $heritier = <<<'SQL'
            m.deleted_at IS NULL AND NOT EXISTS (
                SELECT 1 FROM media p
                WHERE m.media_type = 'tv_emission' AND p.id = m.parent_media_id AND p.company_id = m.company_id
            ) AND NOT EXISTS (SELECT 1 FROM media_podcasts mp WHERE mp.media_id = m.id)
        SQL;
        // Le média ou sa fiche opposés (SIREN, adresse, numéro) : ni site, ni contact.
        $candidats = "FROM media m JOIN companies c ON c.id = m.company_id WHERE m.workspace_id = ? AND ({$siteAHeriter} OR {$contactAHeriter}) AND {$heritier}";
        $heritier .= ' AND ' . MediasOpposes::clause('m.workspace_id', ['m.siren'], ['m.company_id']) . ' AND m.id = ANY(?::bigint[])';

        // 1) Site web : hérité SEULEMENT s'il manque. Un site déjà présent n'est jamais remplacé, sauf pour un média
        //    extrait de sa propre fiche (`naf-extract`), qui en reste le miroir.
        $site = <<<SQL
            UPDATE media m
            SET website = c.website,
                website_status = 'found',
                website_method = COALESCE(m.website_method, 'company-sync'),
                website_checked_at = now(),
                enrich_status = 'enriched',
                enriched_at = COALESCE(m.enriched_at, now()),
                updated_at = now()
            FROM companies c
            WHERE m.workspace_id = ? AND m.company_id = c.id
              AND {$siteAHeriter} AND {$heritier}
        SQL;

        // 2) Email / téléphone : hérités uniquement si le média ne les a pas.
        $contact = <<<SQL
            UPDATE media m
            SET email = COALESCE(NULLIF(m.email, ''), c.email_generic),
                phone = COALESCE(NULLIF(m.phone, ''), c.phone),
                -- Un email posé (hérité ou déjà présent) ⇒ média enrichi. Le
                -- téléphone seul ne suffit pas (cohérent avec le backfill migration).
                enrich_status = CASE
                    WHEN COALESCE(NULLIF(m.email, ''), c.email_generic) IS NOT NULL THEN 'enriched'
                    ELSE m.enrich_status END,
                enriched_at = CASE
                    WHEN COALESCE(NULLIF(m.email, ''), c.email_generic) IS NOT NULL THEN COALESCE(m.enriched_at, now())
                    ELSE m.enriched_at END,
                updated_at = now()
            FROM companies c
            WHERE m.workspace_id = ? AND m.company_id = c.id
              AND {$contactAHeriter} AND {$heritier}
        SQL;

        [$opposes, $lignes] = MediasOpposes::ecrireParLots(
            $espace,
            'm.id',
            MediasOpposes::MEDIA_ET_FICHE,
            $candidats,
            [$espace],
            MediasOpposes::DE_MEDIA_ET_FICHE,
            static fn (string $permis, string $fermees): array => [
                DB::affectingStatement($site, [$espace, $permis]),
                DB::affectingStatement(MediasOpposes::sansAdresseFermee($contact, 'm.id', 'c.email_generic', $fermees), [$espace, $permis]),
            ],
            'c',
        );
        [$siteSynced, $contactSynced] = $lignes + [0, 0];

        $this->info("✓ Sync média←entreprise : {$siteSynced} sites alignés, {$contactSynced} contacts hérités, " . count($opposes) . ' écartés (opposition).');

        return self::SUCCESS;
    }
}
