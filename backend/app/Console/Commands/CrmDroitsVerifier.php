<?php

namespace App\Console\Commands;

use App\Crm\Console\ConsoleAccess;
use App\Models\User;
use App\Services\Auth\DernierProprietaire;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * L8-09 — Vérifie la cohérence des droits : pour chaque compte actif d'un espace, `user_workspaces.role_slug`
 * (vérité du schéma) doit être EXACTEMENT l'unique rôle Spatie que le compte porte dans cet espace.
 *
 * LECTURE SEULE : aucune écriture, aucune correction automatique. Échoue (code 1) et NOMME chaque compte
 * incohérent par son identifiant — jamais par son adresse.
 *
 * Annonce aussi la règle de lecture des espaces désignés par leur nom ({@see ConsoleAccess::peutLire()}) et combien de comptes en
 * bénéficient comme propriétaires de l'espace principal. Une annonce, pas un contrôle : elle ne change pas le code de sortie. Mais un espace
 * principal sans AUCUN propriétaire actif fait échouer : plus personne n'y réglerait l'IA commune ni n'y nommerait un propriétaire.
 */
class CrmDroitsVerifier extends Command
{
    protected $signature = 'crm:droits:verifier';

    protected $description = 'Vérifie que le rôle de chaque compte (user_workspaces) correspond à son rôle Spatie (lecture seule)';

    public function handle(): int
    {
        $type = (new User)->getMorphClass();
        $incoherents = [];

        $liens = DB::table('user_workspaces')->whereNull('revoked_at')
            ->orderBy('workspace_id')->orderBy('user_id')
            ->get(['user_id', 'workspace_id', 'role_slug']);
        $actifs = [];
        foreach ($liens as $lien) {
            $actifs[$lien->user_id . '|' . $lien->workspace_id] = $lien->role_slug;
        }

        // Rôles réellement portés, par (compte, espace). Seul un rôle GLOBAL (team_id nul, garde web) compte comme tel.
        $portes = [];
        $lignes = DB::table('model_has_roles as mr')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.model_type', $type)
            ->get(['mr.model_id', 'mr.team_id', 'r.name', 'r.team_id as role_team', 'r.guard_name']);
        foreach ($lignes as $l) {
            $global = $l->role_team === null && $l->guard_name === 'web';
            $portes[$l->model_id . '|' . $l->team_id][] = $global ? $l->name : $l->name . '#non-global';
        }

        // 1 + 2 : tout compte avec un lien actif doit porter exactement son rôle ; tout rôle porté exige un lien actif.
        foreach ($actifs as $cle => $slug) {
            if (($portes[$cle] ?? []) !== [$slug]) {
                $incoherents[] = (string) explode('|', $cle)[0];
            }
        }
        foreach (array_keys($portes) as $cle) {
            if (! isset($actifs[$cle])) {
                $incoherents[] = (string) explode('|', $cle)[0];
            }
        }

        $principal = ConsoleAccess::espacePrincipalId();
        $this->line(ConsoleAccess::REGLE_ESPACE_NOMME);
        $this->line($principal === null ? 'Espace principal absent : seuls les membres de ces espaces les lisent.' : sprintf(
            'Espace principal : %d propriétaire(s) les lisent à ce titre.',
            count(array_filter(array_keys($actifs), static fn (string $cle): bool => str_ends_with($cle, '|' . $principal) && in_array('owner', $portes[$cle] ?? [], true))),
        ));

        $sansProprietaire = $principal !== null && ! DernierProprietaire::actifs($principal)->exists();

        // Permissions directes : le code n'en accorde aucune, mais Spatie les respecterait.
        foreach (DB::table('model_has_permissions')->where('model_type', $type)->pluck('model_id') as $id) {
            $incoherents[] = (string) $id;
        }

        $ecarts = $this->ecartsMatrice();
        $incoherents = array_values(array_unique($incoherents));

        if ($incoherents === [] && $ecarts === [] && ! $sansProprietaire) {
            $this->info(sprintf('Droits cohérents : %d compte(s) vérifié(s).', count($liens)));

            return self::SUCCESS;
        }

        if ($sansProprietaire) {
            $this->error('L’espace principal n’a aucun propriétaire actif (compte ouvert, mot de passe choisi, rôle de propriétaire).');
            $this->line('Personne ne peut plus y nommer un propriétaire ni changer les réglages d’IA communs, et aucun écran ne permet d’en sortir. Rendez ce rôle à un compte avant toute mise en service.');
        }
        if ($incoherents !== []) {
            $this->error(sprintf('%d compte(s) incohérent(s) (identifiants) :', count($incoherents)));
            foreach ($incoherents as $id) {
                $this->line($id);
            }
        }
        if ($ecarts !== []) {
            $this->error('Matrice rôles → permissions différente de l\'instantané :');
            foreach ($ecarts as $ligne) {
                $this->line($ligne);
            }
        }

        return self::FAILURE;
    }

    /**
     * Compare la matrice globale en base à l'instantané figé ; renvoie une ligne par écart (noms de rôles/permissions).
     *
     * @return list<string>
     */
    private function ecartsMatrice(): array
    {
        $chemin = base_path('tests/Feature/Droits/instantanes/matrice-droits.json');
        if (! is_file($chemin)) {
            return ['instantané de la matrice introuvable : comparaison impossible'];
        }
        $attendu = json_decode((string) file_get_contents($chemin), true) ?: [];

        $reel = [];
        $roles = DB::table('roles')->whereNull('team_id')->where('guard_name', 'web')->get(['id', 'name']);
        foreach ($roles as $role) {
            $reel[$role->name] = DB::table('role_has_permissions as rp')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $role->id)->orderBy('p.name')->pluck('p.name')->all();
        }

        $ecarts = [];
        foreach (array_unique([...array_keys($attendu), ...array_keys($reel)]) as $nom) {
            $a = $attendu[$nom] ?? [];
            $r = $reel[$nom] ?? [];
            foreach (array_diff($r, $a) as $p) {
                $ecarts[] = "{$nom} : permission en trop {$p}";
            }
            foreach (array_diff($a, $r) as $p) {
                $ecarts[] = "{$nom} : permission manquante {$p}";
            }
            if (! isset($attendu[$nom]) || ! isset($reel[$nom])) {
                $ecarts[] = "{$nom} : rôle " . (isset($reel[$nom]) ? 'inattendu' : 'absent');
            }
        }

        return $ecarts;
    }
}
