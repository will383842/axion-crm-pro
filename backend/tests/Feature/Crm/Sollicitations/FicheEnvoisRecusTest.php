<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Envoi\Information\MessageInformation;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\SollicitationsFixtures as S;
use Tests\TestCase;

/* Fiche entreprise : la carte « Envois reçus » est servie par le serveur. Données fictives, aucun envoi. */
uses(TestCase::class, RefreshDatabase::class);

function ferLire(object $test, array $m, int $entreprise, string $role = 'owner'): array
{
    $test->actingAs(S::utilisateur($m, $role));

    return $test->getJson("/api/v1/companies/{$entreprise}")->assertOk()->json();
}

test('la fiche rend les envois, le plus récent d\'abord, avec campagne, message, état et réponse', function () {
    $m = S::monde();
    $fiche = S::fiche($m);
    $seq = S::sequence($m, 'Campagne ZZ');
    $inscription = S::servie($m, $seq, $fiche, '2026-11-01 10:00:00+00', 'reponse');
    S::parti($m, $seq, $fiche, $inscription, '2026-11-05 10:00:00+00', 2);

    expect(ferLire($this, $m, $fiche[0])['envois'])->toBe([
        ['campagne' => 'Campagne ZZ', 'message' => 'Relance 1', 'statut' => 'Parti', 'le' => '2026-11-05T10:00:00+00:00', 'reponse' => 'reçue', 'personne' => 'Alex ZZDurand'],
        ['campagne' => 'Campagne ZZ', 'message' => 'Premier message', 'statut' => 'Parti', 'le' => '2026-11-01T10:00:00+00:00', 'reponse' => null, 'personne' => 'Alex ZZDurand'],
    ]);
});

test('opposition, adresse rejetée et départ au sort incertain sont dits', function () {
    $m = S::monde();
    $fiche = S::fiche($m);
    $seq = S::sequence($m, 'Campagne ZZ');
    S::servie($m, $seq, $fiche, '2026-11-03 10:00:00+00', 'opposition');
    S::servie($m, $seq, S::fiche($m, $fiche[0], 'Sam', 'ZZMartin'), '2026-11-02 10:00:00+00', 'rebond_dur');
    S::inscription($m, $seq, S::fiche($m, $fiche[0], 'Lou', 'ZZPetit'), 'issue_incertaine', '2026-11-01 10:00:00+00');

    $envois = ferLire($this, $m, $fiche[0])['envois'];

    expect(array_column($envois, 'statut'))->toBe(['Parti', 'Adresse rejetée', 'Peut-être parti'])
        ->and(array_column($envois, 'reponse'))->toBe(['opposition à vos envois', null, null]);
});

test('vingt envois au plus ; jamais contactée = liste vide ; le message d\'information ne compte pas', function () {
    $m = S::monde();
    $fiche = S::fiche($m);
    $seq = S::sequence($m, 'Campagne ZZ');
    $inscription = S::inscription($m, $seq, $fiche);
    for ($i = 1; $i <= 22; $i++) {
        S::parti($m, $seq, $fiche, $inscription, sprintf('2026-10-%02d 10:00:00+00', $i), $i);
    }
    $autre = S::fiche($m);
    S::servie($m, S::sequence($m, null, MessageInformation::sequence($m['ws'])), $autre, '2026-11-02 10:00:00+00');

    $envois = ferLire($this, $m, $fiche[0])['envois'];

    expect($envois)->toHaveCount(20)->and($envois[0]['le'])->toBe('2026-10-22T10:00:00+00:00')
        ->and(ferLire($this, $m, $autre[0])['envois'])->toBe([]);
});

test('compte en lecture seule : le nom de la personne se lit comme dans la liste des contacts de la même fiche, sans aucune coordonnée', function () {
    $m = S::monde();
    $fiche = S::fiche($m);
    S::servie($m, S::sequence($m, 'Campagne ZZ'), $fiche, '2026-11-01 10:00:00+00');

    DB::table('contacts')->where('id', $fiche[1])->update(['email' => 'alex.zzdurand@example.test']);
    $lue = ferLire($this, $m, $fiche[0], 'viewer');

    expect($lue['envois'][0]['personne'])->toBe($lue['contacts'][0]['first_name'] . ' ' . $lue['contacts'][0]['last_name'])->toBe('Alex ZZDurand')
        ->and(json_encode($lue))->not->toContain('alex.zzdurand@example.test');
});

test('fiches fusionnées : la fiche gardée montre les envois faits sous la fiche absorbée', function () {
    $m = S::monde();
    WorkspaceContext::set($m['ws']);
    $gardee = F::sansSiren($m['ws'], 'ZZ Jumelle');
    $absorbee = S::fiche($m, F::sansSiren($m['ws'], 'ZZ Jumelle'));
    S::servie($m, S::sequence($m, 'Campagne ZZ'), $absorbee, '2026-11-01 10:00:00+00');
    app(FusionFiches::class)->fusionner($m['ws'], $gardee, $absorbee[0], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);

    expect(ferLire($this, $m, $gardee)['envois'])->toHaveCount(1);
});

test('lecture en panne : la fiche le dit, jamais « aucun envoi »', function () {
    $m = S::monde();
    $fiche = S::fiche($m);
    DB::statement('ALTER TABLE envoi_registre_envois RENAME TO zz_registre_en_panne');

    $lue = ferLire($this, $m, $fiche[0]);

    expect($lue['envois'])->toBeNull()->and($lue['envois_illisibles'])->toBeTrue()->and($lue['id'])->toBe($fiche[0]);
});

test('deux espaces, la même entreprise : la fiche ne montre que les envois de son espace', function () {
    $la = S::monde();
    $ici = S::monde();
    [$ficheLa, $ficheIci] = [S::fiche($la), S::fiche($ici)];
    DB::table('companies')->whereIn('id', [$ficheLa[0], $ficheIci[0]])->update(['siren' => '900000001', 'denomination' => 'ZZ Même entreprise']);
    S::servie($la, S::sequence($la, 'Campagne ailleurs ZZ'), $ficheLa, '2026-11-01 10:00:00+00');

    expect(ferLire($this, $ici, $ficheIci[0])['envois'])->toBe([]);
    $this->getJson("/api/v1/companies/{$ficheLa[0]}")->assertNotFound();
});
