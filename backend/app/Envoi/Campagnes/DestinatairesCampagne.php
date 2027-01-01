<?php

namespace App\Envoi\Campagnes;

use App\Crm\Rgpd\CauseEffacement;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Gardes\RessembleAUnRefus;
use App\Envoi\Information\AttenteInformation;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\RelationAvancee;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use App\Support\MasquageCoordonnees;

/**
 * Liste nominative des destinataires d'une campagne (recette U2). LECTURE SEULE, une seule instruction par page, filtre d'espace sur chaque table
 * en plus de la RLS. L'état de chacun sort des MÊMES définitions que les compteurs (`CompteursCampagne::sqlParInscription`).
 * Une personne effacée, en corbeille ou dont l'entreprise l'est n'est jamais rendue : elle est seulement comptée (`non_affichees`).
 * L'adresse générale sans personne est affichée sous son entreprise.
 */
final class DestinatairesCampagne
{
    /** Groupe affiché => états : chaque personne est dans UN seul groupe. */
    public const GROUPES = [
        'en_file' => ['a_envoyer'], 'partis' => ['envoye', 'remis'], 'refuses' => ['rebond_dur', 'rebond_mou'], 'ont_repondu' => ['a_repondu'],
        'arretes' => ['relances_annulees'], 'exclus' => ['desinscrit', 'plainte', 'exclu'],
    ];

    private const MOTIFS = [
        Evenement::MOTIF_ENTREPRISE => 'Une autre personne de la même entreprise a répondu ou s’est opposée',
        Evenement::MOTIF_ADRESSE => 'Adresse déjà arrêtée par un autre envoi',
        ClotureInscriptionsCampagne::MOTIF_ARRETEE => 'Campagne arrêtée',
        ClotureInscriptionsCampagne::MOTIF_TERMINEE => 'Campagne terminée',
        AppartenanceCible::MOTIF_RETIRE => 'Retiré de la liste ou du segment après la préparation',
        RelationAvancee::MOTIF_CLIENT => 'Entreprise devenue cliente',
        RelationAvancee::MOTIF_RENDEZ_VOUS => 'Rendez-vous pris',
        AttenteInformation::MOTIF => 'Attend le message d’information, puis 15 jours : la campagne partira ensuite',
        Sequenceur::MOTIF_DEJA_RECU => 'A déjà reçu ce message',
        Sequenceur::MOTIF_ISSUE_INCERTAINE => 'Départ incertain : jamais renvoyé, pour éviter un doublon',
        Sequenceur::MOTIF_REPORTS_EPUISES => 'Trop de reports : abandonné',
        'garde:' . RessembleAUnRefus::MOTIF => RessembleAUnRefus::PHRASE,
        'garde:' . ReglesSollicitation::DEJA_RECU_CAMPAGNE => 'L’entreprise a déjà reçu cette campagne',
        'garde:' . ReglesSollicitation::CAMPAGNE_EXCLUE => 'A reçu une campagne que vous avez exclue',
        'garde:' . ReglesSollicitation::SOLLICITEE_RECEMMENT => 'Sollicitée trop récemment par une autre campagne',
        'garde:refus_definitif_du_serveur' => 'Refusé définitivement par le serveur d’envoi',
        'garde:' . EnvoiAutorise::SEGMENT_INCONNU => 'Type d’entreprise non ouvert aux campagnes',
        'garde:fiche_introuvable_ou_adresse_changee' => 'L’adresse de la fiche a changé',
    ];

