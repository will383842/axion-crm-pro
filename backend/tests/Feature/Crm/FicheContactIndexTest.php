<?php

/**
 * CRM v2 lot 3, fiche F1 — quatre index de la fiche contact (ajout seul, performance).
 * Test du contenu exact de chaque index (colonnes, ordre DESC, prédicat), du rejeu de la migration
 * et du nettoyage d'un index resté INVALIDE. Pas d'EXPLAIN (instable sur petite base).
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function ficheIndexDefinitionAttendue(): array
{
    return [
        'idx_envoi_inscriptions_contact_hist' => ['envoi_inscriptions', '(workspace_id, contact_id, inscrite_le DESC)', null],
        'idx_envoi_inscriptions_personne_hist' => ['envoi_inscriptions', '(workspace_id, personne_id)', 'personne_id IS NOT NULL'],
        'idx_envoi_rep_class_contact' => ['envoi_reponses_classements', '(workspace_id, contact_id)', 'contact_id IS NOT NULL'],
        'idx_activities_person_chrono' => ['activities', '(workspace_id, person_key, occurred_at DESC, id DESC)', 'person_key IS NOT NULL'],
    ];
}

function ficheIndexRejouerMigration(): void
{
    $chemin = glob(database_path('migrations/2026_12_22_000300_fiche_contact_index.php'))[0] ?? null;
    expect($chemin)->not->toBeNull();
    (require $chemin)->up();
}

it('pose les quatre index de la fiche avec la définition attendue', function () {
    foreach (ficheIndexDefinitionAttendue() as $nom => [$table, $colonnes, $predicat]) {
        $def = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = ?", [$nom]);
        expect($def)->not->toBeNull("index {$nom} absent");
        expect($def->indexdef)->toContain("ON public.{$table} USING btree {$colonnes}");
        if ($predicat === null) {
            expect($def->indexdef)->not->toContain(' WHERE ');
        } else {
            expect($def->indexdef)->toContain("WHERE ({$predicat})");
        }
    }
});

it('rejoue la migration sans erreur ni doublon', function () {
    ficheIndexRejouerMigration();
    ficheIndexRejouerMigration();
    $n = DB::selectOne("SELECT count(*) AS n FROM pg_indexes WHERE schemaname = 'public' AND indexname = ANY (?)", ['{' . implode(',', array_keys(ficheIndexDefinitionAttendue())) . '}']);
    expect((int) $n->n)->toBe(4);
});

it('nettoie un index resté invalide puis le recrée', function () {
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'public.idx_activities_person_chrono'::regclass");
    ficheIndexRejouerMigration();
    $v = DB::selectOne("SELECT indisvalid FROM pg_index WHERE indexrelid = 'public.idx_activities_person_chrono'::regclass");
    expect((bool) $v->indisvalid)->toBeTrue();
});

it('a un retour réel qui retire seulement ses quatre index', function () {
    $chemin = database_path('migrations/2026_12_22_000300_fiche_contact_index.php');
    (require $chemin)->down();
    $n = DB::selectOne("SELECT count(*) AS n FROM pg_indexes WHERE schemaname = 'public' AND indexname = ANY (?)", ['{' . implode(',', array_keys(ficheIndexDefinitionAttendue())) . '}']);
    expect((int) $n->n)->toBe(0);
    (require $chemin)->up();
});
