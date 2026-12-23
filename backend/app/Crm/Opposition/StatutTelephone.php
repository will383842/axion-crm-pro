<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * V4-15 — « peut-on proposer d'appeler cette personne ? », LECTURE SEULE, par LOTS : un nombre fixe de requêtes pour toute une page.
 *
 * L'opposition se lit sur TOUTES les fiches de la personne (même `person_key`), corbeille comprise : marque posée par la mise à l'écart
 * ({@see EcartTelephone}), opposition donnée à la presse, ou l'un de ses numéros dans une liste ({@see NumeroOppose}).
 * Lecture impossible (clé d'empreinte absente, erreur SQL) : `inconnu`, jamais `ouvert`. Un numéro seulement illisible n'est pas opposé.
 */
final class StatutTelephone
{
    public const OUVERT = 'ouvert';

    public const OPPOSE = 'oppose';

    public const INCONNU = 'inconnu';

    /**
     * @param  list<int>  $contacts
     * @return array<int, self::OUVERT|self::OPPOSE|self::INCONNU>
     */
    public function pourContacts(string $workspaceId, array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }
        try {
            // Point de sauvegarde : une lecture en échec ne casse pas la transaction de l'appelant.
            return DB::transaction(fn (): array => $this->lire($workspaceId, $contacts));
        } catch (Throwable) {
            return array_fill_keys($contacts, self::INCONNU);
        }
    }

    /**
     * @param  list<int>  $contacts
     * @return array<int, self::OUVERT|self::OPPOSE|self::INCONNU>
     */
    private function lire(string $workspaceId, array $contacts): array
    {
        $etats = array_fill_keys($contacts, self::INCONNU); // une fiche introuvable reste inconnue
        $numeros = [];
        // `d` : la fiche demandée ; `c` : chaque fiche de la même personne.
        foreach (DB::select(
            "SELECT d.id, c.phone, COALESCE(c.metadata ->> 'telephone_ecarte_le', c.metadata ->> 'opposition_presse_le') IS NOT NULL AS refus
             FROM contacts d JOIN contacts c ON c.workspace_id = d.workspace_id AND c.person_key = d.person_key WHERE d.workspace_id = ? AND d.id = ANY(?::bigint[])
             UNION SELECT id, phone, COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL
             FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[])",
            [$workspaceId, $ids = '{' . implode(',', $contacts) . '}', $workspaceId, $ids],
        ) as $l) {
            $id = (int) $l->id;
            $etats[$id] = $l->refus || $etats[$id] === self::OPPOSE ? self::OPPOSE : self::OUVERT;
            if (is_string($l->phone) && trim($l->phone) !== '') {
                $numeros[$id][] = $l->phone;
            }
        }
        $numeros = array_filter($numeros, static fn (int $id): bool => $etats[$id] === self::OUVERT, ARRAY_FILTER_USE_KEY); // une marque suffit
        try {
            $refuses = $numeros === [] ? [] : DB::transaction(static fn (): array => NumeroOppose::lesquels($workspaceId, array_merge(...array_values($numeros))));
        } catch (Throwable) {
            return array_fill_keys(array_keys($numeros), self::INCONNU) + $etats; // les marques, elles, ont été lues
        }
        foreach ($numeros as $id => $portes) {
            if (array_intersect($portes, $refuses) !== []) {
                $etats[$id] = self::OPPOSE;
            }
        }

        return $etats;
    }
}
