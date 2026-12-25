<?php

/**
 * D1 (recette V1-V2) — annuler une fusion depuis l'écran « Doublons à vérifier ». La liste n'annonce que ce qui s'annule vraiment, au seul
 * compte qui en a le droit ; l'essai à blanc dit ce qui reviendrait ; et rien de posé DEPUIS la fusion (refus, rebond, trace) ne se perd.
 * Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Contacts\GestesContact;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Doublons\RefusFusion;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\RefusDesFiches;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DAA_ADRESSE = 'zed@zz-annuler.example.invalid';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->ws = F::espace('zz-annuler');
    $this->garde = F::fiche($this->ws, 'ZZ Gardee', ['postcode' => '69200']);
    $this->absorbee = F::sansSiren($this->ws, 'ZZ Absorbee', ['postcode' => '69200', 'phone' => '+33 4 00 00 00 20']);
    $this->seule = F::contact($this->ws, $this->absorbee, 'Zoe', 'ZZSEULE');
    // Homonymes : celle de la gardée n'a ni adresse ni numéro, la fusion les lui recopie.
    $this->jumelleGarde = F::contact($this->ws, $this->garde, 'Zed', 'ZZJUMEAU', ['person_key' => hash('sha256', 'zz-zed')]);
    $this->jumelleAbsorbee = F::contact($this->ws, $this->absorbee, 'Zed', 'ZZJUMEAU', ['email' => DAA_ADRESSE, 'email_status' => 'valid', 'phone' => '+33 6 00 00 00 21']);
    $this->fusion = daaFusionner($this->ws, $this->garde, $this->absorbee);
    $this->annuler = fn (?int $fusion = null, array $corps = []) => $this->postJson('/api/v1/doublons/fusions/' . ($fusion ?? $this->fusion) . '/annuler', $corps);
});

function daaFusionner(string $ws, int $garde, int $absorbee): int
{
    return WorkspaceContext::run($ws, fn (): int => app(FusionFiches::class)->fusionner($ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
}

function daaCompte(string $ws, string $role): User
{
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@example.invalid', 'name' => 'ZZ ' . $role,
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $user->assignRole($role);

    return $user;
}

/** L'organisation de cette fiche refuse tout contact, à cette date. */
function daaOpposer(string $ws, int $fiche, DateTimeInterface $le): void
{
    $siren = (string) DB::table('companies')->where('id', $fiche)->value('siren');
    DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'organisation', 'empreinte' => RegistreOppositionManuel::empreinte($siren),
        'valeur' => $siren, 'motif' => 'test', 'auteur' => 'test', 'cree_le' => $le]);
}

function daaCorbeille(int $fiche): bool
{
    return DB::table('companies')->where('id', $fiche)->value('deleted_at') !== null;
}

test('la liste annonce la fusion annulable à qui peut supprimer, et à lui seul', function () {
    foreach (['viewer', 'operator'] as $role) {
        $this->actingAs(daaCompte($this->ws, $role));
        $this->getJson('/api/v1/doublons')->assertOk()->assertJsonMissingPath('meta.fusions_recentes');
        ($this->annuler)()->assertForbidden();
    }
    expect(daaCorbeille($this->absorbee))->toBeTrue();

    foreach (['admin', 'owner'] as $role) {
        $this->actingAs(daaCompte($this->ws, $role));
        $this->getJson('/api/v1/doublons')->assertOk()->assertJsonCount(1, 'meta.fusions_recentes')
            ->assertJsonPath('meta.fusions_recentes.0.id', $this->fusion)
            ->assertJsonPath('meta.fusions_recentes.0.garde', 'ZZ Gardee')
            ->assertJsonPath('meta.fusions_recentes.0.absorbee', 'ZZ Absorbee');
    }
});

test('annuler rend les deux fiches et leurs personnes ; une seconde fois : refus dit', function () {
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)()->assertOk()->assertJsonPath('ok', true)->assertJsonPath('bilan.remis', 1)->assertJsonPath('bilan.non_retrouves', 0);

    expect(daaCorbeille($this->absorbee))->toBeFalse()
        ->and(DB::table('contacts')->where('id', $this->seule)->value('company_id'))->toBe($this->absorbee)
        ->and(DB::table('fusions_fiches')->where('id', $this->fusion)->value('annulee_par'))->toBe('console');
    $this->getJson('/api/v1/doublons')->assertJsonPath('meta.fusions_recentes', []);
    ($this->annuler)()->assertStatus(409)->assertJsonPath('error', 'deja_annulee');
});

