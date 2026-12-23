<?php

use App\Crm\Collecte\IngestionCommerciauxCollectes;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-03 / V2-04 — ingestion des commerciaux collectés : normalisation, dédoublonnage, provenance,
 * oppositions respectées, rien n'est jamais effacé. Données fictives seulement (exemple.test, numéros fictifs).
 */
uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: string, 1: string} [espace, site] */
function ingEspaceSite(): array
{
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Ing', 'slug' => 'ing-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'site-' . substr($site, 0, 8) . '.exemple.test']);
    WorkspaceContext::set($ws);

    return [$ws, $site];
}

function ingLot(array ...$lignes): array
{
    return $lignes;
}

it('normalise nom, téléphone, URL et localisation', function () {
    [$ws, $site] = ingEspaceSite();
    $r = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot([
        'url' => 'HTTPS://Exemple.TEST/agent/1#haut',
        'nom' => "  Agent   Fictif \n",
        'telephone' => '06 12 34 56 78',
        'code_postal' => '20100',
        'moteur' => 'http',
    ]));
    expect($r['crees'])->toBe(1);
    $l = DB::table('commerciaux_collectes')->first();
    expect($l->url)->toBe('https://exemple.test/agent/1')
        ->and($l->nom)->toBe('Agent Fictif')
        ->and($l->telephone)->toBe('+33612345678')
        ->and($l->departement)->toBe('2A')
        ->and($l->code_postal)->toBe('20100');
    expect(DB::table('commerciaux_collectes_sources')->count())->toBe(1);
});

it('rejette une ligne sans URL valide sans toucher aux autres', function () {
    [$ws, $site] = ingEspaceSite();
    $r = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(
        ['url' => 'javascript:alert(1)', 'moteur' => 'http'],
        ['url' => 'https://exemple.test/a', 'moteur' => 'http'],
    ));
    expect($r['rejetes'])->toBe(1)->and($r['crees'])->toBe(1);
});

it('dédoublonne par page puis par téléphone, et garde chaque page comme source', function () {
    [$ws, $site] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http']));
    // Même page revue : pas de doublon.
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http']));
    // Autre page, même numéro (écrit autrement) : même commercial, deuxième source.
    $r = $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/b', 'telephone' => '+33 6 12 34 56 78', 'moteur' => 'http']));
    expect($r['rattaches'])->toBe(1)
        ->and(DB::table('commerciaux_collectes')->count())->toBe(1)
        ->and(DB::table('commerciaux_collectes_sources')->count())->toBe(2);
});

it('complète une fiche sans jamais écraser une valeur par du vide, et efface la marque « page absente »', function () {
    [$ws, $site] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'nom' => 'Premier', 'moteur' => 'http']));
    DB::table('commerciaux_collectes')->update(['absente_depuis' => now()]);
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'nom' => null, 'telephone' => '0687654321', 'moteur' => 'navigateur']));
    $l = DB::table('commerciaux_collectes')->first();
    expect($l->nom)->toBe('Premier')->and($l->telephone)->toBe('+33687654321')->and($l->absente_depuis)->toBeNull();
});

it('respecte une opposition : le numéro opposé n\'est pas gardé, rien n\'est effacé, la page reste tracée', function () {
    [$ws, $site] = ingEspaceSite();
    DB::table('opt_out')->insert(['phone_hash' => EmpreinteTelephone::de('+33612345678'), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    $r = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'nom' => 'Opposé', 'telephone' => '06 12 34 56 78', 'moteur' => 'http']));
    expect($r['opposes'])->toBe(1);
    $l = DB::table('commerciaux_collectes')->first();
    expect($l->telephone)->toBeNull()->and($l->nom)->toBe('Opposé');
    expect(DB::table('commerciaux_collectes_sources')->count())->toBe(1)
        ->and(DB::table('opt_out')->count())->toBe(1);
});

it('lève si la clé d\'empreinte manque plutôt que d\'ingérer un numéro non contrôlé', function () {
    [$ws, $site] = ingEspaceSite();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    expect(fn () => (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http'])))
        ->toThrow(RuntimeException::class);
    expect(DB::table('commerciaux_collectes')->count())->toBe(0);
});

it('ne mélange pas les espaces et refuse un site d\'un autre espace', function () {
    [$ws, $site] = ingEspaceSite();
    [$ws2, $site2] = ingEspaceSite();
    expect(fn () => (new IngestionCommerciauxCollectes)->recevoir($ws, $site2, ingLot(['url' => 'https://exemple.test/a', 'moteur' => 'http'])))
        ->toThrow(InvalidArgumentException::class);
});

it('relie la source au passage connu et ignore un passage inconnu', function () {
    [$ws, $site] = ingEspaceSite();
    (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'moteur' => 'http', 'passage_id' => (string) Str::uuid()]));
    expect(DB::table('commerciaux_collectes_sources')->value('passage_id'))->toBeNull();
});

