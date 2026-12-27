<?php

/**
 * PR 5a : un automatisme peut proposer `website` et `phone` (et plus
 * seulement `email_generic`). Rien n'est écrit sur la fiche : la valeur
 * entre dans la file, le propriétaire décide.
 *
 * Fixtures FICTIVES : noms « ZZ », `.example.invalid`, numéros en 01 99.
 */

use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Propositions\PropositionImpossible;
use App\Crm\Propositions\Propositions;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Sites\SiteFiable;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\FicheJoignable;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
});

test('un automatisme propose un site différent : proposition, fiche intacte', function () {
    $ws = F::espace('zz-p5a-site');
    $id = F::fiche($ws, 'ZZ Site', ['website' => 'https://ancien.example.invalid']);

    $r = app(Propositions::class)->proposerAutomatisme($ws, 'entreprise', $id, 'website', 'https://nouveau.example.invalid', 'site-verifie');

    expect($r)->toBe(Propositions::PROPOSEE)
        ->and(DB::table('companies')->where('id', $id)->value('website'))->toBe('https://ancien.example.invalid')
        ->and(DB::table('propositions_champs')->where('entite_id', $id)->where('champ', 'website')->where('origine', 'site-verifie')->count())->toBe(1);
});

test('un automatisme propose un téléphone en conflit : proposition, fiche intacte', function () {
    $ws = F::espace('zz-p5a-tel');
    $id = F::fiche($ws, 'ZZ Tel', ['phone' => '0199000001']);

    $r = app(Propositions::class)->proposerAutomatisme($ws, 'entreprise', $id, 'phone', '0199000002', 'site-verifie');

    expect($r)->toBe(Propositions::PROPOSEE)
        ->and(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0199000001');
});

test('même numéro ou même site écrit autrement : identique, aucune proposition', function () {
    $ws = F::espace('zz-p5a-ident');
    $id = F::fiche($ws, 'ZZ Ident', ['phone' => '+33 1 99 00 00 01', 'website' => 'http://www.zz-ident.example.invalid']);
    $p = app(Propositions::class);

    expect($p->proposerAutomatisme($ws, 'entreprise', $id, 'phone', '0199000001', 'site-verifie'))->toBe(Propositions::IDENTIQUE)
        ->and($p->proposerAutomatisme($ws, 'entreprise', $id, 'website', 'https://zz-ident.example.invalid/', 'site-verifie'))->toBe(Propositions::IDENTIQUE)
        ->and(DB::table('propositions_champs')->count())->toBe(0);
});

test('champ vide mais déclaré, ou fiche protégée : une proposition, jamais une écriture', function () {
    $ws = F::espace('zz-p5a-decl');
    $declaree = F::fiche($ws, 'ZZ Declaree', ['phone' => null, 'field_origins' => json_encode(['phone' => 'declared'])]);
    $protegee = F::fiche($ws, 'ZZ Protegee', ['website' => null]);
    F::lier($ws, $protegee, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));
    $p = app(Propositions::class);

    expect($p->proposerAutomatisme($ws, 'entreprise', $declaree, 'phone', '0199000001', 'site-verifie'))->toBe(Propositions::PROPOSEE)
        ->and($p->proposerAutomatisme($ws, 'entreprise', $protegee, 'website', 'https://zz.example.invalid', 'site-verifie'))->toBe(Propositions::PROPOSEE)
        ->and(DB::table('companies')->where('id', $declaree)->value('phone'))->toBeNull()
        ->and(DB::table('companies')->where('id', $protegee)->value('website'))->toBeNull();
});

test('accepter un site proposé ne le rend PAS vérifié, quel que soit l ancien site', function (?string $methode, bool $marqueur) {
    $ws = F::espace('zz-p5a-acc');
    $verifie = ['statut' => 'verifie', 'url' => 'https://ancien.example.invalid/', 'preuve' => 'siren-accueil'];
    $id = F::fiche($ws, 'ZZ Accepte', [
        'website' => 'https://ancien.example.invalid/', 'website_method' => $methode,
        'metadata' => json_encode(['autre' => 1] + ($marqueur ? [SiteFiable::CLE => $verifie] : [])),
    ]);
    $p = app(Propositions::class);
    $p->proposerAutomatisme($ws, 'entreprise', $id, 'website', 'https://nouveau.example.invalid/?a=1', 'site-verifie');
    $fiche = DB::table('companies')->where('id', $id)->first();
    $par = new User;
    $par->id = (string) Str::uuid();

    $p->accepter($ws, (int) DB::table('propositions_champs')->value('id'), $par, Propositions::empreinte('entreprise', $fiche, 'website'));

    $apres = DB::table('companies')->where('id', $id)->first();
    $meta = json_decode((string) $apres->metadata, true);
    expect($apres->website)->toBe('https://nouveau.example.invalid/?a=1')
        ->and(SiteFiable::estNonVerifie($apres->website_method, $apres->metadata))->toBeTrue()
        ->and(DB::table('companies')->where('id', $id)->whereRaw(SiteFiable::nonVerifieSql())->exists())->toBeTrue()
        ->and($meta['autre'])->toBe(1);
    if ($marqueur) {
        // La preuve de l'ancien site n'est pas perdue : elle est rangée.
        expect($meta[SiteFiable::CLE]['ancien'])->toEqual($verifie);
    }
})->with([
    'jamais deviné' => [null, false],
    'deviné puis prouvé' => ['guess', true],
    'candidat prouvé' => ['candidat-prouve', true],
    'deviné non vérifié' => ['guess', false],
]);