test('l’essai à blanc dit ce qui reviendrait et n’écrit rien', function () {
    $this->actingAs(daaCompte($this->ws, 'admin'));
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['phone' => '+33 6 00 00 00 99']); // corrigé depuis la fusion

    ($this->annuler)(null, ['a_blanc' => true])->assertOk()
        ->assertJsonPath('bilan.remis', 1)->assertJsonPath('bilan.champs_modifies_depuis', 1);

    expect(daaCorbeille($this->absorbee))->toBeTrue()
        ->and(DB::table('fusions_fiches')->where('id', $this->fusion)->value('annulee_at'))->toBeNull();
    ($this->annuler)(null, ['a_blanc' => 'peut-être'])->assertStatus(422);
});

test('une fusion d’un autre espace, inconnue, ou un numéro illisible : 404', function () {
    $this->actingAs(daaCompte(F::espace('zz-ailleurs'), 'owner'));
    ($this->annuler)()->assertNotFound();
    $this->getJson('/api/v1/doublons')->assertOk()->assertJsonPath('meta.fusions_recentes', []);
    $this->postJson('/api/v1/doublons/fusions/99999999999999999999/annuler')->assertNotFound();
    $this->postJson('/api/v1/doublons/fusions/abc/annuler')->assertNotFound();
    expect(daaCorbeille($this->absorbee))->toBeTrue();
});

test('ce qui ne s’annule pas n’est pas annoncé, et la route le refuse', function (string $cas, string $raison) {
    $this->actingAs(daaCompte($this->ws, 'admin'));
    match ($cas) {
        'fiche absorbée restaurée à la main' => DB::table('companies')->where('id', $this->absorbee)->update(['deleted_at' => null]),
        'fiche gardée fusionnée à son tour' => $seconde = daaFusionner($this->ws, F::sansSiren($this->ws, 'ZZ Tierce'), $this->garde),
        'organisation opposée depuis' => daaOpposer($this->ws, $this->garde, now()->addMinute()),
    };

    expect(array_column($this->getJson('/api/v1/doublons')->assertOk()->json('meta.fusions_recentes'), 'id'))->toBe(isset($seconde) ? [$seconde] : []);
    foreach ([['a_blanc' => true], []] as $corps) {
        ($this->annuler)(null, $corps)->assertStatus(409)->assertJsonPath('error', $raison);
    }
    expect(DB::table('fusions_fiches')->where('id', $this->fusion)->value('annulee_at'))->toBeNull();

    if (isset($seconde)) { // la plus récente d'abord : la première redevient annulable
        ($this->annuler)($seconde)->assertOk();
        ($this->annuler)()->assertOk();
        expect(daaCorbeille($this->absorbee))->toBeFalse();
    }
})->with([
    ['fiche absorbée restaurée à la main', 'absorbee_modifiee'],
    ['fiche gardée fusionnée à son tour', 'gardee_a_la_corbeille'],
    ['organisation opposée depuis', 'opposition_depuis'],
]);

test('TÉMOIN : une organisation opposée AVANT la fusion n’empêche pas de l’annuler', function () {
    daaOpposer($this->ws, $this->garde, now()->subDay());
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)()->assertOk();
});

test('un refus posé depuis la fusion sur la personne gardée ferme aussi celle qui revient', function (string $geste) {
    $ws = $this->ws;
    // Le cas dur : le refus ne tient qu'à la fiche, aucune coordonnée commune ne le porte.
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => null, 'phone' => null]);
    WorkspaceContext::run($ws, fn () => match ($geste) {
        'téléphone' => app(CanauxContact::class)->ecarter($ws, hash('sha256', 'zz-zed'), 'telephone', 'test'),
        'marque seule' => EcartTelephone::marquerFiche($ws, $this->jumelleGarde),
        'presse' => DB::table('contacts')->where('id', $this->jumelleGarde)->update(['metadata' => DB::raw("metadata || jsonb_build_object('opposition_presse_le', '" . now('Europe/Paris')->toDateString() . "')")]),
        'mise à l’écart' => MiseAEcart::contacts([$this->jumelleGarde], 'opposition'),
    });
    $this->actingAs(daaCompte($ws, 'admin'));

    ($this->annuler)()->assertOk()->assertJsonPath('bilan.refus_suivis', 1);

    $revenue = DB::table('contacts')->where('id', $this->jumelleAbsorbee)->first();
    expect($revenue->phone)->toBe('+33 6 00 00 00 21'); // rien n'est effacé
    if ($geste === 'mise à l’écart') {
        expect($revenue->deleted_at)->not->toBeNull()->and(json_decode($revenue->metadata, true))->toHaveKeys(['mis_a_l_ecart_le', 'motif']);
    } else {
        expect(WorkspaceContext::run($ws, fn () => app(StatutTelephone::class)->pourContacts($ws, [$this->jumelleAbsorbee])))->toBe([$this->jumelleAbsorbee => StatutTelephone::OPPOSE]);
    }
})->with(['téléphone', 'marque seule', 'presse', 'mise à l’écart']);

