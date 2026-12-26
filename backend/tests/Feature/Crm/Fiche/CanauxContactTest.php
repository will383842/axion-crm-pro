<?php

/**
 * Lot 3 F5 — canaux et mise à l'écart (e-mail, téléphone) depuis la fiche. Données fictives (example.test).
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Rgpd\SiteGdprService;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Models\User;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const F5_MAIL = 'zoe@societe-a.example.test';
const F5_TEL = '+33100000042';

function f5Acteur(string $ws, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

/** @return array<string, array{etat: string, motifs: array<int, string>, valeur: ?string, ecartable: ?string}> */
function f5Canaux(object $t): array
{
    $r = $t->getJson("/api/v1/crm/persons/{$t->cle}/canaux")->assertOk();

    return collect($r->json('canaux'))->keyBy('canal')->all();
}

function f5Opt(string $scope, string $reason = 'stop', string $mail = F5_MAIL): void
{
    DB::table('opt_out')->insert(['email' => $mail, 'email_hash' => ListeSuppression::empreinte($mail), 'scope' => $scope, 'source' => 'test', 'reason' => $reason, 'created_at' => now()]);
}

beforeEach(function () {
    config(['crm.console_v2' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-f5-a');
    $this->cle = hash('sha256', 'zz-f5-' . Str::random(8));
    $this->entreprise = F::fiche($this->ws, 'ZZ Entreprise A', ['email_generic' => 'contact@societe-a.example.test']);
    $this->contact = F::contact($this->ws, $this->entreprise, 'Zoe', 'Martin', ['person_key' => $this->cle, 'email' => F5_MAIL, 'phone' => F5_TEL]);
    $this->actingAs(f5Acteur($this->ws, 'owner'));
});

test('tout est ouvert sans opposition ; l\'adresse générique est à part', function () {
    $c = f5Canaux($this);
    foreach (['email', 'appel', 'sms', 'lettre', 'reseau'] as $canal) {
        expect($c[$canal]['etat'])->toBe('ouvert');
    }
    expect($c['email']['valeur'])->toBe(F5_MAIL)->and($c['email']['ecartable'])->toBe('email')->and($c['appel']['ecartable'])->toBe('telephone')
        ->and($c['reseau']['ecartable'])->toBeNull();
    $r = $this->getJson("/api/v1/crm/persons/{$this->cle}/canaux")->assertOk();
    expect($r->json('generique'))->toBe(['valeur' => 'contact@societe-a.example.test', 'dernier_recours' => true]);
});

test('STOP e-mail : e-mail, appel et SMS opposés (n1 : le serveur refuse l’appel, la fiche ne l’affiche plus « ouvert »)', function () {
    f5Opt('business', 'stop');
    $c = f5Canaux($this);
    foreach (['email', 'appel', 'sms'] as $canal) {
        expect($c[$canal]['etat'])->toBe('oppose')->and($c[$canal]['motifs'])->toContain('stop');
    }
    // Le refus d'être appelée peut encore être inscrit : il protège aussi ce numéro ailleurs.
    expect($c['appel']['ecartable'])->toBe('telephone')->and($c['appel']['motifs'])->not->toContain('registre');
    $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/telephone/ecarter")->assertCreated();
    expect(f5Canaux($this)['appel']['motifs'])->toContain('registre');
});

test('registre téléphone : appel ET sms opposés ensemble', function () {
    app(OppositionParCanal::class)->inscrireTelephone($this->ws, F5_TEL, 'test', 'zz');
    $c = f5Canaux($this);
    expect($c['appel']['etat'])->toBe('oppose')->and($c['sms']['etat'])->toBe('oppose')->and($c['email']['etat'])->toBe('ouvert');
});

test('opt_out lettre, opt_out reseau et abonnement désabonné', function () {
    f5Opt('lettre');
    expect(f5Canaux($this)['lettre']['etat'])->toBe('oppose');
    DB::table('opt_out')->delete();
    f5Opt('reseau');
    $c = f5Canaux($this);
    expect($c['reseau']['etat'])->toBe('oppose')->and($c['lettre']['etat'])->toBe('ouvert');
    $p = DB::table('personnes')->insertGetId(['workspace_id' => $this->ws, 'person_key' => $this->cle, 'email' => F5_MAIL, 'email_hash' => ListeSuppression::empreinte(F5_MAIL),
        'email_nature' => 'pro', 'premiere_source' => 'zz', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('abonnements')->insert(['workspace_id' => $this->ws, 'personne_id' => $p, 'canal' => 'lettre', 'statut' => 'desabonne', 'motif_desabonnement' => 'stop', 'dernier_evenement_at' => now()]);
    expect(f5Canaux($this)['lettre']['etat'])->toBe('oppose');
});

test('art. 21 : tous les canaux opposés', function () {
    f5Opt('business', 'gdpr_art21');
    app(OppositionParCanal::class)->inscrireTelephone($this->ws, F5_TEL, 'test', 'zz');
    $c = f5Canaux($this);
    expect($c['email']['motifs'])->toContain('art21')->and($c['appel']['etat'])->toBe('oppose');
});

test('effacement (univers seuls, sans portée lettre ni reseau) et art. 21 : lettre et reseau opposés aussi', function (string $cas) {
    if ($cas === 'art21') {
        f5Opt('business', 'gdpr_art21');
    } else {
        config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
        app(SiteGdprService::class)->erase($this->cle, F5_MAIL);
        expect(DB::table('opt_out')->whereIn('scope', ['lettre', 'reseau'])->count())->toBe(0);
    }
    foreach (f5Canaux($this) as $canal) {
        expect($canal['etat'])->toBe('oppose')->and($canal['motifs'])->toContain('art21');
    }
})->with(['art21', 'effacement']);

test('corbeille : coordonnée jamais affichée, mais opposition gardée et mise à l\'écart complète', function () {
    $ancien = 'ancienne@societe-b.example.test';
    $retiree = F::fiche($this->ws, 'ZZ Entreprise B', ['email_generic' => 'contact@societe-b.example.test', 'deleted_at' => now()]);
    DB::table('contacts')->where('id', $this->contact)->update(['email' => $ancien, 'phone' => '+33100000043', 'company_id' => $retiree, 'deleted_at' => now()]);
    $lire = fn () => $this->getJson("/api/v1/crm/persons/{$this->cle}/canaux")->assertOk();

    // Tout est à la corbeille : rien à afficher, le geste reste possible.
    expect($lire()->getContent())->not->toContain('societe-b')->not->toContain('+33100000043')->and($lire()->json('generique'))->toBeNull();
    expect(f5Canaux($this)['email'])->toMatchArray(['valeur' => null, 'etat' => 'ouvert', 'ecartable' => 'email']);

    // Un contact vivant de la même personne, rattaché à une entreprise à la corbeille : son adresse seule s'affiche.
    F::contact($this->ws, $retiree, 'Zoe', 'Martin-Bis', ['person_key' => $this->cle, 'email' => F5_MAIL, 'phone' => F5_TEL]);
    expect(f5Canaux($this)['email']['valeur'])->toBe(F5_MAIL)->and(f5Canaux($this)['appel']['valeur'])->toBe(F5_TEL)
        ->and($lire()->getContent())->not->toContain('societe-b');

    // L'écart couvre aussi l'adresse du contact à la corbeille.
    $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/email/ecarter")->assertCreated();
    expect(DB::table('envoi_oppositions_registre')->where('portee', 'adresse')->pluck('empreinte')->sort()->values()->all())
        ->toBe(collect([F5_MAIL, $ancien])->map(fn (string $m): string => ListeSuppression::empreinte($m))->sort()->values()->all());
});

test('corbeille : le STOP d\'une adresse supprimée vaut toujours pour la personne', function () {
    DB::table('contacts')->where('id', $this->contact)->update(['deleted_at' => now()]);
    F::contact($this->ws, $this->entreprise, 'Zoe', 'Martin-Bis', ['person_key' => $this->cle, 'email' => 'nouvelle@societe-a.example.test']);
    f5Opt('business');
    expect(f5Canaux($this)['email'])->toMatchArray(['valeur' => 'nouvelle@societe-a.example.test', 'etat' => 'oppose']);
});

test('erreur de lecture : inconnu, traité comme opposé', function () {
    DB::unprepared('ALTER TABLE opt_out RENAME TO opt_out_zz');
    try {
        $c = f5Canaux($this);
    } finally {
        DB::unprepared('ALTER TABLE opt_out_zz RENAME TO opt_out');
    }
    foreach ($c as $canal) {
        expect($canal['etat'])->toBe('inconnu');
    }
    expect(DB::table('opt_out')->count())->toBe(0);
});

test('valeur masquée sans contacts.view_pii', function () {
    $this->actingAs(f5Acteur($this->ws, 'viewer'));
    $c = f5Canaux($this);
    expect($c['email']['valeur'])->not->toBe(F5_MAIL)->and($c['email']['valeur'])->toContain('***');
});

test('écarter sans workspaces.manage → 403, rien écrit', function () {
    $this->actingAs(f5Acteur($this->ws, 'operator'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/email/ecarter")->assertForbidden();
    expect(DB::table('envoi_oppositions_registre')->count())->toBe(0);
});

test('écarter email : registre + site prévenu, aucune ligne effacée ; second appel → 409 ; reserve non envoyé', function () {
    $avant = [DB::table('contacts')->count(), DB::table('personnes')->count(), DB::table('companies')->count()];
    $r = $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/email/ecarter")->assertCreated();
    expect($r->json('etat'))->toBe('oppose')->and($r->json('cible'))->toBe('email');
    expect(DB::table('envoi_oppositions_registre')->where('portee', 'adresse')->count())->toBe(1)
        ->and(DB::table('crm_outbound_events')->where('email_hash', ListeSuppression::empreinte(F5_MAIL))->count())->toBe(1)
        ->and([DB::table('contacts')->count(), DB::table('personnes')->count(), DB::table('companies')->count()])->toBe($avant);
    expect(f5Canaux($this)['email']['etat'])->toBe('oppose');
    $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/email/ecarter")->assertStatus(409);
    // E3 : la garde d'envoi refuse déjà ce contact, sans demande de retrait.
    $d = new DemandeEnvoi($this->ws, F5_MAIL, [['verification' => 'valide']], 'FR', null, 'expediteur.example.test', 'ZZ Expediteur SAS', now()->subDays(5)->toDateTimeImmutable(), null, 'federations', true);
    expect(EnvoiAutorise::oppositionSeule($d))->toBeIn([EnvoiAutorise::OPPOSITION_REGISTRE, EnvoiAutorise::OPPOSITION_STOP]);
});

test('écarter telephone : registre téléphone, rien vers le site ; sms → 422', function () {
    $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/telephone/ecarter")->assertCreated();
    expect(DB::table('envoi_oppositions_registre')->where('portee', 'telephone')->count())->toBe(1)->and(DB::table('crm_outbound_events')->count())->toBe(0);
    $c = f5Canaux($this);
    expect($c['appel']['etat'])->toBe('oppose')->and($c['sms']['etat'])->toBe('oppose');
    $this->postJson("/api/v1/crm/persons/{$this->cle}/canaux/sms/ecarter")->assertStatus(422);
});

test('aucune route de levée d\'opposition (source)', function () {
    $src = (string) file_get_contents(base_path('routes/api.php'));
    expect($src)->not->toMatch('~canaux[^\n]*(Route::delete|levee|lever)~i');
    expect(collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), '/canaux') && in_array('DELETE', $r->methods(), true)))->toHaveCount(0);
});
