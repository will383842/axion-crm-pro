<?php

namespace App\Crm\EspaceApporteur;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-03 — toutes les personnes que le CRM relie à une fiche, avec leurs coordonnées. SEULE lecture, partagée par les noms à
 * masquer ({@see NomsDePersonnes}) et par les oppositions ({@see OppositionsEntreprise}). LECTURE SEULE, par lots.
 *
 * Contacts (de la fiche, ou reliés par une affaire), personnes rattachées, professionnels de santé, journalistes. Les médias
 * de la fiche y sont aussi, pour leurs coordonnées seulement. La corbeille (`deleted_at`) est lue EXPRÈS : une personne
 * retirée reste connue. Toute table qui relie une personne à une entreprise s'ajoute ici, et au tableau de
 * `TableauNomsEtOppositionsTest`.
 */
final class PersonnesDeLaFiche
{
    /**
     * @param  list<stdClass>  $lignes  fiches portant id et siren
     * @return array<int, list<stdClass>> id de fiche => lignes {prenom, nom, email, phone, linkedin, site, origine, nature, role}
     */
    public function lire(string $workspaceId, array $lignes): array
    {
        $parSiren = [];
        foreach ($lignes as $l) {
            $parSiren[trim((string) $l->siren)][] = (int) $l->id;
        }
        $ids = array_map(static fn (stdClass $l): int => (int) $l->id, $lignes);
        $sirens = array_map('strval', array_keys($parSiren));
        $contact = "c.first_name AS prenom, c.last_name AS nom, c.email, c.phone, c.linkedin_url AS linkedin, NULL AS site, c.discovery_source AS origine, c.metadata ->> 'kind' AS nature, c.role, c.deleted_at";
        $sansOrigine = 'NULL AS origine, NULL AS nature, NULL AS role';
        $lectures = [
            DB::table('contacts as c')->whereIn('c.company_id', $ids)->where('c.workspace_id', $workspaceId)->selectRaw("c.company_id, NULL AS siren, {$contact}"),
            DB::table('deals as d')->join('contacts as c', static fn (JoinClause $j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
                ->whereIn('d.company_id', $ids)->where('d.workspace_id', $workspaceId)->selectRaw("d.company_id, NULL AS siren, {$contact}"),
            DB::table('personnes')->whereIn('company_id', $ids)->where('workspace_id', $workspaceId)
                ->selectRaw("company_id, NULL AS siren, first_name AS prenom, last_name AS nom, email, phone, NULL AS linkedin, NULL AS site, {$sansOrigine}"),
            DB::table('health_practitioners')->where('workspace_id', $workspaceId)->where(static fn ($q) => $q->whereIn('company_id', $ids)->orWhereIn('siren', $sirens))
                ->selectRaw("company_id, siren, prenom, nom, email, phone, NULL AS linkedin, NULL AS site, {$sansOrigine}, deleted_at"),
            DB::table('journalists')->where('workspace_id', $workspaceId)->whereIn('company_id', $ids)
                ->selectRaw("company_id, NULL AS siren, first_name AS prenom, last_name AS nom, email, phone, linkedin_slug AS linkedin, NULL AS site, {$sansOrigine}, deleted_at"),
            DB::table('media as m')->join('journalists as j', static fn (JoinClause $x) => $x->on('j.media_id', '=', 'm.id')->on('j.workspace_id', '=', 'm.workspace_id'))
                ->where('m.workspace_id', $workspaceId)->whereIn('m.company_id', $ids)
                ->selectRaw("m.company_id, NULL AS siren, j.first_name AS prenom, j.last_name AS nom, j.email, j.phone, j.linkedin_slug AS linkedin, NULL AS site, {$sansOrigine}, j.deleted_at"),
            DB::table('media')->where('workspace_id', $workspaceId)->whereIn('company_id', $ids)
                ->selectRaw("company_id, NULL AS siren, NULL AS prenom, NULL AS nom, email, phone, NULL AS linkedin, website AS site, {$sansOrigine}, deleted_at"),
        ];
        $connues = array_fill_keys($ids, []);
        foreach ($lectures as $lecture) {
            foreach ($lecture->get() as $p) {
                $fiches = $parSiren[trim((string) $p->siren)] ?? [];
                foreach (array_unique([...$fiches, (int) $p->company_id]) as $id) {
                    if (isset($connues[$id])) {
                        $connues[$id][] = $p;
                    }
                }
            }
        }

        return $connues;
    }
}
