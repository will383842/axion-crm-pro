<?php

use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\PopulationsDemandees;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-36b — populations demandées (D6, K-quater) et FLUX de chacune ; « tout le monde » sans doublon entre flux.
 * LECTURE SEULE, aucun envoi. Données fictives (*.example.test).
 */
uses(TestCase::class, RefreshDatabase::class);

/** Une fiche (entreprise) de l'espace, avec un contact joignable à l'adresse donnée. Rend l'identifiant du contact. */
function flxFiche(string $ws, string $email): int
{
    static $n = 0;
    $n++;
    $co = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '77777777' . $n % 10, 'denomination' => 'Société fictive ' . $n]);

    return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $n, 'email' => $email]);
}

/** Lot « prospection » bâti à la main, comme la cible « tous » : UN nominatif par entreprise (le premier contact de chaque fiche), pas un par contact. */
function flxLotParEntreprise(string $ws): LotDestinataires
{
    $premiers = DB::table('contacts')->where('workspace_id', $ws)->orderBy('id')->get(['id', 'company_id', 'email'])->unique('company_id');
    $dests = [];
    foreach ($premiers as $c) {
        $dests[] = new Destinataire('entreprises', (int) $c->id, (int) $c->company_id, null, ListeSuppression::empreinte((string) $c->email));
    }

    return new LotDestinataires($dests, ['membres' => count($dests), 'retenus' => count($dests), 'doublon' => 0], null);
}

test('V2-36b chaque population a SON flux ; inconnue = refus', function () {
    expect(PopulationsDemandees::flux('tous_les_contacts'))->toBe(['prospection'])
        ->and(PopulationsDemandees::flux('segment'))->toBe(['prospection'])
        ->and(PopulationsDemandees::flux('tous_les_apporteurs'))->toBe(['reseau'])
        ->and(PopulationsDemandees::flux('tout_le_monde'))->toBe(['prospection', 'reseau']);
    expect(fn () => PopulationsDemandees::flux('prospects_apporteurs'))->toThrow(SelectionRefusee::class);
});

test('V2-36b « tout le monde » : une adresse d\'apporteur ne reçoit que la lettre réseau, comptée en doublon côté prospection', function () {
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Flx', 'slug' => 'flx-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $contactSeul = flxFiche($ws, 'seul@flx.example.test');
    flxFiche($ws, 'apporteur@flx.example.test');

    $net = PopulationsDemandees::sansDoublonInterFlux(flxLotParEntreprise($ws), [ListeSuppression::empreinte('Apporteur@flx.example.test')]);

    expect(array_map(static fn (Destinataire $d): int => $d->contactId, $net->destinataires))->toBe([$contactSeul])
        ->and($net->compteurs['doublon'])->toBe(1)->and($net->compteurs['retenus'])->toBe(1);
});
