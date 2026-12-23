<?php

namespace App\Crm\Collecte;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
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
 *   De même un numéro seulement VU sur une de ses pages (`commerciaux_collectes_valeurs`), jamais retenu ou écarté par « Garder ». Il n'est
 *   pas inscrit au registre : la même fiche peut encore le reprendre (« Remplacer »), et elle reste fermée.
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
     * @param  string|null  $repriseSur  fiche qui veut reprendre un numéro vu sur ses propres pages : cette seule raison ne le lui refuse pas
     *
     * @throws RuntimeException clé d'empreinte absente
     */
    public static function parmi(string $espace, array $numeros, ?string $repriseSur = null): bool
    {
        return self::lesquels($espace, $numeros, $repriseSur) !== [];
    }

    /**
     * Ceux de ces numéros qui sont opposés.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     *
     * @throws RuntimeException clé d'empreinte absente
     */
    public static function lesquels(string $espace, array $numeros, ?string $repriseSur = null): array
    {
        $opposes = [];
        foreach (array_chunk(array_values(array_unique($numeros)), self::LOT) as $lot) {
            $opposes = [...$opposes, ...self::dansLesListes($espace, $lot), ...self::connusDUnePersonneOpposee($espace, $lot, $repriseSur)];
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
        // V4-15 : un refus lui-même mal écrit (« 01 99 00 00 70 / 71 », poste, texte).
        $irreguliers = OppositionParCanal::numerosIrreguliers();
        foreach ($irreguliers === [] ? [] : $numeros as $numero) {
            foreach (NumerosDuChamp::lire($numero) as $e164) {
                if (array_intersect([$e164, (string) NormaliseurTelephone::equivalente($e164)], $irreguliers) !== []) {
                    $opposes[] = $numero;
                }
            }
        }

        return array_values(array_unique($opposes));
    }

    /**
     * Numéros qu'une personne opposée A PORTÉS (historique), qu'elle porte sous une autre écriture, ou vus sur ses pages sans être retenus.
     * Celui qu'elle porte tel quel n'est pas rendu : la collecte le rattache à sa fiche, où chaque canal garde sa propre opposition.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private static function connusDUnePersonneOpposee(string $espace, array $numeros, ?string $repriseSur): array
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
        // Chaque valeur retenue est notée elle aussi : celle que la fiche porte encore ne dit rien de plus, elle est écartée dès la requête.
        $vues = []; // fiche → numéros demandés, vus sur ses pages
        foreach (DB::table('commerciaux_collectes_valeurs as v')->join('commerciaux_collectes as c', 'c.id', '=', 'v.commercial_id')
            ->where('v.workspace_id', $espace)->where('v.champ', 'telephone')->whereIn('v.valeur', array_map('strval', array_keys($formes)))
            ->whereRaw('c.telephone IS DISTINCT FROM v.valeur')->distinct()->get(['v.commercial_id', 'v.valeur']) as $l) {
            $vues[(string) $l->commercial_id] = [...$vues[(string) $l->commercial_id] ?? [], ...$formes[(string) $l->valeur]];
        }
        if ($porteuses === [] && $vues === []) {
            return [];
        }
        $personnes = OppositionParCanal::personnes($espace, array_map('strval', array_keys($porteuses + $vues)));
        foreach ($vues as $fiche => $demandes) {
            if ($repriseSur !== null && in_array(strtolower($repriseSur), $personnes[$fiche]['fiches'], true)) {
                continue;
            }
            // Porté aujourd'hui par une autre fiche de la même personne, sous n'importe quelle écriture : même règle que pour la sienne.
            $portes = array_merge([], ...array_values(array_intersect_key($formes, array_flip($personnes[$fiche]['actuels']))));
            $porteuses[$fiche] = [...$porteuses[$fiche] ?? [], ...array_diff($demandes, $portes)];
        }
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
        // V4-15 : chaque numéro d'un champ qui en porte plusieurs, et les formes que gardait la lecture d'avant.
        foreach (NumerosDuChamp::lire($numero) as $e164) {
            array_push($formes, ...NumerosDuChamp::chiffres($e164));
        }
        foreach (NormaliseurTelephone::formesInternationales($numero) as $forme) {
            $formes[] = substr($forme, 1);
        }

        return array_values(array_unique($formes));
    }
}
