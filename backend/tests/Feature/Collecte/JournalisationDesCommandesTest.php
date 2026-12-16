<?php

use App\Crm\Collecte\RegistreCollectes;
use App\Crm\EspaceProspection;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-23 — chaque passage d'une commande de collecte existante écrit UNE ligne `collecte_passages`.
 * Les commandes tournent « à vide » (base de test vide, fichiers inexistants) : aucune donnée réelle, aucun réseau.
 */
uses(TestCase::class, RefreshDatabase::class);

afterEach(fn () => WorkspaceContext::clear()); // ne pas laisser un espace posé aux tests suivants

beforeEach(fn () => Http::fake(fn () => Http::response('', 503))); // aucun appel réseau réel

/** commande => arguments minimaux (les arguments obligatoires pointent vers un fichier inexistant) */
function jcCommandes(): array
{
    $absent = '/inexistant/essai-v1-23.csv';

    return [
        'insee_sirene' => ['crm:insee:importer-familles' => [], 'crm:insee:mise-a-jour-mensuelle' => []],
        'annuaire_officiel' => ['crm:public:annuaire-officiel' => []],
        'pharmacies' => [
            'crm:pharmacies:contacts-osm' => [],
            'crm:pharmacies:enrichir' => [],
            'crm:pharmacies:import-finess' => ['fichier' => $absent],
            'crm:pharmacies:telephones-finess' => ['fichier' => $absent],
        ],
        'sante_finess' => ['crm:sante:enrichir-finess' => ['fichier' => $absent]],
        'contacts_osm' => ['crm:entreprises:contacts-osm' => []],
        'presse' => [
            'media:enrich' => [],
            'journalists:scrape-ours' => [],
            'crm:presse:importer' => ['file' => $absent],
            'crm:presse:harmoniser' => [],
            'crm:presse:classer-medias' => [],
            'crm:presse:verifier-sites' => [],
        ],
        'federations' => ['crm:import-federations' => ['file' => $absent], 'crm:federations:trouver-sites' => []],
        'opco' => ['crm:enrichir-opco' => []],
        'verification_emails' => ['crm:emails:verifier' => []],
        'sites_entreprises' => ['crm:entreprises:verifier-sites' => []],
        'signaux' => ['signals:nightly-scan' => []],
        'evenements' => ['crm:import-evenements' => ['file' => $absent]],
    ];
}

