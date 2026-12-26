<?php

namespace App\Crm\Telephone;

use App\Crm\Opposition\JournalTelephone;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * « Peut-on proposer d'appeler cette personne ? » : la SEULE décision, celle que l'appel et le rappel reçoivent et que chaque écran affiche. Lue sur TOUTES
 * les fiches de la personne (même `person_key`), corbeille comprise : {@see StatutTelephone}, le registre LinkedIn, puis toute opposition générale (STOP,
 * désinscription, art. 21, plainte, organisation, mise à l'écart). Un rebond ne ferme que l'adresse. LECTURE SEULE, un nombre fixe de requêtes par page.
 * Registre illisible : `inconnu`.
 */
final class EtatAppel
{
    /** Opposée à tout contact, elle ou son entreprise : aucun refus propre au téléphone n'est inscrit. */
    public const OPPOSITION = 'opposition';

    /** @var array<int, true> fiches dont le profil refusé est le LEUR, à la dernière lecture */
    private array $parLeurProfil = [];

    /** @return array{etat: string, motif: string|null} */
    public function pourContact(string $workspaceId, int $contact): array
    {
        $telephone = (new StatutTelephone)->pourContact($workspaceId, $contact);
        $profil = $this->avecProfils($workspaceId, [$contact => $telephone['etat']])[$contact];
        $etat = $this->avecOppositions($workspaceId, [$contact => $profil])[$contact];

        if ($etat === $telephone['etat']) {
            return $telephone;
        }
        if ($etat !== $profil) {
            return ['etat' => $etat, 'motif' => $etat === StatutTelephone::OPPOSE ? self::OPPOSITION : null];
        }
        if ($etat !== StatutTelephone::OPPOSE) {
            return ['etat' => $etat, 'motif' => null];
        }

        // Refusé par le profil d'une AUTRE fiche de même clé : peut-être une collègue à la même adresse. L'appel reste fermé, sans dire qu'elle a refusé.
        return ['etat' => $etat, 'motif' => isset($this->parLeurProfil[$contact]) ? StatutTelephone::PERSONNE : StatutTelephone::NUMERO];
    }

    /**
     * @param  list<int>  $contacts
     * @return array<int, string>
     */
    public function pourContacts(string $workspaceId, array $contacts): array
    {
        return $this->avecOppositions($workspaceId, $this->avecProfils($workspaceId, (new StatutTelephone)->pourContacts($workspaceId, $contacts)));
    }

    /**
     * Toutes les adresses de la personne ; l'organisation de la fiche demandée, et celle de sa dernière fiche vivante (l'appel se note sur elle).
     *
     * @param  array<int, string>  $etats
     * @return array<int, string>
     */
    private function avecOppositions(string $workspaceId, array $etats): array
    {
        $aLire = array_keys(array_diff($etats, [StatutTelephone::OPPOSE]));
        if ($aLire === []) {
            return $etats;
        }
        try {
            $refusees = DB::transaction(static function () use ($workspaceId, $aLire): array {
                $ids = '{' . implode(',', $aLire) . '}';
                $lignes = DB::select(
                    "WITH d AS (SELECT id, workspace_id, person_key FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[])),
                          f AS (SELECT d.id AS demande, c.id, c.email::text AS email, c.company_id, c.metadata ?? 'mis_a_l_ecart_le' AS ecartee, c.deleted_at IS NULL AS vivante
                                  FROM d JOIN contacts c ON c.workspace_id = d.workspace_id AND c.person_key = d.person_key
                                UNION SELECT d.id, c.id, c.email::text, c.company_id, c.metadata ?? 'mis_a_l_ecart_le', c.deleted_at IS NULL
                                  FROM d JOIN contacts c ON c.workspace_id = d.workspace_id AND c.id = d.id),
                          v AS (SELECT demande, max(id) FILTER (WHERE vivante) AS derniere FROM f GROUP BY demande)
                     SELECT f.demande, f.email, e.siren, COALESCE(f.ecartee, false)
                            OR EXISTS (SELECT 1 FROM d JOIN personnes p ON p.workspace_id = d.workspace_id AND p.person_key = d.person_key WHERE d.id = f.demande AND p.opposition_at IS NOT NULL) AS refus
                       FROM f JOIN v ON v.demande = f.demande
                       LEFT JOIN companies e ON e.workspace_id = ? AND e.id = f.company_id AND f.id IN (f.demande, v.derniere)",
                    [$workspaceId, $ids, $workspaceId],
                );
                $statuts = (new StatutOpposition)->pourLignes($workspaceId, array_map(static fn (\stdClass $l): array => ['email' => $l->email, 'siren' => $l->siren], $lignes), sansRebondsDurs: true);

                return array_column(array_filter($lignes, static fn (\stdClass $l, int $i): bool => $l->refus || $statuts[$i]['opposee'], ARRAY_FILTER_USE_BOTH), 'demande');
            });
        } catch (Throwable $e) {
            JournalTelephone::erreur('opposition.telephone: oppositions illisibles, aucun appel proposé', ['workspace_id' => $workspaceId], $e);

            return array_fill_keys($aLire, StatutTelephone::INCONNU) + $etats;
        }

        return array_fill_keys(array_map(intval(...), $refusees), StatutTelephone::OPPOSE) + $etats;
    }

    /**
     * @param  array<int, string>  $etats
     * @return array<int, string>
     */
    private function avecProfils(string $workspaceId, array $etats): array
    {
        $aLire = array_keys(array_diff($etats, [StatutTelephone::OPPOSE]));
        if ($aLire === []) {
            return $etats;
        }
        try {
            // Point de sauvegarde : une lecture en échec ne casse pas la transaction de l'appelant.
            $refuses = DB::transaction(function () use ($workspaceId, $aLire): array {
                $ids = '{' . implode(',', $aLire) . '}';
                $lignes = DB::select(
                    'SELECT d.id, c.id AS fiche, c.linkedin_url AS lien FROM contacts d JOIN contacts c ON c.workspace_id = d.workspace_id AND c.person_key = d.person_key
                      WHERE d.workspace_id = ? AND d.id = ANY(?::bigint[]) AND c.linkedin_url IS NOT NULL
                     UNION SELECT id, id, linkedin_url FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND linkedin_url IS NOT NULL',
                    [$workspaceId, $ids, $workspaceId, $ids],
                );

                $refusees = array_intersect_key($lignes, (new StatutOpposition)->liensRefuses($workspaceId, array_column($lignes, 'lien')));
                $this->parLeurProfil = array_fill_keys(array_column(array_filter($refusees, static fn (\stdClass $l): bool => $l->id === $l->fiche), 'id'), true);

                return array_column($refusees, 'id');
            });
        } catch (Throwable $e) {
            JournalTelephone::erreur('opposition.telephone: refus par profil illisibles, aucun appel proposé', ['workspace_id' => $workspaceId], $e);

            return array_fill_keys($aLire, StatutTelephone::INCONNU) + $etats;
        }

        return array_fill_keys(array_map(intval(...), $refuses), StatutTelephone::OPPOSE) + $etats;
    }
}
