<?php

use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\NumeroOppose;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15 — la file de contact et les prospects collectés (V2-04) lisent les mêmes oppositions. Numéros fictifs. */
beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC'));
});
afterEach(fn () => Carbon\Carbon::setTestNow());

/** @return array{string, string} espace, fiche collectée */
function v415rFiche(string $telephone, string $page = 'a'): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'slug' => 'v415r-' . Str::random(8), 'name' => 'Espace V4-15',
        'settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])])]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => "https://annuaire.exemple.test/{$page}", 'moteur' => 'http', 'telephone' => $telephone]);

    return [$ws, $id];
}

function v415rCorriger(string $ws, string $id, string $telephone): void
{
    DB::transaction(fn () => EcritureProspect::corriger($ws, DB::table('commerciaux_collectes')->where('id', $id)->lockForUpdate()->first(['id', 'telephone']), ['telephone' => $telephone]));
}

test('corriger un numéro trop long laisse la fiche ouverte : illisible n’est pas opposé', function () {
    [$ws, $id] = v415rFiche('+3319900007112');
    expect(EcritureProspect::canauxFermes($ws, $id, '+3319900007112'))->toBe(['appel', 'sms']); // tant qu'il est illisible : au doute, fermé
    v415rCorriger($ws, $id, '+33199000071');

    expect(EcritureProspect::canauxFermes($ws, $id, '+33199000071'))->toBe([])
        ->and(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $id)->count())->toBe(0)
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->count())->toBe(0)
        ->and(OppositionParCanal::canauxOpposesParFiche($ws, [$id]))->toBe([$id => []]);
});

test('témoin : le numéro contenu dans l’ancien était opposé, la fiche reste fermée', function (string $refus) {
    [$ws, $id] = v415rFiche('+3319900007112');
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => $refus]);
    v415rCorriger($ws, $id, '+33199000072');

    expect(EcritureProspect::canauxFermes($ws, $id, '+33199000072'))->toBe(['appel', 'sms'])
        ->and((new OppositionParCanal)->canauxOpposes($ws, null, '01 99 00 00 72'))->toBe(['appel', 'sms']); // le nouveau suit la personne
})->with(['0199000071', '199000071', '01 99 00 00 70 / 00 71']);

test('une personne opposée à un numéro illisible : ce qui s’y lit entre au registre', function () {
    [$ws, $id] = v415rFiche('+3319900007112');
    EcritureProspect::opposer($ws, $id, 'appel');

    expect((new OppositionParCanal)->canauxOpposes($ws, null, '01 99 00 00 71'))->toBe(['appel', 'sms'])
        ->and((new OppositionParCanal)->canauxOpposes($ws, null, '01 99 00 00 79'))->toBe([]);
});

test('un refus mal écrit dans opt_out ferme aussi le contrôle des prospects, quelle que soit sa portée', function (string $refus, string $portee) {
    [$ws] = v415rFiche('+33199000079');
    expect(NumeroOppose::lesquels($ws, ['+33199000070', '+33199000078']))->toBe([]); // témoin
    DB::table('opt_out')->insert(['scope' => $portee, 'source' => 'test', 'phone' => $refus]);

    expect(NumeroOppose::lesquels($ws, ['+33199000070', '+33199000078']))->toBe(['+33199000070']);
})->with(['199000070', '01 99 00 00 71 / 00 70', '01 99 00 00 70 poste 12', '033 1 99 00 00 70'])->with(['business', 'vivier']);

test('un numéro seulement proposé à une personne opposée n’est jamais proposé par la file', function (string $vu, bool $opposee) {
    [$ws, $id] = v415rFiche('+33199000079');
    DB::table('commerciaux_collectes_valeurs')->insert(['workspace_id' => $ws, 'commercial_id' => $id, 'champ' => 'telephone', 'valeur' => $vu, 'origine' => 'manuelle']);
    if ($opposee) {
        (new OppositionParCanal)->enregistrer($ws, $id, 'appel', 'test');
    }
    $cie = DB::table('companies')->insertGetId(['workspace_id' => $ws, 'denomination' => 'Fictive', 'siren' => '100000001', 'legal_form' => '5710']);
    $contact = DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $cie, 'last_name' => 'Fictif', 'legal_basis' => 'legitimate_interest_b2b', 'phone' => '01 99 00 00 70']);
    $affaire = DB::table('deals')->insertGetId(['workspace_id' => $ws, 'company_id' => $cie, 'primary_contact_id' => $contact]);

    $file = (new FileContact)->construire($ws);
    expect($file['proposables'])->toBe($opposee ? [] : [$affaire])->and($file['ecartes'])->toBe($opposee ? [$affaire => ['opposition']] : []);
})->with([['+33199000070', true], ['+33199000070', false], ['+3319900007012', true]]); // illisible sans opposition : au doute, non proposé