test('TÉMOIN : un refus d’avant la fusion, ou aucun refus, ne ferme pas la personne qui revient', function (?string $le) {
    if ($le !== null) {
        DB::table('contacts')->where('id', $this->jumelleGarde)->update(['metadata' => DB::raw("metadata || '{\"telephone_ecarte_le\": \"{$le}\"}'"), 'phone' => null]);
    }
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)()->assertOk()->assertJsonPath('bilan.refus_suivis', 0);

    expect(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('metadata'))->not->toContain('telephone_ecarte_le');
})->with(['avant' => ['2026-01-05'], 'aucun' => [null]]);

test('une désinscription ou un rebond reçu depuis la fusion reste attaché à l’adresse qui revient', function (string $type) {
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $fichier = tempnam(sys_get_temp_dir(), 'daa');
    file_put_contents($fichier, json_encode(['type' => $type, 'email' => DAA_ADRESSE, 'campagne' => 'zz', 'date' => now()->toIso8601String()]) . "\n");
    expect(Artisan::call('crm:campagne:retours', ['file' => $fichier]))->toBe(0);
    unlink($fichier);
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)()->assertOk();

    $revenue = DB::table('contacts')->where('id', $this->jumelleAbsorbee)->first(['email', 'email_status']);
    expect($revenue->email)->toBe(DAA_ADRESSE)
        ->and((new StatutOpposition)->pourLignes($this->ws, [['email' => $revenue->email, 'siren' => null]])[0]['opposee'])->toBeTrue();
    if ($type === 'rebond_dur') {
        expect($revenue->email_status)->toBe('invalid')
            ->and(DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte(DAA_ADRESSE))->exists())->toBeTrue();
    }
})->with(['desinscription', 'rebond_dur']);

test('un échange noté depuis la fusion est gardé, sur la fiche où il a été écrit', function () {
    $note = (int) DB::table('activities')->insertGetId(['workspace_id' => $this->ws, 'type' => 'note', 'kind' => 'note', 'subject_type' => 'company', 'subject_id' => $this->garde, 'created_at' => now()]);
    $ajoutee = F::contact($this->ws, $this->garde, 'Zia', 'ZZAJOUTEE');
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)()->assertOk();

    expect(DB::table('activities')->where('id', $note)->value('subject_id'))->toBe($this->garde)
        ->and(DB::table('contacts')->where('id', $ajoutee)->value('company_id'))->toBe($this->garde);
});

/** @return array{opposee: bool, motifs: list<string>} */
function daaStatut(string $ws, int $contact): array
{
    return (new StatutOpposition)->pourLignes($ws, [['email' => DB::table('contacts')->where('id', $contact)->value('email'), 'siren' => null]])[0];
}

/** Un retour de campagne à cette adresse, par la vraie commande. */
function daaRetour(string $ws, string $type, string $adresse): void
{
    config(['crm.ingest.business_workspace' => F::slug($ws)]);
    $fichier = tempnam(sys_get_temp_dir(), 'daa');
    file_put_contents($fichier, json_encode(['type' => $type, 'email' => $adresse, 'campagne' => 'zz', 'date' => now()->toIso8601String()]) . "\n");
    expect(Artisan::call('crm:campagne:retours', ['file' => $fichier]))->toBe(0);
    unlink($fichier);
}

function daaAnnuler(string $ws, int $fusion, bool $aBlanc = false): array
{
    return WorkspaceContext::run($ws, fn (): array => app(FusionFiches::class)->annuler($ws, $fusion, 'test', $aBlanc));
}

const DAA_NEUVE = 'zed.neuf@zz-annuler.example.invalid';

