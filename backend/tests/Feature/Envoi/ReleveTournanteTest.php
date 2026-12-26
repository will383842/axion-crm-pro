<?php

/**
 * Relève planifiée et TOURNANTE : la borne de temps ne laisse plus jamais les mêmes boîtes de côté.
 * AUCUN réseau : lecteur en mémoire, horloge figée qui avance de 20 s par boîte (3 boîtes par passage). Données FICTIVES.
 */

use App\Envoi\Imap\FabriqueLecteurs;
use App\Envoi\Imap\LecteurBoite;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\RecepteurRetoursCrm;
use App\Envoi\Imap\RegistreMessagesEnvoyesMemoire;
use App\Envoi\Imap\ReleveFourreToutCommande;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Imap\ReleveImapCommande;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Chaque boîte demandée « coûte » 20 s ; les demandes sont notées dans l'ordre. */
final class FabriqueLenteTournante implements FabriqueLecteurs
{
    /** @var list<string> */
    public array $demandes = [];

    public function __construct(public readonly LecteurBoiteMemoire $lecteur) {}

    public function fabrique(string $boite): LecteurBoite
    {
        $this->demandes[] = $boite;
        Carbon::setTestNow(now()->addSeconds(20));

        return $this->lecteur;
    }
}

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
    $this->ws = F::espace('zz-releve-tournante');
    config(['crm.ingest.business_workspace' => F::slug($this->ws), 'envoi.reel_actif' => true, 'envoi.releve_actif' => true]);
    $this->lecteur = new LecteurBoiteMemoire;
    $this->fabrique = new FabriqueLenteTournante($this->lecteur);
    $this->app->bind(ReleveImap::class, fn () => new ReleveImap($this->fabrique, new RegistreMessagesEnvoyesMemoire, new RecepteurRetoursCrm));
});

afterEach(fn () => Carbon::setTestNow());

function tourneBoite(string $ws): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert([
        'id' => $id, 'workspace_id' => $ws, 'adresse' => 'zz-' . substr($id, 0, 8) . '@example.test',
        'hote' => 'smtp.example.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'zz-chiffre',
    ]);

    return $id;
}

/** Lance un passage et rend les boîtes demandées pendant celui-ci. */
function tournePassage(object $t, string $commande): array
{
    $t->fabrique->demandes = [];
    Artisan::call($commande);

    return $t->fabrique->demandes;
}

function tourneFourreTout(object $t, int $n): array
{
    $boites = [];
    for ($i = 1; $i <= $n; $i++) {
        $boites[sprintf('d%02d.example.test', $i)] = (string) Str::uuid();
    }
    config(['envoi.fourre_tout.espace' => $t->ws, 'envoi.fourre_tout.boites' => $boites]);
    $ids = array_values($boites);
    sort($ids);

    return $ids;
}

function tourneEvenement(string $signature): mixed
{
    return collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, $signature));
}

test('borne_atteinte_le_passage_suivant_reprend_ou_il_s_est_arrete (relève de toutes les boîtes, deux espaces)', function () {
    $autre = F::espace('zz-releve-tournante-bis');
    $boites = [tourneBoite($this->ws), tourneBoite($this->ws), tourneBoite($this->ws), tourneBoite($this->ws), tourneBoite($autre), tourneBoite($autre), tourneBoite($autre)];

    $passages = [];
    for ($i = 0; $i < 3; $i++) {
        $passages[] = tournePassage($this, ReleveImapCommande::SIGNATURE_PLANIFIEE);
    }

    expect($passages[0])->toHaveCount(3)
        ->and(array_intersect($passages[0], $passages[1]))->toBe([])
        ->and(array_values(array_unique(array_merge(...$passages))))->toEqualCanonicalizing($boites)
        // le troisième passage finit le tour puis recommence
        ->and(array_slice($passages[2], 1))->toBe(array_slice($passages[0], 0, 2));
});

