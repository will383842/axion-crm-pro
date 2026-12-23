<?php

use App\Crm\Collecte\IngestionCommerciauxCollectes;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\CanauxContact;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Envoi\Conformite\LecteurOppositions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V4-15 — aucun numéro opposé n'échappe à cause de son ÉCRITURE : chaque écriture × chaque lieu. Numéros fictifs.
 */
beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC')); // mardi 11:00 à Paris
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function v415eEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'v415e-' . Str::random(8), 'name' => 'Espace V4-15',
        'settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])])]);

    return $id;
}

function v415eFiche(string $ws, array $contact, array $societe = []): int
{
    $cie = DB::table('companies')->insertGetId($societe + ['workspace_id' => $ws, 'denomination' => 'Fictive ' . Str::random(5), 'siren' => (string) random_int(100000000, 999999999), 'legal_form' => '5710']);

    return DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $cie, 'last_name' => 'Fictif' . Str::random(5), 'legal_basis' => 'legitimate_interest_b2b']);
}

/** Pose l'écriture au lieu voulu ; rend l'affaire, dont le contact a sinon un numéro neutre. */
function v415ePoser(string $ws, string $champ, string $lieu): int
{
    if ($lieu === 'autre fiche') {
        v415eFiche($ws, ['phone' => $champ, 'person_key' => 'p-ecritures']);
    }
    $id = v415eFiche($ws, ['phone' => $lieu === 'contact' ? $champ : '+33199000079', 'person_key' => 'p-ecritures'], match ($lieu) {
        'entreprise' => ['phone' => $champ],
        'signals.phones' => ['signals' => json_encode(['phones' => [$champ]])],
        'contact_channels' => ['signals' => json_encode(['contact_channels' => ['phones' => [$champ]]])],
        default => [],
    });

    return DB::table('deals')->insertGetId(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $id)->value('company_id'), 'primary_contact_id' => $id]);
}

function v415eConstruire(string $ws): array
{
    return (new FileContact)->construire($ws);
}

const V415E_SEPARES = ['01 99 00 00 72, 01 99 00 00 70', '+33 1 99 00 00 72, +33 1 99 00 00 70', '+33 1 99 00 00 72 / 01 99 00 00 70',
    '+32 2 000 00 71 / 01 99 00 00 70', '+262 692 00 00 71, +33 6 92 00 00 70', '+32 2 000 00 71 / +32 2 000 00 70'];

