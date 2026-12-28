<?php

/*
 * Aucun passage RÉEL tant que la notice publique garde un texte à compléter ou la mention « Projet de texte ». L'essai n'est pas concerné.
 * Identités fictives, aucun appel réseau.
 */

use App\Crm\Collecte\NoticeCollecte;
use App\Jobs\EssaiRecetteJob;
use App\Jobs\PassageRecetteJob;
use App\Models\User;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as Banc;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake();
    Queue::fake();
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40),
        'notice.responsable' => 'Responsable Fictif SAS', 'notice.adresse' => '1 rue de l\'Exemple', 'notice.contact' => 'donnees@responsable.example.test', 'notice.valide' => true]);
});

afterEach(function () {
    Http::assertNothingSent();
    Carbon::setTestNow();
});

/** @return array{0: string, 1: User, 2: string} espace, propriétaire, site prêt pour un passage réel */
function ngpMonde(): array
{
    $ws = Banc::espace();
    $u = Banc::compte($ws, 'owner');
    DB::table('user_workspaces')->updateOrInsert(['user_id' => $u->id, 'workspace_id' => $ws], ['role_slug' => 'owner']);
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'actif']);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $s, 'version' => 1, 'definition' => '{"format":"recette.v2"}',
        'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
    ngpPassage($ws, $s, ['mode' => 'essai', 'issue' => 'reussi', 'debut_le' => now()->subMinute(), 'fin_le' => now()]);

    return [$ws, $u, $s];
}

/** @param array<string, mixed> $plus */
function ngpPassage(string $ws, string $site, array $plus): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1]);

    return $id;
}

dataset('notices incomplètes', [
    'responsable entre crochets' => ['notice.responsable', '[nom du responsable de traitement à renseigner]', 'responsable'],
    'responsable vide' => ['notice.responsable', '', 'responsable'],
    'adresse entre crochets' => ['notice.adresse', '[adresse postale à renseigner]', 'adresse'],
    'adresse faite d\'espaces' => ['notice.adresse', '  ', 'adresse'],
    'contact absent' => ['notice.contact', null, 'contact'],
    'projet de texte' => ['notice.valide', false, 'Projet de texte'],
]);

it('notice incomplète : passage réel refusé à l\'écran, à la reprise et dans le job, avec ce qui manque', function (string $cle, mixed $valeur, string $manque) {
    [$ws, $u, $s] = ngpMonde();
    $pause = ngpPassage($ws, $s, ['issue' => 'pause', 'motif_arret' => 'budget']);
    config([$cle => $valeur]);

    expect(PassageRecetteJob::refus((object) ['statut' => 'actif']))->toBe('notice_incomplete')->and(implode(' ', NoticeCollecte::manques()))->toContain($manque);
    foreach (["sites/{$s}/passages", "passages/{$pause}/reprise"] as $chemin) {
        $motif = $this->actingAs($u)->postJson('/api/v1/collecte/' . $chemin, ['mode' => 'reel'])->assertStatus(409)->json('motif');
        expect($motif)->toContain('notice')->and($motif)->toContain($manque);
    }
    expect(DB::table('collecte_passages')->where('id', $pause)->value('issue'))->toBe('pause');
    Queue::assertNothingPushed();

    $id = ngpPassage($ws, $s, []);
    (new PassageRecetteJob($s, $id, 'ecran'))->pourEspace($ws)->handle();
    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('id', $id)->value('motif_arret'))->toBe('notice_incomplete');
})->with('notices incomplètes');

it('notice complète : passage réel accepté', function () {
    [, $u, $s] = ngpMonde();
    expect(NoticeCollecte::manques())->toBe([])->and(PassageRecetteJob::refus((object) ['statut' => 'actif']))->toBeNull();
    $this->actingAs($u)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(202);
    Queue::assertPushed(PassageRecetteJob::class, 1);
});

it('l\'essai sur quelques fiches n\'est pas concerné par la notice', function () {
    [, $u, $s] = ngpMonde();
    config(['notice.responsable' => '', 'notice.valide' => false]);
    $this->actingAs($u)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'essai'])->assertStatus(202);
    Queue::assertPushed(EssaiRecetteJob::class, 1);
});

it('la vérification avant allumage dit ce qui manque à la notice, sans en montrer le contenu', function (string $cle, mixed $valeur, string $manque) {
    config(['queue.default' => 'redis']);
    $lancer = static fn (): array => [Artisan::call('crm:collecte:verifier-avant-allumage', ['--interrupteur' => 'COLLECTE_SITES_REEL_ENABLED']), Artisan::output()];
    expect($lancer()[0])->toBe(0);

    config([$cle => $valeur]);
    [$code, $sortie] = $lancer();
    expect($code)->toBe(1)->and($sortie)->toContain('PAS PRÊT')->and($sortie)->toContain($manque)->and($sortie)->not->toContain('Responsable Fictif');
})->with('notices incomplètes');

it('la mention « Projet de texte » dépend d\'un réglage, affichée par défaut', function () {
    $this->get('/notice-collecte')->assertOk()->assertDontSee('Projet de texte', false)->assertDontSee('à valider', false);
    $avant = getenv('NOTICE_VALIDEE');
    try {
        foreach (['' => false, 'non' => false, 'false' => false, 'true' => true] as $valeur => $attendu) {
            $_ENV['NOTICE_VALIDEE'] = $_SERVER['NOTICE_VALIDEE'] = $valeur;
            putenv('NOTICE_VALIDEE=' . $valeur);
            expect((require config_path('notice.php'))['valide'])->toBe($attendu);
        }
        unset($_ENV['NOTICE_VALIDEE'], $_SERVER['NOTICE_VALIDEE']);
        putenv('NOTICE_VALIDEE');
        config(['notice' => require config_path('notice.php')]);
    } finally {
        $_ENV['NOTICE_VALIDEE'] = $_SERVER['NOTICE_VALIDEE'] = (string) $avant;
        putenv('NOTICE_VALIDEE=' . $avant);
    }
    $this->get('/notice-collecte')->assertSee('Projet de texte', false)->assertSee('durée à valider', false);
});