test('adresse corrigée depuis la fusion, puis opposée : la personne qui revient est fermée aussi, sous son ancienne adresse', function (string $voie) {
    $r = WorkspaceContext::run($this->ws, fn (): array => (new GestesContact)->modifier($this->ws, $this->jumelleGarde, ['email' => DAA_NEUVE]));
    expect($r['etat'])->toBe('ok');
    $voie === 'registre'
        ? WorkspaceContext::run($this->ws, fn () => app(RegistreOppositionManuel::class)->inscrire($this->ws, 'adresse', DAA_NEUVE, 'test', 'test'))
        : daaRetour($this->ws, $voie, DAA_NEUVE);
    expect(daaStatut($this->ws, $this->jumelleAbsorbee)['opposee'])->toBeFalse(); // témoin
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)(null, ['a_blanc' => true])->assertOk()->assertJsonPath('bilan.refus_suivis', 1);
    expect(daaStatut($this->ws, $this->jumelleAbsorbee)['opposee'])->toBeFalse(); // à blanc : rien d'écrit
    ($this->annuler)()->assertOk()->assertJsonPath('bilan.refus_suivis', 1);

    expect(daaStatut($this->ws, $this->jumelleAbsorbee)['opposee'])->toBeTrue()
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('email'))->toBe(DAA_ADRESSE)
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('deleted_at'))->toBeNull()
        ->and(daaStatut($this->ws, $this->seule)['opposee'])->toBeFalse();
})->with(['desinscription', 'plainte', 'registre']);

test('adresse déjà opposée saisie par erreur pendant la fusion, puis corrigée : personne n’a refusé, rien ne se ferme', function (string $portee, string $ensuite, bool $chaine) {
    $faute = 'autre@zz-oppose.example.invalid'; // celle de quelqu'un d'autre, opposée avant
    WorkspaceContext::run($this->ws, fn () => app(RegistreOppositionManuel::class)->inscrire($this->ws, $portee, $portee === 'domaine' ? 'zz-oppose.example.invalid' : $faute, 'test', 'test'));
    $gardee = $this->jumelleGarde;
    $fusions = [$this->fusion];
    if ($chaine) {
        $c = F::sansSiren($this->ws, 'ZZ Haute', ['postcode' => '69200']);
        $gardee = F::contact($this->ws, $c, 'Zed', 'ZZJUMEAU', ['person_key' => hash('sha256', 'zz-zed-haut')]);
        array_unshift($fusions, daaFusionner($this->ws, $c, $this->garde));
    }
    config(['crm.console_v2' => true, 'crm.ingest.business_workspace' => F::slug($this->ws)]);
    $this->actingAs(daaCompte($this->ws, 'admin'));
    foreach ([$faute, $ensuite] as $email) {
        $this->patchJson("/api/v1/crm/contacts/{$gardee}", ['email' => $email])->assertOk()->assertJsonPath('data.opposition.opposee', $email === $faute);
    }

    foreach ($fusions as $fusion) {
        ($this->annuler)($fusion)->assertOk()->assertJsonPath('bilan.refus_suivis', 0);
    }
    foreach ([DAA_ADRESSE, $ensuite] as $email) {
        expect((new StatutOpposition)->pourLignes($this->ws, [['email' => $email, 'siren' => null]])[0]['opposee'])->toBeFalse($email);
    }
})->with(['adresse', 'domaine'])->with(['la bonne remise' => [DAA_ADRESSE], 'une troisième' => [DAA_NEUVE]])->with(['simple' => [false], 'chaîne' => [true]]);

test('refus enregistré pendant l’annulation : relu juste avant de valider', function (string $qui) {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE]);
    $fait = false;
    DB::listen(function ($requete) use (&$fait, $qui) {
        if ($fait || ! str_starts_with($requete->sql, 'UPDATE companies SET deleted_at = NULL')) {
            return;
        }
        $fait = true;
        $qui === 'organisation' ? daaOpposer($this->ws, $this->garde, now()->addMinute()) : app(RegistreOppositionManuel::class)->inscrire($this->ws, 'adresse', DAA_NEUVE, 'test', 'test');
    });

    if ($qui === 'organisation') {
        expect(fn () => daaAnnuler($this->ws, $this->fusion))->toThrow(RefusFusion::class, RefusFusion::MESSAGES['opposition_depuis'])
            ->and(daaCorbeille($this->absorbee))->toBeTrue();
    } else {
        expect(daaAnnuler($this->ws, $this->fusion)['refus_suivis'])->toBe(1)->and(daaStatut($this->ws, $this->jumelleAbsorbee)['opposee'])->toBeTrue();
    }
    expect($fait)->toBeTrue();
})->with(['organisation', 'personne']);

