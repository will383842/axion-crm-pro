<?php

namespace App\Crm\SuiviBoites;

use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Les boîtes reliées, leur accès et leur curseur. CHAQUE lecture et chaque écriture porte l'espace ET l'utilisateur : personne, pas même un
 * administrateur, n'atteint la boîte d'un autre. {@see self::ouvrir()} est le SEUL endroit qui déchiffre un mot de passe.
 */
final class DepotSuiviBoites
{
    /** Au-delà, seul le propriétaire relance la lecture (« Réessayer ») : aucune boucle de tentatives. */
    public const PANNES_MAX = 3;

    /** Jours d'historique lus au premier branchement. */
    public const HISTORIQUE_JOURS = 30;

    /**
     * Branche la boîte, ou remplace le mot de passe de celle qui l'est déjà (même adresse, même hôte).
     *
     * @return ?string l'identifiant de la boîte ; null : une AUTRE boîte est déjà branchée
     */
    public function brancher(string $ws, string $userId, string $hote, string $adresse, #[SensitiveParameter] string $motDePasse, bool $avecTexte): ?string
    {
        $coffre = SuiviBoites::coffre();
        $fournisseur = HotesSuivis::LISTE[$hote] ?? null;
        if ($coffre === null || ! SuiviBoites::ouvert() || $fournisseur === null || $motDePasse === '') {
            throw new \RuntimeException('Boîte reliée : enregistrement impossible.');
        }
        $adresse = mb_strtolower(trim($adresse));

        return WorkspaceContext::run($ws, fn (): ?string => DB::transaction(function () use ($ws, $userId, $hote, $fournisseur, $adresse, $motDePasse, $avecTexte, $coffre): ?string {
            // Deux branchements à la fois du même compte passent l'un après l'autre.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["suivi_boites:{$ws}:{$userId}"]);
            $boite = $this->siennes($ws, $userId)->lockForUpdate()->first();
            if ($boite !== null && ($boite->adresse !== $adresse || $boite->hote !== $hote)) {
                return null;
            }
            $id = $boite === null ? (string) Str::uuid() : (string) $boite->id;
            if ($boite === null) {
                DB::table('suivi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'user_id' => $userId, 'fournisseur' => $fournisseur, 'hote' => $hote, 'adresse' => $adresse,
                    'texte_accepte_le' => $avecTexte ? now() : null, 'lire_depuis' => now()->subDays(self::HISTORIQUE_JOURS)]);
            } else {
                $this->retirerAcces($ws, $userId, $id);
                $this->siennes($ws, $userId)->update(['etat' => 'branchee', 'etat_le' => now(), 'pannes_de_suite' => 0,
                    'texte_accepte_le' => $avecTexte ? ($boite->texte_accepte_le ?? now()) : null]);
            }
            // Le chiffré dit pour qui il vaut : recopié sur la ligne d'un autre, il ne s'ouvre pas.
            DB::table('suivi_boites_acces')->insert(['workspace_id' => $ws, 'user_id' => $userId, 'boite_id' => $id,
                'secret_chiffre' => $coffre->encryptString(json_encode(['b' => $id, 'u' => $userId, 's' => $motDePasse], JSON_THROW_ON_ERROR))]);

            return $id;
        }));
    }

    /** La boîte branchée de cet utilisateur, sans rien de l'accès ; null : aucune. */
    public function lire(string $ws, string $userId): ?\stdClass
    {
        return WorkspaceContext::run($ws, fn (): ?\stdClass => $this->siennes($ws, $userId)
            ->first(['id', 'fournisseur', 'hote', 'adresse', 'texte_accepte_le', 'etat', 'etat_le', 'derniere_releve_le', 'branchee_le']));
    }

