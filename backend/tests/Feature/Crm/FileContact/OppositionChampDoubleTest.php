<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Rgpd\SiteGdprService;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15 — un effacement ou une opposition ne perd aucun numéro d'un champ qui en porte plusieurs. Données fictives. */
beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC'));
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function v415dEspace(?string $slug = null): string
{
    $reglages = json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])]);
    $id = $slug === null ? null : DB::table('workspaces')->where('slug', $slug)->value('id');
    if ($id !== null) {
        DB::table('workspaces')->where('id', $id)->update(['settings' => $reglages]);

        return (string) $id;
    }
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => $slug ?? 'v415d-' . Str::random(8), 'name' => 'Espace V4-15', 'settings' => $reglages]);

    return $id;
}

function v415dFiche(string $ws, array $contact, array $societe = []): int
{
    $cie = DB::table('companies')->insertGetId($societe + ['workspace_id' => $ws, 'denomination' => 'Fictive ' . Str::random(5), 'siren' => (string) random_int(100000000, 999999999), 'legal_form' => '5710']);

    return DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $cie, 'last_name' => 'Fictif' . Str::random(5), 'legal_basis' => 'legitimate_interest_b2b']);
}

/** @return list<string> canaux fermés pour ce numéro dans un AUTRE espace que celui de l'opposition */
function v415dAilleurs(string $numero): array
{
    return (new OppositionParCanal)->canauxOpposes(v415dEspace(), null, $numero);
}

const V415D_CHAMPS = ['01 99 00 00 72 - 70', '01 99 00 00 72 / 00 70', '01 99 00 00 72 01 99 00 00 70', '1 99 00 00 72 / 1 99 00 00 70', '01 99 00 00 72 ou 70'];

test('effacement venu du site : chaque numéro du champ est opposé partout', function (string $champ) {
    $ws = v415dEspace((string) config('crm.ingest.business_workspace', 'axion-ia'));
    v415dFiche($ws, ['phone' => $champ, 'email' => 'personne@exemple.test']);
    expect(v415dAilleurs('01 99 00 00 70'))->toBe([]); // témoin
    app(SiteGdprService::class)->erase(str_repeat('a', 64), 'personne@exemple.test', 'business');

    expect(v415dAilleurs('01 99 00 00 72'))->toBe(['appel', 'sms'])->and(v415dAilleurs('01 99 00 00 70'))->toBe(['appel', 'sms'])
        ->and(v415dAilleurs('01 99 00 00 79'))->toBe([]);
})->with(V415D_CHAMPS);

test('effacement de la console : chaque numéro du champ est opposé, celui de la fiche comme celui de la demande', function (string $champ, bool $demande) {
    v415dFiche(v415dEspace((string) config('crm.ingest.business_workspace', 'axion-ia')), ['phone' => $demande ? null : $champ, 'email' => 'personne@exemple.test']);
    app(GdprErasureService::class)->erase('personne@exemple.test', $demande ? $champ : null);

    expect(v415dAilleurs('01 99 00 00 72'))->toBe(['appel', 'sms'])->and(v415dAilleurs('01 99 00 00 70'))->toBe(['appel', 'sms']);
})->with(V415D_CHAMPS)->with([true, false]);

test('effacement : le standard d’une organisation, cité dans le même champ, n’est pas opposé pour tous', function () {
    $ws = v415dEspace((string) config('crm.ingest.business_workspace', 'axion-ia'));
    v415dFiche($ws, ['phone' => '01 99 00 00 72 - 70', 'email' => 'personne@exemple.test'], ['phone' => '01 99 00 00 72']);
    app(SiteGdprService::class)->erase(str_repeat('a', 64), 'personne@exemple.test', 'business');

    expect(v415dAilleurs('01 99 00 00 70'))->toBe(['appel', 'sms'])->and(v415dAilleurs('01 99 00 00 72'))->toBe([]);
});

test('opposition d’un journaliste : chaque numéro du champ est opposé', function (string $champ) {
    $media = DB::table('media')->insertGetId(['workspace_id' => $ws = v415dEspace(), 'name' => 'Media fictif', 'media_type' => 'presse_quotidien']);
    $id = DB::table('journalists')->insertGetId(['workspace_id' => $ws, 'media_id' => $media, 'last_name' => 'Fictif', 'phone' => $champ]);
    LienJournalisteContact::opposer($id);

    expect(v415dAilleurs('01 99 00 00 72'))->toBe(['appel', 'sms'])->and(v415dAilleurs('01 99 00 00 70'))->toBe(['appel', 'sms']);
})->with(V415D_CHAMPS);

test('liste d’opposition : un numéro n’est pas perdu parce que l’adresse y était déjà, et le rejeu n’ajoute rien', function () {
    $dedup = app(DeduplicationService::class);
    $dedup->addOptOut('personne@exemple.test', null, 'test');
    foreach ([1, 2] as $passage) {
        $dedup->addOptOut('personne@exemple.test', '01 99 00 00 72 - 70', 'test', null, ['business']);
        expect(DB::table('opt_out')->where('scope', 'business')->count())->toBe(3, "passage {$passage}");
    }
    expect(v415dAilleurs('01 99 00 00 72'))->toBe(['appel', 'sms'])->and(v415dAilleurs('01 99 00 00 70'))->toBe(['appel', 'sms']);
});

test('un téléphone fait de seules espaces, insécables comprises, n’est pas un numéro : jamais proposé', function (string $vide) {
    $ws = v415dEspace();
    $id = v415dFiche($ws, ['phone' => $vide]);
    DB::table('deals')->insert(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $id)->value('company_id'), 'primary_contact_id' => $id]);

    expect((new FileContact)->construire($ws))->toMatchArray(['fermeture' => null, 'proposables' => []])
        ->and(DB::table('contacts')->where('id', $id)->value('phone'))->toBe($vide);
})->with(["\u{00A0}", "\u{202F}\u{00A0}", "\u{200B}", "\t", ' ']);