test('personne retirée à la main de la fiche gardée : l’annulation annonce qu’elle revient, sans rien fermer', function (bool $ecartee) {
    WorkspaceContext::run($this->ws, fn () => (new GestesContact)->retirer($this->ws, $this->jumelleGarde, 'test'));
    if ($ecartee) { // TÉMOIN : elle a refusé, elle ne revient pas
        DB::table('contacts')->where('id', $this->jumelleGarde)->update(['metadata' => DB::raw("metadata || jsonb_build_object('mis_a_l_ecart_le', '" . now('Europe/Paris')->toDateString() . "')")]);
    }
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)(null, ['a_blanc' => true])->assertOk()->assertJsonPath('bilan.personnes_retirees', $ecartee ? 0 : 1);
    ($this->annuler)()->assertOk()->assertJsonPath('bilan.refus_suivis', $ecartee ? 1 : 0);
    expect(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('deleted_at') !== null)->toBe($ecartee);
})->with(['retirée' => [false], 'témoin : mise à l’écart' => [true]]);

test('TÉMOIN : un rebond à l’adresse corrigée ne concerne que cette adresse', function () {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE]);
    daaRetour($this->ws, 'rebond_dur', DAA_NEUVE);

    expect(daaAnnuler($this->ws, $this->fusion)['refus_suivis'])->toBe(0)
        ->and(daaStatut($this->ws, $this->jumelleAbsorbee)['opposee'])->toBeFalse();
});

test('oppositions illisibles : l’annulation est refusée, avec un message clair, et rien n’est écrit', function (string $table) {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE, 'linkedin_url' => 'https://www.linkedin.com/in/zz-illisible']);
    $this->actingAs(daaCompte($this->ws, 'admin'));
    DB::statement("ALTER TABLE {$table} RENAME TO zz_cachee");

    ($this->annuler)()->assertStatus(409)->assertJsonPath('error', 'oppositions_illisibles')
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'pas pu être lues') && str_contains($m, 'rien n\'a été fait'));

    expect(daaCorbeille($this->absorbee))->toBeTrue();
})->with(['email_suppressions', 'envoi_oppositions_registre', 'envoi_oppositions_linkedin']);

test('chaîne A→B→C, l’organisation du haut s’oppose : A et B ne se rouvrent dans aucun ordre', function (bool $hautDabord) {
    $c = F::fiche($this->ws, 'ZZ Haute', ['postcode' => '69200']);
    DB::table('companies')->where('id', $this->garde)->update(['siren' => null, 'foreign_id' => 'evt:zz-milieu']);
    $haute = daaFusionner($this->ws, $c, $this->garde);
    daaOpposer($this->ws, $c, now()->addMinute());

    foreach ($hautDabord ? [$haute, $this->fusion] : [$this->fusion, $haute] as $fusion) {
        expect(fn () => daaAnnuler($this->ws, $fusion))->toThrow(RefusFusion::class, RefusFusion::MESSAGES['opposition_depuis']);
    }
    expect(daaCorbeille($this->absorbee))->toBeTrue()->and(daaCorbeille($this->garde))->toBeTrue();
})->with(['la plus récente d’abord' => [true], 'la plus ancienne d’abord' => [false]]);

