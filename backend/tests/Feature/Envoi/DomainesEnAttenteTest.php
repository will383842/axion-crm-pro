<?php

/**
 * Domaines ajoutés au CRM bien avant leur mise en service (docs/envoi/JOUR-J.md, J-30) : envoi réel ÉTEINT, sans résolveur ni
 * configuration DNS. L'attente prévue est rappelée une fois par jour ; toute autre cause, et l'envoi allumé, alertent comme avant.
 */

use App\Console\Commands\EnvoiListesNoiresControler;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Infrastructure\EcrituresInfrastructure;
use App\Envoi\ListesNoires\AlerteurJournal;
use App\Envoi\ListesNoires\DepotControles;
use App\Envoi\ListesNoires\GardeListes;
use App\Envoi\ListesNoires\ResolveurDns;
use App\Envoi\ListesNoires\SurveillanceListes;
use App\Support\WorkspaceContext;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-11-11 08:00:00 UTC');
    config(['envoi.reel_actif' => false, 'envoi.listes_noires.resolveur' => '', 'envoi.listes_noires.ips' => [], 'envoi.dns.domaines' => []]);
    // Le service du fournisseur, avec l'horloge figée par l'essai au lieu de l'horloge réelle.
    app()->singleton(SurveillanceListes::class, fn ($app) => new SurveillanceListes(
        $app->make(ResolveurDns::class),
        $app->make(DepotControles::class),
        new AlerteurJournal($app->make(DepotSocle::class)),
        ['zen.spamhaus.org'],
        ['dbl.spamhaus.org'],
        fn () => now()->toDateTimeImmutable(),
    ));
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Attente', 'slug' => 'attente-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    // Comme l'écran « Ajouter un domaine » (achete_le = jour de l'ajout), qui refuse lui les noms réservés tels que « .invalid ».
    $this->ajouter = fn (string $nom) => WorkspaceContext::run($this->ws, fn () => DB::insert('INSERT INTO envoi_domaines (workspace_id, nom, achete_le, flux) VALUES (?, ?, CURRENT_DATE, ?)', [$this->ws, $nom, 'prospection']));
    $this->domaine = fn (string $nom): object => WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', $nom)->first());

    $this->journal = [];
    Log::listen(function ($e): void {
        $this->journal[] = [$e->level, $e->message];
    });
    $this->lignes = fn (string $niveau, string $contient = ''): int => count(array_filter($this->journal, fn (array $l): bool => $l[0] === $niveau && str_contains($l[1], $contient)));

    // Un passage planifié : la commande, puis le rappel d'échec du planificateur.
    $this->evenement = fn () => collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'envoi:listes-noires:controler'));
    $this->passage = function (): int {
        $code = Artisan::call('envoi:listes-noires:controler');
        if ($code !== 0) {
            ($this->evenement)()->finish(app(), $code);
        }

        return $code;
    };
    $this->cacheEnPanne = function (): void {
        Cache::extend('panne', fn () => Cache::repository(new class extends ArrayStore
        {
            public function get($key)
            {
                throw new RuntimeException('cache en panne');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('cache en panne');
            }

            public function forget($key)
            {
                throw new RuntimeException('cache en panne');
            }
        }));
        config(['cache.stores.panne' => ['driver' => 'panne'], 'cache.default' => 'panne']);
    };
});

afterEach(fn () => Carbon::setTestNow());

const PLANIFICATEUR = 'envoi:listes-noires:controler :';

test('envoi éteint, aucun résolveur : un rappel par jour, avec le geste, jamais critique ; le code de sortie reste 1', function () {
    ($this->ajouter)('un.example.invalid');
    ($this->ajouter)('deux.example.invalid');

    foreach (['08:00', '08:01', '09:30', '22:00'] as $heure) { // un même jour à l'heure de l'application
        Carbon::setTestNow("2026-11-11 {$heure}:00 UTC");
        expect(($this->passage)())->toBe(1);
    }

    expect(($this->lignes)('critical'))->toBe(0)
        ->and(($this->lignes)('warning', PLANIFICATEUR))->toBe(1)
        ->and(($this->lignes)('warning', 'un.example.invalid'))->toBe(1)
        ->and(($this->lignes)('warning', 'deux.example.invalid'))->toBe(1)
        ->and(($this->lignes)('warning', 'poser LISTES_NOIRES_RESOLVEUR'))->toBe(3);

    Carbon::setTestNow('2026-11-12 08:00:00 UTC');
    ($this->passage)();
    expect(($this->lignes)('warning'))->toBe(6)->and(($this->lignes)('critical'))->toBe(0);
});

