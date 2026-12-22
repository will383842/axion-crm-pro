<?php

/**
 * L8-12 — mesures sur le volume : rapport JSON, liste fermée, mêmes verrous que L8-11, lecture seule.
 * Volume réduit (2 000 fiches fictives) ; aucune donnée réelle.
 */

use App\Crm\Volume\RequetesMesurees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00', 'UTC'));
    putenv('VOLUME_FICTIF_AUTORISE=1');
    $_ENV['VOLUME_FICTIF_AUTORISE'] = '1';
    config(['envoi.reel_actif' => false]);
    $this->sortie = sys_get_temp_dir() . '/volume-mesures-' . bin2hex(random_bytes(4)) . '.json';
});

afterEach(function (): void {
    putenv('VOLUME_FICTIF_AUTORISE');
    unset($_ENV['VOLUME_FICTIF_AUTORISE']);
    @unlink($this->sortie);
    Carbon::setTestNow();
});

function peuplerVolume(int $n = 2000): void
{
    expect(Artisan::call('crm:volume-fictif', ['--fiches' => $n, '--espace' => 'volume-fictif']))->toBe(0);
}

/**
 * Une ligne dans chacune des trois tables de `matrice_droits`. Vides, elles peuvent n'occuper aucune page :
 * EXPLAIN omet alors « Buffers » selon l'état du cache et du VACUUM, et le test rougit au hasard.
 */
function peuplerMatriceDroits(): void
{
    $role = DB::table('roles')->insertGetId(['name' => 'role-fictif']);
    $permission = DB::table('permissions')->insertGetId(['name' => 'permission.fictive']);
    DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
}

function mesurer(string $sortie, int $repetitions = 3): int
{
    return Artisan::call('crm:volume-mesurer', ['--repetitions' => $repetitions, '--sortie' => $sortie]);
}

it('le rapport contient chaque requête de la liste fermée avec p50, p95 et plan', function (): void {
    peuplerVolume();
    peuplerMatriceDroits();
    expect(mesurer($this->sortie))->toBe(0);

    $rapport = json_decode((string) file_get_contents($this->sortie), true, 512, JSON_THROW_ON_ERROR);
    expect($rapport['repetitions'])->toBe(3);
    expect(array_keys($rapport['requetes']))->toBe(RequetesMesurees::NOMS);
    foreach ($rapport['requetes'] as $nom => $mesure) {
        expect($mesure['p50_ms'])->toBeNumeric()->and($mesure['p95_ms'])->toBeGreaterThanOrEqual($mesure['p50_ms']);
        expect($mesure['plan'])->toBeString()->and($mesure['plan'])->toContain('Execution Time')->and($mesure['plan'])->toContain('Buffers');
    }
});

it('la liste est fermée : les neuf requêtes attendues, une option inconnue est refusée', function (): void {
    expect(RequetesMesurees::NOMS)->toBe([
        'contacts_page_1', 'contacts_page_200', 'contacts_recherche_nom', 'fiche_contact', 'chronologie_contact',
        'journal_page_1', 'matrice_droits', 'audience_comptage', 'journal_filtre_action',
    ]);
    expect(fn () => Artisan::call('crm:volume-mesurer', ['--requete' => 'select 1']))->toThrow(InvalidOptionException::class);
    expect(fn () => Artisan::call('crm:volume-mesurer', ['--sql' => 'select 1']))->toThrow(InvalidOptionException::class);
});

it('refuse sans VOLUME_FICTIF_AUTORISE=1 et n\'écrit aucun rapport', function (): void {
    peuplerVolume(50);
    putenv('VOLUME_FICTIF_AUTORISE');
    unset($_ENV['VOLUME_FICTIF_AUTORISE']);
    expect(mesurer($this->sortie))->toBe(1)->and(file_exists($this->sortie))->toBeFalse();
});

it('refuse en production', function (): void {
    peuplerVolume(50);
    config(['app.env' => 'production']);
    expect(mesurer($this->sortie))->toBe(1)->and(file_exists($this->sortie))->toBeFalse();
});

it('refuse si l\'envoi réel est actif', function (): void {
    peuplerVolume(50);
    config(['envoi.reel_actif' => true]);
    expect(mesurer($this->sortie))->toBe(1)->and(file_exists($this->sortie))->toBeFalse();
});

it('refuse un hôte de base hors liste fermée', function (): void {
    peuplerVolume(50);
    $connexion = config('database.default');
    config(["database.connections.{$connexion}.host" => 'db.exemple.invalid']);
    expect(mesurer($this->sortie))->toBe(1)->and(file_exists($this->sortie))->toBeFalse();
});

it('refuse une base de plus de 1000 fiches hors espace volume-fictif', function (): void {
    peuplerVolume(50);
    $ws = (string) DB::table('workspaces')->insertGetId(['slug' => 'autre', 'name' => 'Autre'], 'id');
    $co = DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '000000001', 'denomination' => 'X'], 'id');
    DB::statement("insert into contacts (workspace_id, company_id, last_name) select ?, ?, 'N' || g from generate_series(1, 1001) g", [$ws, $co]);
    expect(mesurer($this->sortie))->toBe(1)->and(file_exists($this->sortie))->toBeFalse();
});

it('refuse si l\'espace volume-fictif n\'existe pas', function (): void {
    expect(mesurer($this->sortie))->toBe(1)->and(file_exists($this->sortie))->toBeFalse();
});

it('ne modifie rien : transaction en lecture seule, comptes identiques, base rouverte en écriture', function (): void {
    peuplerVolume();
    $tables = ['workspaces', 'companies', 'contacts', 'activities', 'business_events', 'audit_logs', 'users'];
    $compte = fn () => array_map(fn ($t) => DB::table($t)->count(), $tables);
    $avant = $compte();
    $ordres = [];
    DB::listen(function ($q) use (&$ordres): void {
        $ordres[] = $q->sql;
    });

    expect(mesurer($this->sortie))->toBe(0);

    expect($compte())->toBe($avant);
    $positionRo = array_search('SET TRANSACTION READ ONLY', $ordres, true);
    expect($positionRo)->not->toBeFalse();
    $premiereMesure = array_key_first(array_filter($ordres, fn ($s) => str_starts_with($s, 'EXPLAIN')));
    expect($positionRo)->toBeLessThan($premiereMesure);
    expect(DB::scalar('show transaction_read_only'))->toBe('off');
    expect(DB::scalar("select current_setting('app.current_workspace_id', true)"))->toBeIn([null, '']);
});
