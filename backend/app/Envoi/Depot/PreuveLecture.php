<?php

namespace App\Envoi\Depot;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Trace datée (journal en ajout seul) de l'état d'une lecture de retours : événements d'un serveur (`source`) ou relève d'une boîte (`boite`).
 * « À jour » = lu jusqu'au bout, sans échec, même s'il n'y avait rien de nouveau. Une lecture commencée mais pas finie écrit l'inverse : elle
 * annule la preuve précédente, dès qu'un lot plein est reçu. `futur` : un message daté du futur retient la lecture. Seule la DERNIÈRE trace
 * compte ; une trace datée du futur (horloge de la base reculée) ne prouve rien.
 */
final class PreuveLecture
{
    public const EVENEMENTS = 'evenements_lus';

    public const RELEVE = 'releve_lue';

    /** Un état inchangé n'est réécrit qu'à ce rythme. */
    private const REECRITURE_MINUTES = 15;

    public static function noter(string $ws, string $canal, string $cle, bool $aJour, bool $futur = false): void
    {
        WorkspaceContext::run($ws, function () use ($ws, $canal, $cle, $aJour, $futur): void {
            $d = self::derniere($ws, $canal, $cle);
            if ($d === null || $d['a_jour'] !== $aJour || $d['futur'] !== $futur || $d['age'] < 0 || $d['age'] >= self::REECRITURE_MINUTES * 60) {
                DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => $canal, 'auteur' => 'lecture', 'details' => json_encode(['cle' => $cle, 'a_jour' => $aJour] + ($futur ? ['futur' => true] : []), JSON_THROW_ON_ERROR)]);
            }
        });
    }

    /** @return 'a_jour'|'en_retard'|'futur'|'inconnue' `futur` : en retard à cause d'un message daté du futur ; `inconnue` : aucune trace, trace trop vieille ou datée du futur */
    public static function etat(string $ws, string $canal, string $cle, int $ageMaxMinutes): string
    {
        $d = WorkspaceContext::run($ws, fn (): ?array => self::derniere($ws, $canal, $cle));
        if ($d === null || $d['age'] < 0 || $d['age'] > $ageMaxMinutes * 60) {
            return 'inconnue';
        }

        return $d['a_jour'] ? 'a_jour' : ($d['futur'] ? 'futur' : 'en_retard');
    }

    /** @return array{a_jour: bool, futur: bool, age: float}|null `age` en secondes, horloge de la base ; négatif : datée du futur */
    private static function derniere(string $ws, string $canal, string $cle): ?array
    {
        $l = DB::selectOne(
            "SELECT (details::jsonb ->> 'a_jour')::boolean AS a_jour, coalesce((details::jsonb ->> 'futur')::boolean, false) AS futur, extract(epoch FROM clock_timestamp() - cree_le) AS age
             FROM envoi_journal_commandes WHERE workspace_id = ? AND commande = ? AND details::jsonb ->> 'cle' = ? ORDER BY id DESC LIMIT 1",
            [$ws, $canal, $cle],
        );

        return $l === null ? null : ['a_jour' => (bool) $l->a_jour, 'futur' => (bool) $l->futur, 'age' => (float) $l->age];
    }
}