test('borne_atteinte_le_passage_suivant_reprend_ou_il_s_est_arrete (fourre-tout)', function () {
    $ids = tourneFourreTout($this, 7);

    expect(tournePassage($this, ReleveFourreToutCommande::SIGNATURE))->toBe(array_slice($ids, 0, 3))
        ->and(tournePassage($this, ReleveFourreToutCommande::SIGNATURE))->toBe(array_slice($ids, 3, 3))
        ->and(tournePassage($this, ReleveFourreToutCommande::SIGNATURE))->toBe([$ids[6], $ids[0], $ids[1]]);
});

test('toutes_les_boites_lues_en_n_passages (30 fourre-tout, dont des pannes qui ne bloquent rien)', function () {
    $ids = tourneFourreTout($this, 30);
    foreach (array_slice($ids, 0, 5) as $panne) {
        $this->lecteur->mettreEnPanne($panne);
    }

    $lues = [];
    for ($i = 0; $i < 10; $i++) {
        $lues = [...$lues, ...tournePassage($this, ReleveFourreToutCommande::SIGNATURE)];
    }

    expect($lues)->toBe($ids);
});

test('la dernière boîte lue sort de la liste : le passage suivant reprend après elle, sans repartir du début', function () {
    $ids = tourneFourreTout($this, 5);
    tournePassage($this, ReleveFourreToutCommande::SIGNATURE);
    config(['envoi.fourre_tout.boites' => array_diff((array) config('envoi.fourre_tout.boites'), [$ids[2]])]);

    expect(tournePassage($this, ReleveFourreToutCommande::SIGNATURE))->toBe([$ids[3], $ids[4], $ids[0]]);
});

test('un STOP dans une boîte au-delà de la borne est lu au passage suivant, jamais perdu', function () {
    $boites = [tourneBoite($this->ws), tourneBoite($this->ws), tourneBoite($this->ws), tourneBoite($this->ws)];
    sort($boites);
    $this->lecteur->deposer($boites[3], new MessageBrut(
        1,
        'stop-1@client.example.test',
        null,
        [],
        'zoe@client.example.test',
        new DateTimeImmutable('2026-12-02 10:00:00', new DateTimeZone('UTC')),
        'Re: bonjour',
        'STOP, ne me contactez plus.',
        [],
    ));

    tournePassage($this, ReleveImapCommande::SIGNATURE_PLANIFIEE);
    expect(DB::table('envoi_evenements')->count())->toBe(0);

    tournePassage($this, ReleveImapCommande::SIGNATURE_PLANIFIEE);
    expect(DB::table('envoi_evenements')->count())->toBe(1);
});

test('non_planifiee_sans_espace_fourre_tout', function () {
    $evenement = tourneEvenement(ReleveFourreToutCommande::SIGNATURE);

    expect($evenement)->not->toBeNull()
        ->and($evenement->expression)->toBe('* * * * *')
        ->and($evenement->withoutOverlapping)->toBeTrue()
        ->and($evenement->onOneServer)->toBeTrue();

    config(['envoi.fourre_tout.espace' => '']);
    expect($evenement->filtersPass($this->app))->toBeFalse();

    config(['envoi.fourre_tout.espace' => $this->ws]);
    expect($evenement->filtersPass($this->app))->toBeTrue();
});

test('inerte_porte_fermee', function () {
    tourneFourreTout($this, 3);
    $evenement = tourneEvenement(ReleveFourreToutCommande::SIGNATURE);
    expect($evenement)->not->toBeNull();

    foreach ([[false, false], [true, false], [false, true]] as [$reel, $releve]) {
        config(['envoi.reel_actif' => $reel, 'envoi.releve_actif' => $releve]);
        expect($evenement->filtersPass($this->app))->toBeFalse()
            ->and(tournePassage($this, ReleveFourreToutCommande::SIGNATURE))->toBe([]);
    }
});
