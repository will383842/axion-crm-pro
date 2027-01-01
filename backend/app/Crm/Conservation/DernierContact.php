<?php

namespace App\Crm\Conservation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LA RÈGLE DU « DERNIER CONTACT » d'une fiche `contacts` (conservation annoncée : 3 ans).
 *
 * C'est la date la PLUS RÉCENTE des faits suivants, pour la fiche et pour les fiches de l'espace à la même adresse :
 *  - échange à l'initiative de la personne (`dernier_echange_initiative_at`), ligne `personnes` de la même adresse ;
 *  - historique : formulaire, demande, rendez-vous, appel, réponse, message, tâche faite, dossier client ;
 *  - message parti (registre des départs) et réponse, stop ou opposition à une séquence ;
 *  - demande RGPD à la même adresse (sauf celle ouverte par cette liste) ;
 *  - affaire (contrat) dont la fiche est l'interlocutrice.
 * Dans le doute, on compte. Notes internes, collecte, enrichissement et rebonds ne sont pas des contacts.
 * Aucun fait : la date de création de la fiche. Une date d'avant 1990 ou dans le futur est INCONNUE.
 *
 * Lecture seule.
 */
final class DernierContact
{
    public const ANNEES = 3;

    public const ORIGINE_DEMANDE = 'liste-trois-ans';

    public static function limite(): CarbonImmutable
    {
        return CarbonImmutable::now()->subYears(self::ANNEES);
    }

    /**
     * @param  list<int>  $ids  fiches de l'espace (le contexte d'espace est posé par l'appelant)
     * @return array<int, array{le: ?string, nature: ?string, ancien: bool}> `le` nul : date inconnue
     */
    public static function pour(string $espace, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rendu = [];
        $limite = self::limite();
        $demain = CarbonImmutable::now()->addDay();
        foreach (DB::select(self::sql(), ['ids' => '{' . implode(',', array_map('intval', $ids)) . '}', 'ws' => $espace, 'origine' => self::ORIGINE_DEMANDE]) as $l) {
            $le = $l->le === null ? null : CarbonImmutable::parse((string) $l->le);
            $connue = $le !== null && $le->year >= 1990 && ($l->nature !== 'creation' || $le <= $demain);
            $rendu[(int) $l->id] = [
                'le' => $connue ? $le->toIso8601String() : null,
                'nature' => $connue ? (string) $l->nature : null,
                'ancien' => $connue && $le < $limite,
            ];
        }

        return $rendu;
    }

    public static function sql(): string
    {
        return <<<'SQL'
            WITH cibles AS (
                SELECT id, email, created_at FROM contacts WHERE workspace_id = :ws AND id = ANY(CAST(:ids AS bigint[])) AND deleted_at IS NULL
            ), lien AS (
                SELECT id AS cible, id AS fiche FROM cibles
                UNION
                SELECT c.id, x.id FROM cibles c JOIN contacts x ON x.email = c.email AND x.workspace_id = :ws
            ), faits AS (
                SELECT l.cible, x.dernier_echange_initiative_at AS le, 'echange' AS nature FROM lien l JOIN contacts x ON x.id = l.fiche
                UNION ALL
                SELECT l.cible, COALESCE(a.done_at, a.occurred_at, a.created_at),
                       CASE WHEN a.kind LIKE 'calendly%' OR a.kind = 'evenement_rencontre' OR a.type = 'meeting' THEN 'rendez_vous'
                            WHEN a.kind = 'press_reply' THEN 'reponse'
                            WHEN a.kind = 'dossier_client_synchro' THEN 'contrat'
                            WHEN a.kind IN ('form_submission', 'lead_magnet_requested', 'application_submitted', 'newsletter_optin',
                                            'newsletter_optout', 'opt_out', 'gdpr_export', 'gdpr_erasure') THEN 'demande'
                            ELSE 'echange' END
                  FROM lien l JOIN activities a ON a.workspace_id = :ws AND a.contact_id = l.fiche
                 WHERE a.kind IN ('form_submission', 'lead_magnet_requested', 'application_submitted', 'newsletter_optin', 'newsletter_optout',
                                  'opt_out', 'gdpr_export', 'gdpr_erasure', 'calendly_booked', 'calendly_completed', 'calendly_no_show',
                                  'calendly_canceled', 'evenement_rencontre', 'press_reply', 'press_release_sent', 'press_followup',
                                  'review_posted', 'call', 'linkedin_message', 'dossier_client_synchro', 'intervention_proposee',
                                  'intervention_acceptee', 'intervention_refusee', 'intervention_realisee', 'partenariat_propose',
                                  'partenariat_en_discussion', 'partenariat_accepte', 'partenariat_refuse')
                    OR (a.done_at IS NOT NULL AND a.kind = 'task')
                    OR (a.kind IS NULL AND a.type IN ('call', 'email', 'meeting'))
                UNION ALL
                SELECT l.cible, r.parti_le, 'message' FROM lien l JOIN envoi_registre_envois r ON r.workspace_id = :ws AND r.contact_id = l.fiche
                UNION ALL
                SELECT l.cible, e.recu_le, 'reponse' FROM lien l
                  JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.contact_id = l.fiche
                  JOIN envoi_inscriptions_evenements e ON e.workspace_id = i.workspace_id AND e.inscription_id = i.id AND e.evenement <> 'rebond_dur'
                UNION ALL
                SELECT c.id, p.derniere_interaction_at, 'echange' FROM cibles c JOIN personnes p ON p.workspace_id = :ws AND p.email = c.email
                UNION ALL
                SELECT c.id, d.requested_at, 'demande' FROM cibles c
                  JOIN rgpd_requests d ON d.workspace_id = :ws AND lower(d.subject_email) = lower(c.email::text)
                 WHERE d.metadata ->> 'origin' IS DISTINCT FROM :origine
                UNION ALL
                SELECT l.cible, a.updated_at, 'contrat' FROM lien l JOIN deals a ON a.workspace_id = :ws AND a.primary_contact_id = l.fiche
            ), dernier AS (
                SELECT DISTINCT ON (cible) cible, le, nature FROM faits WHERE le >= TIMESTAMPTZ '1990-01-01' ORDER BY cible, le DESC
            )
            SELECT c.id, COALESCE(d.le, c.created_at) AS le, CASE WHEN d.le IS NULL THEN 'creation' ELSE d.nature END AS nature
              FROM cibles c LEFT JOIN dernier d ON d.cible = c.id
            SQL;
    }
}