test('website et phone sont admis pour un automatisme, pas pour un tiers', function () {
    expect(Propositions::champAdmis('entreprise', 'website', 'site-verifie'))->toBeTrue()
        ->and(Propositions::champAdmis('entreprise', 'phone', 'site-verifie'))->toBeTrue()
        ->and(Propositions::libelleChamp('entreprise', 'website'))->not->toBe('website');
});

test('un champ hors liste reste refusé pour un automatisme', function () {
    $ws = F::espace('zz-p5a-refus');
    $id = F::fiche($ws, 'ZZ Refus');

    app(Propositions::class)->proposerAutomatisme($ws, 'entreprise', $id, 'city', 'Lyon', 'site-verifie');
})->throws(InvalidArgumentException::class);

/** Ouvre une proposition, joue `$entreTemps`, puis tente de l'accepter. Rend la fiche après coup. */
function psaAccepterApres(string $ws, string $entite, int $id, string $champ, string $valeur, Closure $entreTemps): void
{
    $p = app(Propositions::class);
    $entite === Propositions::ENTREPRISE
        ? $p->proposerAutomatisme($ws, $entite, $id, $champ, $valeur, 'site-verifie')
        : $p->proposer($ws, $entite, $id, $champ, $valeur, 'apporteur');
    $entreTemps($ws, $id);
    $fiche = DB::table($entite === Propositions::ENTREPRISE ? 'companies' : 'contacts')->where('id', $id)->first();
    $par = new User;
    $par->id = (string) Str::uuid();

    $p->accepter($ws, (int) DB::table('propositions_champs')->where('entite_id', $id)->value('id'), $par, Propositions::empreinte($entite, $fiche, $champ));
}