test('chaîne A→B→C, la personne du haut refuse : celles de B et de A reviennent fermées, dans les deux ordres', function (string $refus, bool $hautDabord, bool $jumelleEnB) {
    if (! $jumelleEnB) { // la personne de A passe sur B, puis trouve son homonyme sur C
        daaAnnuler($this->ws, $this->fusion);
        DB::table('contacts')->where('id', $this->jumelleGarde)->update(['last_name' => 'ZZAUTRE']);
        $this->fusion = daaFusionner($this->ws, $this->garde, $this->absorbee);
        expect(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('company_id'))->toBe($this->garde);
    }
    $c = F::sansSiren($this->ws, 'ZZ Haute', ['postcode' => '69200']);
    $enHaut = F::contact($this->ws, $c, 'Zed', 'ZZJUMEAU');
    $haute = daaFusionner($this->ws, $c, $this->garde);
    DB::table('contacts')->where('id', $enHaut)->update(['email' => DAA_NEUVE, 'phone' => null]);
    match ($refus) {
        'mise à l’écart' => WorkspaceContext::run($this->ws, fn () => MiseAEcart::contacts([$enHaut], 'opposition')),
        'téléphone' => WorkspaceContext::run($this->ws, fn () => EcartTelephone::marquerFiche($this->ws, $enHaut)),
        'désinscription' => daaRetour($this->ws, 'desinscription', DAA_NEUVE),
        'aucun' => null,
    };

    foreach ($hautDabord ? [$haute, $this->fusion] : [$this->fusion, $haute] as $fusion) {
        daaAnnuler($this->ws, $fusion);
    }

    expect(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('company_id'))->toBe($this->absorbee);
    foreach ($jumelleEnB ? [$this->jumelleGarde, $this->jumelleAbsorbee] : [$this->jumelleAbsorbee] as $id) {
        $p = DB::table('contacts')->where('id', $id)->first(['email', 'deleted_at']);
        $etat = [
            'ecart' => $p->deleted_at !== null,
            'telephone' => WorkspaceContext::run($this->ws, fn () => app(StatutTelephone::class)->pourContacts($this->ws, [$id]))[$id] === StatutTelephone::OPPOSE,
            'adresse' => daaStatut($this->ws, $id)['opposee'],
        ];
        expect($etat)->toBe([
            'ecart' => $refus === 'mise à l’écart', 'telephone' => $refus === 'téléphone', 'adresse' => $refus === 'désinscription' && $p->email !== null,
        ]);
    }
    expect(daaStatut($this->ws, $this->jumelleAbsorbee)['opposee'])->toBe($refus === 'désinscription');
})->with(['mise à l’écart', 'téléphone', 'désinscription', 'aucun'])->with(['haut d’abord' => [true], 'bas d’abord' => [false]])->with(['homonyme en B' => [true], 'personne déplacée' => [false]]);

test('chaîne trop longue pour être lue : refus, rien d’écrit', function () {
    $haut = $this->garde;
    foreach (range(1, 17) as $i) {
        $suivante = F::sansSiren($this->ws, "ZZ Haute {$i}");
        DB::table('fusions_fiches')->insert(['workspace_id' => $this->ws, 'garde_id' => $suivante, 'absorbee_id' => $haut, 'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()]);
        $haut = $suivante;
        if ($i === 16) {
            daaAnnuler($this->ws, $this->fusion, true); // TÉMOIN : 16 niveaux se lisent
        }
    }

    expect(fn () => daaAnnuler($this->ws, $this->fusion))->toThrow(RefusFusion::class, RefusFusion::MESSAGES['chaine_trop_longue'])
        ->and(daaCorbeille($this->absorbee))->toBeTrue();
});

/** Le même geste sous le rôle de production : sans privilège, la RLS forcée. */
function daaSousRole(Closure $geste): mixed
{
    DB::statement('SET LOCAL ROLE axion_app');
    expect(DB::selectOne('SELECT rolsuper OR rolbypassrls AS libre FROM pg_roles WHERE rolname = current_user')->libre)->toBeFalse();
    $rendu = $geste();
    DB::statement('RESET ROLE');

    return $rendu;
}

test('adresse qui se ferme et que d’autres portent : leur nombre est annoncé, sans nom ; ni la personne elle-même, ni la corbeille, ni un autre espace', function () {
    $ailleurs = F::espace('zz-ailleurs');
    F::contact($ailleurs, F::fiche($ailleurs, 'ZZ Ailleurs'), 'Zoé', 'ZZLOIN', ['email' => DAA_ADRESSE]);
    F::contact($this->ws, $this->garde, 'Zac', 'ZZRETIRE', ['email' => DAA_ADRESSE, 'deleted_at' => now()]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE]);
    $this->actingAs(daaCompte($this->ws, 'admin'));
    ($this->annuler)(null, ['a_blanc' => true])->assertOk()->assertJsonPath('bilan.adresses_partagees', 0); // aucun refus, rien ne se ferme
    daaRetour($this->ws, 'desinscription', DAA_NEUVE);
    ($this->annuler)(null, ['a_blanc' => true])->assertOk()->assertJsonPath('bilan.refus_suivis', 1)->assertJsonPath('bilan.adresses_partagees', 0); // elle seule

    $collegue = F::contact($this->ws, $this->garde, 'Zac', 'ZZCOLLEGUE', ['email' => mb_strtoupper(DAA_ADRESSE)]);
    F::fiche($this->ws, 'ZZ Organisation', ['email_generic' => DAA_ADRESSE]);
    foreach ([['ZZ Journaliste', null], ['ZZ Collegue', $collegue]] as [$nom, $contact]) { // le second est le collègue : compté une fois
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => $nom, 'email' => DAA_ADRESSE, 'contact_id' => $contact, 'created_at' => now(), 'updated_at' => now()]);
    }

    $r = ($this->annuler)(null, ['a_blanc' => true])->assertOk()->assertJsonPath('bilan.adresses_partagees', 3);
    expect($r->getContent())->not->toContain('ZZ')->not->toContain('@');
    expect(daaSousRole(fn (): array => daaAnnuler($this->ws, $this->fusion))['adresses_partagees'])->toBe(3);
    expect(DB::table('contacts')->where('id', $collegue)->first(['deleted_at', 'metadata']))->deleted_at->toBeNull()->metadata->not->toContain('refus'); // l'adresse se ferme, pas sa fiche
});