/** @return array<string, array{string, string, bool}> écriture => [champ, numéro opposé, un seul numéro lisible en entier] */
function v415eEcritures(): array
{
    $m = '+33199000070'; // métropole
    $r = '+262692000070'; // La Réunion
    $b = '+3220000070'; // Belgique
    $lisibles = [
        $m => ['0199000070', '01 99 00 00 70', '01.99.00.00.70', '01-99-00-00-70', '01/99/00/00/70', "01\u{00A0}99\u{00A0}00\u{00A0}00\u{00A0}70", "01\u{202F}99\u{202F}00\u{202F}00\u{202F}70", '(01) 99 00 00 70',
            '+33199000070', '+33 1 99 00 00 70', '+33 (0)1 99 00 00 70', '+33 01 99 00 00 70', '+33.1.99.00.00.70', '+33-1-99-00-00-70',
            '0033199000070', '0033 1 99 00 00 70', '0033 (0)1 99 00 00 70', '0033 01 99 00 00 70', '00 33 1 99 00 00 70'],
        $r => ['0692000070', '06 92 00 00 70', '+262692000070', '+262 692 00 00 70', '+262 0692 00 00 70', '+262 (0)692 00 00 70', '00262 692 00 00 70', '00262 0692 00 00 70', '+33 6 92 00 00 70'],
        '+590690000070' => ['0690 00 00 70', '+590 690 00 00 70', '+590 0690 00 00 70', '00590 0690000070'],
        '+594694000070' => ['0694 00 00 70', '+594 694 00 00 70', '+594 0694 00 00 70'],
        '+596696000070' => ['0696 00 00 70', '+596 696 00 00 70', '+596 0696 00 00 70'],
        '+508508410070' => ['0508 41 00 70', '+508 508 41 00 70', '+508 0508 41 00 70', '+508 41 00 70', '+508 0 41 00 70'],
        '+687250070' => ['+687 25 00 70', '00687 250070', '+687 0 25 00 70'],
        '+68940000070' => ['+689 40 00 00 70', '00689 40000070', '+689 0 40 00 00 70'],
        $b => ['+32 2 000 00 70', '0032 2 000 00 70', '+32 (0)2 000 00 70', '+32 02 000 00 70', '+32 2/000 00 70'],
        '+376800070' => ['+376 800 070', '00376 800070'],
    ];
    // Deux numéros, un poste ou un indicatif sans « + » : le champ ne se lit pas en entier.
    $illisibles = [
        $m => ['33199000070', '33 1 99 00 00 70', '33 01 99 00 00 70', '(+33) 1 99 00 00 70', '+33 1 99 00 00 70 12', '+33 1 99 00 00 70 1', '01 99 00 00 70 12', '0033 1 99 00 00 70 poste 12', '01 99 00 00 70 p.12',
            '01 99 00 00 70 #12', '+33 1 99 00 00 70 / 72', '+33 1 99 00 00 72 / 70', '0033 1 99 00 00 70 / 72', '01 99 00 00 72/70', '01 99 00 00 72 ou 70', '01 99 00 00 71 / 72 / 70',
            '01 99 00 00 72 - 70', '01 99 00 00 72, 01 99 00 00 70', '+33 1 99 00 00 72, +33 1 99 00 00 70', '+33 1 99 00 00 72 / 01 99 00 00 70', '+33 1 99 00 00 72 - 01 99 00 00 70',
            '+33199000072 0199000070', '01 99 00 00 72 01 99 00 00 70', '01 99 00 00 7 / 01 99 00 00 70', '01 99 00 00 72 – 01 99 00 00 70', 'Tél. 01 99 00 00 70 (matin)',
            '01/99/00/00/72 ; 01/99/00/00/70', '+32 2 000 00 71 / 01 99 00 00 70'],
        $r => ['262692000070', '262 0692 00 00 70', '+262 692 00 00 70 12', '+262 0692 00 00 70 / 71', '+262 692 00 00 71 / 70', '0692 00 00 71 - 0692 00 00 70', '+262 692 00 00 71, +33 6 92 00 00 70'],
        '+590690000070' => ['+590 690 00 00 70 12', '+590 0690 00 00 71 / 70'],
        '+594694000070' => ['+594 694 00 00 71 / 70'], '+596696000070' => ['+596 0696 00 00 70 12'],
        '+508508410070' => ['+508 41 00 70 12', '+508 41 00 71 / 70'], '+687250070' => ['+687 25 00 70 12', '+687 25 00 71 / 70'], '+68940000070' => ['+689 40 00 00 70 12', '+689 40 00 00 71 / 70'],
        $b => ['+32 2 000 00 71 / 70', '+32 2 000 00 71 / +32 2 000 00 70', '+32 2 000 00 71 +32 2 000 00 70', '0032 2 000 00 71 0032 2 000 00 70', '+32 2 000 00 70 12', '32 2 000 00 70'],
        '+376800070' => ['+376 800 070 / 071', '+376 800 070 / 800 071', '+376 800 071 - 070'],
    ];
    $cas = [];
    foreach ([[$lisibles, true], [$illisibles, false]] as [$jeu, $lisible]) {
        foreach ($jeu as $numero => $champs) {
            foreach ($champs as $champ) {
                $cas[$champ] = [$champ, (string) $numero, $lisible];
            }
        }
    }

    return $cas;
}

test('le tableau garde au moins 60 écritures', fn () => expect(count(v415eEcritures()))->toBeGreaterThanOrEqual(100));

