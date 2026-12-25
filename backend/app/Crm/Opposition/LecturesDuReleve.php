<?php

namespace App\Crm\Opposition;

use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;
use stdClass;

/**
 * Les lectures déjà faites pendant UN relevé. Une personne se cherche de proche en proche, dans tous les espaces : la même question y revient quatre
 * fois sur cinq. Elle n'est posée qu'une fois.
 *
 * La mémoire naît et meurt avec {@see self::pendant()}, qui n'entoure QUE des lectures : aucune écriture, aucune attente de verrou. Rien ne survit donc à une
 * écriture, ni ne passe d'une demande à l'autre. Hors de lui, chaque lecture va à la base, comme avant.
 */
final class LecturesDuReleve
{
    /** @var ?array<string, list<stdClass>> nul : aucun relevé en cours */
    private static ?array $lues = null;

    /** L'espace où lire, tant qu'on n'y est pas encore entré. */
    private static ?string $voulu = null;

    /**
     * Un point de sauvegarde pour tout le relevé : une panne est annulée AVANT de rendre l'espace précédent, et n'emporte pas la transaction de l'appelant.
     *
     * @template T
     *
     * @param  Closure(): T  $releve  des lectures seulement
     * @return T
     */
    public static function pendant(Closure $releve): mixed
    {
        if (self::$lues !== null) {
            return $releve();
        }
        $avant = WorkspaceContext::current();
        self::$lues = [];
        try {
            return DB::transaction($releve);
        } finally {
            self::$lues = self::$voulu = null;
            if (WorkspaceContext::current() !== $avant) {
                WorkspaceContext::set($avant);
            }
        }
    }

    public static function enCours(): bool
    {
        return self::$lues !== null;
    }

    /**
     * {@see WorkspaceContext::run()}, mais pendant un relevé on n'entre dans l'espace qu'à la première lecture nouvelle. Le travail ne lit donc QUE par
     * {@see self::lire()}. Une panne SQL ne rend pas l'espace ici : {@see self::pendant()} le fait, une fois la panne annulée.
     *
     * @template T
     *
     * @param  Closure(): T  $travail
     * @return T
     */
    public static function dans(string $espace, Closure $travail): mixed
    {
        if (self::$lues === null) {
            return WorkspaceContext::run($espace, $travail);
        }
        [$avant, $vouluAvant] = [WorkspaceContext::current(), self::$voulu];
        self::$voulu = $espace;
        $panneSql = false;
        try {
            return $travail();
        } catch (PDOException $e) {
            $panneSql = true;
            throw $e;
        } finally {
            self::$voulu = $vouluAvant;
            if (! $panneSql && WorkspaceContext::current() !== $avant) {
                WorkspaceContext::set($avant);
            }
        }
    }

    /**
     * Des copies : qui reçoit une ligne peut y écrire.
     *
     * @param  list<mixed>  $valeurs
     * @return list<stdClass>
     */
    public static function lire(string $sql, array $valeurs): array
    {
        if (self::$lues === null) {
            return array_values(DB::select($sql, $valeurs));
        }
        $espace = self::$voulu ?? WorkspaceContext::current();
        $cle = serialize([$espace, $sql, $valeurs]);
        if (! isset(self::$lues[$cle])) {
            if (WorkspaceContext::current() !== $espace) {
                WorkspaceContext::set($espace);
            }
            self::$lues[$cle] = array_values(DB::select($sql, $valeurs));
        }

        return array_map(static fn (stdClass $l): stdClass => clone $l, self::$lues[$cle]);
    }
}
