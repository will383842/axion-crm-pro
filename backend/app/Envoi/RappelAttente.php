<?php

namespace App\Envoi;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Domaines ajoutés au CRM avant leur mise en service (docs/envoi/JOUR-J.md, J-30) : envoi réel éteint, ce qui leur manque est
 * PRÉVU et se rappelle une fois par jour, en avertissement. Ne change AUCUN état : ni prêt, ni vérifié, ni pause, ni blocage.
 * Au moindre doute (lecture impossible), l'alerte d'origine reste.
 */
final class RappelAttente
{
    public static function envoiEteint(): bool
    {
        return config('envoi.reel_actif') === false;
    }

    /** Jamais contrôlé avec succès, jamais contrôlé en base, et absent de la configuration DNS. */
    public static function jamaisMisEnService(string $workspaceId, string $domaine): bool
    {
        if (array_key_exists($domaine, (array) config('envoi.dns.domaines', []))) {
            return false;
        }
        try {
            return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_domaines')
                ->where('workspace_id', $workspaceId)->where('nom', $domaine)
                ->whereNull('spf_verifie_le')->whereNull('dkim_verifie_le')->whereNull('dmarc_verifie_le')->exists()
                && ! DB::table('envoi_controles_dns')->where('workspace_id', $workspaceId)->where('domaine', $domaine)->exists());
        } catch (Throwable) {
            return false;
        }
    }

    /** Un avertissement par jour et par clé. Cache en panne : il part quand même. */
    public static function avertir(string $cle, string $message): void
    {
        try {
            $cle = 'envoi:rappel-attente:' . $cle . ':' . now()->toDateString();
            // `add` rend faux quand la clé existe, mais aussi quand le magasin n'écrit pas : `has` départage.
            $aDire = Cache::add($cle, true, now()->addDays(2)) || ! Cache::has($cle);
        } catch (Throwable) {
            $aDire = true;
        }
        if ($aDire) {
            Log::warning($message);
        }
    }
}
