<?php

/**
 * C11 (audit vitesse) : un export long envoie ses premières lignes tôt, se termine par une marque de fin, et une coupure se dit.
 * Un export court reste écrit en entier avant de partir. Fixtures fictives.
 */

use App\Models\User;
use App\Support\FichierCsv;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-fil');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'fil-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
    // Deux lots de 500 : de quoi couper un export au milieu.
    DB::table('media')->insert(array_map(fn (int $i): array => ['workspace_id' => $this->ws, 'name' => sprintf('ZZ Media %04d', $i), 'media_type' => 'radio'], range(1, 1001)));
});

/** @return list<string> les morceaux dans l'ordre où le navigateur les reçoit */
function filMorceaux($reponse, ?Closure $pendant = null): array
{
    $morceaux = [];
    ob_start(function (string $m) use (&$morceaux): string {
        if ($m !== '') {
            $morceaux[] = $m;
        }

        return '';
    });
    $reponse->baseResponse->sendContent();
    ob_end_clean();

    return $morceaux;
}

test('export court : écrit en entier avant de partir, sans marque de fin, avec ses comptes', function () {
    $r = $this->get('/api/v1/media/export')->assertOk();
    expect($r->headers->get(FichierCsv::ENTETE_DIRECT))->toBeNull()->and($r->headers->get('X-Lignes-Exclues'))->toBe('0');
    expect($r->streamedContent())->not->toContain(FichierCsv::FIN)->toContain('ZZ Media 1001');
});

test('export long : les premières lignes partent avant la fin de la lecture, et la marque de fin clôt le fichier', function () {
    config(['exports.seuil_direct_secondes' => 0]);
    $lectures = 0;
    $avantEnvoi = null;
    DB::listen(function ($q) use (&$lectures) {
        if (str_contains($q->sql, 'from "media"') && str_contains($q->sql, 'limit')) {
            $lectures++;
        }
    });

    $r = $this->get('/api/v1/media/export')->assertOk();
    $avantEnvoi = $lectures;
    expect($r->headers->get(FichierCsv::ENTETE_DIRECT))->toBe('1')->and($r->headers->get('X-Lignes-Exclues'))->toBeNull();

    $morceaux = filMorceaux($r);
    $tout = implode('', $morceaux);
    expect($avantEnvoi)->toBe(1) // un seul lot lu quand la réponse part
        ->and(count($morceaux))->toBeGreaterThan(1)
        ->and($morceaux[0])->toContain('ZZ Media 0001')->not->toContain('ZZ Media 1001')
        ->and($tout)->toContain('ZZ Media 1001')->toEndWith(FichierCsv::FIN . "\n")
        ->and(substr_count($tout, 'ZZ Media '))->toBe(1001);
});

test('export long coupé par une panne : le fichier le dit et ne porte pas la marque de fin', function () {
    config(['exports.seuil_direct_secondes' => 0]);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures) {
        if (str_contains($q->sql, 'from "media"') && str_contains($q->sql, 'limit') && ++$lectures === 2) {
            throw new RuntimeException('panne simulée pendant le flux');
        }
    });

    $tout = implode('', filMorceaux($this->get('/api/v1/media/export')->assertOk()));
    expect($tout)->toContain(FichierCsv::INTERROMPU)->not->toContain(FichierCsv::FIN);
});

test('export long refusé avant la première ligne : toujours une erreur, jamais un fichier', function () {
    config(['exports.seuil_direct_secondes' => 0, 'crm.provenance_tiers.cle_empreinte_telephone' => null]);
    DB::table('media')->where('name', 'ZZ Media 0001')->update(['phone' => '+33199000001']);

    $this->get('/api/v1/media/export')->assertStatus(503)->assertJsonPath('error', 'oppositions_illisibles');
});

test('l’écran peut lire l’en-tête qui annonce la marque de fin', function () {
    expect(config('cors.exposed_headers'))->toContain(FichierCsv::ENTETE_DIRECT);
});
