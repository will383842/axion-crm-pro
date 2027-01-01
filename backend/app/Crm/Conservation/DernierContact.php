<?php

namespace App\Crm\Conservation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LA RÈGLE DU « DERNIER CONTACT » d'une fiche `contacts` (conservation annoncée : 3 ans).
 *
 * Seul compte ce qui VIENT DE LA PERSONNE ou se fait AVEC ELLE. C'est la date la plus récente des faits suivants, pour la
 * fiche et pour les fiches de l'espace à la même adresse :
 *  - échange à son initiative, formulaire, demande, avis, candidature, abonnement ou désabonnement ;
 *  - rendez-vous, appel, rencontre, intervention ou partenariat auquel elle a répondu, relation LinkedIn acceptée ;
 *  - réponse à un message (reconnue par une séquence, ou reçue de son adresse), STOP ou opposition ;
 *  - demande RGPD à la même adresse (sauf celle ouverte par cette liste) ;
 *  - dossier client, et affaire arrivée au moins à « a répondu » dont la fiche est l'interlocutrice.
 *
 * NE COMPTENT PAS : un message envoyé par nous et resté sans réponse, une relance, une proposition, une tâche, une note,
 * une affaire sans réponse, une réponse automatique d'absence, la collecte, un rebond.
 *
 * Aucun fait : la date de création de la fiche. Une date d'avant 1990 ou dans le futur est INCONNUE : sauf fait récent
 * par ailleurs, la fiche est alors comptée à part, jamais retenue ni oubliée en silence.
 *
 * Lecture seule. Les fiches de même adresse se cherchent par `contacts_portant_adresse` : sous la sécurité par espace, une égalité
 * sur `email` n'atteint pas l'index et relirait toute la table à chaque tranche et à chaque page.
 */
final class DernierContact
{
    public const ANNEES = 3;

    public const ORIGINE_DEMANDE = 'liste-trois-ans';

    public static function limite(): CarbonImmutable
    {
        return CarbonImmutable::now()->subYears(self::ANNEES);
    }

    /** Au-delà, une date est une erreur de saisie. */
    public static function futur(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDay();
    }

    /**
     * @param  list<int>  $ids  fiches de l'espace (le contexte d'espace est posé par l'appelant)
     * @return array<int, array{le: ?string, nature: ?string, ancien: bool, en_demande: bool}> `le` nul : date inconnue ;
     *                                                                                         `en_demande` : effacement demandé, pas encore traité
     */
    public static function pour(string $espace, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rendu = [];
        $limite = self::limite();
        foreach (DB::select(self::sql(), [
            'ids' => '{' . implode(',', array_map('intval', $ids)) . '}', 'ws' => $espace, 'origine' => self::ORIGINE_DEMANDE,
            'futur' => self::futur()->toIso8601String(),
        ]) as $l) {
            $le = $l->le === null ? null : CarbonImmutable::parse((string) $l->le);
            $recent = $le !== null && $le >= $limite;
            $connue = $le !== null && ($recent || ! $l->douteux);
            $rendu[(int) $l->id] = [
                'le' => $connue ? $le->toIso8601String() : null,
                'nature' => $connue ? (string) $l->nature : null,
                'ancien' => $connue && ! $recent,
                'en_demande' => (bool) $l->en_demande,
            ];
        }

        return $rendu;
    }

