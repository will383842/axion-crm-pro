<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * V4-15 — « peut-on proposer d'appeler cette personne ? », LECTURE SEULE, par LOTS : un nombre fixe de requêtes pour toute une page.
 *
 * L'opposition se lit sur TOUTES les fiches de la personne (même `person_key`), corbeille comprise : marque posée par la mise à l'écart
 * ({@see EcartTelephone}), opposition donnée à la presse, ou l'un de ses numéros dans une liste ({@see NumeroOppose}). Un standard partagé
 * ne ferme que la fiche qui le porte : le portable d'un collègue reste ouvert. Une fiche sans clé, au même nom et au même numéro qu'une fiche
 * marquée, est la même personne : c'est ainsi qu'une fiche collectée après le refus reste fermée ({@see EcartTelephone::refusAuMemeNumero()}).
 * Lecture impossible (clé d'empreinte absente, erreur SQL) : `inconnu`, jamais `ouvert`. Un numéro seulement illisible n'est pas opposé.
 */
final class StatutTelephone
{
    public const OUVERT = 'ouvert';

    public const OPPOSE = 'oppose';

    public const INCONNU = 'inconnu';

    /** Pourquoi c'est opposé : la personne a refusé, ou seul ce numéro est opposé (standard, refus donné par quelqu'un d'autre). */
    public const PERSONNE = 'personne';

    public const NUMERO = 'numero';

    /** @var array<int, self::PERSONNE|self::NUMERO> motif de chaque fiche opposée, à la dernière lecture */
    private array $motifs = [];

    /** @param  OppositionsTelephone|null  $lues  oppositions déjà lues, pour un export ; sinon lues pour ces seules fiches */
    public function __construct(private readonly ?OppositionsTelephone $lues = null) {}

    /**
     * L'état d'une fiche, avec sa raison quand elle est opposée.
     *
     * @return array{etat: self::OUVERT|self::OPPOSE|self::INCONNU, motif: self::PERSONNE|self::NUMERO|null}
     */
    public function pourContact(string $workspaceId, int $contact): array
    {
        $etat = $this->pourContacts($workspaceId, [$contact])[$contact];

        return ['etat' => $etat, 'motif' => $etat === self::OPPOSE ? $this->motifs[$contact] ?? self::PERSONNE : null];
    }

    /**
     * @param  list<int>  $contacts
     * @return array<int, self::OUVERT|self::OPPOSE|self::INCONNU>
     */
    public function pourContacts(string $workspaceId, array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }
        $this->motifs = [];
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
            [$refuses, $partages, $connus] = $numeros === [] ? [[], [], []] : DB::transaction(function () use ($workspaceId, $numeros, $siens): array {
                $refuses = NumeroOppose::lesquels($workspaceId, array_merge(...array_values($numeros)), listes: $this->lues?->listes);
                ['personnes' => $connus, 'numeros' => $sansNom] = EcartTelephone::refusAuMemeNumero($workspaceId, $numeros, $refuses, $this->lues?->marquees);
                $refuses = array_values(array_unique([...$refuses, ...$sansNom]));
                // Refusés, et portés par une AUTRE fiche de la personne : seuls ceux-là demandent de savoir s'ils sont partagés.
                $ailleurs = array_merge([], ...array_map(static fn (int $id): array => array_intersect(array_diff($numeros[$id], [$siens[$id] ?? null]), $refuses), array_keys($numeros)));

                return [$refuses, EcartTelephone::partages($workspaceId, array_values(array_unique($ailleurs))), $connus];
            });
        } catch (Throwable $e) {
            self::journaliser($workspaceId, $e);

            return array_fill_keys(array_keys($numeros), self::INCONNU) + $etats; // les marques, elles, ont été lues
        }
        foreach ($numeros as $id => $portes) {
            if (isset($connus[$id])) {
                $etats[$id] = self::OPPOSE;
                $this->motifs[$id] = self::PERSONNE;
            } elseif (in_array($siens[$id] ?? null, $refuses, true) || array_intersect($portes, array_diff($refuses, $partages)) !== []) {
                $etats[$id] = self::OPPOSE;
                $this->motifs[$id] = self::NUMERO;
            }
        }

        return $etats;
    }

    /** Sans le message de l'erreur : il peut citer un numéro. */
    private static function journaliser(string $workspaceId, Throwable $e): void
    {
        JournalTelephone::erreur('opposition.telephone: état du téléphone illisible, aucun appel proposé', ['workspace_id' => $workspaceId], $e);
    }
}