test('personne opposée : jamais proposée, quelle que soit l’écriture et le lieu', function (string $champ, string $oppose, bool $lisible, string $lieu) {
    $ws = v415eEspace();
    $affaire = v415ePoser($ws, $champ, $lieu);
    // Témoin : lisible, elle est proposée tant que rien ne s'y oppose. Illisible au premier abord : au doute, jamais.
    $avant = v415eConstruire($ws);
    expect($avant['fermeture'])->toBeNull();
    if ($lisible) {
        expect($avant['proposables'])->toBe([$affaire]);
    } else { // deux numéros complets bien séparés : chacun est jugé, l'affaire reste proposable
        expect($avant['proposables'])->toBe(in_array($champ, V415E_SEPARES, true) ? [$affaire] : []);
    }

    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => $oppose]);
    expect(v415eConstruire($ws))->toMatchArray(['fermeture' => null, 'proposables' => [], 'ecartes' => [$affaire => ['opposition']]]);
})->with(v415eEcritures())->with(['contact', 'autre fiche', 'entreprise', 'signals.phones', 'contact_channels']);

test('l’opposition inscrite au registre de l’espace, en empreinte, est retrouvée', function (string $champ, string $oppose, bool $lisible, string $lieu) {
    $ws = v415eEspace();
    $affaire = v415ePoser($ws, $champ, $lieu);
    (new OppositionParCanal)->inscrireTelephone($ws, $oppose, 'test', 'test');

    expect(v415eConstruire($ws)['ecartes'])->toBe([$affaire => ['opposition']])
        ->and((new OppositionParCanal)->canauxOpposes($ws, null, $champ))->toBe(['appel', 'sms']);
})->with(array_filter(v415eEcritures(), fn (array $c): bool => $c[2]))->with(['contact', 'entreprise']);

test('fiche mise à l’écart : la personne est reconnue par son numéro, quelle que soit l’écriture', function (string $champ, string $oppose) {
    $ws = v415eEspace();
    v415eFiche($ws, ['phone' => $champ, 'metadata' => '{"motif":"demande_effacement"}', 'deleted_at' => now()]);
    $id = v415eFiche($ws, ['phone' => $oppose]);
    $affaire = DB::table('deals')->insertGetId(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $id)->value('company_id'), 'primary_contact_id' => $id]);

    expect(v415eConstruire($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with(v415eEcritures());

test('l’opposition elle-même peut être mal écrite dans opt_out', function (string $champ, string $numero) {
    $ws = v415eEspace();
    $affaire = v415ePoser($ws, $numero, 'contact');
    expect(v415eConstruire($ws)['proposables'])->toBe([$affaire]) // témoin
        ->and((new OppositionParCanal)->canauxOpposes($ws, null, $numero))->toBe([]);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => $champ]);

    expect(v415eConstruire($ws)['ecartes'])->toBe([$affaire => ['opposition']])
        ->and((new OppositionParCanal)->canauxOpposes($ws, null, $numero))->toBe(['appel', 'sms']);
})->with(v415eEcritures());

