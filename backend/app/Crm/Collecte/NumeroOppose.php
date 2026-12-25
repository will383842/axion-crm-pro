<?php

namespace App\Crm\Collecte;

use App\Crm\Opposition\OppositionsTelephone;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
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

    /** Numéros contrôlés par requête : chacun a une cinquantaine d'écritures, envoyées en UN seul tableau ({@see self::parmiValeurs()}). */
    private const LOT = 500;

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
     * @param  OppositionsTelephone|null  $lues  oppositions déjà lues, pour un export
     * @return list<string>
     *
     * @throws RuntimeException clé d'empreinte absente
     */
    public static function lesquels(string $espace, array $numeros, ?string $repriseSur = null, ?OppositionsTelephone $lues = null): array
    {
        $opposes = [];
        foreach (array_chunk(array_values(array_unique($numeros)), self::LOT) as $lot) {
            $opposes = [...$opposes, ...self::dansLesListes($espace, $lot, $lues), ...self::connusDUnePersonneOpposee($espace, $lot, $repriseSur, $lues)];
        }

        return array_values(array_unique($opposes));
    }

    /**
     * Ce que disent les listes : de ces seules écritures, ou ENTIÈRES (sans `$cherchees`), lues une fois pour un export de milliers de numéros.
     *
     * @param  list<array{chiffres: list<string>, empreintes: list<string>, anciennes: list<string>}>|null  $cherchees
     * @return array{empreintes: array<string, true>, anciennes: array<string, true>, chiffres: array<int|string, true>, irreguliers: list<string>}
     */
    public static function listes(string $espace, ?array $cherchees = null): array
    {
        $parmi = static fn (Builder $q, string $colonne, array $cles, string $type = 'text'): Builder => $cherchees === null ? $q : $q->whereRaw(...self::parmiValeurs(
            $colonne,
            array_merge([], ...array_map(static fn (string $cle): array => array_merge([], ...array_column($cherchees, $cle)), $cles)),
            $type,
        ));
        $ensemble = static fn (array $valeurs): array => array_fill_keys(array_map('strval', $valeurs), true);
        $registre = $ensemble($parmi(DB::table('envoi_oppositions_registre')->where('workspace_id', $espace)->where('portee', 'telephone'), 'empreinte', ['empreintes', 'anciennes'])->pluck('empreinte')->all());
        $enClair = "regexp_replace(phone, '[^0-9]', '', 'g')";

        return [
            'empreintes' => $registre + $ensemble($parmi(DB::table('opt_out')->whereNotNull('phone_hash'), 'phone_hash', ['empreintes'])->pluck('phone_hash')->all()),
            'anciennes' => $registre + $ensemble($parmi(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $espace)->where('nature', 'telephone'), 'empreinte', ['anciennes'], 'bpchar')->pluck('empreinte')->all()),
            'chiffres' => $ensemble($parmi(DB::table('opt_out')->whereNotNull('phone'), $enClair, ['chiffres'])->distinct()->pluck(DB::raw($enClair . ' AS chiffres'))->all()),
            'irreguliers' => OppositionParCanal::numerosIrreguliers(), // V4-15 : un refus lui-même mal écrit (« 01 99 00 00 70 / 71 », poste, texte)
        ];
    }

    /**
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private static function dansLesListes(string $espace, array $numeros, ?OppositionsTelephone $lues = null): array
    {
        if ($numeros === []) {
            return [];
        }
        EmpreinteTelephone::exigerCle();
        // Listes déjà lues : une empreinte qu'aucune liste ne porte n'est pas calculée.
        [$nouvelles, $vieilles] = [$lues === null || $lues->listes['empreintes'] !== [], $lues === null || $lues->listes['anciennes'] !== []];
        $cherchees = [];
        foreach ($numeros as $i => $numero) {
            $chiffres = self::chiffres($numero);
            $formes = array_values(array_unique([...$chiffres, ...array_map(static fn (string $c): string => '+' . $c, $chiffres), $numero]));
            $cherchees[$i] = ['chiffres' => $chiffres, 'empreintes' => $nouvelles ? EmpreinteTelephone::toutes($formes) : [],
                'anciennes' => $vieilles ? array_map(static fn (string $f): string => hash('sha256', $f), $formes) : []]; // sha256 : lecture seulement
        }
        $listes = $lues->listes ?? self::listes($espace, array_values($cherchees));
        $presente = static function (array $valeurs, array $liste): bool {
            foreach ($valeurs as $v) {
                if (isset($liste[$v])) {
                    return true;
                }
            }

            return false;
        };
        $irreguliers = array_fill_keys($listes['irreguliers'], true);

        return array_values(array_filter($numeros, static fn (string $numero, int $i): bool => $presente($cherchees[$i]['empreintes'], $listes['empreintes'])
            || $presente($cherchees[$i]['anciennes'], $listes['anciennes'])
            || $presente($cherchees[$i]['chiffres'], $listes['chiffres'])
            || ($irreguliers !== [] && $presente(array_merge([], ...array_map(static fn (string $e164): array => [$e164, (string) NormaliseurTelephone::equivalente($e164)], NumerosDuChamp::lire($numero))), $irreguliers)), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Numéros qu'une personne opposée A PORTÉS (historique), qu'elle porte sous une autre écriture, ou vus sur ses pages sans être retenus.
     * Celui qu'elle porte tel quel n'est pas rendu : la collecte le rattache à sa fiche, où chaque canal garde sa propre opposition.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private static function connusDUnePersonneOpposee(string $espace, array $numeros, ?string $repriseSur, ?OppositionsTelephone $lues = null): array
    {
        if ($lues?->connus === []) {
            return []; // aucun prospect collecté dans cet espace
        }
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
        if ($lues !== null) { // aucun de ces numéros n'est connu des prospects : rien à demander
            [$formes, $actuelles] = [array_intersect_key($formes, $lues->connus), array_intersect_key($actuelles, $lues->connus)];
        }
        if ($formes === []) {
            return [];
        }
        $porteuses = []; // fiche → numéros demandés
        foreach (DB::table('commerciaux_collectes_historique')->where('workspace_id', $espace)->where('champ', 'telephone')
            ->whereRaw(...self::parmiValeurs('valeur', array_keys($formes)))->get(['commercial_id', 'valeur']) as $l) {
            $porteuses[(string) $l->commercial_id] = [...$porteuses[(string) $l->commercial_id] ?? [], ...$formes[(string) $l->valeur]];
        }
        foreach (DB::table('commerciaux_collectes')->where('workspace_id', $espace)
            ->whereRaw(...self::parmiValeurs('telephone', array_keys($actuelles)))->get(['id', 'telephone']) as $l) {
            $porteuses[(string) $l->id] = [...$porteuses[(string) $l->id] ?? [], ...$actuelles[(string) $l->telephone]];
        }
        // Chaque valeur retenue est notée elle aussi : celle que la fiche porte encore ne dit rien de plus, elle est écartée dès la requête.
        $vues = []; // fiche → numéros demandés, vus sur ses pages
        foreach (DB::table('commerciaux_collectes_valeurs as v')->join('commerciaux_collectes as c', 'c.id', '=', 'v.commercial_id')
            ->where('v.workspace_id', $espace)->where('v.champ', 'telephone')->whereRaw(...self::parmiValeurs('v.valeur', array_keys($formes)))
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
        $refuses = array_merge([], ...array_map(static fn (array $lot): array => self::dansLesListes($espace, $lot, $lues), array_chunk($autres, self::LOT)));
        $opposes = [];
        foreach ($porteuses as $fiche => $demandes) {
            if (array_intersect(['appel', 'sms'], $personnes[$fiche]['canaux']) !== [] || array_intersect($refuses, $personnes[$fiche]['numeros']) !== []) {
                $opposes = [...$opposes, ...$demandes];
            }
        }

        return $opposes;
    }

    /**
     * « colonne parmi ces valeurs », en UN paramètre : plusieurs milliers de `?` coûtaient plus que la lecture elle-même.
     *
     * @param  list<int|string>  $valeurs
     * @return array{string, array{string}}
     */
    private static function parmiValeurs(string $colonne, array $valeurs, string $type = 'text'): array
    {
        $tableau = '{' . implode(',', array_map(static fn (int|string $v): string => '"' . addcslashes((string) $v, '"\\') . '"', $valeurs)) . '}';

        return ["{$colonne} = ANY(?::{$type}[])", [$tableau]];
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
