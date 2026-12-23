<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Contacts\GestesContact;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Fiche\CanauxContact;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15 — une personne qui refuse d'être appelée le reste quand son numéro est corrigé, remplacé ou recopié. Données fictives. */
beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.person_key.secret' => 'secret-de-test']);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC')); // mardi 11:00 à Paris
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'slug' => 'v415s-' . Str::random(8), 'name' => 'Espace V4-15',
        'settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])])]);
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function v415sFiche(?string $telephone, array $contact = []): int
{
    $cie = $contact['company_id'] ?? DB::table('companies')->insertGetId(['workspace_id' => test()->ws, 'denomination' => 'Fictive ' . Str::random(5), 'siren' => (string) random_int(100000000, 999999999), 'legal_form' => '5710']);

    return DB::table('contacts')->insertGetId($contact + ['workspace_id' => test()->ws, 'company_id' => $cie, 'last_name' => 'Fictif' . Str::random(5), 'phone' => $telephone,
        'person_key' => 'p-suit', 'legal_basis' => 'legitimate_interest_b2b']);
}

function v415sAffaire(int $contact): int
{
    return DB::table('deals')->insertGetId(['workspace_id' => test()->ws, 'company_id' => DB::table('contacts')->where('id', $contact)->value('company_id'), 'primary_contact_id' => $contact]);
}

function v415sEcarter(string $cle = 'p-suit'): bool
{
    return app(CanauxContact::class)->ecarter(test()->ws, $cle, 'telephone', 'test');
}

function v415sModifier(int $contact, array $champs): void
{
    expect(WorkspaceContext::run(test()->ws, fn (): array => (new GestesContact)->modifier(test()->ws, $contact, $champs))['etat'])->toBe('ok');
}

/** @return array<string, array{string, array<int, string>}> état et motifs par canal */
function v415sEtats(string $cle = 'p-suit'): array
{
    return array_map(fn (array $c): array => [$c['etat'], $c['motifs']], array_column(app(CanauxContact::class)->lire(test()->ws, $cle)['canaux'], null, 'canal'));
}

const V415S_NUMEROS = ['3949', '06 12 34 56 7', '6 12 34 56 7', '+33 6 12 34 56 7', '01 99 00 00 70'];

test('écarter, corriger le numéro : la personne reste opposée, le nouveau numéro entre au registre', function (string $avant, bool $corbeille) {
    $id = v415sFiche($avant);
    $affaire = v415sAffaire($id);
    if ($corbeille) { // la fiche corrigée n'est pas celle qui portait le numéro
        DB::table('contacts')->where('id', $id)->update(['deleted_at' => now()]);
        $affaire = v415sAffaire($id = v415sFiche(null));
    }
    expect(v415sEcarter())->toBeTrue();
    v415sModifier($id, ['phone' => '01 99 00 00 71']);

    expect((new FileContact)->construire($this->ws))->toBe(['fermeture' => null, 'proposables' => [], 'ecartes' => [$affaire => ['opposition']]])
        ->and((new OppositionParCanal)->canauxOpposes($this->ws, null, '01 99 00 00 71'))->toBe(['appel', 'sms'])
        ->and(v415sEtats()['appel'])->toBe(['oppose', ['registre']])->and(v415sEtats()['sms'][0])->toBe('oppose')
        ->and(v415sEcarter())->toBeFalse(); // rien de neuf à inscrire
})->with(V415S_NUMEROS)->with(['même fiche' => false, 'autre fiche à la corbeille' => true]);

test('témoin : sans opposition, le numéro corrigé rend la personne proposable et rien n’entre au registre', function (string $avant) {
    $affaire = v415sAffaire($id = v415sFiche($avant));
    v415sModifier($id, ['phone' => '01 99 00 00 71']);

    expect((new FileContact)->construire($this->ws)['proposables'])->toBe([$affaire])
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
})->with(V415S_NUMEROS);

test('le numéro change sans passer par la fiche (import) : la marque suffit', function () {
    $affaire = v415sAffaire($id = v415sFiche('06 12 34 56 7'));
    v415sEcarter();
    DB::table('contacts')->where('id', $id)->update(['phone' => '01 99 00 00 71']);

    expect((new FileContact)->construire($this->ws)['ecartes'])->toBe([$affaire => ['opposition']])
        ->and(v415sEcarter())->toBeTrue(); // refait : le nouveau numéro entre au registre
});

test('fiche ajoutée après l’opposition, puis adresse changée : elle quitte la personne, pas l’opposition', function () {
    v415sFiche('3949');
    v415sEcarter();
    $affaire = v415sAffaire($id = v415sFiche('01 99 00 00 72', ['email' => 'avant@exemple.test']));
    v415sModifier($id, ['email' => 'apres@exemple.test']);

    expect(DB::table('contacts')->where('id', $id)->value('person_key'))->not->toBe('p-suit')
        ->and((new FileContact)->construire($this->ws)['ecartes'])->toBe([$affaire => ['opposition']])
        ->and((new OppositionParCanal)->canauxOpposes($this->ws, null, '01 99 00 00 72'))->toBe(['appel', 'sms']);
});

