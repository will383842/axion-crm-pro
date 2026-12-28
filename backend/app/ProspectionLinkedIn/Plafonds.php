<?php

namespace App\ProspectionLinkedIn;

use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PONT-LINKEDIN LI-B2 — invitations restantes aujourd'hui et cette semaine (ISO, lundi à dimanche) pour un expéditeur.
 * Dernière ligne de `pl_plafonds` (ajout seul) ou défauts de `config/prospection_linkedin.php` ; les invitations déjà faites
 * sont comptées dans `pl_journal` (geste `invitation_faite`, hors « sans effet »). Samedi et dimanche ⇒ 0 si
 * `jours_ouvres_seulement`. LECTURE SEULE ; une erreur de lecture remonte (l'appelant refuse).
 */
final class Plafonds
{
    /**
     * Les plafonds en vigueur (dernier réglage, sinon défauts). Lecture seule.
     *
     * @return array{invitations_jour: int, invitations_semaine: int, messages_jour: int, notes_mois: int, jours_ouvres_seulement: bool}
     */
    public function enVigueur(string $workspaceId, string $expediteurId): array
    {
        $defauts = (array) config('prospection_linkedin.plafonds', []);
        $ligne = WorkspaceContext::run($workspaceId, static fn () => DB::table('pl_plafonds')
            ->where('workspace_id', $workspaceId)->where('expediteur_user_id', $expediteurId)->orderByDesc('id')->first());
        $lire = static fn (string $k): int => (int) ($ligne->{$k} ?? $defauts[$k] ?? 0);

        return [
            'invitations_jour' => $lire('invitations_jour'), 'invitations_semaine' => $lire('invitations_semaine'),
            'messages_jour' => $lire('messages_jour'), 'notes_mois' => $lire('notes_mois'),
            'jours_ouvres_seulement' => (bool) ($ligne->jours_ouvres_seulement ?? $defauts['jours_ouvres_seulement'] ?? true),
        ];
    }

    /** @return array{jour: int, semaine: int} */
    public function restants(string $workspaceId, string $expediteurId, ?CarbonImmutable $maintenant = null): array
    {
        $t = $maintenant ?? CarbonImmutable::now((string) config('app.timezone'));
        $p = $this->enVigueur($workspaceId, $expediteurId);
        $jourMax = $p['invitations_jour'];
        $semaineMax = $p['invitations_semaine'];
        $ouvres = $p['jours_ouvres_seulement'];

        if ($ouvres && $t->isWeekend()) {
            return ['jour' => 0, 'semaine' => 0];
        }

        $faitesJour = $this->faites($workspaceId, $expediteurId, $t->startOfDay());
        $faitesSemaine = $this->faites($workspaceId, $expediteurId, $t->startOfWeek(CarbonImmutable::MONDAY));

        return ['jour' => max(0, $jourMax - $faitesJour), 'semaine' => max(0, $semaineMax - $faitesSemaine)];
    }

    private function faites(string $workspaceId, string $expediteurId, CarbonImmutable $depuis): int
    {
        return (int) WorkspaceContext::run($workspaceId, static fn () => DB::table('pl_journal as j')
            ->join('pl_prospects as p', static fn ($jn) => $jn->on('p.workspace_id', '=', 'j.workspace_id')->on('p.id', '=', 'j.prospect_id'))
            ->where('j.workspace_id', $workspaceId)->where('p.expediteur_user_id', $expediteurId)
            ->where('j.evenement', 'invitation_faite')->where('j.sans_effet', false)
            ->where('j.recu_le', '>=', $depuis->toIso8601String())->count());
    }
}