it('respecte une opposition inscrite seulement en clair (opt_out.phone), sous toutes les formes', function () {
    [$ws, $site] = ingEspaceSite();
    DB::table('opt_out')->insert(['phone' => '+33 6.12-34 56 78', 'scope' => 'business', 'source' => 'gdpr_erasure_bisystem', 'created_at' => now()]);
    $r = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(
        ['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http'],
        ['url' => 'https://exemple.test/b', 'telephone' => '+33612345678', 'moteur' => 'http'],
    ));
    expect($r['opposes'])->toBe(2)
        ->and(DB::table('commerciaux_collectes')->whereNotNull('telephone')->count())->toBe(0)
        ->and(DB::table('commerciaux_collectes')->count())->toBe(2);
});

it('respecte une opposition en clair pour un numéro d\'outre-mer', function () {
    [$ws, $site] = ingEspaceSite();
    DB::table('opt_out')->insert(['phone' => '0262123456', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    $r = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '+262 262 12 34 56', 'moteur' => 'http']));
    expect($r['opposes'])->toBe(1);
});

it('ne mélange pas deux espaces : même numéro, deux fiches, aucune fusion croisée', function () {
    [$ws, $site] = ingEspaceSite();
    [$ws2, $site2] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http']));
    $r = $s->recevoir($ws2, $site2, ingLot(['url' => 'https://exemple.test/z', 'telephone' => '0612345678', 'moteur' => 'http']));
    expect($r['crees'])->toBe(1)->and($r['rattaches'])->toBe(0)
        ->and(DB::table('commerciaux_collectes')->where('telephone', '+33612345678')->count())->toBe(2)
        ->and(DB::table('commerciaux_collectes')->where('workspace_id', $ws2)->value('telephone'))->toBe('+33612345678');
});

it('une page nouvelle dont le numéro est déjà pris dans l\'espace ne casse pas (relecture après conflit)', function () {
    [$ws, $site] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http']));
    // Même lot : deux pages, même numéro.
    $r = $s->recevoir($ws, $site, ingLot(
        ['url' => 'https://exemple.test/b', 'telephone' => '0612345678', 'moteur' => 'http'],
        ['url' => 'https://exemple.test/c', 'telephone' => '0612345678', 'moteur' => 'http'],
    ));
    expect($r['crees'])->toBe(0)->and($r['rattaches'])->toBe(2)
        ->and(DB::table('commerciaux_collectes')->count())->toBe(1)
        ->and(DB::table('commerciaux_collectes_sources')->count())->toBe(3);
});

it('compte en opposés une ligne dont le téléphone est au registre de la garde, sans annuler le lot', function () {
    [$ws, $site] = ingEspaceSite();
    DB::statement('SELECT commerciaux_collectes_inscrire_opposition(?, ?, ?)', [$ws, '+33612345678', null]);
    $r = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(
        ['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http'],
        ['url' => 'https://exemple.test/b', 'nom' => 'Autre', 'moteur' => 'http'],
    ));
    expect($r['opposes'])->toBe(1)->and($r['crees'])->toBe(1)
        ->and(DB::table('commerciaux_collectes')->count())->toBe(1)
        ->and(DB::table('commerciaux_collectes_sources')->count())->toBe(1);
});

it('une fiche existante opposée n\'est pas touchée : ni complétée ni nouvelle source', function () {
    [$ws, $site] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'moteur' => 'http']));
    DB::table('commerciaux_collectes')->update(['oppose_le' => now()]);
    $r = $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'nom' => 'Nouveau', 'moteur' => 'http', 'passage_id' => null]));
    expect($r['opposes'])->toBe(1)->and($r['mis_a_jour'])->toBe(0)
        ->and(DB::table('commerciaux_collectes')->value('nom'))->toBeNull()
        ->and(DB::table('commerciaux_collectes_sources')->count())->toBe(1);
});

it('ne complète pas une fiche avec un téléphone inscrit au registre', function () {
    [$ws, $site] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'moteur' => 'http']));
    DB::statement('SELECT commerciaux_collectes_inscrire_opposition(?, ?, ?)', [$ws, '+33687654321', null]);
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0687654321', 'moteur' => 'http']));
    expect(DB::table('commerciaux_collectes')->value('telephone'))->toBeNull();
});

it('refuse un site d\'un autre espace avant tout traitement, dans le contexte d\'espace', function () {
    [$ws] = ingEspaceSite();
    WorkspaceContext::set(null);
    expect(fn () => (new IngestionCommerciauxCollectes)->recevoir($ws, (string) Str::uuid(), ingLot(['url' => 'https://exemple.test/a'])))
        ->toThrow(InvalidArgumentException::class);
});

