<?php

use App\Jobs\EssaiRecetteJob;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/* L'essai prend le verrou du site ; son bilan d'échec garde le nombre de requêtes déjà faites. Site inventé. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::preventStrayRequests();
});
afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: string, 2: string} espace, site, passage */
function evEssai(): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ev-' . Str::random(8), 'name' => 'Ev'])->id;
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $e, 'domaine' => 'exemple.test', 'statut' => 'brouillon', 'delai_ms' => 1000]);
    $r = (string) json_encode(['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml'],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['attr' => 'a[href^="tel:"]@href']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]]);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'site_id' => $s, 'version' => 1, 'format' => 'recette.v2',
        'definition' => $r, 'empreinte' => hash('sha256', $r), 'moteur' => 'http', 'etat' => 'brouillon', 'origine' => 'ecran', 'auteur' => 'test']);
    $p = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $p, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => 'essai', 'declencheur' => 'ecran', 'debut_le' => now('UTC')->subMinute()]);

    return [$e, $s, $p];
}

test('verrou du site pris : l\'essai ne lit rien, passage clos en pause « lecture_en_cours »', function () {
    [$e, $s, $p] = evEssai();
    $verrou = Cache::lock('collecte:site-lecture:' . $s, 60);
    expect($verrou->get())->toBeTrue();

    (new EssaiRecetteJob($s, 1, $p))->pourEspace($e)->handle();

    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('pause')->and($l->motif_arret)->toBe('lecture_en_cours')->and($l->fin_le)->not->toBeNull()
        ->and(json_decode($l->compteurs, true)['requetes'])->toBe(0);
    Http::assertNothingSent();
    $verrou->release();
});

test('verrou libre : l\'essai le prend puis le rend', function () {
    [$e, $s, $p] = evEssai();
    Http::fake(['*' => Http::response('', 404)]);

    (new EssaiRecetteJob($s, 1, $p))->pourEspace($e)->handle();

    expect(DB::table('collecte_passages')->where('id', $p)->value('motif_arret'))->not->toBe('lecture_en_cours');
    $verrou = Cache::lock('collecte:site-lecture:' . $s, 5);
    expect($verrou->get())->toBeTrue();
    $verrou->release();
});

test('bilan d\'échec : le nombre de requêtes déjà faites est écrit', function () {
    [$e, $s, $p] = evEssai();
    Http::fake(['https://exemple.test/robots.txt' => Http::response('', 404), '*' => fn () => throw new RuntimeException('panne')]);
    DB::unprepared("CREATE FUNCTION ev_refuse_bilan() RETURNS trigger AS \$f\$ BEGIN
        IF NEW.motif_arret IS DISTINCT FROM 'erreur_essai' AND NEW.issue <> 'en_cours' THEN RAISE EXCEPTION 'panne'; END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER ev_refuse_bilan BEFORE UPDATE ON collecte_passages FOR EACH ROW EXECUTE FUNCTION ev_refuse_bilan()');

    (new EssaiRecetteJob($s, 1, $p))->pourEspace($e)->handle();

    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('echec')->and($l->motif_arret)->toBe('erreur_essai')
        ->and(json_decode($l->compteurs, true)['requetes'])->toBeGreaterThan(0);
});
