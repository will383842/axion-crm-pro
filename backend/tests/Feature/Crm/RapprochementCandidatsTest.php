<?php

/**
 * V2-35 — rapprochement des anciens candidats de même empreinte e-mail : propositions seulement, jamais de fusion.
 * Adresses inventées (domaine example.test).
 */

use App\Crm\Doublons\RapprochementCandidats;
use App\Crm\Taxonomy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function cand35(string $email, string $cree, array $plus = []): int
{
    $ws = DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id');

    return (int) DB::table('candidates')->insertGetId(array_merge([
        'workspace_id' => $ws, 'last_name' => 'ZZ TEST', 'email' => $email, 'relation_type' => 'candidat_commercial',
        'lifecycle_stage' => 'nouveau', 'legal_basis' => 'precontractual', 'attributes' => '{}', 'experiences' => '[]',
        'created_at' => $cree, 'updated_at' => $cree,
    ], $plus));
}

function ws35(): string
{
    return (string) DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id');
}

test('à blanc : compte les paires sans rien écrire', function () {
    cand35('a@example.test', '2026-08-01 10:00:00');
    cand35(' A@Example.test ', '2026-09-25 10:00:00');
    $bilan = app(RapprochementCandidats::class)->proposer(ws35(), false);
    expect($bilan)->toBe(['groupes' => 1, 'paires' => 1, 'creees' => 0]);
    expect(DB::table('candidats_rapprochements')->count())->toBe(0);
});

test('appliquer : une proposition en attente, rejouable, et aucune fiche candidat modifiée', function () {
    $ancien = cand35('b@example.test', '2026-08-01 10:00:00');
    $recent = cand35('B@example.test', '2026-10-01 10:00:00');
    $avant = DB::table('candidates')->orderBy('id')->get()->toArray();

    $service = app(RapprochementCandidats::class);
    expect($service->proposer(ws35(), true)['creees'])->toBe(1);
    expect($service->proposer(ws35(), true)['creees'])->toBe(0);

    $ligne = DB::table('candidats_rapprochements')->first();
    expect($ligne->candidat_reference_id)->toBe($ancien)
        ->and($ligne->candidat_doublon_id)->toBe($recent)
        ->and($ligne->statut)->toBe('en_attente')
        ->and($ligne->empreinte_email)->toBe(hash('sha256', 'b@example.test'));
    expect(DB::table('candidates')->orderBy('id')->get()->toArray())->toEqual($avant);
});

test('le plus ancien doit être arrivé avant le 19/09', function () {
    cand35('c@example.test', '2026-09-25 10:00:00');
    cand35('c@example.test', '2026-10-01 10:00:00');
    expect(app(RapprochementCandidats::class)->proposer(ws35(), true)['paires'])->toBe(0);
});

test('écartés : corbeille, anonymisé, opposé, sans e-mail', function () {
    cand35('d@example.test', '2026-08-01 10:00:00');
    cand35('d@example.test', '2026-08-02 10:00:00', ['deleted_at' => '2026-08-03 10:00:00']);
    cand35('d@example.test', '2026-08-02 10:00:00', ['anonymized_at' => '2026-08-03 10:00:00']);
    cand35('d@example.test', '2026-08-02 10:00:00', ['opt_out' => true]);
    cand35('', '2026-08-01 10:00:00');
    cand35('', '2026-08-02 10:00:00');
    expect(app(RapprochementCandidats::class)->proposer(ws35(), true)['paires'])->toBe(0);
});

test('confirmer et refuser ne touchent que la proposition, une seule fois', function () {
    cand35('e@example.test', '2026-08-01 10:00:00');
    cand35('e@example.test', '2026-08-02 10:00:00');
    $service = app(RapprochementCandidats::class);
    $service->proposer(ws35(), true);
    $id = (int) DB::table('candidats_rapprochements')->value('id');

    expect($service->confirmer(ws35(), $id, 7))->toBeTrue();
    expect($service->refuser(ws35(), $id, 7))->toBeFalse();
    $ligne = DB::table('candidats_rapprochements')->first();
    expect($ligne->statut)->toBe('confirmee')->and($ligne->decide_par)->toBe(7);
    expect(DB::table('candidates')->count())->toBe(2);
});

test('une proposition ne se supprime pas', function () {
    cand35('f@example.test', '2026-08-01 10:00:00');
    cand35('f@example.test', '2026-08-02 10:00:00');
    app(RapprochementCandidats::class)->proposer(ws35(), true);
    expect(fn () => DB::table('candidats_rapprochements')->delete())->toThrow(QueryException::class);
});

test('la commande est à blanc par défaut et refuse --a-blanc avec --appliquer', function () {
    cand35('g@example.test', '2026-08-01 10:00:00');
    cand35('g@example.test', '2026-08-02 10:00:00');
    $this->artisan('crm:candidats-rapprocher')->assertSuccessful();
    expect(DB::table('candidats_rapprochements')->count())->toBe(0);
    $this->artisan('crm:candidats-rapprocher --a-blanc --appliquer')->assertFailed();
    $this->artisan('crm:candidats-rapprocher --appliquer')->assertSuccessful();
    expect(DB::table('candidats_rapprochements')->count())->toBe(1);
});