    private const SUITE = <<<'SQL'
        , etat AS (
            SELECT f.*, CASE
                WHEN (opp OR motif_arret LIKE 'garde:opposition%') AND pla THEN 'plainte'
                WHEN opp OR motif_arret LIKE 'garde:opposition%' THEN 'desinscrit'
                WHEN dur THEN 'rebond_dur' WHEN rep THEN 'a_repondu' WHEN mou THEN 'rebond_mou'
                WHEN statut = 'arretee' THEN 'relances_annulees' WHEN env > 0 THEN 'envoye' ELSE 'a_envoyer' END AS etat
            FROM f
        ),
        pers AS MATERIALIZED (
            SELECT e.iid, e.etat, e.motif_arret, e.env, e.etape, e.code, e.le, i.population, i.contact_id, i.empreinte_adresse,
                CASE WHEN i.repli_generique THEN NULL ELSE COALESCE(c.first_name, p.first_name) END AS prenom,
                CASE WHEN i.repli_generique AND i.contact_id IS NULL THEN 'Adresse générale de l’entreprise' WHEN i.repli_generique THEN NULL WHEN i.population = 'reseau' THEN 'Apporteur ' || a.reference_externe ELSE COALESCE(c.last_name, p.last_name) END AS nom,
                COALESCE(o.denomination, p.entreprise_declaree) AS organisation,
                CASE WHEN i.repli_generique THEN o.email_generic::text ELSE COALESCE(c.email, p.email)::text END AS adresse,
                CASE i.population WHEN 'entreprises' THEN o.id IS NOT NULL AND (c.id IS NOT NULL OR (i.repli_generique AND i.contact_id IS NULL)) WHEN 'personnes' THEN p.id IS NOT NULL ELSE a.id IS NOT NULL END AS visible
            FROM etat e
                JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.id = e.iid
                -- LATERAL + LIMIT : une recherche par clé primaire et par personne, jamais un balayage du CRM entier (boucles imbriquées coupées, voir `lire`).
                LEFT JOIN LATERAL (SELECT id, first_name, last_name, email FROM contacts WHERE workspace_id = :ws AND id = i.contact_id AND deleted_at IS NULL LIMIT 1) c ON true
                LEFT JOIN LATERAL (SELECT id, denomination, email_generic FROM companies WHERE workspace_id = :ws AND id = i.entreprise_id AND deleted_at IS NULL LIMIT 1) o ON true
                -- Opposée PUIS effacée avant le correctif de #1241 : le motif est resté celui de l'opposition. L'effacement se lit donc aussi dans ses autres traces.
                LEFT JOIN LATERAL (SELECT z.id, z.first_name, z.last_name, z.email, z.entreprise_declaree FROM personnes z WHERE z.workspace_id = :ws AND z.id = i.personne_id
                    AND COALESCE(z.opposition_motif, '') NOT IN ('demande_effacement', 'opposition_puis_effacement')
                    AND NOT EXISTS (SELECT 1 FROM rgpd_requests q WHERE q.workspace_id = :ws AND q.type = 'erasure' AND q.status NOT IN ('rejected', 'expired') AND q.subject_email = z.email)
                    AND NOT EXISTS (SELECT 1 FROM opt_out WHERE email_hash = i.empreinte_adresse AND %EFFACEMENT%)
                    -- Même égalité que `k.email = z.email`, par l'index (`PorteursAdresse`) : sinon toute la table des contacts est relue pour chaque personne.
                    AND NOT EXISTS (SELECT 1 FROM public.contacts_portant_adresse(:ws, ARRAY[z.email]) AS f (id)
                        CROSS JOIN LATERAL (SELECT 1 FROM contacts WHERE workspace_id = :ws AND id = f.id AND deleted_at IS NOT NULL AND metadata ->> 'motif' = 'demande_effacement' LIMIT 1) k)
                    AND NOT EXISTS (SELECT 1 FROM abonnements b WHERE b.workspace_id = :ws AND b.personne_id = z.id AND b.motif_desabonnement = 'demande_effacement')
                    LIMIT 1) p ON true
                LEFT JOIN LATERAL (SELECT id, reference_externe FROM reseau_apporteurs WHERE workspace_id = :ws AND id = i.reseau_apporteur_id LIMIT 1) a ON true
        ),
        choix AS (
            SELECT * FROM pers WHERE visible AND etat = ANY (string_to_array(:etats, ','))
                AND (:q = '' OR lower(unaccent(concat_ws(' ', prenom, nom, organisation, CASE WHEN :clair = 'oui' THEN adresse END))) LIKE lower(unaccent(:q)))
        )
        SELECT (SELECT json_object_agg(etat, n) FROM (SELECT etat, count(*) AS n FROM pers WHERE visible GROUP BY etat) x) AS etats,
            (SELECT count(*) FROM pers WHERE NOT visible) AS caches, (SELECT count(*) FROM choix) AS total,
            (SELECT json_agg(y) FROM (SELECT * FROM choix ORDER BY le DESC NULLS LAST, iid LIMIT :limite::int OFFSET :saut::int) y) AS lignes
        SQL;

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>, groupes: array<string, int>, non_affichees: int} */
    public function page(string $ws, string $campagne, ?string $etat, ?string $groupe, string $q, int $page, int $parPage, bool $masquer): array
    {
        $etats = $groupe === null ? array_merge(...array_values(self::GROUPES)) : self::GROUPES[$groupe];
        $valeurs = [
            'etats' => implode(',', $etat === null ? $etats : array_intersect($etats, [$etat])), 'q' => $q === '' ? '' : '%' . addcslashes($q, '%_\\') . '%',
            'clair' => $masquer ? 'non' : 'oui', // adresse masquée : la recherche ne doit pas permettre de la deviner
            'limite' => (string) $parPage, 'saut' => (string) (($page - 1) * $parPage),
        ];
        [$sql, $liaisons] = CompteursCampagne::preparer($ws, [$campagne], CompteursCampagne::sqlParInscription() . str_replace('%EFFACEMENT%', CauseEffacement::LIGNE, self::SUITE), $valeurs);
        $r = CompteursCampagne::lire($ws, $sql, $liaisons)[0];
        /** @var array<string, int> $parEtat */
        $parEtat = (array) json_decode((string) ($r->etats ?? '{}'), true);
        $total = (int) $r->total;

        return [
            'data' => array_map(fn (array $l): array => self::exposer($l, $campagne, $masquer), array_values((array) json_decode((string) ($r->lignes ?? '[]'), true))),
            'meta' => ['page' => $page, 'par_page' => $parPage, 'total' => $total, 'pages' => (int) ceil($total / $parPage)],
            'groupes' => array_map(static fn (array $e): int => array_sum(array_intersect_key($parEtat, array_flip($e))), self::GROUPES),
            'non_affichees' => (int) $r->caches,
        ];
    }

    /**
     * @param  array<string, mixed>  $l
     * @return array<string, mixed> forme `Destinataire` du contrat
     */
    private static function exposer(array $l, string $campagne, bool $masquer): array
    {
        $adresse = (string) $l['adresse'];
        // La fiche porte aujourd'hui une AUTRE adresse que celle de l'inscription : on ne prétend pas avoir écrit à celle-là.
        if ($adresse !== '' && ListeSuppression::empreinte($adresse) !== trim((string) $l['empreinte_adresse'])) {
            $adresse = '';
        }

        return [
            'id' => $l['iid'], 'campagne_id' => $campagne, 'contact_id' => $l['contact_id'],
            'adresse' => $masquer ? (string) MasquageCoordonnees::email($adresse) : $adresse,
            'prenom' => $l['prenom'], 'nom' => $l['nom'], 'organisation' => $l['organisation'], 'etape' => $l['etape'], 'etat' => $l['etat'],
            'dernier_evenement_le' => $l['le'] === null ? null : (new \DateTimeImmutable($l['le']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'code_serveur' => str_starts_with((string) $l['etat'], 'rebond') ? $l['code'] : null,
            'motif' => match (true) {
                $l['etat'] === 'desinscrit' && $l['env'] === 0 => 'Opposition connue avant le départ : rien ne lui a été envoyé',
                $l['etat'] === 'relances_annulees' => self::MOTIFS[$l['motif_arret']] ?? 'Écartée par un contrôle avant le départ',
                default => null,
            },
        ];
    }
}