test('la marque : posée une fois, date gardée, rien d’autre n’est touché, même sur un contenu inattendu', function (?string $metadata, array $garde) {
    $id = v415sFiche('3949', ['metadata' => $metadata ?? '{}']);
    $lire = fn (): array => json_decode((string) DB::table('contacts')->where('id', $id)->value('metadata'), true);
    v415sEcarter();
    expect($lire())->toEqual($garde + ['telephone_ecarte_le' => '2026-12-22']);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-23 10:00', 'UTC'));

    expect(v415sEcarter())->toBeFalse()->and($lire()['telephone_ecarte_le'])->toBe('2026-12-22');
})->with([['{"kind":"console"}', ['kind' => 'console']], ['{}', []], ['[]', []]]);

test('la marque ne passe ni à une autre personne, ni à un autre espace', function () {
    $affaire = v415sAffaire(v415sFiche('01 99 00 00 73', ['person_key' => 'p-autre']));
    $ailleurs = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ailleurs, 'slug' => 'v415s-' . Str::random(8), 'name' => 'Autre espace', 'settings' => '{}']);
    $cie = DB::table('companies')->insertGetId(['workspace_id' => $ailleurs, 'denomination' => 'Fictive', 'siren' => '100000001']);
    $autre = DB::table('contacts')->insertGetId(['workspace_id' => $ailleurs, 'company_id' => $cie, 'last_name' => 'Fictif', 'person_key' => 'p-suit', 'metadata' => '{}']);
    v415sFiche('3949');
    v415sEcarter();

    expect(DB::table('contacts')->where('id', $autre)->value('metadata'))->toBe('{}')
        ->and((new FileContact)->construire($this->ws)['proposables'])->toBe([$affaire]);
});

test('numéro illisible sans opposition réelle : « inconnu », jamais « opposé » ; le geste reste offert', function (string $champ) {
    v415sFiche($champ);
    expect(v415sEtats()['appel'])->toBe(['inconnu', []])->and(v415sEtats()['sms'])->toBe(['inconnu', []])->and(v415sEtats()['email'][0])->toBe('ouvert');
    v415sEcarter();
    expect(v415sEtats()['appel'])->toBe(['oppose', ['registre']]);
})->with(['3949', '06 12 34 56 7', 'voir le standard']);

test('numéro double dont un seul est au registre : opposé, pas « inconnu »', function () {
    v415sFiche('01 99 00 00 71 / 72');
    (new OppositionParCanal)->inscrireTelephone($this->ws, '01 99 00 00 72', 'test', 'test');
    expect(v415sEtats()['appel'])->toBe(['oppose', ['registre']]);
});

test('registres illisibles : la marque se lit encore', function () {
    v415sFiche('3949', ['email' => 'personne@exemple.test', 'person_key' => 'p-suit']);
    v415sEcarter();
    DB::statement('ALTER TABLE opt_out RENAME TO illisible');
    expect(v415sEtats()['appel'][0])->toBe('oppose')->and(v415sEtats()['email'][0])->toBe('inconnu');
});

test('opposition donnée à la presse : la personne n’est pas proposée', function () {
    $affaire = v415sAffaire(v415sFiche('01 99 00 00 70', ['metadata' => '{"opposition_presse_le":"2026-01-01"}']));
    expect((new FileContact)->construire($this->ws)['ecartes'])->toBe([$affaire => ['opposition']]);
});

test('fusion de deux entreprises : l’homonyme gardé reçoit la marque avec le numéro', function () {
    $absorbe = v415sFiche('3949', ['first_name' => 'Zoe', 'last_name' => 'Fictif']);
    v415sEcarter();
    $garde = v415sFiche(null, ['first_name' => 'Zoe', 'last_name' => 'Fictif', 'person_key' => 'p-garde']);
    $temoin = v415sFiche(null, ['first_name' => 'Ana', 'last_name' => 'Fictif', 'person_key' => 'p-temoin']);
    $lire = fn (int $id, string $colonne): mixed => DB::table('contacts')->where('id', $id)->value($colonne);
    WorkspaceContext::run($this->ws, function () use ($absorbe, $garde, $lire): void {
        $jumeaux = new ReflectionMethod(FusionFiches::class, 'jumeaux');
        $completer = new ReflectionMethod(FusionFiches::class, 'completerJumeaux');
        $fusion = app(FusionFiches::class);
        $completer->invoke($fusion, $this->ws, $jumeaux->invoke($fusion, $this->ws, (int) $lire($garde, 'company_id'), (int) $lire($absorbe, 'company_id')));
    });
    expect($lire($garde, 'phone'))->toBe('3949')->and($lire($garde, 'metadata'))->toContain('telephone_ecarte_le')
        ->and($lire($temoin, 'metadata'))->not->toContain('telephone_ecarte_le');
    v415sModifier($garde, ['phone' => '01 99 00 00 71']);

    $affaire = v415sAffaire($garde);
    expect((new FileContact)->construire($this->ws)['ecartes'])->toBe([$affaire => ['opposition']]);
});

test('erreur de lecture : le journal ne cite ni numéro ni adresse, seulement la classe et le code', function () {
    v415sAffaire(v415sFiche('01 99 00 00 70', ['email' => 'secret@exemple.test']));
    DB::statement('ALTER TABLE opt_out RENAME COLUMN phone TO illisible');
    $lignes = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$lignes): void {
        $lignes[] = $m->message . ' ' . json_encode($m->context) . ' ' . ($m->context['exception'] ?? '');
    });
    expect((new FileContact)->construire($this->ws)['fermeture'])->toBe('illisible');

    $journal = implode("\n", $lignes);
    expect($journal)->toContain('QueryException')->toMatch('/"code":"[0-9A-Z]{5}"/')->not->toContain('99000070')->not->toContain('99 00 00 70')->not->toContain('secret@exemple.test');
});
