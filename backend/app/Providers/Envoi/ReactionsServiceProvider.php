<?php

namespace App\Providers\Envoi;

use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\TemoinBase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * Point d'entrée réservé au lot « réactions (effets des retours sur les envois et les contacts) ».
 * Vide à dessein (lot V0 préparatoire) : le lot y ajoute ses liaisons sans toucher à EnvoiServiceProvider.
 */
class ReactionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Reprise après restauration : deux fichiers HORS BASE, sur le volume partagé `storage`.
        $this->app->bind(TemoinBase::class, fn () => new TemoinBase((string) config('envoi.hors_base_dossier')));
        $this->app->bind(JournalHorsBase::class, fn () => new JournalHorsBase((string) config('envoi.hors_base_dossier')));
    }

    public function boot(): void
    {
        DB::listen(fn (QueryExecuted $q) => $this->app->make(JournalHorsBase::class)->capter($q));
    }
}