/** L'espace par défaut : celui où les commandes sans --workspace écrivent leur passage (créé s'il n'existe pas). */
function jcEspace(): string
{
    $existant = EspaceProspection::parDefaut();
    if ($existant !== null) {
        return $existant;
    }
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Jc', 'slug' => 'jc-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @return array{0: ?int, 1: ?string} code de sortie, classe de l'exception */
function jcLancer(string $commande, array $arguments): array
{
    try {
        return [Artisan::call($commande, $arguments), null];
    } catch (Throwable $e) {
        return [null, $e::class];
    }
}

function jcLignes(string $ws)
{
    WorkspaceContext::set($ws);

    return DB::table('collecte_passages')->where('workspace_id', $ws)->get();
}

dataset('familles', function () {
    foreach (jcCommandes() as $systeme => $commandes) {
        yield $systeme => [$commandes];
    }
});

test('chaque commande journalisée écrit UNE ligne par passage, au bon système', function (array $commandes) {
    $ws = jcEspace();
    foreach ($commandes as $commande => $arguments) {
        $avant = jcLignes($ws)->pluck('id')->all();
        [$code, $exception] = jcLancer($commande, $arguments);
        $lignes = jcLignes($ws);
        $nouvelles = $lignes->reject(fn ($x) => in_array($x->id, $avant, true))->values();
        expect($nouvelles)->toHaveCount(1, "{$commande} : une ligne par passage");

        $l = $nouvelles[0];
        expect($l->systeme)->toBe(RegistreCollectes::systemeDeLaCommande($commande))
            ->and($l->declencheur)->toBe('commande')
            ->and($l->fin_le)->not->toBeNull();
        if ($exception !== null) {
            expect($l->issue)->toBe('echec')->and($l->motif_arret)->toBe('exception ' . class_basename($exception));
        } else {
            expect($l->issue)->toBe($code === 0 ? 'reussi' : 'echec');
            expect($l->motif_arret)->toBe($code === 0 ? null : 'code de sortie ' . $code);
            expect(json_decode($l->compteurs, true))->toHaveKeys(['code_sortie', 'duree_ms']);
        }
        expect($l->compteurs . $l->motif_arret)->not->toContain('@');
    }
})->with('familles');

test('toutes les commandes demandées ont une ligne dans le registre et utilisent le trait', function () {
    $attendues = [];
    foreach (jcCommandes() as $systeme => $commandes) {
        foreach (array_keys($commandes) as $commande) {
            expect(RegistreCollectes::systemeDeLaCommande($commande))->toBe($systeme);
            $attendues[] = $commande;
        }
    }
    $avec = [];
    foreach (Artisan::all() as $nom => $commande) {
        if (in_array('App\Crm\Collecte\JournaliseLaCommande', class_uses_recursive($commande), true)) {
            $avec[] = $nom;
        }
    }
    sort($attendues);
    sort($avec);
    expect($avec)->toBe($attendues);
});

test('--dry-run : passage en mode essai ; sans --dry-run : mode réel ; --apply absent : essai', function () {
    $ws = jcEspace();
    $avant = jcLignes($ws)->pluck('id')->all();
    Artisan::call('crm:pharmacies:enrichir', ['--dry-run' => true]);
    Artisan::call('crm:insee:importer-familles', ['--dry-run' => true]);
    Artisan::call('crm:enrichir-opco');
    Artisan::call('crm:pharmacies:contacts-osm');                    // --apply absent : essai à blanc
    Artisan::call('crm:pharmacies:contacts-osm', ['--apply' => true]);
    Artisan::call('crm:presse:classer-medias');                      // --appliquer absent : essai à blanc
    Artisan::call('crm:presse:verifier-sites');                      // idem
    $modes = jcLignes($ws)->reject(fn ($x) => in_array($x->id, $avant, true))->groupBy('systeme')->map(fn ($g) => $g->pluck('mode')->sort()->values()->all())->all();
    expect($modes['opco'])->toBe(['reel'])
        ->and($modes['insee_sirene'])->toBe(['essai'])
        ->and($modes['pharmacies'])->toBe(['essai', 'essai', 'reel'])
        ->and($modes['presse'])->toBe(['essai', 'essai']);
});

test('une panne de journalisation ne change ni le code de sortie, ni la sortie, ni l exception', function () {
    $ws = jcEspace();
    $avant = jcLignes($ws)->count();
    $normal = [jcLancer('signals:nightly-scan', []), jcLancer('crm:enrichir-opco', []), jcLancer('crm:import-evenements', ['file' => '/inexistant/x.csv'])];
    Artisan::call('signals:nightly-scan');
    $sortieNormale = Artisan::output();

    DB::statement('ALTER TABLE collecte_passages RENAME TO collecte_passages_en_panne'); // annulé en fin de test (transaction)
    $enPanne = [jcLancer('signals:nightly-scan', []), jcLancer('crm:enrichir-opco', []), jcLancer('crm:import-evenements', ['file' => '/inexistant/x.csv'])];
    Artisan::call('signals:nightly-scan');

    expect($enPanne)->toBe($normal)
        ->and(Artisan::output())->toBe($sortieNormale);
    DB::statement('ALTER TABLE collecte_passages_en_panne RENAME TO collecte_passages');
    expect(jcLignes($ws)->count() - $avant)->toBe(4);
});

test('espace introuvable : la collecte garde son code de sortie et rien n est écrit', function () {
    $ws = jcEspace();
    $avant = jcLignes($ws)->count();
    [$code] = jcLancer('crm:enrichir-opco', ['--workspace' => 'espace-qui-n-existe-pas']);
    expect($code)->toBe(1)->and(jcLignes($ws)->count())->toBe($avant);
});

test('une commande hors registre n écrit aucune ligne', function () {
    $ws = jcEspace();
    $avant = jcLignes($ws)->count();
    Artisan::call('crm:pharmacies:rapport-enrichissement');
    expect(jcLignes($ws)->count())->toBe($avant);
});
