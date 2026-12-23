<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Rgpd\MiseAEcart;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-03 — tout ce que le CRM relie à une fiche : personnes, médias, inscriptions à un envoi, transmissions d'apporteurs. SEULE
 * lecture, partagée par les noms à masquer ({@see NomsDePersonnes}) et par les oppositions ({@see OppositionsEntreprise}).
 * LECTURE SEULE, par lots.
 *
 * Chaque ligne porte ses coordonnées (une colonne par nature ; `email_hash` : des empreintes séparées par une espace ; `libre` : un tableau JSON à fouiller) et `opposee` : une
 * MARQUE d'opposition posée sur la ligne elle-même. La corbeille (`deleted_at`) est lue EXPRÈS : une personne retirée reste
 * connue, mais la corbeille seule n'est pas une opposition (la console y range aussi les doublons).
 *
 * BORNE : au-delà de `LIGNES_MAX` lignes reliées, la fiche est rendue opposée (on ne peut plus tout vérifier) au lieu de faire
 * échouer toute la recherche. Table ou colonne ajoutée au CRM : `InventaireOppositionsTest` rougit tant qu'elle n'est pas classée.
 */
final class PersonnesDeLaFiche
{
    public const LIGNES_MAX = 300;

    /** `nature` d'une ligne de média : ses coordonnées comptent, mais ce n'est pas une personne. */
    public const MEDIA = 'media';

    private const COLONNES = ['prenom', 'nom', 'email', 'email_hash', 'phone', 'linkedin', 'site', 'libre', 'origine', 'nature', 'role', 'opposee'];

    private const INSCRIPTION_OPPOSEE = "i.motif_arret IN ('stop', 'opposition', 'garde:opposition')"
        . " OR EXISTS (SELECT 1 FROM envoi_inscriptions_evenements e WHERE e.inscription_id = i.id AND e.evenement IN ('stop', 'opposition'))";

    /**
     * Mise à l'écart, opposition de presse ou effacement ; ou STOP de cette personne, même si son adresse a changé depuis, et même
     * si l'envoi était inscrit par une AUTRE fiche. Une réponse classée STOP une fois, à tort ou à raison, compte : le doute écarte.
     */
    private const CONTACT_OPPOSE = "jsonb_exists_any(COALESCE(c.metadata, '{}'::jsonb), ARRAY['mis_a_l_ecart_le', 'opposition_presse_le', 'telephone_ecarte_le']) OR c.metadata ->> 'motif' = '" . MiseAEcart::MOTIF_EFFACEMENT . "'"
        . ' OR EXISTS (SELECT 1 FROM envoi_liens_desinscription l JOIN envoi_oppositions o ON o.lien_id = l.id WHERE l.workspace_id = c.workspace_id AND l.contact_id = c.id)'
        . ' OR EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = c.workspace_id AND i.contact_id = c.id AND (' . self::INSCRIPTION_OPPOSEE . '))'
        . " OR EXISTS (SELECT 1 FROM envoi_reponses_classements g JOIN envoi_reponses_classements s ON s.reponse_id = g.reponse_id AND s.classement = 'stop' WHERE g.workspace_id = c.workspace_id AND g.contact_id = c.id)";

    /** Les adresses auxquelles on lui a écrit, en empreinte : un STOP y est rangé, même si son adresse a changé depuis. */
    private const ADRESSES_DU_CONTACT = "(SELECT string_agg(a.e, ' ') FROM (SELECT i.empreinte_adresse::text AS e FROM envoi_inscriptions i WHERE i.workspace_id = c.workspace_id AND i.contact_id = c.id"
        . ' UNION SELECT l.empreinte_adresse::text FROM envoi_liens_desinscription l WHERE l.workspace_id = c.workspace_id AND l.contact_id = c.id) a)';

    private const ADRESSES_DE_LA_PERSONNE = "concat_ws(' ', p.email_hash, (SELECT string_agg(i.empreinte_adresse::text, ' ') FROM envoi_inscriptions i WHERE i.workspace_id = p.workspace_id AND i.personne_id = p.id))";

    /** Opposition, désabonnement, ou accord retiré sans accord plus récent. */
    private const PERSONNE_OPPOSEE = "p.opposition_at IS NOT NULL OR EXISTS (SELECT 1 FROM abonnements a WHERE a.personne_id = p.id AND a.statut = 'desabonne')"
        . " OR (SELECT x ->> 'nature' FROM jsonb_array_elements(CASE WHEN jsonb_typeof(p.consentements) = 'array' THEN p.consentements ELSE '[]' END) x"
        . " WHERE x ->> 'nature' IN ('optin', 'retrait') ORDER BY x ->> 'date' DESC, x ->> 'nature' DESC LIMIT 1) = 'retrait'"
        . ' OR EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = p.workspace_id AND i.personne_id = p.id AND (' . self::INSCRIPTION_OPPOSEE . '))';

