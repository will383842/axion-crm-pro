<?php

namespace Tests\Feature\Envoi;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\PuisJeEcrire;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures as F;

/* Reprise de la recette V3/V4 : « Puis-je écrire à… ? » lit l'adresse générale par son index, sans tenir compte de la casse, et reste borné.
   Données fictives. */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    Carbon::setTestNow('2026-11-16 09:00:00');
    $this->ws = $this->espace(true);
    $e = F::fiche($this->ws->id, 'ZZ Retenue', ['siren' => '552100554', 'email_generic' => ' Contact@ZZ-Retenue.example.invalid ']);
    NePasDemarcher::exclureSansFin($this->ws->id, '552100554');
});
afterEach(fn () => Carbon::setTestNow());

test('adresse générale écrite avec une autre casse : l’entreprise est bien dite à ne pas démarcher', function () {
    expect((new PuisJeEcrire)->repondre($this->ws->id, 'CONTACT@zz-retenue.example.invalid', now()))->toBe(['peut' => false, 'motif' => 'ne_pas_demarcher']);
});

test('lecture de l’adresse générale trop longue : « adresse non vérifiée », jamais « oui », et le délai d’avant est rétabli', function () {
    // Une vue lente à la place de la table ; tout est annulé avec la transaction de l'essai.
    DB::statement('ALTER TABLE companies RENAME TO companies_reelle');
    DB::statement('CREATE VIEW companies AS SELECT * FROM companies_reelle WHERE pg_sleep(5) IS NOT NULL');
    DB::statement("SET LOCAL statement_timeout = '30s'");

    $depart = microtime(true);
    $reponse = (new PuisJeEcrire)->repondre($this->ws->id, 'contact@zz-retenue.example.invalid', now());

    expect($reponse)->toBe(['peut' => false, 'motif' => 'adresse_non_verifiee'])
        ->and(microtime(true) - $depart)->toBeLessThan(4.0)
        // La transaction reste utilisable, avec son délai.
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('30s');
});

test('lecture réussie : le délai d’avant est rétabli aussi', function () {
    DB::statement("SET LOCAL statement_timeout = '30s'");
    (new PuisJeEcrire)->repondre($this->ws->id, 'contact@zz-retenue.example.invalid', now());

    expect(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('30s');
});
