<?php

namespace App\Crm\Telephone;

use App\Crm\Opposition\JournalTelephone;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * « Peut-on proposer d'appeler cette personne ? », refus par profil LinkedIn compris : {@see StatutTelephone}, puis le registre LinkedIn, lu sur
 * TOUTES les fiches de la personne (même `person_key`), corbeille comprise. LECTURE SEULE, deux requêtes par page. Registre illisible : `inconnu`.
 */
final class EtatAppel
{
    /** @var array<int, true> fiches dont le profil refusé est le LEUR, à la dernière lecture */
    private array $parLeurProfil = [];

    /** @return array{etat: string, motif: string|null} */
    public function pourContact(string $workspaceId, int $contact): array
    {
        $telephone = (new StatutTelephone)->pourContact($workspaceId, $contact);
        $etat = $this->avecProfils($workspaceId, [$contact => $telephone['etat']])[$contact];

        if ($etat === $telephone['etat']) {
            return $telephone;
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
        return $this->avecProfils($workspaceId, (new StatutTelephone)->pourContacts($workspaceId, $contacts));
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