    /**
     * @param  list<stdClass>  $lignes  fiches portant id et siren
     * @return array<int, list<stdClass>> id de fiche => lignes aux colonnes de `COLONNES`
     */
    public function lire(string $workspaceId, array $lignes): array
    {
        $ids = array_map(static fn (stdClass $l): int => (int) $l->id, $lignes);
        $connues = array_fill_keys($ids, []);
        $fiches = ['{' . implode(',', $ids) . '}', '{' . implode(',', array_map(static fn (stdClass $l): string => preg_match('/^\d{9}$/', trim((string) $l->siren)) === 1 ? trim((string) $l->siren) : 'NULL', $lignes)) . '}'];
        foreach (self::lectures() as $sql) {
            foreach (DB::select($sql, [...$fiches, $workspaceId]) as $p) {
                $connues[(int) $p->fiche][] = $p;
            }
        }
        foreach ($connues as $id => $siennes) {
            if (count($siennes) > self::LIGNES_MAX) {
                $connues[$id] = [(object) (['opposee' => true] + array_fill_keys(self::COLONNES, null))];
            }
        }

        return $connues;
    }

    /** @return list<string> */
    private static function lectures(): array
    {
        $contact = ['prenom' => 'c.first_name', 'nom' => 'c.last_name', 'email' => 'c.email', 'email_hash' => self::ADRESSES_DU_CONTACT, 'phone' => 'c.phone', 'linkedin' => 'c.linkedin_url', 'origine' => 'c.discovery_source', 'nature' => "c.metadata ->> 'kind'",
            'role' => 'c.role', 'libre' => 'jsonb_build_array(c.metadata, c.sources, ' . self::lien('c.twitter_url') . ')', 'opposee' => self::CONTACT_OPPOSE];
        $personne = ['prenom' => 'p.first_name', 'nom' => 'p.last_name', 'email' => 'p.email', 'email_hash' => self::ADRESSES_DE_LA_PERSONNE, 'phone' => 'p.phone', 'opposee' => self::PERSONNE_OPPOSEE];
        $praticien = ['prenom' => 'h.prenom', 'nom' => 'h.nom', 'email' => 'h.email', 'phone' => 'h.phone'];
        $journaliste = ['prenom' => 'j.first_name', 'nom' => 'j.last_name', 'email' => 'j.email', 'phone' => 'j.phone', 'linkedin' => self::profil('j.linkedin_slug'),
            'libre' => 'jsonb_build_array(j.socials, ' . self::lien('j.source_url') . ')', 'opposee' => 'j.opt_out'];
        $media = ['nature' => "'" . self::MEDIA . "'", 'email' => 'm.email', 'phone' => 'm.phone', 'site' => 'm.website', 'libre' => 'jsonb_build_array(m.socials)'];
        $ailleurs = 'c.workspace_id = f.ws AND c.company_id IS DISTINCT FROM f.fiche';
        // `media.siren` n'a pas d'index : jointure, et non une lecture par fiche.
        $parSiren = 'media m ON m.siren = f.siren::bpchar AND m.workspace_id = f.ws AND m.company_id IS DISTINCT FROM f.fiche';

        return [
            self::parFiche($contact, 'contacts c WHERE c.company_id = f.fiche AND c.workspace_id = f.ws'),
            self::parFiche($contact, "deals d JOIN contacts c ON c.id = d.primary_contact_id WHERE d.company_id = f.fiche AND d.workspace_id = f.ws AND {$ailleurs}"),
            self::parFiche($contact, "personnes p JOIN contacts c ON c.id = p.contact_id WHERE p.company_id = f.fiche AND p.workspace_id = f.ws AND {$ailleurs}"),
            self::parFiche($contact, "journalists j JOIN contacts c ON c.id = j.contact_id WHERE j.company_id = f.fiche AND j.workspace_id = f.ws AND {$ailleurs}"),
            self::parFiche($contact, "media m JOIN journalists j ON j.media_id = m.id JOIN contacts c ON c.id = j.contact_id WHERE m.company_id = f.fiche AND m.workspace_id = f.ws AND {$ailleurs}"),
            self::parFiche($personne, 'personnes p WHERE p.company_id = f.fiche AND p.workspace_id = f.ws'),
            self::parFiche($personne, 'contacts c JOIN personnes p ON p.contact_id = c.id WHERE c.company_id = f.fiche AND p.workspace_id = f.ws AND p.company_id IS DISTINCT FROM f.fiche'),
            self::parFiche($personne, 'contacts c JOIN personnes p ON p.workspace_id = c.workspace_id AND p.person_key = c.person_key WHERE c.company_id = f.fiche AND p.workspace_id = f.ws'
                . ' AND p.company_id IS DISTINCT FROM f.fiche AND p.contact_id IS DISTINCT FROM c.id'),
            self::parFiche($praticien, 'health_practitioners h WHERE h.company_id = f.fiche AND h.workspace_id = f.ws'),
            self::parFiche($praticien, 'health_practitioners h WHERE h.siren = f.siren::bpchar AND h.workspace_id = f.ws AND h.company_id IS DISTINCT FROM f.fiche'),
            self::parFiche($journaliste, 'journalists j WHERE j.company_id = f.fiche AND j.workspace_id = f.ws'),
            self::parFiche($journaliste, 'media m JOIN journalists j ON j.media_id = m.id WHERE m.company_id = f.fiche AND j.workspace_id = f.ws AND j.company_id IS DISTINCT FROM f.fiche'),
            self::parFiche($journaliste, 'contacts c JOIN journalists j ON j.contact_id = c.id WHERE c.company_id = f.fiche AND j.workspace_id = f.ws AND j.company_id IS DISTINCT FROM f.fiche'),
            self::parJointure($journaliste, "{$parSiren} JOIN journalists j ON j.media_id = m.id"),
            self::parFiche($media, 'media m WHERE m.company_id = f.fiche AND m.workspace_id = f.ws'),
            self::parJointure($media, $parSiren),
            self::parFiche(['email_hash' => 'i.empreinte_adresse', 'opposee' => self::INSCRIPTION_OPPOSEE], 'envoi_inscriptions i WHERE i.workspace_id = f.ws AND i.entreprise_id = f.fiche'),
            self::parJointure(['linkedin' => self::profil('l.linkedin_slug')], 'pl_prospects l ON l.siren = f.siren::bpchar AND l.workspace_id = f.ws'),
            self::parJointure(['libre' => 'jsonb_build_array(r.charge)', 'opposee' => "r.statut IN ('opposee', 'effacee')"], 'reseau_enrichissements r ON r.cible_entreprise_id = f.fiche AND r.workspace_id = f.ws'),
        ];
    }