test('empreinte inscrite avec la lecture d’avant : toujours retrouvée', function (string $inscrite, string $champ, string $registre) {
    $ws = v415eEspace();
    $affaire = v415ePoser($ws, $champ, 'contact');
    expect((new OppositionParCanal)->canauxOpposes($ws, null, $champ))->toBe([]); // témoin
    match ($registre) {
        'espace' => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'telephone', 'empreinte' => EmpreinteTelephone::de($inscrite), 'valeur_chiffree' => 'chiffre-fictif', 'motif' => 'test', 'source' => 'manuel', 'auteur' => 'test']),
        'commerciaux' => DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $ws, 'nature' => 'telephone', 'empreinte' => hash('sha256', $inscrite)]),
        default => DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone_hash' => EmpreinteTelephone::de($inscrite)]),
    };

    expect(v415eConstruire($ws)['ecartes'])->toBe([$affaire => ['opposition']])
        ->and((new OppositionParCanal)->canauxOpposes($ws, null, $champ))->toBe(['appel', 'sms']);
})->with([['+2620692000070', '0692 00 00 70'], ['+2620692000070', '+262 0692 00 00 70'], ['+262692000070', '+262 0692 00 00 70'], ['+5900690000070', '+590690000070'], ['+3220000070', '+32 (0)2 000 00 70'],
    ['+32020000070', '+32 2 000 00 70'], ['+6870250070', '+687 25 00 70'], ['+508410070', '0508 41 00 70'], ['+508508410070', '+508 41 00 70'], ['+33199000070', '01 99 00 00 70']])
    ->with(['espace', 'commerciaux', 'opt_out']);

test('commercial opposé dont le numéro a été gardé par la lecture d’avant : l’opposition suit la personne', function (string $garde, string $champ, bool $lisible) {
    $ws = v415eEspace();
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => "https://annuaire.exemple.test/{$id}", 'moteur' => 'http', 'telephone' => $garde]);
    $affaire = v415ePoser($ws, $champ, 'contact');
    expect(v415eConstruire($ws)['proposables'])->toBe($lisible ? [$affaire] : []); // témoin ; numéro gardé illisible : au doute, non
    (new OppositionParCanal)->enregistrer($ws, $id, 'appel', 'test');

    expect(v415eConstruire($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([['+2620692000070', '0692 00 00 70', true], ['+3319900007112', '01 99 00 00 71', false]]);

test('mise à l’écart d’une personne au champ double : chaque numéro entre au registre', function () {
    $ws = v415eEspace();
    v415eFiche($ws, ['phone' => '+33 1 99 00 00 71 / 72', 'person_key' => 'p-double']);
    expect(app(CanauxContact::class)->ecarter($ws, 'p-double', 'telephone', 'test'))->toBeTrue();

    foreach (['01 99 00 00 71', '01 99 00 00 72'] as $numero) {
        expect((new OppositionParCanal)->canauxOpposes($ws, null, $numero))->toBe(['appel', 'sms']);
    }
    expect((new OppositionParCanal)->canauxOpposes($ws, null, '01 99 00 00 73'))->toBe([]);
});

test('collecte : un numéro opposé sous sa forme d’avant n’est pas recollecté', function (string $inscrite, string $recu) {
    $ws = v415eEspace();
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $ws, 'nature' => 'telephone', 'empreinte' => hash('sha256', $inscrite)]);
    $bilan = (new IngestionCommerciauxCollectes)->recevoir($ws, $site, [['url' => 'https://exemple.test/a', 'telephone' => $recu, 'moteur' => 'http']]);

    expect($bilan['opposes'])->toBe(1)->and(DB::table('commerciaux_collectes')->where('workspace_id', $ws)->count())->toBe(0);
})->with([['+2620692000070', '0692 00 00 70'], ['+262692000070', '+262 0692 00 00 70'], ['+33199000070', '01 99 00 00 70']]);

test('écran des oppositions : une empreinte inscrite avec la lecture d’avant se retrouve encore', function (string $inscrite, string $recherche) {
    $ws = v415eEspace();
    DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'telephone', 'empreinte' => EmpreinteTelephone::de($inscrite), 'valeur_chiffree' => Crypt::encryptString($inscrite), 'motif' => 'test', 'source' => 'manuel', 'auteur' => 'test']);

    expect((new LecteurOppositions)->page($ws, $recherche, 1, 10, true)['total'])->toBe(1)
        ->and((new LecteurOppositions)->page($ws, '01 99 00 00 79', 1, 10, true)['total'])->toBe(0);
})->with([['+3319900007172', '+33 1 99 00 00 71 / 72'], ['+2620692000070', '+262 0692 00 00 70'], ['+33199000070', '01 99 00 00 70']]);