test('envoi ALLUMÉ : rien ne change — critique à chaque passage et par domaine, même pause, même blocage', function () {
    ($this->ajouter)('un.example.invalid');
    config(['envoi.reel_actif' => true]);
    $pause = fn (): bool => app(GardeListes::class)->domaineEnPause($this->ws, 'un.example.invalid');
    $depart = Carbon::createFromTimestampUTC(time()); // la garde compte la durée « non fiable » à l'horloge réelle
    Carbon::setTestNow($depart);

    expect(($this->passage)())->toBe(1)->and($pause())->toBeFalse();
    Carbon::setTestNow($depart->copy()->addMinute());
    ($this->passage)();
    Carbon::setTestNow($depart->copy()->addMinutes(61));
    ($this->passage)();

    expect(($this->lignes)('critical', PLANIFICATEUR . ' contrôle des listes noires non fiable ou incomplet.'))->toBe(3)
        ->and(($this->lignes)('critical', 'un.example.invalid'))->toBe(2) // au départ, puis une heure plus tard
        ->and(($this->lignes)('warning'))->toBe(0);
});

test('le blocage « non fiable » est le même envoi éteint ou allumé', function (bool $reel) {
    ($this->ajouter)('un.example.invalid');
    config(['envoi.reel_actif' => $reel]);
    // La garde juge la durée à l'horloge réelle : le premier contrôle est daté dans le passé.
    Carbon::setTestNow(Carbon::createFromTimestampUTC(time() - 3600));
    ($this->passage)();

    expect(app(GardeListes::class)->domaineEnPause($this->ws, 'un.example.invalid'))->toBeTrue();
})->with(['éteint' => false, 'allumé' => true]);

test('envoi éteint, autre cause : critique, comme avant', function (string $resolveur) {
    ($this->ajouter)('un.example.invalid');
    config(['envoi.listes_noires.resolveur' => $resolveur]);
    ($this->passage)();

    expect(($this->lignes)('critical', PLANIFICATEUR))->toBe(1)
        ->and(($this->lignes)('critical', 'un.example.invalid'))->toBe(1)
        ->and(($this->lignes)('warning'))->toBe(0);
})->with(['invalide' => 'unbound', 'public' => '9.9.9.9', 'relais Docker' => '127.0.0.11']);

test('envoi éteint, sonde en échec ou exception : critique', function (array $adresses) {
    ($this->ajouter)('un.example.invalid');
    app()->instance(ResolveurDns::class, new class($adresses) implements ResolveurDns
    {
        public function __construct(private array $adresses) {}

        public function adresses(): array
        {
            return $this->adresses === [] ? throw new RuntimeException('plantage') : $this->adresses;
        }

        public function interroger(string $nom): array
        {
            return [];
        }
    });
    try {
        ($this->passage)();
    } catch (RuntimeException) {
        ($this->evenement)()->finish(app(), 1); // la commande a planté : le planificateur voit un code non nul
    }

    expect(($this->lignes)('critical', PLANIFICATEUR))->toBe(1)->and(($this->lignes)('warning'))->toBe(0);
})->with(['sonde en échec' => [['127.0.0.1']], 'plantage' => [[]]]);

test('envoi éteint, résolveur absent MAIS autre chose échoue : le planificateur reste critique', function (string $panne) {
    ($this->ajouter)('un.example.invalid');
    if ($panne === 'configuration rejetée') {
        config(['envoi.listes_noires.ips' => ['192.0.2.1@pas-un-uuid']]);
    } else {
        DB::statement('ALTER TABLE envoi_controles_listes RENAME TO envoi_controles_listes_absente');
    }
    ($this->passage)();

    expect(($this->lignes)('critical', PLANIFICATEUR))->toBe(1)->and(($this->lignes)('warning', PLANIFICATEUR))->toBe(0);
})->with(['configuration rejetée', 'exception sur un contrôle']);

test('un plantage après un rappel n’est pas couvert par ce rappel', function () {
    ($this->ajouter)('un.example.invalid');
    ($this->passage)();
    ($this->evenement)()->finish(app(), 1); // passage suivant mort avant d’avoir rien dit

    expect(($this->lignes)('critical', PLANIFICATEUR))->toBe(1)->and(($this->lignes)('warning', PLANIFICATEUR))->toBe(1);
});

