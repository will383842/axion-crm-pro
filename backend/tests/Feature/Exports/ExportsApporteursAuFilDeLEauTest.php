<?php

/**
 * Export long (au fil de l'eau) et apporteurs du réseau : la fermeture vaut à chaque lot, et une liste devenue incomplète en route coupe
 * le fichier au vu de tous. Joué sous le rôle propriétaire puis sous le rôle applicatif. Données inventées, dépôt public.
 */

use App\Models\User;
use App\Support\FichierCsv;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('rgpd');

const EAF_APPORTEUR = 'apporteur@eaf.example.test';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-eaf');
    OriginesJeu::espace('reseau-apporteurs');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'eaf-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
    // Deux lots de 500 ; l'apporteur et son voisin sont tous deux dans le second.
    DB::table('media')->insert(array_map(fn (int $i): array => ['workspace_id' => $this->ws, 'name' => sprintf('ZZ Media %04d', $i), 'media_type' => 'radio',
        'email' => match ($i) {
            700 => EAF_APPORTEUR, 701 => 'voisin@eaf.example.test', default => null
        }], range(1, 1001)));
    eafApporteur([EAF_APPORTEUR]);
    config(['exports.seuil_direct_secondes' => 0]);
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

/** @param  list<string>  $adresses  aucune : la liste des apporteurs a un trou */
function eafApporteur(array $adresses): void
{
    $id = (string) Str::uuid();
    DB::table('reseau_apporteurs')->insert(['id' => $id, 'workspace_id' => DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id'),
        'reference_externe' => 'eaf-ref-' . substr($id, 0, 12), 'type' => 'particulier', 'statut' => 'actif',
        'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']);
}

function eafRole(string $role): void
{
    if ($role === 'applicatif') {
        DB::statement('SET ROLE axion_app');
    }
}

/** @return string le fichier tel que le navigateur le reçoit */
function eafFichier($reponse): string
{
    $tout = '';
    ob_start(function (string $m) use (&$tout): string {
        $tout .= $m;

        return '';
    });
    $reponse->baseResponse->sendContent();
    ob_end_clean();

    return $tout;
}

test('au fil de l’eau : l’apporteur du second lot ne sort pas, le fichier va jusqu’à sa marque de fin', function (string $role) {
    eafRole($role);

    $r = $this->get('/api/v1/media/export')->assertOk();
    expect($r->headers->get(FichierCsv::ENTETE_DIRECT))->toBe('1');
    $tout = eafFichier($r);

    expect(DB::selectOne('SELECT current_user AS u')->u === 'axion_app')->toBe($role === 'applicatif')
        ->and($tout)->toContain('voisin@eaf.example.test')->toContain('ZZ Media 1001')->not->toContain(EAF_APPORTEUR)
        ->toEndWith(FichierCsv::FIN . "\n")
        ->and(substr_count($tout, 'ZZ Media '))->toBe(1000);
})->with(['proprietaire', 'applicatif']);

test('au fil de l’eau : liste devenue incomplète entre deux lots, coupure visible et jamais la marque de fin', function (string $role) {
    eafRole($role);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures, $role) {
        if (str_contains($q->sql, 'from "media"') && str_contains($q->sql, 'limit') && ++$lectures === 2) {
            DB::statement('RESET ROLE'); // l'écriture du réseau n'est pas le geste éprouvé
            eafApporteur([]);
            eafRole($role);
        }
    });

    $tout = eafFichier($this->get('/api/v1/media/export')->assertOk());

    expect($lectures)->toBe(2)
        ->and($tout)->toContain('ZZ Media 0500')->toContain(FichierCsv::INTERROMPU)
        ->not->toContain('ZZ Media 0701')->not->toContain(EAF_APPORTEUR)->not->toContain(FichierCsv::FIN);
})->with(['proprietaire', 'applicatif']);
