<?php

namespace App\Console\Commands;

use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * V2-52 — rattrapage : les médias déjà importés comme « portail_web » ou « blog »
 * dont le NOM dit « podcast » passent au type `podcast`, DANS UN SEUL ESPACE
 * (--espace, défaut : crm.ingest.business_workspace). Sans --appliquer : simple
 * compte (aucune écriture). Rien n'est effacé ; seul `media_type` change, l'id et
 * l'ancien type de chaque média sont journalisés avant la mise à jour.
 */
class CrmPresseRattraperPodcasts extends Command
{
    protected $signature = 'crm:presse:rattraper-podcasts
        {--espace= : slug ou id de l\'espace (défaut : crm.ingest.business_workspace)}
        {--appliquer : écrire (sinon : compter seulement)}';

    protected $description = 'Passe au type podcast les médias web d\'un espace dont le nom contient « podcast » (compte seul sans --appliquer)';

    public function handle(): int
    {
        $espace = (string) ($this->option('espace') ?: config('crm.ingest.business_workspace'));
        $id = Str::isUuid($espace) ? $espace : DB::table('workspaces')->whereNull('deleted_at')->where('slug', $espace)->value('id');
        if (! $id) {
            $this->error("Espace introuvable : {$espace}.");

            return self::FAILURE;
        }
        $id = (string) $id;

        return WorkspaceContext::run($id, function () use ($id): int {
            $base = fn () => DB::table('media')
                ->where('workspace_id', $id)
                ->whereNull('deleted_at')
                ->whereIn('media_type', ['portail_web', 'blog'])
                ->whereRaw("unaccent(lower(name)) LIKE '%podcast%'");

            $n = $base()->count();
            if (! $this->option('appliquer')) {
                $this->info("{$n} média(s) à rattraper (aucune écriture).");

                return self::SUCCESS;
            }

            $modifies = 0;
            foreach ($base()->get(['id', 'media_type']) as $m) {
                Log::info('crm:presse:rattraper-podcasts', ['workspace_id' => $id, 'media_id' => $m->id, 'ancien_media_type' => $m->media_type]);
                $modifies += DB::table('media')->where('workspace_id', $id)->where('id', $m->id)
                    ->update(['media_type' => 'podcast', 'updated_at' => now()]);
            }
            $this->info("{$modifies} média(s) passé(s) au type podcast.");

            return self::SUCCESS;
        });
    }
}