test('téléphone opposé entre la proposition et la décision : jamais écrit, la proposition reste à refuser', function (Closure $opposer) {
    $ws = F::espace('zz-p5a-opp');
    $id = F::fiche($ws, 'ZZ Opposee', ['phone' => '0199000009']);

    expect(fn () => psaAccepterApres($ws, 'entreprise', $id, 'phone', '0199000001', $opposer))->toThrow(PropositionImpossible::class)
        ->and(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0199000009')
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
})->with([
    'opt_out' => [fn () => DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33199000001', 'source' => 'zz', 'created_at' => now()])],
    'registre des oppositions' => [fn (string $ws) => DB::table('envoi_oppositions_registre')->insert([
        'workspace_id' => $ws, 'portee' => 'telephone', 'empreinte' => EmpreinteTelephone::de('0199000001'), 'valeur' => null,
        'valeur_chiffree' => 'zz', 'motif' => 'zz', 'source' => 'manuel', 'auteur' => 'zz',
    ])],
    'contact de la fiche qui refuse les appels' => [fn (string $ws, int $id) => F::contact($ws, $id, 'Zoe', 'ZZREFUS', [
        'phone' => '01 99 00 00 01', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-10-01']),
    ])],
    'contact de la fiche opposé à la presse' => [fn (string $ws, int $id) => F::contact($ws, $id, 'Zoe', 'ZZPRESSE', [
        'phone' => '01 99 00 00 01', 'metadata' => json_encode(['opposition_presse_le' => '2026-10-01']),
    ])],
    'contact resté sur une fiche absorbée' => [fn (string $ws, int $id) => F::refusChezUneAbsorbee($ws, $id, '01 99 00 00 01')],
    'clé d empreinte absente : oppositions illisibles' => [fn () => config(['crm.provenance_tiers.cle_empreinte_telephone' => null])],
]);

test('téléphone d une personne opposé entre-temps : jamais écrit', function () {
    $ws = F::espace('zz-p5a-pers');
    $id = F::contact($ws, F::fiche($ws, 'ZZ Personne'), 'Zoe', 'ZZPERS', ['phone' => '0199000009']);

    expect(fn () => psaAccepterApres($ws, 'personne', $id, 'phone', '0199000001', fn () => DB::table('opt_out')->insert([
        'scope' => 'business', 'phone' => '0199000001', 'source' => 'zz', 'created_at' => now(),
    ])))->toThrow(PropositionImpossible::class)
        ->and(DB::table('contacts')->where('id', $id)->value('phone'))->toBe('0199000009');
});

test('adresse opposée ou supprimée entre-temps : jamais écrite', function (Closure $opposer) {
    $ws = F::espace('zz-p5a-mail');
    $id = F::fiche($ws, 'ZZ Mail', ['siren' => '732829320', 'email_generic' => 'ancien@zz.example.invalid']);

    expect(fn () => psaAccepterApres($ws, 'entreprise', $id, 'email_generic', 'contact@zz.example.invalid', $opposer))->toThrow(PropositionImpossible::class)
        ->and((string) DB::table('companies')->where('id', $id)->value('email_generic'))->toBe('ancien@zz.example.invalid');
})->with([
    'liste de suppression' => [fn () => ListeSuppression::inscrire('contact@zz.example.invalid', ListeSuppression::PLAINTE, 'zz')],
    'opt_out' => [fn () => DB::table('opt_out')->insert([
        'scope' => 'business', 'email_hash' => ListeSuppression::empreinte('contact@zz.example.invalid'), 'source' => 'zz', 'created_at' => now(),
    ])],
    'organisation opposée par son SIREN' => [fn (string $ws) => app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', '732 829 320', 'zz', 'zz')],
]);

test('adresse : l opposition d une AUTRE organisation, ou d un autre espace, n empêche rien', function () {
    $ws = F::espace('zz-p5a-siren');
    $id = F::fiche($ws, 'ZZ Voisine', ['siren' => '732829320', 'email_generic' => 'ancien@zz.example.invalid']);

    psaAccepterApres($ws, 'entreprise', $id, 'email_generic', 'contact@zz.example.invalid', function () use ($ws) {
        app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', '552100554', 'zz', 'zz');
        app(RegistreOppositionManuel::class)->inscrire(F::espace('zz-p5a-siren-b'), 'organisation', '732829320', 'zz', 'zz');
    });
    expect((string) DB::table('companies')->where('id', $id)->value('email_generic'))->toBe('contact@zz.example.invalid');
});

test('valeur non opposée : l acceptation écrit toujours ; refuser reste possible quand elle est opposée', function () {
    $ws = F::espace('zz-p5a-libre');
    $libre = F::fiche($ws, 'ZZ Libre', ['phone' => '0199000009']);
    psaAccepterApres($ws, 'entreprise', $libre, 'phone', '0199000002', fn () => null);
    expect(DB::table('companies')->where('id', $libre)->value('phone'))->toBe('0199000002');

    $opposee = F::fiche($ws, 'ZZ Refusable', ['phone' => '0199000008']);
    $p = app(Propositions::class);
    $p->proposerAutomatisme($ws, 'entreprise', $opposee, 'phone', '0199000001', 'site-verifie');
    DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '0199000001', 'source' => 'zz', 'created_at' => now()]);
    $par = new User;
    $par->id = (string) Str::uuid();
    $p->refuser($ws, (int) DB::table('propositions_champs')->where('entite_id', $opposee)->value('id'), $par);
    expect(DB::table('propositions_champs')->where('entite_id', $opposee)->value('statut'))->toBe('refusee');
});

/**
 * L'ORGANISATION OPPOSÉE PAR SON SEUL SIREN (aucun numéro, aucune adresse au registre) : proposition et acceptation, pour chaque coordonnée.
 * Le relevé est tenu par les tests des trois commandes. Une autre organisation, ou le même SIREN dans un autre espace, ne bloque rien.
 */
dataset('coordonnées', [
    'téléphone' => ['phone', '0199000009', '0199000001'],
    'adresse' => ['email_generic', 'ancien@zz.example.invalid', 'contact@zz.example.invalid'],
    'site' => ['website', 'https://ancien.example.invalid', 'https://nouveau.example.invalid'],
]);

function psaOpposer(string $ws, string $siren): void
{
    app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', $siren, 'zz', 'zz');
}

test('organisation opposée par son SIREN : aucune proposition', function (string $champ, string $avant, string $valeur) {
    $ws = F::espace('zz-org-prop');
    $opposee = F::fiche($ws, 'ZZ Opposee', ['siren' => '732829320', $champ => $avant]);
    $autre = F::fiche($ws, 'ZZ Autre', ['siren' => '552100554', $champ => $avant]);
    psaOpposer($ws, '732829320');
    psaOpposer(F::espace('zz-org-prop-b'), '552100554');
    $p = app(Propositions::class);

    expect($p->proposerAutomatisme($ws, 'entreprise', $opposee, $champ, $valeur, 'site-verifie'))->toBe(Propositions::IGNOREE)
        ->and($p->proposerAutomatisme($ws, 'entreprise', $autre, $champ, $valeur, 'site-verifie'))->toBe(Propositions::PROPOSEE)
        ->and(DB::table('propositions_champs')->pluck('entite_id')->all())->toBe([$autre]);
})->with('coordonnées');

test('organisation opposée par son SIREN après la proposition : acceptation refusée, fiche intacte', function (string $champ, string $avant, string $valeur) {
    $ws = F::espace('zz-org-acc');
    $id = F::fiche($ws, 'ZZ Opposee', ['siren' => '732829320', $champ => $avant]);

    expect(fn () => psaAccepterApres($ws, 'entreprise', $id, $champ, $valeur, fn () => psaOpposer($ws, '732829320')))->toThrow(PropositionImpossible::class)
        ->and((string) DB::table('companies')->where('id', $id)->value($champ))->toBe($avant)
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
})->with('coordonnées');

test('autre organisation ou autre espace opposé après la proposition : l acceptation écrit', function (string $champ, string $avant, string $valeur) {
    $ws = F::espace('zz-org-libre');
    $id = F::fiche($ws, 'ZZ Voisine', ['siren' => '732829320', $champ => $avant]);

    psaAccepterApres($ws, 'entreprise', $id, $champ, $valeur, function () use ($ws) {
        psaOpposer($ws, '552100554');
        psaOpposer(F::espace('zz-org-libre-b'), '732829320');
    });
    expect((string) DB::table('companies')->where('id', $id)->value($champ))->toBe($valeur);
})->with('coordonnées');

test('tiers : le téléphone d une organisation opposée n est ni rempli ni proposé, celui d une autre l est ; le reste de la fiche suit', function () {
    $ws = F::espace('zz-org-tiers');
    $opposee = F::fiche($ws, 'ZZ Opposee', ['siren' => '732829320', 'phone' => null, 'city' => null]);
    $autre = F::fiche($ws, 'ZZ Autre', ['siren' => '552100554', 'phone' => null]);
    $contact = F::contact($ws, $opposee, 'Zoe', 'ZZORG', ['phone' => null]);
    psaOpposer($ws, '732829320');
    $p = app(Propositions::class);

    expect($p->proposer($ws, 'entreprise', $opposee, 'phone', '0199000001', 'apporteur'))->toBe(Propositions::IGNOREE)
        ->and($p->proposer($ws, 'personne', $contact, 'phone', '0199000001', 'apporteur'))->toBe(Propositions::IGNOREE)
        ->and($p->proposer($ws, 'entreprise', $opposee, 'city', 'Zzville', 'apporteur'))->toBe(Propositions::REMPLI)
        ->and($p->proposer($ws, 'entreprise', $autre, 'phone', '0199000001', 'apporteur'))->toBe(Propositions::REMPLI)
        ->and(DB::table('companies')->where('id', $opposee)->value('phone'))->toBeNull()
        ->and(DB::table('contacts')->where('id', $contact)->value('phone'))->toBeNull();
});

test('téléphone d une personne : l opposition de son entreprise par SIREN compte, même entreprise à la corbeille', function (bool $corbeille) {
    $ws = F::espace('zz-org-pers');
    $entreprise = F::fiche($ws, 'ZZ Opposee', ['siren' => '732829320']);
    $id = F::contact($ws, $entreprise, 'Zoe', 'ZZPERS', ['phone' => '0199000009']);

    expect(fn () => psaAccepterApres($ws, 'personne', $id, 'phone', '0199000001', function () use ($ws, $entreprise, $corbeille) {
        psaOpposer($ws, '732829320');
        DB::table('companies')->where('id', $entreprise)->update(['deleted_at' => $corbeille ? now() : null]);
    }))->toThrow(PropositionImpossible::class)
        ->and(DB::table('contacts')->where('id', $id)->value('phone'))->toBe('0199000009');
})->with([false, true]);

test('joignabilité : un site accepté, devenu douteux, recalcule la fiche', function () {
    $ws = F::espace('zz-p5a-joign');
    $id = F::fiche($ws, 'ZZ Suivie', FicheJoignable::attributs('contact@zz-ancien.test', Joignabilite::EMAIL_VALIDE)
        + ['website' => 'https://zz-ancien.test/']);

    psaAccepterApres($ws, Propositions::ENTREPRISE, $id, 'website', 'https://nouveau.zz-ancien.test/', static function (): void {});
    // Même domaine d'adresse : le nouveau site n'est pas prouvé, la boîte est mise en doute.
    expect(FicheJoignable::etat($id))->toBe(Joignabilite::EMAIL_NON_VERIFIE);
});
