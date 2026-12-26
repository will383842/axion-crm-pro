<?php

namespace App\Envoi\Gardes;

use App\Crm\Opposition\FormesAdresse;
use Illuminate\Support\Facades\DB;

/**
 * Les adresses portées par une fiche cliente de l'espace : par une de ses personnes, ou comme adresse générale. Corbeille COMPRISE (`deleted_at`
 * n'est pas filtré : jamais de prospection à un client). Casse, espaces et alias « +… » ignorés, comme pour une opposition. Sous le rôle
 * applicatif, la RLS interdit de chercher par les index « sans alias » (expressions non étanches) : la lecture part des fiches au stade client
 * (`idx_companies_workspace_lifecycle_stage`), puis de leurs personnes. Son coût suit donc le nombre de clients de l'espace. LECTURE SEULE ; aucune exception attrapée : une panne n'autorise rien.
 */
final class AdressesClientes
{
    public const ETAPE = 'client';

    /**
     * @param  list<string>  $adresses
     * @return array<string, true> parmi `$adresses`, telles que reçues, celles à écarter
     */
    public static function parmi(string $ws, array $adresses): array
    {
        if ($adresses === []) {
            return [];
        }
        $portees = array_column(DB::select(...self::requete($ws, $adresses)), 'adresse');

        return array_fill_keys(array_values(array_filter($adresses, static fn (string $a): bool => array_intersect(FormesAdresse::sansAlias($a), $portees) !== [])), true);
    }

    /**
     * @param  list<string>  $adresses
     * @return array{0: string, 1: list<string>} requête et paramètres
     */
    public static function requete(string $ws, array $adresses): array
    {
        $formes = array_values(array_unique(array_merge(...array_map(FormesAdresse::sansAlias(...), $adresses))));
        $formes = '{' . implode(',', array_map(static fn (string $f): string => '"' . addcslashes($f, '"\\') . '"', $formes)) . '}';
        [$personne, $generale] = [FormesAdresse::sansAliasSql('p.email'), FormesAdresse::sansAliasSql('f.email_generic')];

        return [
            "SELECT {$personne} AS adresse FROM contacts p JOIN companies f ON f.id = p.company_id AND f.workspace_id = p.workspace_id
              WHERE p.workspace_id = ? AND f.lifecycle_stage = ? AND strpos(p.email::text, '@') > 0 AND {$personne} = ANY(?::text[])
             UNION SELECT {$generale} FROM companies f
              WHERE f.workspace_id = ? AND f.lifecycle_stage = ? AND strpos(f.email_generic::text, '@') > 0 AND {$generale} = ANY(?::text[])",
            [$ws, self::ETAPE, $formes, $ws, self::ETAPE, $formes],
        ];
    }
}
