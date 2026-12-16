<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * V2-52 — rattrapage : les médias déjà importés comme « portail_web » ou « blog »
 * dont le NOM dit « podcast » passent au type `podcast`. Sans --appliquer : simple
 * compte (aucune écriture). Rien n'est effacé ; seul `media_type` change, la valeur
 * d'avant est écrite dans le journal de la commande.
 */
class CrmPresseRattraperPodcasts extends Command
{
    protected $signature = 'crm:presse:rattraper-podcasts {--appliquer : écrire (sinon : compter seulement)}';

    protected $description = 'Passe au type podcast les médias web dont le nom contient « podcast » (compte seul sans --appliquer)';

    public function handle(): int
    {
        $base = fn () => DB::table('media')
            ->whereNull('deleted_at')
            ->whereIn('media_type', ['portail_web', 'blog'])
            ->whereRaw("unaccent(lower(name)) LIKE '%podcast%'");

        $n = $base()->count();
        if (! $this->option('appliquer')) {
            $this->info("{$n} média(s) à rattraper (aucune écriture).");

            return self::SUCCESS;
        }

        $modifies = $base()->update(['media_type' => 'podcast', 'updated_at' => now()]);
        $this->info("{$modifies} média(s) passé(s) au type podcast.");

        return self::SUCCESS;
    }
}
