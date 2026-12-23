<?php

namespace App\Crm\Collecte;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * LE contrôle « ce numéro est-il opposé ? » des prospects apporteurs : collecte, correction, remplacement, fusion, écran et segments
 * passent tous par ici, pour qu'un refus vu par l'un le soit par les autres.
 *
 * - Toutes les écritures : nationale, +33, 0033, et chaque indicatif d'outre-mer (un numéro national est unique : aucun risque de viser
 *   quelqu'un d'autre), en clair comme en empreinte.
 * - Toutes les listes : `opt_out` (globale, TOUTES portées), registre manuel de l'espace, registre durable des fiches opposées.
 * - Les fiches elles-mêmes : un numéro que portait une personne opposée (appel, SMS ou un de ses autres numéros refusé dans une liste) reste
 *   opposé, même si l'opposition est arrivée après la correction, ou sans clé d'empreinte (rien n'a alors pu être inscrit au registre).
 * - Clé d'empreinte absente : exception, jamais « non opposé ».
 */
final class NumeroOppose
{
    private const INDICATIFS = ['33', ...ListeSuppression::INDICATIFS_OUTRE_MER];

    /** Numéros contrôlés par requête : chacun a une cinquantaine d'écritures. */
    private const LOT = 100;

    /**
     * Un de ces numéros est-il opposé ?
     *
     * @param  list<string>  $numeros
     *
     * @throws RuntimeException clé d'empreinte absente
     */
    public static function parmi(string $espace, array $numeros): bool
    {
        return self::lesquels($espace, $numeros) !== [];
    }

    /**
     * Ceux de ces numéros qui sont opposés.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     *
     * @throws RuntimeException clé d'empreinte absente
     */
    public static function lesquels(string $espace, array $numeros): array
    {
        $opposes = [];
        foreach (array_chunk(array_values(array_unique($numeros)), self::LOT) as $lot) {
            $opposes = [...$opposes, ...self::dansLesListes($espace, $lot), ...self::portesParUnePersonneOpposee($espace, $lot)];
        }

        return array_values(array_unique($opposes));
    }

    /**
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private static function dansLesListes(string $espace, array $numeros): array
    {
        $parChiffres = $parEmpreinte = $parAncienne = []; // écriture → numéros demandés
        foreach ($numeros as $numero) {
            $chiffres = self::chiffres($numero);
            foreach ($chiffres as $c) {
                $parChiffres[$c][] = $numero;
            }
            foreach (array_unique([...$chiffres, ...array_map(static fn (string $c): string => '+' . $c, $chiffres), $numero]) as $forme) {
                $parEmpreinte[EmpreinteTelephone::de($forme)][] = $numero;
                $parAncienne[hash('sha256', $forme)][] = $numero; // sha256 : lecture seulement
            }
        }
        if ($parEmpreinte === []) {
            return [];
        }
        $toutes = $parEmpreinte + $parAncienne;
        $trouvees = [
            ...DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $espace)->where('nature', 'telephone')->whereIn('empreinte', array_keys($parAncienne))->pluck('empreinte')->all(),
            ...DB::table('envoi_oppositions_registre')->where('workspace_id', $espace)->where('portee', 'telephone')->whereIn('empreinte', array_keys($toutes))->pluck('empreinte')->all(),
            ...DB::table('opt_out')->whereIn('phone_hash', array_keys($parEmpreinte))->pluck('phone_hash')->all(),
        ];
        $opposes = array_merge([], ...array_map(static fn ($e): array => $toutes[(string) $e] ?? [], $trouvees));
        if ($parChiffres !== []) {
            $enClair = "regexp_replace(phone, '[^0-9]', '', 'g')";
            $lus = DB::table('opt_out')->whereNotNull('phone')
                ->whereRaw($enClair . ' IN (' . implode(', ', array_fill(0, count($parChiffres), '?')) . ')', array_map('strval', array_keys($parChiffres)))
                ->distinct()->pluck(DB::raw($enClair . ' AS chiffres'))->all();
            $opposes = array_merge($opposes, ...array_map(static fn ($c): array => $parChiffres[(string) $c] ?? [], $lus));
        }

        return array_values(array_unique($opposes));
    }

    /**
     * Numéros qu'une personne opposée A PORTÉS (historique), ou qu'elle porte sous une autre écriture. Celui qu'elle porte tel quel n'est pas
     * rendu : la collecte le rattache à sa fiche, où chaque canal garde sa propre opposition.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private static function portesParUnePersonneOpposee(string $espace, array $numeros): array
    {
        $formes = $actuelles = []; // écriture → numéros demandés
        foreach ($numeros as $numero) {
            $tel = NormaliseurTelephone::internationale($numero);
            foreach (array_unique([...array_map(static fn (string $c): string => '+' . $c, self::chiffres($numero)), $numero]) as $forme) {
                $formes[$forme][] = $numero;
                if ($forme !== $numero && $forme !== $tel) {
                    $actuelles[$forme][] = $numero;
                }
            }
        }
        $porteuses = []; // fiche → numéros demandés
        foreach (DB::table('commerciaux_collectes_historique')->where('workspace_id', $espace)->where('champ', 'telephone')
            ->whereIn('valeur', array_map('strval', array_keys($formes)))->get(['commercial_id', 'valeur']) as $l) {
            $porteuses[(string) $l->commercial_id] = [...$porteuses[(string) $l->commercial_id] ?? [], ...$formes[(string) $l->valeur]];
        }
        foreach (DB::table('commerciaux_collectes')->where('workspace_id', $espace)
            ->whereIn('telephone', array_map('strval', array_keys($actuelles)))->get(['id', 'telephone']) as $l) {
            $porteuses[(string) $l->id] = [...$porteuses[(string) $l->id] ?? [], ...$actuelles[(string) $l->telephone]];
        }
        if ($porteuses === []) {
            return [];
        }
        $personnes = OppositionParCanal::personnes($espace, array_map('strval', array_keys($porteuses)));
        $autres = array_values(array_unique(array_merge([], ...array_values(array_map(static fn (array $p): array => $p['numeros'], $personnes)))));
        $refuses = array_merge([], ...array_map(static fn (array $lot): array => self::dansLesListes($espace, $lot), array_chunk($autres, self::LOT)));
        $opposes = [];
        foreach ($porteuses as $fiche => $demandes) {
            if (array_intersect(['appel', 'sms'], $personnes[$fiche]['canaux']) !== [] || array_intersect($refuses, $personnes[$fiche]['numeros']) !== []) {
                $opposes = [...$opposes, ...$demandes];
            }
        }

        return $opposes;
    }

    /** @return list<string> toutes les écritures du numéro, réduites à leurs chiffres */
    private static function chiffres(string $numero): array
    {
        $formes = ListeSuppression::variantesTelephone($numero);
        foreach (array_filter([NormaliseurTelephone::normaliser($numero), $formes[0] ?? null]) as $national) {
            if (preg_match('/^0[1-9]\d{8}$/', $national) === 1) {
                $formes = array_merge($formes, ListeSuppression::ecritures($national, self::INDICATIFS));
            }
        }

        return array_values(array_unique($formes));
    }
}
