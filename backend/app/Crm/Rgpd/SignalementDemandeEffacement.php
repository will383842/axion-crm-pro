<?php

namespace App\Crm\Rgpd;

use App\Events\NotificationCreated;
use App\Http\Controllers\Api\Crm\ATraiterController;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * L3c-0 (ADR contrat v3 § 6, B2) — SIGNALER à Will une demande d'effacement.
 *
 * Une demande d'effacement (venue du site ou de la console) ne supprime rien :
 * elle met la personne à l'écart et PRÉVIENT le propriétaire, qui décide. Le
 * signal est double :
 *  - une notification in-app (`notifications`) pour chaque compte `owner` de
 *    l'espace, diffusée par l'événement `NotificationCreated` ;
 *  - la pastille de l'entrée « Demandes RGPD » du menu (compteur
 *    `demandes_rgpd` de `ATraiterController`, demandes `pending`).
 *
 * Le texte ne porte JAMAIS l'adresse de la personne. Une panne du signal ne
 * fait jamais échouer la mise à l'écart déjà actée : journalisée, jamais avalée.
 *
 * `notifications` porte une RLS stricte : `signaler()` pose LUI-MÊME le contexte
 * de l'espace reçu, puis rend celui de l'appelant (le site l'appelle hors contexte).
 */
final class SignalementDemandeEffacement
{
    public const TYPE = 'rgpd.demande_effacement';

    public const LIEN = '/rgpd/requests?statut=ouverte';

    public static function signaler(string $workspaceId, string $origine): void
    {
        try {
            WorkspaceContext::run($workspaceId, static fn () => self::prevenir($workspaceId, $origine));
        } catch (\Throwable $e) {
            Log::error('rgpd.demande_effacement: signalement en échec', [
                'workspace_id' => $workspaceId,
                'exception' => $e::class,
            ]);
            report($e);
        }
    }

    /**
     * Rattrapage (passage du matin, `rgpd:verifications-en-attente`) : une demande `pending` qu'AUCUN signalement de l'espace n'a
     * suivie est signalée (`true` = relance tentée). Le signalement écrit sert de marque (jamais purgé) : le passage suivant ne trouve plus rien.
     * Sans propriétaire, rien ne marquerait le passage : pas d'alerte, elle se répéterait chaque matin.
     */
    public static function rattraper(string $workspaceId): bool
    {
        try {
            $oubliee = WorkspaceContext::run($workspaceId, static fn (): bool => DB::table('rgpd_requests as d')
                ->where('d.workspace_id', $workspaceId)->where('d.type', 'erasure')->where('d.status', 'pending')
                ->whereNotExists(static fn (Builder $q) => $q->selectRaw('1')->from('notifications as n')
                    ->whereColumn('n.workspace_id', 'd.workspace_id')->where('n.type', self::TYPE)
                    // Les deux dates viennent de l'application ; à la seconde, pour ne pas dépendre de leur précision.
                    ->whereRaw("n.created_at >= date_trunc('second', d.requested_at)"))
                ->exists());
            if (! $oubliee || self::proprietaires($workspaceId) === []) {
                return false;
            }
        } catch (\Throwable $e) {
            Log::error('rgpd.demande_effacement: rattrapage en échec', ['workspace_id' => $workspaceId, 'exception' => $e::class]);

            return false;
        }
        self::signaler($workspaceId, 'rattrapage d’un signalement manqué');

        return true;
    }

    private static function prevenir(string $workspaceId, string $origine): void
    {
        $titre = 'Demande d’effacement RGPD à traiter';
        $corps = 'Une personne a demandé l’effacement de ses données (origine : ' . $origine
            . '). Elle est mise à l’écart, rien n’est supprimé : ouvrez « Demandes RGPD » pour décider.';
        $proprietaires = self::proprietaires($workspaceId);

        foreach ($proprietaires as $userId) {
            // Point de sauvegarde : un refus n'avorte pas la transaction de l'appelant.
            $id = DB::transaction(static fn () => DB::table('notifications')->insertGetId([
                'workspace_id' => $workspaceId,
                'user_id' => $userId,
                'type' => self::TYPE,
                'title' => $titre,
                'body' => $corps,
                'action_url' => self::LIEN,
                'created_at' => now(),
            ]));

            event(new NotificationCreated($workspaceId, $id, self::TYPE, $titre, $corps, 'warning', self::LIEN, $userId));
        }

        if ($proprietaires === []) {
            Log::warning('rgpd.demande_effacement: aucun propriétaire à prévenir', ['workspace_id' => $workspaceId]);
        }

        ATraiterController::oublier($workspaceId);

        self::alerter($workspaceId, $origine);
    }

    /** @return list<string> comptes `owner` de l'espace */
    private static function proprietaires(string $workspaceId): array
    {
        return array_values(DB::table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('r.name', 'owner')
            ->where('mhr.model_type', 'App\\Models\\User')
            ->where(function ($q) use ($workspaceId): void {
                $q->where('mhr.team_id', $workspaceId)->orWhereNull('mhr.team_id');
            })
            ->distinct()
            ->pluck('mhr.model_id')
            ->map(static fn ($id): string => (string) $id)
            ->all());
    }

    /**
     * Alerte #411 (cloche + e-mail, éteinte par défaut). Corps SANS donnée de
     * personne : l'origine et le nombre de demandes ouvertes. Une panne ici ne
     * remet jamais en cause la mise à l'écart ni le filet ci-dessus.
     */
    private static function alerter(string $workspaceId, string $origine): void
    {
        try {
            $ouvertes = DB::table('rgpd_requests')
                ->where('workspace_id', $workspaceId)->where('type', 'erasure')
                ->whereIn('status', ['pending', 'processing'])->count();

            app(Alerte::class)->envoyer(
                'Demande d’effacement à traiter',
                'Une demande d’effacement est arrivée (origine : ' . $origine . '). Demandes ouvertes : ' . $ouvertes
                . '. La personne est mise à l’écart, rien n’est supprimé.',
                'crm',
                'attention',
                self::LIEN,
                ['workspace_id' => $workspaceId],
            );
        } catch (\Throwable $e) {
            Log::error('rgpd.demande_effacement: alerte en échec', ['exception' => $e::class]);
        }
    }
}
