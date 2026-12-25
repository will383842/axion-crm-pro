<?php

namespace App\Crm\Console;

use App\Crm\Taxonomy;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * RÔLES PAR UNIVERS (plan §2.10) — l'étanchéité vaut aussi pour les humains.
 *
 * La RLS (lot L0) et les policies Postgres restent l'autorité : elles empêchent
 * un contrôleur oublieux de fuiter. Cette classe est la ceinture applicative
 * qui, en plus, refuse EXPLICITEMENT (403) l'accès à l'univers vivier à qui
 * n'en est pas membre — un refus lisible vaut mieux qu'une liste vide, qui se
 * confond avec « il n'y a rien ».
 *
 * ── La règle, en une phrase ────────────────────────────────────────────────
 * L'accès au VIVIER exige une ligne `user_workspaces` NON RÉVOQUÉE vers le
 * workspace `vivier-candidats`, et le droit `companies.view` DANS cet espace ;
 * ou d'être propriétaire de l'espace principal ({@see self::peutLire()}). Même
 * règle pour tout espace désigné par son nom.
 *
 * Elle est délibérément plus stricte que « le workspace courant de
 * l'utilisateur » : `users.current_workspace_id` est un simple pointeur
 * d'affichage, modifiable par l'utilisateur lui-même via le sélecteur de
 * workspace. Faire reposer une frontière RGPD sur un pointeur d'affichage,
 * c'est n'avoir aucune frontière. L'appartenance, elle, est posée par un admin.
 */
final class ConsoleAccess
{
    /**
     * Identifiant du workspace vivier, ou null s'il n'existe pas encore en base
     * (environnements où la migration L1 n'a pas été jouée).
     */
    public static function vivierWorkspaceId(): ?string
    {
        $id = DB::table('workspaces')
            ->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * L'utilisateur est-il membre NON RÉVOQUÉ de ce workspace ?
     */
    public static function isMemberOf(User $user, string $workspaceId): bool
    {
        return DB::table('user_workspaces')
            ->where('user_id', $user->getKey())
            ->where('workspace_id', $workspaceId)
            ->whereNull('revoked_at')
            ->exists();
    }

    /** La règle de {@see self::peutLire()}, dite aux exploitants. */
    public const REGLE_ESPACE_NOMME = 'Espaces désignés par leur nom (réseau d’apporteurs, candidats) : lus par leurs membres dont le rôle y donne companies.view, et par le propriétaire de l’espace principal.';

    /**
     * Peut-il LIRE cet espace désigné par son nom (réseau d'apporteurs, candidats), et non par son espace courant ?
     *
     * Oui s'il en est membre ET y a `companies.view` (les rôles se donnent espace par espace : celui de l'espace courant ne vaut pas ici), ou
     * s'il est propriétaire de l'espace principal. Le propriétaire d'un autre espace n'a rien.
     */
    public static function peutLire(User $user, string $workspaceId): bool
    {
        return self::dansSonRole($user, $workspaceId, static fn (User $u): bool => $u->checkPermissionTo('companies.view'))
            || self::proprietairePrincipal($user);
    }

    /** Est-il propriétaire de l'espace principal, quel que soit son espace courant ? Faux si cet espace est introuvable. */
    public static function proprietairePrincipal(User $user): bool
    {
        $principal = self::espacePrincipalId();

        return $principal !== null && self::dansSonRole($user, $principal, static fn (User $u): bool => $u->hasRole('owner'));
    }

    /** L'espace principal, désigné par `crm.ingest.business_workspace` ; null s'il est absent, à la corbeille ou non désigné. */
    public static function espacePrincipalId(): ?string
    {
        $id = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace'))->whereNull('deleted_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Ce que le rôle du compte dit DANS cet espace ; faux s'il n'en est pas membre. Le contexte de rôles de la requête est rendu.
     *
     * @param  Closure(User): bool  $question
     */
    private static function dansSonRole(User $user, string $workspaceId, Closure $question): bool
    {
        if (! self::isMemberOf($user, $workspaceId)) {
            return false;
        }
        $roles = app(PermissionRegistrar::class);
        $courant = $roles->getPermissionsTeamId();
        $roles->setPermissionsTeamId($workspaceId);
        try {
            // Une instance neuve : celle de la requête garde en mémoire les rôles de l'espace courant.
            $compte = User::query()->whereKey($user->getKey())->first();

            return $compte !== null && $question($compte);
        } finally {
            $roles->setPermissionsTeamId($courant);
        }
    }

    /** L'espace de ce nom s'il existe et si le compte peut le lire ; null sinon, sans dire lequel des deux. */
    public static function espaceLisible(User $user, string $slug): ?string
    {
        $id = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');

        return is_string($id) && self::peutLire($user, $id) ? $id : null;
    }

    /**
     * Accès à l'univers vivier — la seule question qui compte pour `/candidates`
     * et pour le volet vivier de la fiche 360°.
     */
    public static function canAccessVivier(User $user): bool
    {
        $vivier = self::vivierWorkspaceId();

        return $vivier !== null && self::peutLire($user, $vivier);
    }

    /**
     * Workspace BUSINESS de travail : le workspace courant de l'utilisateur,
     * sauf s'il s'agit du vivier (auquel cas il n'y a pas d'univers business
     * courant — les deux navigations sont distinctes, cf. conception §2.2).
     */
    public static function businessWorkspaceId(User $user): ?string
    {
        $current = $user->current_workspace_id;
        if ($current === null || $current === '') {
            return null;
        }

        $vivier = self::vivierWorkspaceId();

        return $vivier !== null && (string) $current === $vivier ? null : (string) $current;
    }

    /**
     * Le workspace courant EST-il le vivier ? Sert aux surfaces qui n'existent
     * que côté business (arbitrage des rapprochements d'entreprises : un
     * candidat n'a pas de SIREN à rapprocher — plan §2.1).
     */
    public static function currentIsVivier(User $user): bool
    {
        $vivier = self::vivierWorkspaceId();

        return $vivier !== null && (string) $user->current_workspace_id === $vivier;
    }
}
