<?php

namespace Tests\Feature\Envoi;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\LecteurOppositions;
use App\Envoi\Conformite\PuisJeEcrire;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Sante\VueSante;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures as F;

/* Recette V3/V4, D12 : origine d'une opposition, « Puis-je écrire à… ? » et politique DMARC dites justes. Données fictives. */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    Carbon::setTestNow('2026-11-16 09:00:00');
    $this->ws = $this->espace(true);
});
afterEach(fn () => Carbon::setTestNow());

test('registre : ajoutée à la main, importée ou posée par l’application, sans réécrire les lignes', function () {
    $ws = $this->ws->id;
    $registre = app(RegistreOppositionManuel::class);
    $registre->inscrire($ws, 'domaine', 'zz-main.example.invalid', 'Courrier reçu', (string) Str::uuid());
    $registre->inscrire($ws, 'domaine', 'zz-auto.example.invalid', 'Posée par un traitement', 'systeme');
    $import = (string) Str::uuid();
    DB::table('envoi_oppositions_imports')->insert(['id' => $import, 'workspace_id' => $ws, 'auteur' => 'x', 'empreinte_fichier' => str_repeat('a', 64), 'jeton_simulation' => (string) Str::uuid()]);
    $registre->inscrireLot($ws, $import, [['portee' => 'domaine', 'valeur' => 'zz-import.example.invalid']], 'import ' . $import, 'x');

    $lues = (new LecteurOppositions)->page($ws, null, 1, 50, true)['data'];
    $par = array_column($lues, 'source', 'adresse_masquee');
    ksort($par);

    expect($par)->toBe(['zz-auto.example.invalid' => 'automatique', 'zz-import.example.invalid' => 'import', 'zz-main.example.invalid' => 'manuel'])
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->distinct()->pluck('source')->all())->toBe(['manuel']);
});

test('« Puis-je écrire à… ? » dit qu’une entreprise est à ne pas démarcher, par sa fiche contact ou son adresse générale', function () {
    $ws = $this->ws->id;
    $e = F::fiche($ws, 'ZZ Retenue', ['siren' => '552100554', 'email_generic' => 'contact@zz-retenue.example.invalid']);
    F::contact($ws, $e, 'P', 'Dupont', ['email' => 'p.dupont@zz-retenue.example.invalid']);
    NePasDemarcher::exclureSansFin($ws, '552100554');

    foreach (['p.dupont@zz-retenue.example.invalid', 'contact@zz-retenue.example.invalid'] as $adresse) {
        expect((new PuisJeEcrire)->repondre($ws, $adresse, now()))->toBe(['peut' => false, 'motif' => 'ne_pas_demarcher']);
    }
    // Un autre espace n'apprend rien.
    expect((new PuisJeEcrire)->repondre($this->espace(true)->id, 'contact@zz-retenue.example.invalid', now())['motif'])->toBe('adresse_non_verifiee');
});

test('santé : la politique DMARC publiée est celle de la page Domaines', function () {
    $ws = $this->ws->id;
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'zz-envoi.example.invalid', 'achete_le' => '2026-01-01']);
    DB::table('envoi_domaines_parametres_dns')->insert(['workspace_id' => $ws, 'domaine' => 'zz-envoi.example.invalid', 'role' => 'dmarc',
        'valeur_lue' => 'v=DMARC1; p=reject', 'points' => json_encode(['dmarc_unique' => 'ok']), 'controle_le' => now()]);

    expect(array_column(app(VueSante::class)->pour($ws, now()->toDateTimeImmutable())['domaines'], 'dmarc'))->toBe(['reject']);
});
