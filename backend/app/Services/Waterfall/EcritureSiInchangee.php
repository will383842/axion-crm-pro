<?php

namespace App\Services\Waterfall;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Site, téléphone et e-mail d'une fiche, écrits par la cascade SEULEMENT si la base porte encore la valeur lue au début du passage.
 *
 * La cascade garde la fiche en mémoire pendant des appels réseau : `save()` écrasait ce qu'une personne avait saisi entre-temps. Ici la
 * condition est dans l'UPDATE même, donc sans course. La fiche en mémoire reprend ensuite ce que porte la base : la saisie sert aux étapes
 * suivantes (son site est lu, son adresse compte), et le `save()` d'une étape ne peut plus la récrire.
 */
final class EcritureSiInchangee
{
    private const RELUS = ['website', 'website_method', 'phone', 'email_generic'];

    /**
     * @param  array{website?: string, phone?: string, email_generic?: string}  $valeurs
     * @param  array{website_method?: string}  $avec  colonnes écrites avec chaque valeur
     * @return bool vrai si au moins une valeur est écrite
     */
    public static function poser(Company $company, array $valeurs, array $avec = []): bool
    {
        $ecrites = 0;
        foreach ($valeurs as $champ => $valeur) {
            $ecrites += DB::table('companies')->where('id', $company->id)
                ->whereRaw("{$champ} IS NOT DISTINCT FROM ?::text", [$company->getRawOriginal($champ)])
                ->update([$champ => $valeur, 'updated_at' => now()] + $avec);
        }
        $base = $valeurs === [] ? null : DB::selectOne('SELECT ' . implode(', ', self::RELUS) . ' FROM companies WHERE id = ?', [$company->id]);
        if ($base !== null) {
            $company->forceFill((array) $base)->syncOriginalAttributes(self::RELUS);
        }

        return $ecrites > 0;
    }
}