test('adresse qui se ferme : les écritures que le registre ferme aussi sont comptées, pas les autres', function (string $ecriture, bool $fermee) {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE]);
    daaRetour($this->ws, 'desinscription', DAA_NEUVE);
    $collegue = F::contact($this->ws, $this->garde, 'Zac', 'ZZCOLLEGUE', ['email' => $ecriture]);
    F::fiche($this->ws, 'ZZ Organisation', ['email_generic' => $ecriture]);
    foreach ([['ZZ Journaliste', null], ['ZZ Collegue', $collegue]] as [$nom, $contact]) { // le second est le collègue : compté une fois
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => $nom, 'email' => $ecriture, 'contact_id' => $contact, 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(daaSousRole(fn (): array => daaAnnuler($this->ws, $this->fusion))['adresses_partagees'])->toBe($fermee ? 3 : 0)
        ->and((new StatutOpposition)->pourLignes($this->ws, [['email' => $ecriture, 'siren' => null]])[0]['opposee'])->toBe($fermee); // le nombre dit ce que le registre ferme
})->with(['alias' => ['zed+presse@zz-annuler.example.invalid', true], 'majuscules et alias' => ['ZED+X@zz-annuler.example.invalid', true], 'point final' => ['zed@zz-annuler.example.invalid.', true],
    'espace insécable' => ["zed@zz-annuler.example.invalid\u{00A0}", true], 'témoin : une autre personne' => ['zoed@zz-annuler.example.invalid', false], 'témoin : un autre domaine' => ['zed@zz-annuler.example.invalid.test', false]]);

test('migration des index pas encore passée (fonction absente) : l’annulation marche, à blanc et pour de vrai, avec le même nombre', function () {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE]);
    daaRetour($this->ws, 'desinscription', DAA_NEUVE);
    F::contact($this->ws, $this->garde, 'Zac', 'ZZCOLLEGUE', ['email' => 'ZED+presse@zz-annuler.example.invalid']);
    F::contact($this->ws, $this->garde, 'Zac', 'ZZRETIRE', ['email' => DAA_ADRESSE, 'deleted_at' => now()]);
    F::contact($this->ws, $this->garde, 'Zoé', 'ZZAUTRE', ['email' => 'zoed@zz-annuler.example.invalid']);
    F::fiche($this->ws, 'ZZ Organisation', ['email_generic' => DAA_ADRESSE . '.']);
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => 'ZZ Journaliste', 'email' => DAA_ADRESSE, 'created_at' => now(), 'updated_at' => now()]);
    $compter = fn (bool $aBlanc): int => daaSousRole(fn (): array => daaAnnuler($this->ws, $this->fusion, $aBlanc))['adresses_partagees'];
    expect($compter(true))->toBe(3); // la fonction est là

    DB::statement('DROP FUNCTION public.fiches_a_l_adresse(uuid, text[])');
    expect($compter(true))->toBe(3)->and($compter(false))->toBe(3)
        ->and(DB::table('fusions_fiches')->where('id', $this->fusion)->value('annulee_at'))->not->toBeNull();
});

test('adresse à alias qui se ferme : la même sans alias, ou avec un autre, reste ouverte et n’est pas comptée', function () {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE]);
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['email' => 'zed+perso@zz-annuler.example.invalid']);
    daaRetour($this->ws, 'desinscription', DAA_NEUVE);
    foreach (['zed+perso@zz-annuler.example.invalid.', DAA_ADRESSE, 'zed+autre@zz-annuler.example.invalid'] as $i => $email) {
        F::contact($this->ws, $this->garde, 'Zac', "ZZCOLLEGUE{$i}", ['email' => $email]);
    }
    expect(daaAnnuler($this->ws, $this->fusion)['adresses_partagees'])->toBe(1);
});

const DAA_PROFIL = 'https://www.linkedin.com/in/zz-refus-fictif';

function daaRefuserProfil(string $ws, string $profil = DAA_PROFIL): void
{
    (new RegistreOppositionLinkedin)->inscrire($ws, $profil, 'test fictif', 'test', 'manuel');
}

