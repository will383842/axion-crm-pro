<?php

namespace App\Crm\Medias;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Opposition\StatutOpposition;
use Closure;
use Generator;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * Les oppositions, pour les commandes `media:*` qui copient des coordonnées en SQL ensembliste. Lecture seule.
 *
 *   - `clause` : l'organisation, par son SIREN, dans la requête même qui écrit ;
 *   - `parmi` : l'adresse et le numéro (que le SQL ne sait pas comparer) et le SIREN de lignes connues ;
 *   - `ecrireParLots` : par lots de 500, ce contrôle, l'écriture, puis le même contrôle AVANT de valider. Un refus arrivé pendant
 *     l'écriture compte donc aussi, et aucun verrou ne dure plus d'un lot.
 *
 * Une fiche à la corbeille compte : un refus reste un refus.
 */
final class MediasOpposes
{
    private const LOT = 500;

    /** Un média `m` et sa fiche `c` : porteurs et jointure, pour `parmi` et `ecrire`. */
    public const MEDIA_ET_FICHE = ['m' => 'email', 'c' => 'email_generic'];

    public const DE_MEDIA_ET_FICHE = 'FROM media m LEFT JOIN companies c ON c.id = m.company_id';

    /**
     * Condition SQL, vraie si aucun de ces SIREN n'est au registre de l'espace. Un SIREN absent (NULL) ne bloque jamais.
     *
     * Le registre garde 9 chiffres (`RegistreOppositionManuel::normaliser`), comme `companies.siren` et `media.siren` (CHAR(9)). Écrite en
     * NOT IN et non en NOT EXISTS : la liste est lue UNE fois puis hachée. Un NOT EXISTS, mal estimé sous la RLS, relisait le registre pour
     * chaque candidat ou faisait lire toute la table `companies` (EXPLAIN). `valeur` n'est jamais NULL pour une organisation (contrainte).
     *
     * @param  string  $espace  colonne de l'espace
     * @param  list<string>  $sirens  colonnes portant un SIREN
     * @param  list<string>  $fiches  colonnes portant l'identifiant d'une fiche `companies`, dont le SIREN est lu
     */
    public static function clause(string $espace, array $sirens, array $fiches = []): string
    {
        $registre = "FROM envoi_oppositions_registre opp %s WHERE opp.portee = 'organisation'";
        $absents = static fn (array $colonnes, string $valeur, string $jointure): array => array_map(
            static fn (string $c): string => "({$c} IS NULL OR ({$espace}, {$c}) NOT IN (SELECT opp.workspace_id, {$valeur} " . sprintf($registre, $jointure) . '))',
            $colonnes,
        );

        return '(' . implode(' AND ', [
            ...$absents($sirens, 'opp.valeur::bpchar', ''),
            ...$absents($fiches, 'opf.id', 'JOIN companies opf ON opf.workspace_id = opp.workspace_id AND opf.siren = opp.valeur::bpchar'),
        ]) . ')';
    }

