<?php

/**
 * PR 5a : un automatisme peut proposer `website` et `phone` (et plus
 * seulement `email_generic`). Rien n'est écrit sur la fiche : la valeur
 * entre dans la file, le propriétaire décide.
 *
 * Fixtures FICTIVES : noms « ZZ », `.example.invalid`, numéros en 01 99.
 */

use App\Crm\FichesProtegees;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\SiteFiable;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
});

test('un automatisme propose un site différent : proposition, fiche intacte', function () {
    $ws = F::espace('zz-p5a-site');
    $id = F::fiche($ws, 'ZZ Site', ['website' => 'https://ancien.example.invalid']);

    $r = app(Propositions::class)->proposerAutomatisme($ws, 'entreprise', $id, 'website', 'https://nouveau.example.invalid', 'site-verifie');

    expect($r)->toBe(Propositions::PROPOSEE)
        ->and(DB::table('companies')->where('id', $id)->value('website'))->toBe('https://ancien.example.invalid')
        ->and(DB::table('propositions_champs')->where('entite_id', $id)->where('champ', 'website')->where('origine', 'site-verifie')->count())->toBe(1);
});

test('un automatisme propose un téléphone en conflit : proposition, fiche intacte', function () {
    $ws = F::espace('zz-p5a-tel');
    $id = F::fiche($ws, 'ZZ Tel', ['phone' => '0199000001']);

    $r = app(Propositions::class)->proposerAutomatisme($ws, 'entreprise', $id, 'phone', '0199000002', 'site-verifie');

    expect($r)->toBe(Propositions::PROPOSEE)
        ->and(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0199000001');
});

test('même numéro ou même site écrit autrement : identique, aucune proposition', function () {
    $ws = F::espace('zz-p5a-ident');
    $id = F::fiche($ws, 'ZZ Ident', ['phone' => '+33 1 99 00 00 01', 'website' => 'http://www.zz-ident.example.invalid']);
    $p = app(Propositions::class);

    expect($p->proposerAutomatisme($ws, 'entreprise', $id, 'phone', '0199000001', 'site-verifie'))->toBe(Propositions::IDENTIQUE)
        ->and($p->proposerAutomatisme($ws, 'entreprise', $id, 'website', 'https://zz-ident.example.invalid/', 'site-verifie'))->toBe(Propositions::IDENTIQUE)
        ->and(DB::table('propositions_champs')->count())->toBe(0);
});

test('champ vide mais déclaré, ou fiche protégée : une proposition, jamais une écriture', function () {
    $ws = F::espace('zz-p5a-decl');
    $declaree = F::fiche($ws, 'ZZ Declaree', ['phone' => null, 'field_origins' => json_encode(['phone' => 'declared'])]);
    $protegee = F::fiche($ws, 'ZZ Protegee', ['website' => null]);
    F::lier($ws, $protegee, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));
    $p = app(Propositions::class);

    expect($p->proposerAutomatisme($ws, 'entreprise', $declaree, 'phone', '0199000001', 'site-verifie'))->toBe(Propositions::PROPOSEE)
        ->and($p->proposerAutomatisme($ws, 'entreprise', $protegee, 'website', 'https://zz.example.invalid', 'site-verifie'))->toBe(Propositions::PROPOSEE)
        ->and(DB::table('companies')->where('id', $declaree)->value('phone'))->toBeNull()
        ->and(DB::table('companies')->where('id', $protegee)->value('website'))->toBeNull();
});

test('accepter un site proposé ne le rend PAS vérifié, quel que soit l ancien site', function (?string $methode, bool $marqueur) {
    $ws = F::espace('zz-p5a-acc');
    $verifie = ['statut' => 'verifie', 'url' => 'https://ancien.example.invalid/', 'preuve' => 'siren-accueil'];
    $id = F::fiche($ws, 'ZZ Accepte', [
        'website' => 'https://ancien.example.invalid/', 'website_method' => $methode,
        'metadata' => json_encode(['autre' => 1] + ($marqueur ? [SiteFiable::CLE => $verifie] : [])),
    ]);
    $p = app(Propositions::class);
    $p->proposerAutomatisme($ws, 'entreprise', $id, 'website', 'https://nouveau.example.invalid/?a=1', 'site-verifie');
    $fiche = DB::table('companies')->where('id', $id)->first();
    $par = new User;
    $par->id = (string) Str::uuid();

    $p->accepter($ws, (int) DB::table('propositions_champs')->value('id'), $par, Propositions::empreinte('entreprise', $fiche, 'website'));

    $apres = DB::table('companies')->where('id', $id)->first();
    $meta = json_decode((string) $apres->metadata, true);
    expect($apres->website)->toBe('https://nouveau.example.invalid/?a=1')
        ->and(SiteFiable::estNonVerifie($apres->website_method, $apres->metadata))->toBeTrue()
        ->and(DB::table('companies')->where('id', $id)->whereRaw(SiteFiable::nonVerifieSql())->exists())->toBeTrue()
        ->and($meta['autre'])->toBe(1);
    if ($marqueur) {
        // La preuve de l'ancien site n'est pas perdue : elle est rangée.
        expect($meta[SiteFiable::CLE]['ancien'])->toEqual($verifie);
    }
})->with([
    'jamais deviné' => [null, false],
    'deviné puis prouvé' => ['guess', true],
    'candidat prouvé' => ['candidat-prouve', true],
    'deviné non vérifié' => ['guess', false],
]);

test('website et phone sont admis pour un automatisme, pas pour un tiers', function () {
    expect(Propositions::champAdmis('entreprise', 'website', 'site-verifie'))->toBeTrue()
        ->and(Propositions::champAdmis('entreprise', 'phone', 'site-verifie'))->toBeTrue()
        ->and(Propositions::libelleChamp('entreprise', 'website'))->not->toBe('website');
});

test('un champ hors liste reste refusé pour un automatisme', function () {
    $ws = F::espace('zz-p5a-refus');
    $id = F::fiche($ws, 'ZZ Refus');

    app(Propositions::class)->proposerAutomatisme($ws, 'entreprise', $id, 'city', 'Lyon', 'site-verifie');
})->throws(InvalidArgumentException::class);
