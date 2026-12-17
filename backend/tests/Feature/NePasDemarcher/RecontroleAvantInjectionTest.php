<?php

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Depot\DepotSocleDb;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-39 — la liste est relue juste avant l'injection d'un message déjà sélectionné, au même endroit que le recontrôle
 * d'opposition (`DepotSocle::adresseOpposee`, sous le verrou de la passerelle). Erreur de lecture => bloqué.
 * Données fictives (*.example.test).
 */
uses(TestCase::class, RefreshDatabase::class);

function npdInscrire(string $ws, string $siren, string $adresse): void
{
    $societe = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => $siren, 'denomination' => 'Société fictive']);
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $societe, 'entreprise_id' => $societe,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'prochaine_echeance' => now(), 'version_figee' => '{}']);
}

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Npd', 'slug' => 'npd-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
});

test('V2-39 une entreprise ajoutée à la liste APRÈS la sélection est refusée avant l\'injection', function () {
    npdInscrire($this->ws, '111111118', 'personne@npd1.example.test');
    npdInscrire($this->ws, '222222226', 'autre@npd2.example.test');
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);

    $depot = new DepotSocleDb;

    expect($depot->adresseOpposee($this->ws, 'personne@npd1.example.test'))->toBeTrue()
        ->and($depot->adresseOpposee($this->ws, 'autre@npd2.example.test'))->toBeFalse();
});

test('V2-39 une exclusion levée (fin passée) ne bloque plus l\'injection', function () {
    npdInscrire($this->ws, '111111118', 'personne@npd1.example.test');
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => gmdate('Y-m-d', time() - 86400)]]);

    expect((new DepotSocleDb)->adresseOpposee($this->ws, 'personne@npd1.example.test'))->toBeFalse();
});

test('V2-39 la liste reçue dans un autre espace bloque aussi l\'injection de cet espace', function () {
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'name' => 'Autre', 'slug' => 'autre-' . substr($autre, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    npdInscrire($autre, '111111118', 'personne@npd1.example.test');
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);

    expect((new DepotSocleDb)->adresseOpposee($autre, 'personne@npd1.example.test'))->toBeTrue();
});

test('V2-39 erreur de lecture de la liste : bloqué par défaut', function () {
    npdInscrire($this->ws, '222222226', 'autre@npd2.example.test');
    DB::statement('ALTER TABLE entreprises_ne_pas_demarcher RENAME TO entreprises_ne_pas_demarcher_cassee');

    expect((new DepotSocleDb)->adresseOpposee($this->ws, 'autre@npd2.example.test'))->toBeTrue();
});
