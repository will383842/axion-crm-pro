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
 * NON COUVERT : « l'adresse n'est pas celle d'un apporteur du réseau ». Le CRM reçoit leurs empreintes (`reseau_apporteurs.empreintes`,
 * ADR V2-61), mais rien ne les lit encore : la garde « jamais de prospection » se branchera ici et dans `EnvoiAutorise`. Tant que c'est le cas, `envoi:segment-entreprises … ouvrir` refuse.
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
            "SELECT c.id, c.email::text AS email, o.siren
               FROM contacts c
               JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[]) AND c.deleted_at IS NULL AND o.deleted_at IS NULL
                AND c.discovery_source IS DISTINCT FROM 'console'
                AND o.relation_type = 'prospect' AND o.entity_nature = 'entreprise'
                AND btrim(COALESCE(o.lifecycle_stage, '')) NOT IN ('', ?)
                AND btrim(COALESCE(o.legal_form, '')) LIKE '5%'
                AND NOT " . GardePresse::estContactPresseSql('c') . '
                AND ' . FichesProtegees::conditionSql('o.id'),
            [$ws, '{' . implode(',', array_map(intval(...), $contactIds)) . '}', AdressesClientes::ETAPE],
        );
        $lignes = array_values(array_filter($lignes, static fn (\stdClass $l): bool => EnvoiAutorise::sirenValide($l->siren)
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
}
