<?php

namespace App\Crm\Ingest;

use App\Events\NotificationCreated;
use App\Support\TracePanne;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Plafond par apporteur sur les compléments d'entreprise, sur le modèle de `ReseauEnrichissementIngest::plafondAtteint`.
 * Compteur de cache 24 h, clé = empreinte de la référence. Seuls les envois traités comptent (ni rejeu, ni refus).
 * Limite assumée : le test puis l'incrément n'est pas atomique, une rafale peut dépasser un peu le plafond.
 *
 * Quand un apporteur atteint le plafond, la cloche prévient les comptes `owner` de l'espace, une fois par période de 24 h.
 * Une panne de l'alerte est journalisée et ne change pas la réponse : le complément est déjà écrit.
 */
final class PlafondComplements
{
    public const TYPE = 'partners.plafond_complements';

    private const FENETRE = 86400;

    public static function atteint(string $apporteurRef): bool
    {
        return (int) Cache::get(self::cle($apporteurRef), 0) >= self::plafond();
    }

    public static function compter(string $workspaceId, string $apporteurRef): void
    {
        $cle = self::cle($apporteurRef);
        if (Cache::add($cle, 0, self::FENETRE)) {
            Cache::forget($cle . ':alerte'); // nouvelle période : l'alerte de la précédente ne fait plus taire celle-ci
        }
        $total = (int) Cache::increment($cle);
        if ($total >= self::plafond() && Cache::add($cle . ':alerte', true, self::FENETRE)) {
            self::signaler($workspaceId, $apporteurRef);
        }
    }

    private static function signaler(string $workspaceId, string $apporteurRef): void
    {
        $titre = 'Plafond de compléments atteint';
        $corps = 'L’apporteur « ' . $apporteurRef . ' » a atteint ' . self::plafond()
            . ' compléments d’entreprise en 24 heures. Les suivants sont refusés jusqu’à demain. À vérifier : est-ce normal ?';
        try {
            WorkspaceContext::run($workspaceId, function () use ($workspaceId, $titre, $corps): void {
                $proprietaires = DB::table('model_has_roles as mhr')
                    ->join('roles as r', 'r.id', '=', 'mhr.role_id')
                    ->where('r.name', 'owner')
                    ->where('mhr.model_type', 'App\\Models\\User')
                    ->where(fn ($q) => $q->where('mhr.team_id', $workspaceId)->orWhereNull('mhr.team_id'))
                    ->distinct()
                    ->pluck('mhr.model_id');
                foreach ($proprietaires as $userId) {
                    $id = DB::table('notifications')->insertGetId([
                        'workspace_id' => $workspaceId, 'user_id' => (string) $userId, 'type' => self::TYPE,
                        'title' => $titre, 'body' => $corps, 'created_at' => now(),
                    ]);
                    event(new NotificationCreated($workspaceId, $id, self::TYPE, $titre, $corps, 'warning', null, (string) $userId));
                }
                if ($proprietaires->isEmpty()) {
                    Log::warning('partners.plafond_complements: aucun propriétaire à prévenir');
                }
            });
        } catch (Throwable $e) {
            Log::error('partners.plafond_complements: alerte en échec', TracePanne::de($e));
        }
    }

    private static function plafond(): int
    {
        return (int) config('crm.partners.reseau_complement_plafond', 100);
    }

    private static function cle(string $apporteurRef): string
    {
        return 'reseau_complements:plafond:' . hash('sha256', $apporteurRef);
    }
}
