<?php

/**
 * R11 bis : la liste des entreprises filtrée par joignabilité tient compte des oppositions arrivées depuis le dernier calcul. Fixtures FICTIVES.
 */

use App\Crm\Emails\VerificationEmail;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-joignables');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'ljo-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
});

function ljoOppose(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

/** @return array<string, string> */
function ljoVerifiee(string $e): array
{
    return ['statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte($e), 'type' => 'generique'];
}

/** @param  array<string, mixed>  $attrs  Fiche « e-mail vérifié valide » à boîte générale vérifiée. */
function ljoFiche(string $ws, string $nom, array $attrs = []): int
{
    $e = 'contact@' . Str::slug($nom) . '.example.test';

    return F::fiche($ws, $nom, $attrs + ['email_generic' => $e, 'joignabilite' => Joignabilite::EMAIL_VALIDE,
        'signals' => json_encode(['email_generic_verification' => ljoVerifiee($e)])]);
}

/** @return list<string> */
function ljoNoms(object $t, string $etats): array
{
    $noms = array_column($t->getJson("/api/v1/companies?vue=liste&filter[joignabilite]={$etats}&per_page=100")->assertOk()->json('data'), 'denomination');
    sort($noms);

    return $noms;
}

test('adresse opposée depuis le calcul : la fiche sort du filtre « e-mail valide », une autre adresse valide la garde', function () {
    ljoFiche($this->ws, 'ZZ LIBRE');
    ljoFiche($this->ws, 'ZZ OPPOSEE');
    ljoFiche($this->ws, 'ZZ EXCLUE', ['siren' => '941000201']);
    $autre = ljoFiche($this->ws, 'ZZ AUTRE');
    F::contact($this->ws, $autre, 'Ada', 'A', ['email' => 'ada@zz-autre.example.test', 'joignabilite' => Joignabilite::EMAIL_VALIDE,
        'metadata' => json_encode(['email_verification' => ljoVerifiee('ada@zz-autre.example.test')])]);
    $personne = F::fiche($this->ws, 'ZZ PERSONNE', ['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    F::contact($this->ws, $personne, 'Bob', 'B', ['email' => 'bob@zz-personne.example.test', 'joignabilite' => Joignabilite::EMAIL_VALIDE]);
    foreach (['contact@zz-opposee.example.test', 'contact@zz-autre.example.test', 'bob@zz-personne.example.test'] as $e) {
        ljoOppose($e);
    }
    WorkspaceContext::run($this->ws, fn () => NePasDemarcher::exclureSansFin($this->ws, '941000201'));

    expect(ljoNoms($this, 'email_valide'))->toBe(['ZZ AUTRE', 'ZZ LIBRE'])
        ->and(ljoNoms($this, 'email_valide,sans_contact'))->toBe(['ZZ AUTRE', 'ZZ LIBRE'])
        ->and(DB::table('companies')->where('id', $personne)->value('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE)
        ->and($this->getJson('/api/v1/companies?vue=liste')->assertOk()->json('data'))->toHaveCount(5);
});

test('numéro opposé : la fiche sort du filtre « avec téléphone », un autre numéro libre la garde', function () {
    $n = static fn (int $i): string => '+3319900' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
    $sans = ['joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE];
    F::fiche($this->ws, 'ZZ LIBRE', $sans + ['phone' => $n(1)]);
    F::fiche($this->ws, 'ZZ OPPOSE', $sans + ['phone' => $n(2)]);
    $deux = F::fiche($this->ws, 'ZZ DEUX', $sans + ['phone' => $n(3)]);
    F::contact($this->ws, $deux, 'Ada', 'A', ['phone' => $n(4)]);
    F::opposerNumero($this->ws, $n(2));
    F::opposerNumero($this->ws, $n(3));

    expect(ljoNoms($this, 'sans_email_avec_telephone'))->toBe(['ZZ DEUX', 'ZZ LIBRE']);
});

test('le nombre de requêtes ne grandit pas avec le nombre de lignes', function () {
    $compter = function (): int {
        Cache::flush(); // le total de la liste est mis en cache : les deux mesures le recomptent
        DB::flushQueryLog();
        DB::enableQueryLog();
        ljoNoms($this, 'email_valide');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ljoFiche($this->ws, 'ZZ UNE');
    ljoOppose('contact@zz-une.example.test');
    $compter(); // premier appel : permissions mises en cache
    $un = $compter();
    foreach (range(1, 30) as $i) {
        ljoFiche($this->ws, "ZZ F{$i}");
    }
    expect($compter())->toBeLessThanOrEqual($un + 1);
});

test('non vérifié, partagé, personnel : opposée, la fiche sort ; une autre adresse aussi joignable la garde', function (string $etat, array $meta) {
    foreach (['ZZ SEULE' => false, 'ZZ DOUBLE' => true] as $nom => $deux) {
        $f = F::fiche($this->ws, $nom, ['joignabilite' => $etat]);
        foreach ($deux ? ['ada', 'bob'] : ['ada'] as $p) {
            $e = $p . '@' . Str::slug($nom) . '.example.test';
            $preuve = $etat === Joignabilite::EMAIL_NON_VERIFIE ? [] : ['email_verification' => ljoVerifiee($e)];
            F::contact($this->ws, $f, $p, 'Z', ['email' => $e, 'joignabilite' => $etat, 'metadata' => json_encode((object) ($meta + $preuve))]);
        }
        ljoOppose('ada@' . Str::slug($nom) . '.example.test');
    }

    expect(ljoNoms($this, $etat))->toBe(['ZZ DOUBLE']);
})->with([
    'non vérifié' => [Joignabilite::EMAIL_NON_VERIFIE, []],
    'partagé' => [Joignabilite::EMAIL_PARTAGE, []],
    'personnel' => [Joignabilite::EMAIL_PERSONNEL, ['email_nature' => 'perso']],
]);

test('adresse valide opposée, il reste une adresse non vérifiée : la fiche sort du filtre « e-mail valide »', function () {
    $f = ljoFiche($this->ws, 'ZZ RESTE');
    F::contact($this->ws, $f, 'Ada', 'A', ['email' => 'ada@zz-reste.example.test', 'joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    ljoOppose('contact@zz-reste.example.test');

    expect(ljoNoms($this, 'email_valide'))->toBe([]);
});

test('numéro opposé : une fiche joignable par e-mail reste dans la liste, même si sa preuve est sur une autre fiche', function () {
    $e = 'commun@zz-commun.example.test';
    ljoFiche($this->ws, 'ZZ PREUVE', ['email_generic' => $e, 'signals' => json_encode(['email_generic_verification' => ljoVerifiee($e)])]);
    ljoFiche($this->ws, 'ZZ NUMERO', ['email_generic' => $e, 'signals' => '{}', 'phone' => '+33199000010']);
    F::opposerNumero($this->ws, '+33199000010');

    expect(ljoNoms($this, 'email_valide'))->toBe(['ZZ NUMERO', 'ZZ PREUVE']);
});

test('personne à la corbeille depuis le calcul : sa seule adresse ou son seul numéro ne rend plus la fiche joignable', function () {
    $corbeille = ['deleted_at' => now()];
    $mail = F::fiche($this->ws, 'ZZ CORBEILLE', ['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    F::contact($this->ws, $mail, 'Ada', 'A', $corbeille + ['email' => 'ada@zz-corbeille.example.test']);
    $tel = F::fiche($this->ws, 'ZZ CORBEILLE TEL', ['joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE]);
    F::contact($this->ws, $tel, 'Bob', 'B', $corbeille + ['phone' => '+33199000011']);
    $garde = ljoFiche($this->ws, 'ZZ GARDEE');
    F::contact($this->ws, $garde, 'Cyd', 'C', $corbeille + ['email' => 'cyd@zz-gardee.example.test']);

    expect(ljoNoms($this, 'email_valide,sans_email_avec_telephone'))->toBe(['ZZ GARDEE']);
});

test('la fiche ne dit plus joignable par téléphone une entreprise que la liste écarte', function () {
    $sans = ['joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE];
    $ids = [];
    foreach (['libre', 'numero', 'registre', 'exclue'] as $i => $cas) {
        $ids[$cas] = F::fiche($this->ws, "ZZ {$cas}", $sans + ['phone' => "+3319900002{$i}", 'siren' => "94100030{$i}"]);
    }
    F::opposerNumero($this->ws, '+33199000021');
    DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'organisation',
        'empreinte' => RegistreOppositionManuel::empreinte('941000302'), 'valeur' => '941000302', 'motif' => 'test', 'auteur' => 'test']);
    WorkspaceContext::run($this->ws, fn () => NePasDemarcher::exclureSansFin($this->ws, '941000303'));
    $fiche = fn (string $cas): ?string => $this->getJson("/api/v1/companies/{$ids[$cas]}")->assertOk()->json('joignabilite');

    expect(ljoNoms($this, 'sans_email_avec_telephone'))->toBe(['ZZ libre'])
        ->and($fiche('libre'))->toBe(Joignabilite::SANS_EMAIL_AVEC_TELEPHONE)
        ->and($fiche('numero'))->toBe(Joignabilite::SANS_CONTACT)
        ->and($fiche('registre'))->toBe(Joignabilite::SANS_CONTACT)
        ->and($fiche('exclue'))->toBe(Joignabilite::SANS_CONTACT)
        ->and(DB::table('companies')->where('id', $ids['numero'])->value('joignabilite'))->toBe(Joignabilite::SANS_EMAIL_AVEC_TELEPHONE);
});

test('oppositions illisibles : aucune fiche n’est dite joignable', function () {
    ljoFiche($this->ws, 'ZZ LIBRE');
    DB::statement('ALTER TABLE envoi_oppositions_registre RENAME TO zz_registre');

    $r = $this->getJson('/api/v1/companies?vue=liste&filter[joignabilite]=email_valide')->assertOk();
    expect($r->json('data'))->toBe([])->and($r->json('degraded'))->toBeTrue();

    $tel = F::fiche($this->ws, 'ZZ TEL', ['joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE, 'phone' => '+33199000030']);
    expect($this->getJson("/api/v1/companies/{$tel}")->assertOk()->json('joignabilite'))->toBe(Joignabilite::SANS_CONTACT);
});

/** @return list<list<string>> lignes du fichier exporté, en-tête exclu */
function ljoExport(object $t, string $query = ''): array
{
    $csv = $t->get("/api/v1/companies/export?{$query}")->assertOk()->streamedContent();
    $flux = fopen('php://memory', 'w+');
    fwrite($flux, substr($csv, 3)); // BOM
    rewind($flux);
    $lignes = [];
    while (($l = fgetcsv($flux)) !== false) {
        $lignes[] = $l;
    }

    return array_slice($lignes, 1);
}

test('personne à la corbeille : la liste, la fiche et l’export disent la même chose', function () {
    $f = F::fiche($this->ws, 'ZZ SEULE', ['joignabilite' => Joignabilite::EMAIL_VALIDE, 'best_email_confidence' => 'A']);
    $p = F::contact($this->ws, $f, 'Ada', 'A', ['deleted_at' => now(), 'email' => 'ada@zz-seule.example.test']);
    $tel = F::fiche($this->ws, 'ZZ STANDARD', ['joignabilite' => Joignabilite::EMAIL_VALIDE, 'phone' => '+33199000040']);
    F::contact($this->ws, $tel, 'Bob', 'B', ['deleted_at' => now(), 'email' => 'bob@zz-standard.example.test']);
    $garde = ljoFiche($this->ws, 'ZZ GARDEE');
    F::contact($this->ws, $garde, 'Cyd', 'C', ['deleted_at' => now(), 'email' => 'cyd@zz-gardee.example.test']);

    $fiche = fn (int $id): ?string => $this->getJson("/api/v1/companies/{$id}")->assertOk()->json('joignabilite');
    expect(ljoNoms($this, 'email_valide'))->toBe(['ZZ GARDEE'])
        ->and($fiche($f))->toBe(Joignabilite::SANS_CONTACT)
        ->and($fiche($tel))->toBe(Joignabilite::SANS_EMAIL_AVEC_TELEPHONE)
        ->and($fiche($garde))->toBe(Joignabilite::EMAIL_VALIDE)
        ->and(array_column(ljoExport($this, 'filter[joignabilite]=email_valide'), 1))->toBe(['ZZ GARDEE']);

    // Sans filtre, la fiche sort toujours, sans la personne ni la note tirée de son adresse.
    $seule = collect(ljoExport($this))->firstWhere(1, 'ZZ SEULE');
    expect([$seule[7], $seule[8], $seule[12]])->toBe(['', '', ''])
        // Rien n'est effacé : la personne reste à la corbeille, avec ses données, et l'état enregistré ne bouge pas.
        ->and(DB::table('contacts')->where('id', $p)->whereNotNull('deleted_at')->value('email'))->toBe('ada@zz-seule.example.test')
        ->and(DB::table('companies')->where('id', $f)->value('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('export filtré « avec téléphone » : une fiche que la liste écarte n’y est pas', function () {
    $sans = ['joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE];
    F::fiche($this->ws, 'ZZ LIBRE', $sans + ['phone' => '+33199000041']);
    F::fiche($this->ws, 'ZZ OPPOSE', $sans + ['phone' => '+33199000042']);
    F::opposerNumero($this->ws, '+33199000042');

    expect(array_column(ljoExport($this, 'filter[joignabilite]=sans_email_avec_telephone'), 1))->toBe(['ZZ LIBRE']);
});