it('remonte les compteurs du lot (créés, mis à jour, rattachés, rejetés) malgré la transaction par ligne', function () {
    [$ws, $site] = ingEspaceSite();
    $s = new IngestionCommerciauxCollectes;
    $s->recevoir($ws, $site, ingLot(['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http']));
    $r = $s->recevoir($ws, $site, ingLot(
        ['url' => 'https://exemple.test/a', 'telephone' => '0612345678', 'moteur' => 'http'],
        ['url' => 'https://exemple.test/b', 'telephone' => '0612345678', 'moteur' => 'http'],
        ['url' => 'https://exemple.test/c', 'moteur' => 'http'],
        ['url' => 'javascript:alert(1)'],
    ));
    expect($r['crees'])->toBe(1)
        ->and($r['mis_a_jour'])->toBe(1)
        ->and($r['rattaches'])->toBe(1)
        ->and($r['rejetes'])->toBe(1);
});

/** @return array{0: array<string, int>, 1: list<array<string, string>>} [bilan, propositions signalées] */
function ingSignaler(string $ws, string $site, array ...$lignes): array
{
    $recues = [];
    $bilan = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, ingLot(...$lignes), function (array $p) use (&$recues): void {
        $recues[] = $p;
    });

    return [$bilan, $recues];
}

it('V2-04 : une valeur différente est signalée en conflit et la fiche reste intacte', function () {
    [$ws, $site] = ingEspaceSite();
    ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif', 'telephone' => '0612345678', 'code_postal' => '38000']);
    [$r, $p] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Autre Fictif', 'telephone' => '0687654321', 'code_postal' => '69000']);
    $l = DB::table('commerciaux_collectes')->first();

    expect($r['conflits'])->toBe(3)->and($r['fusions_proposees'])->toBe(0)
        ->and($l->nom)->toBe('Agent Fictif')->and($l->telephone)->toBe('+33612345678')->and($l->code_postal)->toBe('38000');
    expect($p)->toBe([
        ['type' => 'conflit', 'commercial_id' => $l->id, 'champ' => 'nom', 'valeur_proposee' => 'Autre Fictif'],
        ['type' => 'conflit', 'commercial_id' => $l->id, 'champ' => 'telephone', 'valeur_proposee' => '+33687654321'],
        ['type' => 'conflit', 'commercial_id' => $l->id, 'champ' => 'code_postal', 'valeur_proposee' => '69000'],
    ]);
});

it('V2-04 : une valeur identique, à la casse près, ou absente n\'est pas un conflit', function () {
    [$ws, $site] = ingEspaceSite();
    ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif', 'telephone' => '0612345678']);
    [$r, $p] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'nom' => 'AGENT FICTIF', 'telephone' => '+33 6 12 34 56 78', 'code_postal' => '38000']);

    expect($r['conflits'])->toBe(0)->and($p)->toBe([]);
});

it('V2-04 : le numéro d\'une autre fiche propose une fusion sans jamais fusionner', function () {
    [$ws, $site] = ingEspaceSite();
    ingSignaler($ws, $site, ['url' => 'https://exemple.test/a'], ['url' => 'https://exemple.test/b', 'telephone' => '0612345678']);
    [$r, $p] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'telephone' => '0612345678']);
    $a = DB::table('commerciaux_collectes')->where('url', 'https://exemple.test/a')->first();
    $b = DB::table('commerciaux_collectes')->where('url', 'https://exemple.test/b')->value('id');

    expect($r['fusions_proposees'])->toBe(1)->and($r['conflits'])->toBe(0)
        ->and($a->telephone)->toBeNull()->and($a->fusionnee_dans)->toBeNull()
        ->and(DB::table('commerciaux_collectes')->count())->toBe(2)
        ->and($p)->toBe([['type' => 'fusion', 'commercial_id' => $a->id, 'autre_id' => $b, 'motif' => 'meme_telephone']]);
});

it('V2-04 : une fiche nouvelle de même nom et même code postal propose une fusion', function () {
    [$ws, $site] = ingEspaceSite();
    ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif', 'code_postal' => '38000']);
    [$r, $p] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/b', 'nom' => 'agent fictif', 'code_postal' => '38000']);
    [$r2] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/c', 'nom' => 'Agent Fictif', 'code_postal' => '69000']);

    expect($r['crees'])->toBe(1)->and($r['fusions_proposees'])->toBe(1)->and($p[0]['motif'])->toBe('meme_nom_code_postal')
        ->and($r2['fusions_proposees'])->toBe(0)
        ->and(DB::table('commerciaux_collectes')->whereNotNull('fusionnee_dans')->count())->toBe(0);
});

it('V2-04 : ni conflit ni fusion proposés avec une fiche opposée ou un numéro opposé', function () {
    [$ws, $site] = ingEspaceSite();
    ingSignaler($ws, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif', 'code_postal' => '38000']);
    DB::table('commerciaux_collectes')->update(['oppose_le' => now()]);
    [$r, $p] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/b', 'nom' => 'Agent Fictif', 'code_postal' => '38000']);
    expect($r['fusions_proposees'])->toBe(0)->and($p)->toBe([]);

    DB::table('opt_out')->insert(['phone' => '0687654321', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    [$r, $p] = ingSignaler($ws, $site, ['url' => 'https://exemple.test/b', 'telephone' => '0687654321']);
    expect($r['conflits'])->toBe(0)->and($p)->toBe([]);
});
