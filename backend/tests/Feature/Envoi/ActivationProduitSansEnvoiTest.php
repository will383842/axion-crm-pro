<?php

/**
 * Produit Envoi activé, envoi réel éteint, aucun serveur : un passage de CHAQUE tâche planifiée `envoi:*` n'expédie rien, ne
 * contacte aucun hôte, ne lève pas ; des domaines ajoutés mais pas mis en service ne deviennent jamais prêts.
 */

use App\Envoi\Dns\ResolveurDns as ResolveurDnsControle;
use App\Envoi\ListesNoires\ResolveurDns as ResolveurDnsListes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AuteurRegistre;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

/** @return list<string> les commandes `envoi:*` réellement planifiées */
function apTaches(): array
{
    $noms = [];
    foreach (app(Schedule::class)->events() as $evenement) {
        if (preg_match('/\s(envoi:[a-z0-9:-]+)/', (string) $evenement->command, $m) === 1) {
            $noms[] = $m[1];
        }
    }

    return array_values(array_unique($noms));
}

function apMonter(): string
{
    $ws = AuteurRegistre::espace('zz-entreprises');
    config(['crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $ws)->value('slug'), 'envoi.reel_actif' => false, 'envoi.releve_actif' => false]);
    expect(Artisan::call('produits:envoi', ['action' => 'activer']))->toBe(0);
    Http::fake();
    Mail::fake();
    Notification::fake();
    // Tout appel DNS du contrôle quotidien ou des listes noires est une connexion : interdit ici.
    app()->instance(ResolveurDnsControle::class, Mockery::mock(ResolveurDnsControle::class));
    $listes = Mockery::mock(ResolveurDnsListes::class);
    $listes->shouldReceive('adresses')->andReturn([]);
    $listes->shouldNotReceive('interroger');
    app()->instance(ResolveurDnsListes::class, $listes);

    return $ws;
}

/** @return array<string, int> code de sortie par tâche (une exception fait échouer le test) */
function apPasser(): array
{
    $codes = [];
    foreach (apTaches() as $tache) {
        $codes[$tache] = Artisan::call($tache);
    }

    return $codes;
}

function apRienNEstParti(): void
{
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    expect(DB::table('envoi_tentatives')->count())->toBe(0);
}

test('après activation, chaque tâche planifiée passe sans rien expédier ni contacter', function () {
    apMonter();

    expect(apTaches())->toContain('envoi:cycle', 'envoi:sante', 'envoi:controle-dns', 'envoi:listes-noires:controler', 'envoi:verdicts:rafraichir')
        // `envoi:sante` sort en échec faute d'adaptateur réel, produit actif ou non : ni alerte ni pause.
        ->and(array_filter(apPasser()))->toBe(['envoi:sante' => 1]);
    apPasser();

    // `envoi:evaluer-freins` parcourt tous les espaces, produit ou non : un battement et une alerte « tableau non validé » par
    // espace et par jour, rien de plus au second passage, aucune pause.
    $espaces = DB::table('workspaces')->whereNull('deleted_at')->count();
    expect(DB::table('envoi_journal_commandes')->pluck('commande')->countBy()->sortKeys()->all())
        ->toBe(['evaluation_freins' => $espaces, 'tableau_non_valide_alerte' => $espaces]);
    apRienNEstParti();
});

test('domaines ajoutés, pas mis en service : aucun prêt, rien ne part, alerte de listes au plus une par heure', function () {
    $ws = apMonter();
    foreach (['un.example.invalid', 'deux.example.invalid'] as $nom) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => now()->toDateString()]);
    }

    $premier = apPasser();
    apPasser();

    // Codes non nuls : aucun paramètre DNS posé, aucun résolveur de listes noires (et `envoi:sante`, comme ci-dessus).
    expect(array_keys(array_filter($premier)))->toEqualCanonicalizing(['envoi:controle-dns', 'envoi:listes-noires:controler', 'envoi:sante'])
        ->and(DB::table('envoi_controles_dns')->where('pret', true)->count())->toBe(0)
        ->and(DB::table('envoi_controles_listes')->where('statut', 'non_liste')->count())->toBe(0)
        ->and(DB::table('envoi_journal_commandes')->where('commande', 'liste_noire_non_fiable')->count())->toBe(2);
    apRienNEstParti();
});