    public static function sql(): string
    {
        return <<<'SQL'
            WITH cibles AS (
                SELECT id, email, created_at, public.empreinte_adresse_sql(email::text) AS empreinte
                  FROM contacts WHERE workspace_id = :ws AND id = ANY(CAST(:ids AS bigint[])) AND deleted_at IS NULL
            ), lien AS (
                SELECT id AS cible, id AS fiche FROM cibles
                UNION
                SELECT c.id, x.id
                  FROM public.contacts_portant_adresse(CAST(:ws AS uuid), ARRAY(SELECT DISTINCT email FROM cibles WHERE email <> '')) AS memes(id)
                  JOIN contacts x ON x.id = memes.id JOIN cibles c ON c.email = x.email
            ), fiches AS (
                SELECT l.cible, l.fiche, x.person_key, x.dernier_echange_initiative_at FROM lien l JOIN contacts x ON x.id = l.fiche
            ), historique AS (
                SELECT f.cible, a.kind, a.type, a.occurred_at, a.created_at
                  FROM fiches f JOIN activities a ON a.workspace_id = :ws AND a.contact_id = f.fiche
                UNION ALL
                SELECT f.cible, a.kind, a.type, a.occurred_at, a.created_at
                  FROM fiches f JOIN activities a ON a.workspace_id = :ws AND a.person_key = f.person_key
            ), faits AS (
                SELECT cible, dernier_echange_initiative_at AS le, 'echange' AS nature FROM fiches
                UNION ALL
                SELECT cible, CASE WHEN occurred_at <= CAST(:futur AS timestamptz) THEN occurred_at ELSE created_at END,
                       CASE WHEN kind LIKE 'calendly%' OR kind = 'evenement_rencontre' OR type = 'meeting' THEN 'rendez_vous'
                            WHEN kind = 'press_reply' THEN 'reponse'
                            WHEN kind = 'dossier_client_synchro' THEN 'contrat'
                            WHEN kind IN ('form_submission', 'lead_magnet_requested', 'application_submitted', 'newsletter_optin',
                                          'newsletter_optout', 'opt_out', 'gdpr_export', 'gdpr_erasure') THEN 'demande'
                            ELSE 'echange' END
                  FROM historique
                 WHERE kind IN ('form_submission', 'lead_magnet_requested', 'application_submitted', 'newsletter_optin', 'newsletter_optout',
                                'opt_out', 'gdpr_export', 'gdpr_erasure', 'calendly_booked', 'calendly_completed', 'calendly_no_show',
                                'calendly_canceled', 'evenement_rencontre', 'press_reply', 'review_posted', 'call', 'dossier_client_synchro',
                                'intervention_acceptee', 'intervention_refusee', 'intervention_realisee',
                                'partenariat_en_discussion', 'partenariat_accepte', 'partenariat_refuse')
                    OR (kind IS NULL AND type IN ('call', 'meeting'))
                UNION ALL
                SELECT f.cible, e.recu_le, 'reponse' FROM fiches f
                  JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.contact_id = f.fiche
                  JOIN envoi_inscriptions_evenements e ON e.workspace_id = i.workspace_id AND e.inscription_id = i.id AND e.evenement <> 'rebond_dur'
                UNION ALL
                SELECT c.id, r.recue_le, 'reponse' FROM cibles c
                  JOIN envoi_reponses r ON r.workspace_id = :ws AND r.empreinte_expediteur = CAST(c.empreinte AS bpchar)
                  JOIN envoi_evenements e ON e.id = r.evenement_id AND e.classe <> 'auto_reponse'
                UNION ALL
                SELECT f.cible, r.recue_le, 'reponse' FROM fiches f
                  JOIN envoi_reponses_classements k ON k.workspace_id = :ws AND k.contact_id = f.fiche
                  JOIN envoi_reponses r ON r.id = k.reponse_id
                  JOIN envoi_evenements e ON e.id = r.evenement_id AND e.classe <> 'auto_reponse'
                UNION ALL
                SELECT c.id, o.enregistree_le, 'demande' FROM cibles c
                  JOIN envoi_oppositions o ON o.workspace_id = :ws AND o.empreinte_adresse = CAST(c.empreinte AS bpchar)
                UNION ALL
                SELECT c.id, o.created_at, 'demande' FROM cibles c JOIN opt_out o ON o.email_hash = c.empreinte
                UNION ALL
                SELECT c.id, GREATEST(p.derniere_interaction_at, p.opposition_at), 'echange' FROM cibles c
                  JOIN personnes p ON p.workspace_id = :ws AND p.email_hash = c.empreinte
                UNION ALL
                SELECT f.cible, GREATEST(p.derniere_interaction_at, p.opposition_at), 'echange' FROM fiches f
                  JOIN personnes p ON p.workspace_id = :ws AND p.contact_id = f.fiche
                UNION ALL
                SELECT f.cible, CAST(r.relation_le AS timestamptz), 'echange' FROM fiches f
                  JOIN relations_linkedin r ON r.workspace_id = :ws AND r.contact_id = f.fiche
                UNION ALL
                SELECT f.cible, j.recu_le, 'echange' FROM fiches f
                  JOIN pl_prospects p ON p.workspace_id = :ws AND p.contact_id = f.fiche
                  JOIN pl_journal j ON j.workspace_id = p.workspace_id AND j.prospect_id = p.id
                   AND j.evenement IN ('invitation_acceptee', 'a_repondu', 'interesse', 'rdv_pris', 'non', 'opposition')
                UNION ALL
                SELECT c.id, d.requested_at, 'demande' FROM cibles c
                  JOIN rgpd_requests d ON d.workspace_id = :ws AND d.subject_email = c.email
                 WHERE d.metadata ->> 'origin' IS DISTINCT FROM :origine
                UNION ALL
                SELECT f.cible, a.updated_at, 'contrat' FROM fiches f
                  JOIN deals a ON a.workspace_id = :ws AND a.primary_contact_id = f.fiche AND a.etape IN ('repondu', 'rendez_vous', 'devis', 'gagne')
            ), juges AS (
                SELECT cible, le, nature, le BETWEEN TIMESTAMPTZ '1990-01-01' AND CAST(:futur AS timestamptz) AS sure FROM faits WHERE le IS NOT NULL
                UNION ALL
                SELECT id, created_at, 'creation', created_at BETWEEN TIMESTAMPTZ '1990-01-01' AND CAST(:futur AS timestamptz) FROM cibles
                 WHERE NOT EXISTS (SELECT 1 FROM faits f WHERE f.cible = cibles.id AND f.le IS NOT NULL)
            ), dernier AS (
                SELECT DISTINCT ON (cible) cible, le, nature FROM juges WHERE sure ORDER BY cible, le DESC
            ), douteux AS (
                SELECT DISTINCT cible FROM juges WHERE NOT sure
            )
            SELECT c.id, d.le, d.nature, x.cible IS NOT NULL AS douteux,
                   COALESCE(c.email IN (SELECT q.subject_email FROM rgpd_requests q WHERE q.workspace_id = :ws
                                         AND q.type = 'erasure' AND q.status IN ('pending', 'processing')), false) AS en_demande
              FROM cibles c LEFT JOIN dernier d ON d.cible = c.id LEFT JOIN douteux x ON x.cible = c.id
            SQL;
    }
}