    /**
     * Pour des lignes qui ne sont pas encore en base.
     *
     * @param  array<array-key, string>  $sirens
     * @return array<array-key, bool> mêmes clés
     *
     * @throws OppositionsIllisibles
     */
    public static function sirens(string $espace, array $sirens): array
    {
        $lignes = array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], $sirens);

        return array_map(static fn (array $s): bool => $s['opposee'], self::lire(static fn (): array => (new StatutOpposition)->pourLignes($espace, $lignes)));
    }

    /**
     * Les candidats dont un porteur (média, chaîne, fiche) a un SIREN, une adresse ou un numéro opposés. N'écrit rien.
     *
     * @param  string  $id  colonne de l'identifiant rendu
     * @param  array<string, string>  $porteurs  alias SQL → sa colonne d'adresse
     * @param  string  $de  « FROM … WHERE … » des candidats
     * @param  list<mixed>  $liaisons
     * @return list<int>
     *
     * @throws OppositionsIllisibles
     */
    public static function identifiants(string $espace, string $id, array $porteurs, string $de, array $liaisons): array
    {
        $opposes = [];
        foreach (self::lots($id, $porteurs, $de, $liaisons) as $lot) {
            $opposes = [...$opposes, ...self::lire(static fn (): array => self::opposesDuLot($espace, $lot, count($porteurs)))];
        }

        return $opposes;
    }

    /**
     * Écrit les candidats permis, lot par lot ({@see ecrire}).
     *
     * @param  array<string, string>  $porteurs
     * @param  string  $de  « FROM … WHERE … » des candidats
     * @param  list<mixed>  $liaisons
     * @param  string  $relus  « FROM … » des mêmes porteurs, sans condition : l'écriture fait sortir la ligne des candidats
     * @param  Closure(string): list<int>  $ecrire  reçoit les identifiants permis ({@see tableau}), rend ses nombres de lignes
     * @return array{0: list<int>, 1: array<int, int>} identifiants opposés, sommes des nombres de lignes
     *
     * @throws OppositionsIllisibles
     */
    public static function ecrireParLots(string $espace, string $id, array $porteurs, string $de, array $liaisons, string $relus, Closure $ecrire): array
    {
        $opposes = $sommes = [];
        foreach (self::lots($id, $porteurs, $de, $liaisons) as $lot) {
            $refuses = self::lire(static fn (): array => self::opposesDuLot($espace, $lot, count($porteurs)));
            $permis = array_values(array_diff(array_map(static fn (stdClass $l): int => (int) $l->id, $lot), $refuses));
            [$tardifs, $nombres] = self::ecrire($espace, $id, $porteurs, $relus, $permis, $ecrire);
            $opposes = [...$opposes, ...$refuses, ...$tardifs];
            foreach ($nombres as $n => $nombre) {
                $sommes[$n] = ($sommes[$n] ?? 0) + $nombre;
            }
        }

        return [$opposes, $sommes];
    }

    /**
     * Écrit ces lignes, puis relit les oppositions avant de valider : si l'une est opposée, l'écriture est annulée et rejouée sans elle.
     *
     * @param  array<string, string>  $porteurs
     * @param  string  $relus  « FROM … », sans condition
     * @param  list<int>  $ids
     * @param  Closure(string): list<int>  $ecrire
     * @return array{0: list<int>, 1: list<int>} identifiants opposés entre-temps, nombres de lignes écrites
     *
     * @throws OppositionsIllisibles
     */
    public static function ecrire(string $espace, string $id, array $porteurs, string $relus, array $ids, Closure $ecrire): array
    {
        $opposes = [];
        while ($ids !== []) {
            DB::beginTransaction();
            try {
                $nombres = $ecrire(self::tableau($ids));
                $tardifs = self::parmi($espace, $id, $porteurs, $relus, $ids);
                $tardifs === [] ? DB::commit() : DB::rollBack();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            if ($tardifs === []) {
                return [$opposes, $nombres];
            }
            $opposes = [...$opposes, ...$tardifs];
            $ids = array_values(array_diff($ids, $tardifs));
        }

        return [$opposes, []];
    }

    /**
     * Celles de ces lignes dont un porteur est opposé, relues maintenant.
     *
     * @param  array<string, string>  $porteurs
     * @param  string  $relus  « FROM … », sans condition
     * @param  list<int>  $ids
     * @return list<int>
     *
     * @throws OppositionsIllisibles
     */
    public static function parmi(string $espace, string $id, array $porteurs, string $relus, array $ids): array
    {
        return self::lire(static fn (): array => self::opposesDuLot(
            $espace,
            DB::select('SELECT ' . self::colonnes($id, $porteurs) . " {$relus} WHERE {$id} = ANY(?::bigint[])", [self::tableau($ids)]),
            count($porteurs),
        ));
    }

    /**
     * Les candidats, par lots et dans l'ordre de leur identifiant : chaque lot est lu après le traitement du précédent.
     *
     * @param  array<string, string>  $porteurs
     * @param  list<mixed>  $liaisons
     * @return Generator<int, array<int, stdClass>>
     */
    private static function lots(string $id, array $porteurs, string $de, array $liaisons): Generator
    {
        // Registre illisible : dit ici, avant toute écriture, même sans aucun candidat.
        self::lire(static fn (): array => DB::select('SELECT 1 FROM envoi_oppositions_registre LIMIT 1'));
        $dernier = 0;
        do {
            $lot = DB::select('SELECT ' . self::colonnes($id, $porteurs) . " {$de} AND {$id} > ? ORDER BY {$id} LIMIT " . self::LOT, [...$liaisons, $dernier]);
            if ($lot !== []) {
                $dernier = (int) end($lot)->id;
                yield $lot;
            }
        } while (count($lot) === self::LOT);
    }

    /** @param  array<string, string>  $porteurs */
    private static function colonnes(string $id, array $porteurs): string
    {
        $colonnes = "{$id} AS id";
        foreach (array_keys($porteurs) as $n => $alias) {
            $colonnes .= ", {$alias}.siren AS siren{$n}, {$alias}.{$porteurs[$alias]} AS email{$n}, {$alias}.phone AS phone{$n}";
        }

        return $colonnes;
    }

    /** @param  list<int>  $ids */
    public static function tableau(array $ids): string
    {
        return '{' . implode(',', $ids) . '}';
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     *
     * @throws OppositionsIllisibles
     */
    public static function lire(Closure $lecture): mixed
    {
        try {
            return $lecture();
        } catch (Throwable $e) {
            throw OppositionsIllisibles::depuis($e);
        }
    }

    /**
     * @param  array<int, stdClass>  $lot
     * @return list<int>
     */
    private static function opposesDuLot(string $espace, array $lot, int $porteurs): array
    {
        $lignes = $numeros = $opposes = [];
        foreach ($lot as $l) {
            for ($n = 0; $n < $porteurs; $n++) {
                $lignes[$l->id . '|' . $n] = ['email' => $l->{'email' . $n}, 'siren' => $l->{'siren' . $n}];
                $numero = trim((string) $l->{'phone' . $n});
                if ($numero !== '') {
                    $numeros[$numero][] = (int) $l->id;
                }
            }
        }
        foreach ((new StatutOpposition)->pourLignes($espace, $lignes) as $cle => $statut) {
            if ($statut['opposee']) {
                $opposes[] = (int) $cle; // « id|porteur »
            }
        }
        foreach (NumeroOppose::lesquels($espace, array_map('strval', array_keys($numeros))) as $numero) {
            $opposes = [...$opposes, ...$numeros[$numero] ?? []];
        }

        return array_values(array_unique($opposes));
    }
}