/** Le refus par profil ferme-t-il cette personne : son profil, son adresse, son numéro (sorties de sa fiche) ? */
function daaFermeeParProfil(string $ws, int $contact): array
{
    $c = DB::table('contacts')->where('id', $contact)->first(['email', 'phone', 'linkedin_url', 'company_id']);
    $refus = WorkspaceContext::run($ws, fn () => RefusDesFiches::lire($ws, [$c->company_id]));

    return [(new StatutOpposition)->liensRefuses($ws, [$c->linkedin_url]) !== [], $c->email === null || daaStatut($ws, $contact)['opposee'], $c->phone === null || $refus->numero($c->phone, [$c->company_id])];
}

test('refus par le profil LinkedIn de la personne gardée : celle qui revient est fermée partout, une collègue non', function (?string $sien) {
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['linkedin_url' => $sien]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['linkedin_url' => DAA_PROFIL, 'email' => null, 'phone' => null]);
    DB::table('contacts')->where('id', $this->seule)->update(['linkedin_url' => 'https://www.linkedin.com/in/zz-collegue', 'email' => 'zoe@zz-annuler.example.invalid', 'phone' => '+33 6 00 00 00 22']);
    daaRefuserProfil($this->ws);
    $this->actingAs(daaCompte($this->ws, 'admin'));

    ($this->annuler)(null, ['a_blanc' => true])->assertOk()->assertJsonPath('bilan.refus_suivis', 1);
    expect(daaSousRole(fn (): array => daaAnnuler($this->ws, $this->fusion))['refus_suivis'])->toBe(1);

    expect(daaFermeeParProfil($this->ws, $this->jumelleAbsorbee))->toBe([true, true, true])
        ->and(daaFermeeParProfil($this->ws, $this->seule))->toBe([false, false, false])
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('linkedin_url'))->toBe($sien ?? DAA_PROFIL);
})->with(['sans profil' => [null], 'avec un autre profil' => ['https://www.linkedin.com/in/zz-ancien-fictif']]);

test('profil recopié par la fusion puis refusé : la personne gardée ne le perd pas, son refus non plus', function (bool $refuse) {
    daaAnnuler($this->ws, $this->fusion);
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['linkedin_url' => DAA_PROFIL, 'email' => null, 'phone' => null]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => DAA_NEUVE, 'phone' => '+33 6 00 00 00 23']);
    $fusion = daaFusionner($this->ws, $this->garde, $this->absorbee);
    expect(DB::table('contacts')->where('id', $this->jumelleGarde)->value('linkedin_url'))->toBe(DAA_PROFIL);
    if ($refuse) {
        daaRefuserProfil($this->ws);
    }

    daaAnnuler($this->ws, $fusion);

    expect(daaFermeeParProfil($this->ws, $this->jumelleGarde)[0])->toBe($refuse)
        ->and(daaFermeeParProfil($this->ws, $this->jumelleGarde)[2])->toBe($refuse)
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->value('linkedin_url'))->toBe($refuse ? DAA_PROFIL : null); // TÉMOIN : sans refus, retiré
})->with(['refusé' => [true], 'témoin' => [false]]);

test('chaîne A→B→C, le profil LinkedIn du haut est refusé : B et A reviennent fermées, dans les deux ordres', function (bool $hautDabord, ?string $profilDeB) {
    $c = F::sansSiren($this->ws, 'ZZ Haute', ['postcode' => '69200']);
    $enHaut = F::contact($this->ws, $c, 'Zed', 'ZZJUMEAU', ['linkedin_url' => DAA_PROFIL]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['linkedin_url' => $profilDeB]);
    $haute = daaFusionner($this->ws, $c, $this->garde);
    DB::table('contacts')->where('id', $enHaut)->update(['email' => DAA_NEUVE, 'phone' => null]);
    daaRefuserProfil($this->ws);

    foreach ($hautDabord ? [$haute, $this->fusion] : [$this->fusion, $haute] as $fusion) {
        daaAnnuler($this->ws, $fusion);
    }

    foreach ([$this->jumelleGarde, $this->jumelleAbsorbee] as $id) {
        expect(daaFermeeParProfil($this->ws, $id))->toBe([true, true, true]);
    }
})->with(['haut d’abord' => [true], 'bas d’abord' => [false]])->with(['B sans profil' => [null], 'B avec un autre' => ['https://www.linkedin.com/in/zz-milieu-fictif']]);