    /**
     * Une lecture par fiche, dans un index, arrêtée à la borne.
     *
     * @param  array<string, string>  $champs
     */
    private static function parFiche(array $champs, string $source): string
    {
        return 'SELECT f.fiche, x.* FROM ' . self::FICHES . ' CROSS JOIN LATERAL (SELECT ' . self::champs($champs) . " FROM {$source} LIMIT " . (self::LIGNES_MAX + 1) . ') x';
    }

    /**
     * Sans index sur le lien : une seule passe pour tout le lot, puis la même borne.
     *
     * @param  array<string, string>  $champs
     */
    private static function parJointure(array $champs, string $source): string
    {
        return 'SELECT * FROM (SELECT f.fiche, row_number() OVER (PARTITION BY f.fiche) AS rang, ' . self::champs($champs) . ' FROM ' . self::FICHES . " JOIN {$source}) x WHERE rang <= " . (self::LIGNES_MAX + 1);
    }

    private const FICHES = '(SELECT u.fiche, u.siren, w.ws FROM unnest(?::bigint[], ?::text[]) AS u(fiche, siren) CROSS JOIN (SELECT ?::uuid AS ws) w) f';

    /** @param  array<string, string>  $champs */
    private static function champs(array $champs): string
    {
        return implode(', ', array_map(static fn (string $c): string => match (true) {
            $c === 'opposee' => 'COALESCE(' . ($champs[$c] ?? 'false') . ', false)',
            isset($champs[$c]) => "({$champs[$c]})::text",
            default => 'NULL::text',
        } . " AS {$c}", self::COLONNES));
    }

    /** Un lien saisi sans « https:// » reste un lien. */
    private static function lien(string $colonne): string
    {
        return "regexp_replace(btrim({$colonne}), '^(https?:)?(//)?', 'https://', 'i')";
    }

    private static function profil(string $colonne): string
    {
        return "'https://www.linkedin.com/in/' || {$colonne}";
    }
}
