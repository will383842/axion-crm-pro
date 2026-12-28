<?php

namespace App\Crm\Emails;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\PorteursAdresse;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Une adresse CONSTRUITE à partir du nom d'une personne (`contacts.email_pattern`, écrit par `WaterfallOrchestrator`) n'a jamais été lue
 * quelque part : la vérification prouve son domaine, pas la boîte. Elle ne part que si elle a aussi été LUE dans l'espace : portée par une
 * personne chez qui elle n'est pas construite, ou adresse générale d'une fiche, hors corbeille. L'adresse reste visible ; rien n'est écrit ici.
 */
final class AdresseConstruite
{
    /**
     * LA définition, en SQL seulement (une jumelle PHP finirait par diverger) : `email_pattern` est l'adresse ACTUELLE. Resté après un changement
     * d'adresse, il est donc sans effet. `field_origins` ne compte pas : enregistrer la fiche sans toucher à l'adresse la marque `declared`.
     * Lue ou donnée ensuite par la personne, l'adresse perd son `email_pattern` ({@see self::lue()}). Jamais NULL.
     */
    public static function sql(string $alias): string
    {
        $propre = static fn (string $colonne): string => "lower(btrim({$alias}.{$colonne}::text, E' \\t\\n\\r\\x0B'))";

        return '(COALESCE(' . $propre('email_pattern') . " <> '' AND " . $propre('email_pattern') . ' = ' . $propre('email') . ', false))';
    }

    /**
     * Expression booléenne, jamais NULL : l'adresse de ce contact est construite et n'a été lue nulle part dans l'espace. Une colonne de plus
     * dans une lecture existante ; les autres porteurs ne sont cherchés que pour une adresse construite, par l'index (`fiches_a_l_adresse`),
     * puis relus un à un par leur clé (sous-requêtes scalaires : un `EXISTS` pourrait être joué en lisant toute la table).
     * À lire dans le contexte de l'espace : sans lui, aucun autre porteur n'est vu, et l'adresse est refusée.
     *
     * @param  bool  $sansFiches  critère de segment, qui n'a droit à aucun accès de plus à `companies` : la corbeille des FICHES n'est pas relue
     */
    public static function jamaisLueSql(string $alias, bool $sansFiches = false): string
    {
        $adresse = "lower(btrim({$alias}.email::text))";
        $fiche = $sansFiches ? 'true' : "(SELECT lower(btrim(ac_g.email_generic::text)) = {$adresse} FROM companies ac_g WHERE ac_g.id = ac_l.id AND ac_g.deleted_at IS NULL)";
        $vivante = $sansFiches ? '' : ' AND (SELECT ac_f.deleted_at IS NULL FROM companies ac_f WHERE ac_f.id = ac_c.company_id)';

        return '(CASE WHEN ' . self::sql($alias) . " THEN NOT EXISTS (
            SELECT 1 FROM public.fiches_a_l_adresse({$alias}.workspace_id, ARRAY[" . FormesAdresse::sansAliasSql("{$alias}.email") . "]) ac_l
             WHERE CASE ac_l.genre WHEN 'companies' THEN {$fiche}
                   ELSE (SELECT lower(btrim(ac_c.email::text)) = {$adresse} AND NOT " . self::sql('ac_c') . "{$vivante}
                           FROM contacts ac_c WHERE ac_c.id = ac_l.id AND ac_c.deleted_at IS NULL) END
        ) ELSE false END)";
    }

    /**
     * Cette adresse vient d'être lue, ou donnée par la personne : elle n'est plus construite. L'adresse, elle, ne change pas.
     *
     * @param  Builder  $contacts  les contacts concernés (table `contacts`)
     */
    public static function lue(Builder $contacts, string $email): void
    {
        $contacts->whereRaw('contacts.email = ?::citext', [trim($email)])->whereRaw(self::sql('contacts'))->update(['email_pattern' => null]);
    }

    /**
     * Une adresse SAISIE À LA MAIN sur une fiche : ce qu'il faut écrire dans `email_pattern`. Si l'espace ne la connaît que construite, elle le
     * reste sur la fiche qui la reçoit ; sans cela, la recopier suffirait à la faire passer pour lue, et elle partirait.
     * Corbeille comprise : une adresse construite sur une fiche supprimée n'a pas été lue pour autant. De même quand la fiche a été vidée ou
     * corrigée depuis : l'adresse n'y survit que dans `email_pattern` (`idx_contacts_adresse_construite`).
     */
    public static function motifDeSaisie(string $workspaceId, ?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return null;
        }
        // `c.email = ?::citext` lirait tous les contacts de l'espace sous la sécurité par ligne : {@see PorteursAdresse}.
        $connue = PorteursAdresse::dansLEspace($workspaceId, static fn (): ?object => DB::selectOne(
            'SELECT 1 AS oui FROM contacts c WHERE c.workspace_id = ? AND ' . PorteursAdresse::SQL . ' AND ' . self::jamaisLueSql('c') . ' LIMIT 1',
            [$workspaceId, ...PorteursAdresse::liaisons($workspaceId, [trim($email)])],
        ));

        if ($connue === null) {
            $connue = PorteursAdresse::dansLEspace($workspaceId, static fn (): ?object => DB::selectOne(
                'SELECT 1 AS oui FROM (SELECT ?::uuid AS workspace_id, ?::text AS email, ?::text AS email_pattern) v
                  WHERE EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = ?::uuid AND c.email_pattern IN (?, ?)) AND ' . self::jamaisLueSql('v'),
                [$workspaceId, trim($email), trim($email), $workspaceId, trim($email), mb_strtolower(trim($email))],
            ));
        }

        return $connue === null ? null : mb_strtolower(trim($email));
    }

    /** @param  list<array<string, mixed>>  $occurrences  clé lue : jamais_lue */
    public static function jamaisLue(array $occurrences): bool
    {
        return in_array(true, array_column($occurrences, 'jamais_lue'), true);
    }
}
