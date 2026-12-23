<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * V4-15 — « peut-on proposer d'appeler cette personne ? », LECTURE SEULE, par LOTS : un nombre fixe de requêtes pour toute une page.
 *
 * L'opposition se lit sur TOUTES les fiches de la personne (même `person_key`), corbeille comprise : marque posée par la mise à l'écart
 * ({@see EcartTelephone}), opposition donnée à la presse, ou l'un de ses numéros dans une liste ({@see NumeroOppose}). Un standard partagé
 * ne ferme que la fiche qui le porte : le portable d'un collègue reste ouvert.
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
        } catch (Throwable $e) {
            self::journaliser($workspaceId, $e);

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
        $numeros = $siens = [];
        // `d` : la fiche demandée ; `c` : chaque fiche de la même personne.
        foreach (DB::select(
            "SELECT d.id, c.id AS fiche, c.phone, COALESCE(c.metadata ->> 'telephone_ecarte_le', c.metadata ->> 'opposition_presse_le') IS NOT NULL AS refus
             FROM contacts d JOIN contacts c ON c.workspace_id = d.workspace_id AND c.person_key = d.person_key WHERE d.workspace_id = ? AND d.id = ANY(?::bigint[])
             UNION SELECT id, id, phone, COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL
             FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[])",
            [$workspaceId, $ids = '{' . implode(',', $contacts) . '}', $workspaceId, $ids],
        ) as $l) {
            $id = (int) $l->id;
            $etats[$id] = $l->refus || $etats[$id] === self::OPPOSE ? self::OPPOSE : self::OUVERT;
            if (is_string($l->phone) && trim($l->phone) !== '') {
                $numeros[$id][] = $l->phone;
                if ((int) $l->fiche === $id) {
                    $siens[$id] = $l->phone;
                }
            }
        }
        $numeros = array_filter($numeros, static fn (int $id): bool => $etats[$id] === self::OUVERT, ARRAY_FILTER_USE_KEY); // une marque suffit
        try {
            [$refuses, $partages] = $numeros === [] ? [[], []] : DB::transaction(static function () use ($workspaceId, $numeros, $siens): array {
                $refuses = NumeroOppose::lesquels($workspaceId, array_merge(...array_values($numeros)));
                // Refusés, et portés par une AUTRE fiche de la personne : seuls ceux-là demandent de savoir s'ils sont partagés.
                $ailleurs = array_merge([], ...array_map(static fn (int $id): array => array_intersect(array_diff($numeros[$id], [$siens[$id] ?? null]), $refuses), array_keys($numeros)));

                return [$refuses, EcartTelephone::partages($workspaceId, array_values(array_unique($ailleurs)))];
            });
        } catch (Throwable $e) {
            self::journaliser($workspaceId, $e);

            return array_fill_keys(array_keys($numeros), self::INCONNU) + $etats; // les marques, elles, ont été lues
        }
        foreach ($numeros as $id => $portes) {
            if (in_array($siens[$id] ?? null, $refuses, true) || array_intersect($portes, array_diff($refuses, $partages)) !== []) {
                $etats[$id] = self::OPPOSE;
            }
        }

        return $etats;
    }

    /** Sans le message de l'erreur : il peut citer un numéro. */
    private static function journaliser(string $workspaceId, Throwable $e): void
    {
        Log::error('opposition.telephone: état du téléphone illisible, aucun appel proposé', ['workspace_id' => $workspaceId, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
    }
}
