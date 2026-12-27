<?php

/**
 * Personnes joignables d'un segment (27/12/2026) : une adresse que `QuarantaineSite` retient n'est ni comptée par l'aperçu ni nommée par le
 * recalcul ; l'entreprise reste membre. Fixtures FICTIVES.
 */

use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-seg-quarantaine');
    $this->autre = F::espace('zz-seg-quarantaine-b');
    $this->service = app(AudienceBuilderService::class);

    $verifie = json_encode(['site_entreprise' => ['statut' => 'verifie']]);
    $trouve = json_encode(['site_entreprise' => ['statut' => 'trouve-verifie', 'origine' => 'candidat', 'ancien' => ['url' => 'https://zz-ancien.example.invalid']]]);
    $devine = ['website' => 'https://www.zz-devine.example.invalid/', 'website_method' => 'guess'];
    // nom => [fiche, adresse générique, personnes (nom => [adresse, source]), générique comptée, personnes comptées]
    $cas = [
        'vérifié' => [['website' => 'zz-verifie.example.invalid', 'website_method' => 'guess2', 'metadata' => $verifie], 'contact@zz-verifie.example.invalid',
            ['a' => ['a@zz-verifie.example.invalid', 'mentions-legales']], false, ['a']],
        'deviné, générique seule' => [$devine, 'contact@zz-devine.example.invalid', [], false, []],
        'deviné, générique derrière des personnes retenues' => [$devine, 'info@zz-devine.example.invalid',
            ['b' => ['b@zz-devine.example.invalid', 'insee'], 'c' => ['c@zz-ailleurs.example.invalid', 'site']], false, []],
        'deviné, personne connue ailleurs' => [$devine, null,
            ['d' => ['d@zz-devine.example.invalid', 'insee'], 'e' => ['e@zz-cabinet.example.invalid', 'insee']], false, ['e']],
        'ancien site' => [['website' => 'zz-prouve.example.invalid', 'website_method' => 'guess', 'metadata' => $trouve], 'contact@zz-ancien.example.invalid',
            ['f' => ['f@zz-ancien.example.invalid', 'insee'], 'g' => ['g@zz-prouve.example.invalid', 'site']], false, ['g']],
        'ancien site, générique sur le domaine prouvé' => [['website' => 'zz-prouve-bis.example.invalid', 'website_method' => 'guess', 'metadata' => $trouve],
            'contact@zz-prouve-bis.example.invalid', ['l' => ['l@zz-ancien.example.invalid', 'insee']], true, []],
        'saisie à la main' => [$devine, null, ['h' => ['h@zz-saisie.example.invalid', 'manuel']], false, ['h']],
        'sans site' => [[], 'contact@zz-sans-site.example.invalid', ['i' => ['i@zz-sans-site.example.invalid', 'site']], false, ['i']],
        'adresse générique seule' => [[], 'contact@zz-generique.example.invalid', [], true, []],
        'personne sans adresse' => [[], 'contact@zz-muette.example.invalid', ['j' => [null, 'insee']], true, []],
        'sans adresse, sans générique' => [[], null, ['k' => [null, 'insee']], false, []],
    ];
    $this->fiches = [];
    $this->personnes = [];
    $this->attendues = [];
    $this->generiques = 0;
    foreach ($cas as $nom => [$attrs, $generique, $personnes, $generiqueComptee, $comptees]) {
        $id = F::fiche($this->ws, "ZZ {$nom}", $attrs + ['sector_main' => 'industrie', 'email_generic' => $generique]);
        $this->fiches[$nom] = $id;
        $this->generiques += (int) $generiqueComptee;
        foreach ($personnes as $p => [$adresse, $source]) {
            $contact = F::contact($this->ws, $id, 'P', "ZZ{$p}", ['email' => $adresse, 'email_status' => 'valid', 'discovery_source' => $source]);
            $this->personnes[$p] = (int) (is_object($contact) ? $contact->id : $contact);
            if (in_array($p, $comptees, true)) {
                $this->attendues[] = $this->personnes[$p];
            }
        }
    }
    // Un autre espace, mêmes critères : rien n'en entre.
    $la = F::fiche($this->autre, 'ZZ ailleurs', ['sector_main' => 'industrie', 'email_generic' => 'contact@zz-b.example.invalid']);
    F::contact($this->autre, $la, 'P', 'ZZB', ['email' => 'p@zz-b.example.invalid', 'email_status' => 'valid']);
    $this->criteres = ['all' => [['field' => 'sector_main', 'op' => 'eq', 'value' => 'industrie']]];
});

test('aperçu et recalcul comptent les mêmes joignables, sans adresse en quarantaine ; toutes les entreprises restent membres', function (string $role) {
    sort($this->attendues);
    $total = count($this->attendues) + $this->generiques;
    if ($role !== 'pgsql') {
        DB::statement('SET LOCAL ROLE axion_app');
    }
    try {
        WorkspaceContext::run($this->ws, function () use ($total): void {
            expect($this->service->preview($this->ws, $this->criteres))->toBe(['companies' => count($this->fiches), 'contacts' => $total]);

            $audience = EmailAudience::create(['workspace_id' => $this->ws, 'name' => 'ZZ segment', 'criteria' => $this->criteres]);
            $this->service->refresh($audience);
            $membres = DB::table('audience_members')->where('audience_id', $audience->id)->get();
            $nommees = $membres->pluck('contact_id')->filter()->map(fn ($id): int => (int) $id)->sort()->values()->all();
            expect($nommees)->toBe($this->attendues)
                ->and($membres->pluck('company_id')->unique()->map(fn ($id): int => (int) $id)->sort()->values()->all())->toBe(array_values($this->fiches));
        });
    } finally {
        DB::statement('RESET ROLE');
    }
})->with(['pgsql', 'role applicatif']);

test('le site vérifié ensuite lève la quarantaine', function () {
    $id = $this->fiches['deviné, générique seule'];
    $avant = $this->service->preview($this->ws, $this->criteres)['contacts'];
    DB::table('companies')->where('id', $id)->update(['metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie']])]);

    expect($this->service->preview($this->ws, $this->criteres)['contacts'])->toBe($avant + 1);
});
