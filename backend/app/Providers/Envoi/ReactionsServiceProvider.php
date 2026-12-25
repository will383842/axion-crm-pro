<?php

namespace App\Providers\Envoi;

use App\Envoi\Restauration\CaptureRefus;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\TemoinBase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        $this->app->bind(JournalHorsBase::class, fn () => new JournalHorsBase((string) config('envoi.hors_base_dossier'), (int) config('envoi.journal_verrou_secondes')));
    }

    public function boot(): void
    {
        // Une seule instance : elle garde la modification en cours entre « avant » et « après ».
        $capture = new CaptureRefus(fn (): JournalHorsBase => $this->app->make(JournalHorsBase::class));
        $branchees = new \WeakMap; // une reconnexion annonce de nouveau la même connexion
        $brancher = static function (Connection $c) use ($capture, $branchees): void {
            if (! isset($branchees[$c])) {
                $branchees[$c] = true;
                $c->beforeExecuting(static fn (string $sql, array $valeurs, Connection $c) => $capture->avant($sql, $valeurs, $c));
            }
        };
        array_map($brancher, DB::getConnections());
        Event::listen(ConnectionEstablished::class, static fn (ConnectionEstablished $e) => $brancher($e->connection));
        Event::listen(QueryExecuted::class, static fn (QueryExecuted $q) => $capture->apres($q));
    }
}
