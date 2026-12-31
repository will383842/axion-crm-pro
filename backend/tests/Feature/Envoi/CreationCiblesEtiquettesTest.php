<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Creation\AssistantCreation;
use App\Http\Controllers\Api\TagsController;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/**
 * Cibles de l'assistant : le nombre de membres d'une étiquette ne dépend pas de son rang dans l'ordre des noms.
 * Il vient d'un seul comptage groupé, gardé en mémoire : jamais de faux zéro. Préfixe `cet`. Données fictives.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->ws = $this->espace(true)->id;
});

function cetEtiquette(string $ws, string $slug, int $membres): int
{
    $tag = (int) DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => $slug, 'name' => $slug]);
    cetRemplir($ws, $tag, $membres);

    return $tag;
}

function cetRemplir(string $ws, int $tag, int $membres): void
{
    for ($i = 0; $i < $membres; $i++) {
        $fiche = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'denomination' => 'Fiche fictive', 'siren' => (string) random_int(100_000_000, 999_999_999)]);
        DB::table('company_tag')->insert(['workspace_id' => $ws, 'company_id' => $fiche, 'tag_id' => $tag]);
    }
}

/**
 * Les cibles de type étiquette, lues sous le rôle applicatif (RLS), comme en service.
 *
 * @return array<string, array{total: ?int, provisoire: bool}>
 */
function cetLire(string $ws, ?AssistantCreation $assistant = null): array
{
    WorkspaceContext::set($ws);
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        $sortie = [];
        foreach (($assistant ?? app(AssistantCreation::class))->cibles($ws, null, null) as $c) {
            if ($c['type'] === 'etiquette') {
                $sortie[$c['reference']] = ['total' => $c['total'], 'provisoire' => $c['provisoire'] ?? false];
            }
        }

        return $sortie;
    } finally {
        DB::statement('RESET ROLE');
    }
}

test('cet 1 : temps des nombres épuisé ⇒ chaque étiquette garde son nombre juste', function () {
    cetEtiquette($this->ws, 'aa-premiere', 2);
    cetEtiquette($this->ws, 'bb-suivante', 3);
    cetEtiquette($this->ws, 'cc-vide', 0);
    $s = 0;
    $lent = new AssistantCreation(app(DepotCampagnes::class), function () use (&$s): int {
        return 100 * 1_000_000_000 * $s++;
    });

    expect(cetLire($this->ws, $lent))->toBe([
        'aa-premiere' => ['total' => 2, 'provisoire' => false],
        'bb-suivante' => ['total' => 3, 'provisoire' => false],
        'cc-vide' => ['total' => 0, 'provisoire' => false],
    ]);
});

test('cet 2 : un comptage déjà en cours ailleurs ⇒ nombre inconnu, jamais zéro, et l’écran n’attend pas', function () {
    cetEtiquette($this->ws, 'aa-premiere', 2);
    $verrou = Cache::lock('crm:chiffre-lent:verrou:' . TagsController::cleComptes($this->ws), 60);
    expect($verrou->get())->toBeTrue();
    try {
        expect(cetLire($this->ws))->toBe(['aa-premiere' => ['total' => null, 'provisoire' => false]]);
    } finally {
        $verrou->release();
    }
    expect(cetLire($this->ws)['aa-premiere']['total'])->toBe(2);
});

test('cet 3 : un nombre ancien est rendu comme provisoire', function () {
    $tag = cetEtiquette($this->ws, 'aa-premiere', 2);
    expect(cetLire($this->ws)['aa-premiere'])->toBe(['total' => 2, 'provisoire' => false]);
    cetRemplir($this->ws, $tag, 1);
    $this->travel(TagsController::COMPTES_FRAIS_S + 1)->seconds();

    expect(cetLire($this->ws)['aa-premiere'])->toBe(['total' => 2, 'provisoire' => true]);
});

test('cet 4 : étiquette remplie après le comptage ⇒ inconnu, jamais un faux zéro', function () {
    $tag = cetEtiquette($this->ws, 'aa-premiere', 0);
    expect(cetLire($this->ws)['aa-premiere']['total'])->toBe(0);
    cetRemplir($this->ws, $tag, 2);

    expect(cetLire($this->ws)['aa-premiere']['total'])->toBeNull();
});
