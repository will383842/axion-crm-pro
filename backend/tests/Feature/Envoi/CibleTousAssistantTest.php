<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Conformite\RegistreOppositionManuel;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\EntreprisesOrdinaires;

/**
 * V2-36a — la cible « tous » traverse l'assistant de création : estimation et contrôle « cible non vide ».
 * Lecture seule, adresses en `*.example.test`, aucun envoi.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
});

/** 4 fiches de l'espace : 1 opposée (adresse générique), 1 en corbeille, 2 propres. */
function ctaFiches(string $ws): void
{
    $base = ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'deleted_at' => null]; // mêmes colonnes partout : un insert groupé l'exige
    DB::table('companies')->insert([
        $base + ['siren' => '600000001', 'email_generic' => 'opposee@cta.example.test'],
        $base + ['siren' => '600000002', 'email_generic' => 'propre1@cta.example.test'],
        $base + ['siren' => '600000003', 'email_generic' => 'propre2@cta.example.test'],
        array_merge($base, ['siren' => '600000004', 'email_generic' => 'corbeille@cta.example.test', 'deleted_at' => now()]),
    ]);
    (new RegistreOppositionManuel)->inscrire($ws, 'adresse', 'opposee@cta.example.test', 'test', 'test');
}

test('estimation « tous » : fiches de l\'espace hors corbeille, oppositions déduites', function () {
    ctaFiches($this->ws->id);
    $id = $this->actingAs($this->owner)->postJson('/api/v1/envoi/brouillons', ['nom' => 'Tous'])->assertCreated()->json('id');

    $r = $this->actingAs($this->owner)->postJson("/api/v1/envoi/brouillons/{$id}/cible/estimation", ['type' => 'tous', 'reference' => 'tous'])->assertOk();

    expect($r->json('total'))->toBe(3)->and($r->json('exclus'))->toBe(1)->and($r->json('restant'))->toBe(2);
});

test('contrôle « cible non vide » : ok pour « tous » dans un espace rempli, bloquant dans un espace vide', function () {
    $cree = function (): string {
        $r = $this->actingAs($this->owner)->postJson('/api/v1/envoi/brouillons', ['nom' => 'Tous'])->assertCreated();
        $this->actingAs($this->owner)->putJson('/api/v1/envoi/brouillons/' . $r->json('id') . '/etapes/1', ['cible' => ['type' => 'tous', 'reference' => 'tous']], ['If-Match' => (string) $r->json('version')])->assertOk();

        return $r->json('id');
    };
    $etat = fn (string $id): ?string => array_column($this->actingAs($this->owner)->getJson("/api/v1/envoi/brouillons/{$id}/controles")->assertOk()->json('controles'), 'etat', 'code')['cible_non_vide'] ?? null;

    $vide = $cree();
    expect($etat($vide))->toBe('bloquant');

    ctaFiches($this->ws->id);
    // Des fiches sans aucune personne : la préparation n'inscrirait personne, le contrôle le dit (aperçu fidèle).
    expect($etat($vide))->toBe('bloquant');

    $e = (int) DB::table('companies')->insertGetId(EntreprisesOrdinaires::fiche($this->ws->id, ['workspace_id' => $this->ws->id, 'denomination' => 'Société fictive']));
    DB::table('contacts')->insert(['workspace_id' => $this->ws->id, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom', 'email' => 'prenom.nom@cta.example.test', 'email_status' => 'valid']);
    expect($etat($vide))->toBe('ok');
});
