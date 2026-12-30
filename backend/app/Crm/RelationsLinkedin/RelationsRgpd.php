<?php

namespace App\Crm\RelationsLinkedin;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ce que l'effacement et la portabilité font des relations d'une personne : celles reliées à ses fiches, et celles du même
 * espace qui portent le profil d'une de ses fiches, chez chaque propriétaire. Une relation sans aucune fiche n'a pas
 * d'adresse : on la trouve par son nom, sur l'écran des relations. L'appelant pose le contexte de l'espace.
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
        $lignes = self::deCesFiches($contacts)->where('workspace_id', $ws)->where('etat', '<>', 'retiree')->orderBy('id')->get();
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

        return array_values(self::deCesFiches($contacts)->orderBy('id')->get(['profil', 'relation_le', 'etat'])
            ->map(static fn (\stdClass $r): array => [
                'profil' => is_string($r->profil) ? ProfilRelation::lien($r->profil) : null,
                'en_relation_depuis' => $r->relation_le === null ? null : substr((string) $r->relation_le, 0, 10),
                'etat' => (string) $r->etat,
            ])->all());
    }

    /** @param  list<int>  $contacts */
    private static function deCesFiches(array $contacts): Builder
    {
        // Corbeille comprise : le droit d'une personne ne dépend pas du rangement de sa fiche.
        $fiches = DB::select('SELECT workspace_id, linkedin_url FROM contacts WHERE id = ANY(?::bigint[]) AND linkedin_url IS NOT NULL', ['{' . implode(',', $contacts) . '}']);

        return DB::table('relations_linkedin')->where(static function (Builder $q) use ($contacts, $fiches): void {
            $q->whereIn('contact_id', $contacts);
            foreach ($fiches as $f) {
                $cle = ProfilRelation::cleDeContact((string) $f->linkedin_url);
                if ($cle !== null) {
                    $q->orWhere(static fn (Builder $o): Builder => $o->where('workspace_id', $f->workspace_id)->where('profil_empreinte', ProfilRelation::empreinte($cle)));
                }
            }
        });
    }
}
