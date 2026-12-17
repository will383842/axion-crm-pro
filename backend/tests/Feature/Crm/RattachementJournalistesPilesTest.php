<?php

/**
 * V2-55 (suites) — les compteurs des piles « journalistes à rattacher » sont
 * calculés AVANT le filtre par pile : demander la pile B ne met pas A et C à 0.
 *
 * Fixtures FICTIVES (dépôt public).
 */

use App\Http\Controllers\Api\JournalistAttachmentController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function pilesLire(string $ws, array $query): array
{
    app()->instance('workspace.id', $ws);
    $reponse = app(JournalistAttachmentController::class)->index(Request::create('/x', 'GET', $query));

    return $reponse->getData(true);
}

it('compte les trois piles même quand une seule est demandée', function () {
    $ws = F::espace('zz-piles');
    foreach (['Journaliste', 'Rédacteur en chef'] as $i => $raw) {
        DB::table('journalists')->insert([
            'workspace_id' => $ws, 'last_name' => 'ZZ Fiche ' . $i, 'media_raw' => $raw,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $toutes = pilesLire($ws, ['pile' => 'a']);
    $filtree = pilesLire($ws, ['pile' => 'b']);

    expect($toutes['meta']['piles']['a'])->toBe(2)
        ->and($filtree['data'])->toBe([])
        ->and($filtree['meta']['piles'])->toBe(['a' => 2, 'b' => 0, 'c' => 0]);
});
