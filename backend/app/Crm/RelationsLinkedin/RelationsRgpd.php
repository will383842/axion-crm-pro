<?php

namespace App\Crm\RelationsLinkedin;

use Illuminate\Support\Facades\DB;

/**
 * Ce que l'effacement et la portabilité font des relations reliées aux fiches d'une personne. Une relation sans fiche n'a
 * pas d'adresse : on la trouve par son nom, sur l'écran des relations. L'appelant pose le contexte de l'espace.
 */
final class RelationsRgpd
{
    /**
     * Effacement (art. 17) : la relation est vidée et son profil entre au registre des refus. Aucune ligne supprimée.
     *
     * @param  list<int>  $contacts
     */
    public static function effacer(string $ws, array $contacts): int
    {
        if ($contacts === []) {
            return 0;
        }
        $lignes = DB::table('relations_linkedin')->where('workspace_id', $ws)->whereIn('contact_id', $contacts)->where('etat', '<>', 'retiree')->orderBy('id')->get();
        foreach ($lignes as $r) {
            GestesRelation::vider($ws, 'demande_effacement', $r, 'demande d’effacement');
        }

        return $lignes->count();
    }

    /**
     * Portabilité (art. 20) : ce que le CRM garde de la relation de cette personne.
     *
     * @param  list<int>  $contacts
     * @return list<array{profil: ?string, en_relation_depuis: ?string, etat: string}>
     */
    public static function copie(array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }

        return array_values(DB::table('relations_linkedin')->whereIn('contact_id', $contacts)->orderBy('id')->get(['profil', 'relation_le', 'etat'])
            ->map(static fn (\stdClass $r): array => [
                'profil' => is_string($r->profil) ? ProfilRelation::lien($r->profil) : null,
                'en_relation_depuis' => $r->relation_le === null ? null : substr((string) $r->relation_le, 0, 10),
                'etat' => (string) $r->etat,
            ])->all());
    }
}