    /** Arrête la relève et efface le mot de passe chiffré ; la boîte, le curseur et le registre restent. Marche même interrupteur éteint. */
    public function debrancher(string $ws, string $userId): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => DB::transaction(function () use ($ws, $userId): bool {
            $id = $this->siennes($ws, $userId)->lockForUpdate()->value('id');
            if ($id === null) {
                return false;
            }
            $this->retirerAcces($ws, $userId, (string) $id);

            return $this->siennes($ws, $userId)->update(['etat' => 'debranchee', 'etat_le' => now()]) === 1;
        }));
    }

    /**
     * Les boîtes qu'une demande automatique peut lire : ni mot de passe refusé, ni pannes répétées, ni compte fermé ou sorti de l'espace.
     *
     * @return list<array{id: string, user_id: string}>
     */
    public function aRelever(string $ws): array
    {
        return WorkspaceContext::run($ws, fn (): array => array_values($this->utilisables($ws)
            ->where(fn (Builder $q) => $q->where('b.etat', 'branchee')->orWhere(fn (Builder $q) => $q->where('b.etat', 'en_panne')->where('b.pannes_de_suite', '<', self::PANNES_MAX)))
            ->orderBy('b.id')->get(['b.id', 'b.user_id'])->map(static fn (object $l): array => ['id' => (string) $l->id, 'user_id' => (string) $l->user_id])->all()));
    }

    /** SEUL endroit qui déchiffre. Null : débranchée, à un autre, mot de passe déjà refusé, compte fermé, clé absente ou changée. */
    public function ouvrir(string $ws, string $userId, string $boiteId): ?AccesSuivi
    {
        $coffre = SuiviBoites::ouvert() ? SuiviBoites::coffre() : null;
        $l = $coffre === null ? null : WorkspaceContext::run($ws, fn (): ?\stdClass => $this->utilisables($ws)
            ->join('suivi_boites_acces as a', fn ($j) => $j->on('a.workspace_id', 'b.workspace_id')->on('a.user_id', 'b.user_id')->on('a.boite_id', 'b.id')->whereNull('a.retire_le'))
            ->where('b.user_id', $userId)->where('b.id', $boiteId)->whereIn('b.etat', ['branchee', 'en_panne'])
            ->first(['b.fournisseur', 'b.hote', 'b.adresse', 'b.texte_accepte_le', 'b.lire_depuis', 'a.id as acces_id', 'a.secret_chiffre']));
        if ($coffre === null || $l === null || ! isset(HotesSuivis::LISTE[(string) $l->hote])) {
            return null;
        }
        try {
            $d = json_decode($coffre->decryptString((string) $l->secret_chiffre), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Exception) {
            return null;
        }
        if (($d['b'] ?? null) !== $boiteId || ($d['u'] ?? null) !== $userId) {
            return null;
        }

        return new AccesSuivi(
            $ws,
            $userId,
            $boiteId,
            (string) $l->acces_id,
            (string) $l->fournisseur,
            (string) $l->hote,
            (string) $l->adresse,
            $l->texte_accepte_le !== null,
            new \DateTimeImmutable((string) $l->lire_depuis),
            (string) $d['s'],
        );
    }

    /**
     * Note l'état après une lecture. Sans effet si la boîte a été débranchée, ou son mot de passe remplacé, pendant qu'on la lisait.
     *
     * @return bool vrai si la boîte VIENT de passer en panne ou d'être refusée : son propriétaire est à prévenir
     */
    public function noter(AccesSuivi $a, string $etat): bool
    {
        return WorkspaceContext::run($a->ws, fn (): bool => DB::transaction(function () use ($a, $etat): bool {
            $avant = $this->siennes($a->ws, $a->userId)->where('id', $a->boiteId)->lockForUpdate()->value('etat');
            if ($avant === null || ! DB::table('suivi_boites_acces')->where('workspace_id', $a->ws)->where('user_id', $a->userId)->where('id', $a->accesId)->whereNull('retire_le')->exists()) {
                return false;
            }
            $this->siennes($a->ws, $a->userId)->where('id', $a->boiteId)->update(
                ($etat === 'branchee' ? ['pannes_de_suite' => 0, 'derniere_releve_le' => now()] : ['pannes_de_suite' => DB::raw('pannes_de_suite + 1')])
                + ($avant === $etat ? [] : ['etat' => $etat, 'etat_le' => now()]),
            );

            return $etat !== 'branchee' && $avant !== $etat;
        }));
    }

    /** Dernier UID lu de ce dossier ; un UIDVALIDITY changé reprend à zéro (le registre écarte ce qui y est déjà). */
    public function curseur(AccesSuivi $a, string $dossier, int $uidValidity): int
    {
        return WorkspaceContext::run($a->ws, function () use ($a, $dossier, $uidValidity): int {
            DB::table('suivi_curseurs')->insertOrIgnore(['workspace_id' => $a->ws, 'user_id' => $a->userId, 'boite_id' => $a->boiteId, 'dossier' => $dossier, 'uid_validity' => $uidValidity]);
            $this->leCurseur($a, $dossier)->where('uid_validity', '<>', $uidValidity)->update(['uid_validity' => $uidValidity, 'dernier_uid' => 0, 'maj_le' => now()]);

            return (int) $this->leCurseur($a, $dossier)->value('dernier_uid');
        });
    }

    /** N'avance que vers l'avant, et seulement pour la numérotation lue. */
    public function avancer(AccesSuivi $a, string $dossier, int $uidValidity, int $uid): void
    {
        WorkspaceContext::run($a->ws, fn (): int => $this->leCurseur($a, $dossier)->where('uid_validity', $uidValidity)->where('dernier_uid', '<', $uid)
            ->update(['dernier_uid' => $uid, 'maj_le' => now()]));
    }

    private function leCurseur(AccesSuivi $a, string $dossier): Builder
    {
        return DB::table('suivi_curseurs')->where('workspace_id', $a->ws)->where('user_id', $a->userId)->where('boite_id', $a->boiteId)->where('dossier', $dossier);
    }

    private function siennes(string $ws, string $userId): Builder
    {
        return DB::table('suivi_boites')->where('workspace_id', $ws)->where('user_id', $userId)->where('etat', '<>', 'debranchee');
    }

    private function utilisables(string $ws): Builder
    {
        return DB::table('suivi_boites as b')->join('users as u', 'u.id', '=', 'b.user_id')->whereNull('u.deleted_at')->where('b.workspace_id', $ws)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('user_workspaces as uw')->whereColumn('uw.workspace_id', 'b.workspace_id')->whereColumn('uw.user_id', 'b.user_id')->whereNotNull('uw.revoked_at'));
    }

    private function retirerAcces(string $ws, string $userId, string $boiteId): void
    {
        DB::table('suivi_boites_acces')->where('workspace_id', $ws)->where('user_id', $userId)->where('boite_id', $boiteId)->whereNull('retire_le')
            ->update(['secret_chiffre' => null, 'retire_le' => now()]);
    }
}
