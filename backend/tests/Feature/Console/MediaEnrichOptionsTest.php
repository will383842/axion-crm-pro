<?php

/**
 * media:enrich — options --sans-email, --site-verifie, --dry-run.
 *
 * Le scraper et la validation MX sont simulés : aucun réseau. Fixtures FICTIVES.
 * Sans option, le comportement de la tâche planifiée ne change pas (témoin).
 */

use App\Services\Email\MxEmailValidator;
use App\Services\Legal\MentionsLegalesScraperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]); // exigée pour comparer un numéro aux oppositions
    $this->espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $this->espace, 'slug' => 'zz-enrich-' . substr(str_replace('-', '', $this->espace), 0, 8), 'name' => 'ZZ enrich',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->appels = [];
    $scraper = Mockery::mock(MentionsLegalesScraperService::class);
    $scraper->shouldReceive('harvestFromWebsite')->andReturnUsing(function (string $site) {
        $this->appels[] = $site;

        return ['emails' => ['redaction@' . $site], 'phones' => ['0102030405']];
    });
    $this->instance(MentionsLegalesScraperService::class, $scraper);

    $mx = Mockery::mock(MxEmailValidator::class);
    $mx->shouldReceive('validate')->andReturn(['status' => 'valid']);
    $this->instance(MxEmailValidator::class, $mx);
});

function enrichCompany(string $espace, ?string $statut): int
{
    return DB::table('companies')->insertGetId([
        'workspace_id' => $espace, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Société fictive',
        'metadata' => $statut === null ? '{}' : json_encode(['site_media' => ['statut' => $statut]]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function enrichMedia(string $espace, string $site, ?string $email = null, ?int $companyId = null): int
{
    return DB::table('media')->insertGetId([
        'workspace_id' => $espace, 'name' => 'Média ' . $site, 'media_type' => 'presse_journal',
        'media_family' => 'editorial', 'source' => 'naf-extract', 'enrich_status' => 'pending',
        'website' => $site, 'email' => $email, 'company_id' => $companyId,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('sans option : tous les médias au site sont traités (comportement inchangé)', function () {
    enrichMedia($this->espace, 'a.example.test');
    enrichMedia($this->espace, 'b.example.test', 'deja@b.example.test');

    $this->artisan('media:enrich')->assertSuccessful();

    expect($this->appels)->toHaveCount(2)
        ->and(DB::table('media')->where('website', 'a.example.test')->value('email'))->toBe('redaction@a.example.test')
        ->and(DB::table('media')->where('website', 'b.example.test')->value('email'))->toBe('deja@b.example.test');
});

it('--sans-email : seulement les médias sans email (vide ou NULL)', function () {
    enrichMedia($this->espace, 'null.example.test');
    enrichMedia($this->espace, 'vide.example.test', '');
    enrichMedia($this->espace, 'plein.example.test', 'x@plein.example.test');

    $this->artisan('media:enrich --sans-email')->assertSuccessful();

    expect($this->appels)->toEqualCanonicalizing(['null.example.test', 'vide.example.test']);
});

it('--site-verifie : seulement verifie et trouve-verifie', function () {
    enrichMedia($this->espace, 'v.example.test', null, enrichCompany($this->espace, 'verifie'));
    enrichMedia($this->espace, 'tv.example.test', null, enrichCompany($this->espace, 'trouve-verifie'));
    enrichMedia($this->espace, 'ac.example.test', null, enrichCompany($this->espace, 'a-confirmer'));
    enrichMedia($this->espace, 'sm.example.test', null, enrichCompany($this->espace, null));
    enrichMedia($this->espace, 'orphelin.example.test');

    $this->artisan('media:enrich --site-verifie')->assertSuccessful();

    expect($this->appels)->toEqualCanonicalizing(['v.example.test', 'tv.example.test']);
});

it('--dry-run : sites lus, aucune écriture, bilan en nombres « auraient été enrichis »', function () {
    $id = enrichMedia($this->espace, 'dry.example.test');
    $avant = (array) DB::table('media')->where('id', $id)->first();

    $this->artisan('media:enrich --dry-run')
        ->expectsOutputToContain('médias lus : 1, auraient été enrichis (email/tél à poser) : 1.')
        ->assertSuccessful();

    expect($this->appels)->toBe(['dry.example.test'])
        ->and((array) DB::table('media')->where('id', $id)->first())->toBe($avant);
});

it('le bilan ne contient que des nombres (aucun email ni site)', function () {
    enrichMedia($this->espace, 'bilan.example.test');

    $this->artisan('media:enrich --sans-email --dry-run')
        ->doesntExpectOutputToContain('bilan.example.test')
        ->doesntExpectOutputToContain('@')
        ->assertSuccessful();
});

it('les options se cumulent', function () {
    enrichMedia($this->espace, 'ok.example.test', null, enrichCompany($this->espace, 'verifie'));
    enrichMedia($this->espace, 'plein.example.test', 'x@plein.example.test', enrichCompany($this->espace, 'verifie'));
    enrichMedia($this->espace, 'nonv.example.test', null, enrichCompany($this->espace, 'a-confirmer'));

    $this->artisan('media:enrich --sans-email --site-verifie')->assertSuccessful();

    expect($this->appels)->toBe(['ok.example.test']);
});
