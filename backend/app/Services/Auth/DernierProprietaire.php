<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un espace ne perd jamais son dernier propriétaire : lui seul en nomme un autre, aucun écran ne rouvrirait la porte.
 *
 * À appeler DANS la transaction du geste (rôle changé, compte fermé), avant d'écrire. Les espaces sont verrouillés, identifiants croissants : deux
 * propriétaires qui se retirent l'un l'autre en même temps s'attendent, et le second est refusé.
 */
final class DernierProprietaire
{
    private const CONSEIL = 'Nommez d’abord un autre propriétaire et attendez qu’il ait choisi son mot de passe.';

    /**
     * @param  ?string  $espace  le seul concerné ; null : tous ceux du compte (il se ferme partout)
     *
     * @throws EspaceSansProprietaire
     */
    public static function exigerUnAutre(string $userId, ?string $espace, ?string $espaceCourant): void
    {
        $espaces = self::proprietes($userId)->when($espace !== null, static fn ($q) => $q->where('mr.team_id', $espace))->pluck('mr.team_id')->map(strval(...))->sort()->values()->all();
        if ($espaces === []) {
            return;
        }
        // Compatible avec les clés étrangères (`NO KEY`) : seuls ces gestes s'attendent.
        DB::select('SELECT id FROM workspaces WHERE id = ANY(?::uuid[]) ORDER BY id FOR NO KEY UPDATE', ['{' . implode(',', $espaces) . '}']);
        foreach ($espaces as $ws) {
            // Relu sous le verrou. Un propriétaire qui ne peut pas encore entrer (invité sans mot de passe) ne compte pas.
            $encore = self::proprietes($userId)->where('mr.team_id', $ws)->exists();
            if ($encore && ! self::actifs($ws)->where('uw.user_id', '<>', $userId)->exists()) {
                throw EspaceSansProprietaire::withMessages([
                    'role' => ($ws === $espaceCourant ? 'Cet espace' : 'Un autre espace') . ' n’aurait plus aucun propriétaire. ' . self::CONSEIL,
                ]);
            }
        }
    }

    /** Les propriétaires de cet espace qui peuvent vraiment entrer : compte ouvert, mot de passe choisi, appartenance et rôle en vigueur. */
    public static function actifs(string $espace): Builder
    {
        return DB::table('user_workspaces AS uw')->join('users AS u', 'u.id', '=', 'uw.user_id')
            ->where('uw.workspace_id', $espace)->where('uw.role_slug', 'owner')->whereNull('uw.revoked_at')
            ->whereNull('u.deleted_at')->whereNotNull('u.password_hash')
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('model_has_roles AS mr')->join('roles AS r', 'r.id', '=', 'mr.role_id')
                ->whereColumn('mr.model_id', 'uw.user_id')->whereColumn('mr.team_id', 'uw.workspace_id')->where('mr.model_type', (new User)->getMorphClass())->where('r.name', 'owner'));
    }

    /** Les espaces en service où ce compte porte le rôle de propriétaire. */
    private static function proprietes(string $userId): Builder
    {
        return DB::table('model_has_roles AS mr')->join('roles AS r', 'r.id', '=', 'mr.role_id')->join('workspaces AS w', 'w.id', '=', 'mr.team_id')
            ->where('mr.model_type', (new User)->getMorphClass())->where('mr.model_id', $userId)->where('r.name', 'owner')->whereNull('w.deleted_at');
    }
}
