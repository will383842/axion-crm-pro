<?php

namespace App\Crm\Campagnes;

use App\Crm\FichesProtegees;
use App\Envoi\Gardes\AdressesClientes;
use App\Envoi\Gardes\EnvoiAutorise;
use Illuminate\Support\Facades\DB;

/**
 * « ENTREPRISE ORDINAIRE » : UNE seule définition, servie à la sélection des destinataires et à la porte d'envoi (segment
 * `Segments::ENTREPRISES`). LECTURE SEULE. Toutes les conditions sont réunies, ou le contact est écarté : une valeur vide
 * ou un doute l'écarte. Aucune exception attrapée : une panne n'autorise rien.
 *
 * « Ni un apporteur du réseau, ni son entreprise » est jugé à la sélection et au départ (`GardeApporteurs`), pas ici : le motif serait faux.
 * Le type s'ouvre par `envoi:segment-entreprises`, seulement si la liste des apporteurs est confirmée complète (ADR V2-61).
 */
final class EntrepriseOrdinaire
{
    /**
     * @param  list<int>  $contactIds
     * @return array<int, true> parmi `$contactIds`, les personnes d'une entreprise ordinaire
     */
    public static function parmi(string $ws, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $lignes = DB::select(
            "SELECT c.id, c.email::text AS email, o.siren, o.legal_form, o.naf, o.naf_rev2, o.effectif_range
               FROM contacts c
               JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[]) AND c.deleted_at IS NULL AND o.deleted_at IS NULL
                AND c.discovery_source IS DISTINCT FROM 'console'
                AND o.relation_type = 'prospect' AND o.entity_nature IN ('entreprise', 'cabinet')
                AND btrim(COALESCE(o.lifecycle_stage, '')) NOT IN ('', ?)
                AND NOT " . GardePresse::estContactPresseSql('c') . '
                AND ' . FichesProtegees::conditionSql('o.id'),
            [$ws, '{' . implode(',', array_map(intval(...), $contactIds)) . '}', AdressesClientes::ETAPE],
        );
        $lignes = array_values(array_filter($lignes, static fn (\stdClass $l): bool => self::societe($l)
            && str_contains((string) $l->email, '@') && ! EnvoiAutorise::estWebmail(trim((string) $l->email))));
        if ($lignes === []) {
            return [];
        }
        $adresses = array_values(array_unique(array_map(static fn (\stdClass $l): string => (string) $l->email, $lignes)));
        $clientes = AdressesClientes::parmi($ws, $adresses);
        $console = GardeConsoleClient::exclues($ws, array_map(static fn (string $a): string => mb_strtolower(trim($a)), $adresses));

        $retenus = [];
        foreach ($lignes as $l) {
            if (! isset($clientes[(string) $l->email]) && ! isset($console[mb_strtolower(trim((string) $l->email))])) {
                $retenus[(int) $l->id] = true;
            }
        }

        return $retenus;
    }

    /**
     * La même définition pour des fiches, sans personne (adresse générale) : les conditions qui portent sur une adresse sont jugées à part.
     *
     * @param  list<int>  $entrepriseIds
     * @return array<int, true>
     */
    public static function parmiEntreprises(string $ws, array $entrepriseIds): array
    {
        if ($entrepriseIds === []) {
            return [];
        }
        $retenues = [];
        foreach (DB::select(
            "SELECT o.id, o.siren, o.legal_form, o.naf, o.naf_rev2, o.effectif_range FROM companies o
              WHERE o.workspace_id = ? AND o.id = ANY(?::bigint[]) AND o.deleted_at IS NULL
                AND o.relation_type = 'prospect' AND o.entity_nature IN ('entreprise', 'cabinet')
                AND btrim(COALESCE(o.lifecycle_stage, '')) NOT IN ('', ?) AND " . FichesProtegees::conditionSql('o.id'),
            [$ws, '{' . implode(',', array_map(intval(...), $entrepriseIds)) . '}', AdressesClientes::ETAPE],
        ) as $l) {
            if (self::societe($l)) {
                $retenues[(int) $l->id] = true;
            }
        }

        return $retenues;
    }

    private static function societe(\stdClass $l): bool
    {
        return EnvoiAutorise::sirenValide($l->siren) && FormesAdmises::admise($l->legal_form, $l->naf, $l->naf_rev2, $l->effectif_range);
    }
}