test('domaine déjà mis en service, ou adresse IP déclarée : son alerte reste critique', function () {
    ($this->ajouter)('service.example.invalid');
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['spf_verifie_le' => now()]));
    config(['envoi.listes_noires.ips' => ['192.0.2.1@' . $this->ws]]);
    ($this->passage)();

    expect(($this->lignes)('critical', 'service.example.invalid'))->toBe(1)
        ->and(($this->lignes)('critical', '192.0.2.1'))->toBe(1);
});

test('contrôle DNS, envoi éteint : un rappel par jour pour les domaines jamais mis en service ; code de sortie 1', function () {
    ($this->ajouter)('un.example.invalid');
    ($this->ajouter)('deux.example.invalid');

    expect(Artisan::call('envoi:controle-dns'))->toBe(1)->and(Artisan::call('envoi:controle-dns'))->toBe(1)
        ->and(($this->lignes)('alert'))->toBe(0)
        ->and(($this->lignes)('warning', 'ENVOI_DNS_DOMAINES'))->toBe(1)
        ->and(($this->lignes)('warning', 'example.invalid'))->toBe(0); // le contrôle DNS ne cite jamais un domaine

    Carbon::setTestNow('2026-11-12 05:45:00 UTC');
    Artisan::call('envoi:controle-dns');
    expect(($this->lignes)('warning', 'ENVOI_DNS_DOMAINES'))->toBe(2);
});

test('contrôle DNS : envoi allumé, ou domaine déjà mis en service, l’alerte reste', function (string $cas) {
    ($this->ajouter)('un.example.invalid');
    if ($cas === 'allumé') {
        config(['envoi.reel_actif' => true]);
    } else {
        WorkspaceContext::run($this->ws, fn () => DB::table('envoi_controles_dns')->insert([
            'workspace_id' => $this->ws, 'domaine' => 'un.example.invalid', 'controle_le' => now(), 'pret' => false, 'pause' => false, 'resultats' => '{}',
        ]));
    }
    Artisan::call('envoi:controle-dns');
    Artisan::call('envoi:controle-dns');

    expect(($this->lignes)('alert', 'domaine sans configuration DNS'))->toBe(2)->and(($this->lignes)('warning'))->toBe(0);
})->with(['allumé', 'déjà contrôlé']);

test('les rappels ne rendent rien prêt ni vérifié, et l’âge compte toujours depuis l’ajout', function () {
    // Ajout réel par le service de l'écran : nom fictif sous une extension qui n'existe pas (« .invalid » y est refusé).
    $id = app(EcrituresInfrastructure::class)->ajouterDomaine($this->ws, 'un.attente.exemple', 'prospection')['id'];
    ($this->passage)();
    Artisan::call('envoi:controle-dns');

    $d = ($this->domaine)('un.attente.exemple');
    $dns = app(EcrituresInfrastructure::class)->verifierDns($this->ws, $id);
    $statuts = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_controles_listes')->where('workspace_id', $this->ws)->pluck('statut')->all());
    expect([$d->spf_verifie_le, $d->dkim_verifie_le, $d->dmarc_verifie_le])->toBe([null, null, null])
        ->and((string) $d->achete_le)->toBe((string) DB::selectOne('SELECT CURRENT_DATE AS j')->j)
        ->and($dns['pret'])->toBeFalse()
        ->and($dns['controle'])->toBe('jamais')
        ->and($statuts)->toBe(['non_fiable']);
});

test('cache en panne : les alertes partent quand même', function () {
    ($this->ajouter)('un.example.invalid');
    ($this->cacheEnPanne)();

    expect(Artisan::call('envoi:listes-noires:controler'))->toBe(1)->and(Artisan::call('envoi:controle-dns'))->toBe(1);
    EnvoiListesNoiresControler::signalerEchec(); // le rappel d'échec du planificateur, sans son verrou (lui aussi en cache)

    expect(($this->lignes)('warning', 'un.example.invalid'))->toBe(1)
        ->and(($this->lignes)('warning', 'ENVOI_DNS_DOMAINES'))->toBe(1)
        ->and(($this->lignes)('critical', PLANIFICATEUR))->toBe(1); // cause invérifiable : critique
});
