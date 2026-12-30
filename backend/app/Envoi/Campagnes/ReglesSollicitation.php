<?php

namespace App\Envoi\Campagnes;

use App\Crm\Sollicitations\DerniereSollicitation;
use App\Envoi\Sequence\MemeEntreprise;
use Illuminate\Support\Facades\DB;

/**
 * « A-t-on le droit de solliciter cette entreprise, cette personne, par CETTE campagne ? » Lue à la préparation (`SelectionDestinataires`) ET au
 * départ du premier message (`GardeDepart`). Ce qui a été sollicité ne se lit que par `DerniereSollicitation`. Lecture seule ; une panne remonte.
 *
 * Règle 1, sans dérogation : une même famille de campagne n'écrit jamais deux fois à la même entreprise (fiches fusionnées comprises), ni à la
 * même personne sous une autre adresse ou une autre fiche.
 */
final class ReglesSollicitation
{
    public const DEJA_RECU_CAMPAGNE = 'deja_recu_campagne';

    public function __construct(private readonly DerniereSollicitation $lecteur) {}

    /**
     * @param  list<int>  $entreprises
     * @param  list<int>  $contacts
     * @return array{entreprises: array<int, array{motif: string}>, contacts: array<int, array{motif: string}>} seules les fiches refusées
     */
    public function refus(string $ws, ?string $campagneId, array $entreprises, array $contacts): array
    {
        $famille = $campagneId === null ? [] : $this->famille($ws, $campagneId);
        $recu = ['motif' => self::DEJA_RECU_CAMPAGNE];

        return [
            'entreprises' => array_fill_keys(array_keys($this->lecteur->pourEntreprises($ws, $entreprises, $famille)), $recu),
            'contacts' => array_fill_keys(array_keys($this->lecteur->pourContacts($ws, $contacts, $famille)), $recu),
        ];
    }

    /**
     * Entreprises ayant une inscription ACTIVE dans une AUTRE séquence de campagne, fiches fusionnées comprises : on les sollicite en ce moment.
     * `adresses` : les autres inscriptions à la même adresse sont tenues par l'index unique de la base, elles ne sont pas rendues ici.
     *
     * @param  list<int>  $entreprises
     * @param  array<int, string>  $adresses  entreprise => empreinte de l'adresse qu'on s'apprête à inscrire
     * @return array<int, true>
     */
    public static function activesAilleurs(string $ws, array $entreprises, ?string $sequenceId, array $adresses = []): array
    {
        if ($entreprises === []) {
            return [];
        }
        $familles = MemeEntreprise::parMembre($ws, array_values(array_unique($entreprises)));
        $sortie = [];
        foreach (DB::select(
            "SELECT i.entreprise_id AS v, i.empreinte_adresse AS empreinte FROM envoi_inscriptions i
               JOIN envoi_sequences s ON s.workspace_id = i.workspace_id AND s.id = i.sequence_id AND s.campagne_id IS NOT NULL
              WHERE i.workspace_id = ? AND i.statut = 'active' AND i.entreprise_id = ANY(?::bigint[]) AND i.sequence_id IS DISTINCT FROM ?::uuid",
            [$ws, '{' . implode(',', array_keys($familles)) . '}', $sequenceId],
        ) as $l) {
            foreach ($familles[(int) $l->v] as $demandee) {
                if (($adresses[$demandee] ?? null) !== trim((string) $l->empreinte)) {
                    $sortie[$demandee] = true;
                }
            }
        }

        return $sortie;
    }

    /** @return list<string> la campagne, sa campagne d'origine et toutes les copies « pour les nouveaux » */
    private function famille(string $ws, string $campagneId): array
    {
        return array_map(strval(...), array_column(DB::select(
            'SELECT m.id FROM envoi_campagnes c JOIN envoi_campagnes m ON m.workspace_id = c.workspace_id
                AND (m.id = COALESCE(c.famille_id, c.id) OR m.famille_id = COALESCE(c.famille_id, c.id))
              WHERE c.workspace_id = ? AND c.id = ?',
            [$ws, $campagneId],
        ), 'id'));
    }
}
