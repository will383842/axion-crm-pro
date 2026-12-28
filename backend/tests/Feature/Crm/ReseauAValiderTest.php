<?php

/**
 * MC-06 — l'API « À valider » : file, détail, valider, refuser, annuler un lot, journal. Données fictives.
 * Rôle owner sur CHAQUE route · fermé tant que la réception l'est · 409 situation_changee, opposee, doublon_certain · double clic ·
 * sélection multiple sous un même lot · « Transmis par » sans référence technique, jamais copié · autre espace = 404.
 */

use App\Crm\FichesProtegees;
use App\Crm\Ingest\NomApporteur;
use App\Crm\Ingest\SituationEnrichissement;
use App\Crm\Opposition\EcartTelephone;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MC06 = '/api/v1/crm/reseau/a-valider';

beforeEach(function (): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = B::espace();
    $this->owner = B::compte($this->ws);
    $this->actingAs($this->owner);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Valide avec l'empreinte affichée à l'instant.
 *
 * @param  array<string, mixed>  $corps
 */
function mc06Valider(TestCase $t, int $id, array $corps = []): TestResponse
{
    $empreinte = $t->getJson(MC06 . "/{$id}")->assertOk()->json('data.empreinte');

    return $t->postJson(MC06 . "/{$id}/valider", $corps + ['action' => 'creer', 'empreinte' => $empreinte]);
}

/** @return list<array{0: string, 1: string, 2: array<string, mixed>}> les sept routes */
function mc06Routes(int $id, string $lot): array
{
    return [
        ['GET', MC06, []], ['GET', MC06 . "/{$id}", []], ['GET', MC06 . '/journal', []],
        ['POST', MC06 . "/{$id}/valider", ['action' => 'creer', 'empreinte' => str_repeat('a', 64)]],
        ['POST', MC06 . "/{$id}/coordonnees", []], ['POST', MC06 . "/{$id}/refuser", []], ['POST', MC06 . "/lots/{$lot}/annuler", ['apercu' => false]],
    ];
}

it('les sept routes existent, et aucune autre ne les complète sans être essayée ici', function (): void {
    $reelles = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'reseau/a-valider'));
    expect($reelles)->toHaveCount(count(mc06Routes(1, 'x')))
        ->and($reelles->every(fn ($r) => in_array('POST', $r->methods(), true) === in_array('permission:companies.update', $r->gatherMiddleware(), true)))->toBeTrue();
});

it('403 pour tout autre rôle, sur CHAQUE route, même fermée, et rien n\'est écrit', function (?string $role, bool $ouverte): void {
    $enr = B::file($this->ws);
    config(['crm.ingest.reseau_enrichissements_enabled' => $ouverte]);
    $avant = B::photo($this->ws);
    $compte = B::compte($this->ws, $role ?? 'viewer');
    if ($role === null) {
        setPermissionsTeamId($this->ws);
        $compte->syncRoles([]);
    }
    $this->actingAs($compte);
    foreach (mc06Routes($enr, (string) Str::uuid()) as [$methode, $url, $corps]) {
        $this->json($methode, $url, $corps)->assertForbidden();
    }
    expect(B::photo($this->ws))->toBe($avant);
})->with(['admin', 'operator', 'viewer', 'aucun rôle' => [null]])->with(['ouverte' => [true], 'fermée' => [false]]);

it('owner d\'un AUTRE espace : 403 ici tant qu\'il n\'est pas owner de l\'espace courant', function (): void {
    $enr = B::file($this->ws);
    $etranger = B::compte(B::espace());
    $etranger->forceFill(['current_workspace_id' => $this->ws])->save();
    $this->actingAs($etranger->fresh())->getJson(MC06 . "/{$enr}")->assertForbidden();
});

it('tout refuse tant que la réception est fermée', function (string $cle, mixed $valeur): void {
    $enr = B::file($this->ws);
    config([$cle => $valeur]);
    $avant = B::photo($this->ws);
    foreach (mc06Routes($enr, (string) Str::uuid()) as [$methode, $url, $corps]) {
        $this->json($methode, $url, $corps)->assertStatus(503)->assertExactJson(['erreur' => 'canal_ferme', 'message' => 'La réception des contacts transmis par les apporteurs est fermée.']);
    }
    expect(B::photo($this->ws))->toBe($avant);
})->with([
    'drapeau fermé' => ['crm.ingest.reseau_enrichissements_enabled', false],
    'charge hors-portée' => ['crm.ingest.reseau_enrichissements_charge_classement', 'hors-portee'],
]);

it('hors de l\'espace : 404 sur chaque route à identifiant', function (): void {
    $autre = B::espace();
    $enr = B::file($autre);
    $this->actingAs(B::compte($autre));
    $lot = (string) mc06Valider($this, $enr)->assertOk()->json('lot_id');
    $avant = B::photo($autre);
    $this->actingAs($this->owner);
    foreach (array_filter(mc06Routes($enr, $lot), fn (array $r): bool => preg_match('~^/(\d+|lots)~', substr($r[1], strlen(MC06))) === 1) as [$methode, $url, $corps]) {
        $this->json($methode, $url, $corps)->assertNotFound();
    }
    $this->getJson(MC06 . '/journal')->assertOk()->assertJsonPath('meta.total', 0);
    expect(B::photo($autre))->toBe($avant);
});

it('la file : à traiter par défaut, filtres statut et type, pagination, aucune trace de l\'apporteur', function (): void {
    foreach (range(1, 3) as $i) {
        B::file($this->ws, ['recu_le' => now()->subHours(4 - $i)]);
    }
    B::file($this->ws, ['statut' => 'a_arbitrer', 'action_proposee' => 'a_arbitrer'], null);
    B::file($this->ws, ['statut' => 'remplacee']);
    $r = $this->getJson(MC06 . '?per_page=2')->assertOk();
    expect($r->json('meta'))->toBe(['total' => 4, 'per_page' => 2, 'page' => 1])->and($r->json('data'))->toHaveCount(2)
        ->and($r->json('data.0.entreprise'))->toBe('Exemple SAS')->and($r->json('data.0.personne'))->toBe('Jeanne Exemple')
        ->and($r->getContent())->not->toContain('apporteur:');
    $this->getJson(MC06 . '?per_page=2&page=2')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson(MC06 . '?statut=remplacee')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson(MC06 . '?type=entreprise')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson(MC06 . '?statut=inconnu')->assertStatus(422);
});

it('le détail : avant puis après, fiches candidates, « Transmis par » lu à l\'affichage', function (): void {
    B::apporteur();
    $id = B::fiche($this->ws, ['denomination' => 'Ancien Nom', 'city' => null, 'postcode' => '75000']);
    $contact = B::contact($this->ws, $id, ['phone' => '0600000009']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $d = $this->getJson(MC06 . "/{$enr}")->assertOk()->json('data');
    $champs = fn (array $c): array => array_column(array_map(fn (array $l): array => ['champ' => $l['champ'], 'v' => [$l['avant'], $l['transmis'], $l['apres'], $l['effet']]], $c['champs']), 'v', 'champ');
    expect($d['transmis_par'])->toBe('Apporteur inconnu')
        ->and($d['entreprises_candidates'][0]['id'])->toBe($id)->and($d['entreprises_candidates'][0]['motif'])->toBe('meme_siren')
        ->and($champs($d['entreprises_candidates'][0]))->toBe([
            'entreprise.siren' => [B::SIREN, B::SIREN, B::SIREN, 'identique'],
            'entreprise.denomination' => ['Ancien Nom', 'Exemple SAS', 'Ancien Nom', 'conflit'],
            'entreprise.code_postal' => ['75000', '75000', '75000', 'identique'],
            'entreprise.ville' => [null, 'Paris', 'Paris', 'rempli'],
            'entreprise.site_web' => [null, 'https://exemple.test', 'https://exemple.test', 'rempli'],
        ])
        ->and($champs($d['personnes_candidates'][0])['personne.telephone'])->toBe(['0600000009', '0600000000', '0600000009', 'conflit'])
        ->and($champs($d['personnes_candidates'][0])['personne.email'])->toBe([null, 'jeanne@exemple.test', 'jeanne@exemple.test', 'rempli']);
    // Ce que l'écran annonce est ce que la validation fait.
    mc06Valider($this, $enr, ['action' => 'mettre_a_jour'])->assertOk();
    $f = B::lire($this->ws, 'companies', ['id' => $id]);
    $c = B::lire($this->ws, 'contacts', ['id' => $contact]);
    expect([$f->denomination, $f->postcode, $f->city, $f->website])->toBe(['Ancien Nom', '75000', 'Paris', 'https://exemple.test'])
        ->and([$c->phone, $c->email])->toBe(['0600000009', 'jeanne@exemple.test']);
});

it('« Transmis par » : aucun nom connu du CRM = libellé neutre, jamais la référence ; owner seulement ; jamais écrit nulle part', function (): void {
    $enr = B::file($this->ws);
    $this->getJson(MC06 . "/{$enr}")->assertOk()->assertJsonPath('data.transmis_par', 'Apporteur inconnu');
    B::apporteur();
    expect($this->getJson(MC06 . "/{$enr}")->assertOk()->assertJsonPath('data.transmis_par', 'Apporteur inconnu')->getContent())->not->toContain(B::APPORTEUR);
    mc06Valider($this, $enr)->assertOk();
    $f = B::lire($this->ws, 'companies', ['siren' => B::SIREN]);
    $traces = json_encode([$f, B::lire($this->ws, 'contacts', ['company_id' => $f->id]), B::lire($this->ws, 'contacts_provenances_tiers', ['workspace_id' => $this->ws]),
        B::dans($this->ws, fn () => DB::table('reseau_enrichissements_journal')->get()), DB::table('audit_logs')->get(), DB::table('business_events')->get()], JSON_UNESCAPED_SLASHES);
    expect($traces)->not->toContain(B::APPORTEUR);
    foreach (['admin', 'viewer'] as $role) {
        expect(fn () => app(NomApporteur::class)->pour(B::compte($this->ws, $role)))->toThrow(AuthorizationException::class);
    }
});

it('sous le rôle applicatif (RLS) : l\'espace de travail ne voit aucun apporteur, et « Transmis par » n\'en sort pas', function (): void {
    $reseau = B::apporteur();
    $this->owner->hasRole('owner');
    B::sousRls(function () use ($reseau): void {
        B::dans($this->ws, function () use ($reseau): void {
            // Témoin : depuis l'espace de travail, la RLS cache l'apporteur.
            expect(DB::table('reseau_apporteurs')->where('workspace_id', $reseau)->count())->toBe(0)
                ->and(app(NomApporteur::class)->pour($this->owner))->toBe('Apporteur inconnu')
                ->and(WorkspaceContext::current())->toBe($this->ws)
                ->and(DB::table('reseau_apporteurs')->count())->toBe(0);
        });
    });
});

it('sous le rôle applicatif (RLS) : tout le parcours, du détail à l\'annulation', function (): void {
    B::apporteur();
    $enr = B::file($this->ws);
    B::sousRls(function () use ($enr): void {
        $this->getJson(MC06)->assertOk()->assertJsonPath('meta.total', 1);
        $lot = mc06Valider($this, $enr)->assertOk()->json('lot_id');
        $this->getJson(MC06 . '/journal')->assertOk()->assertJsonPath('data.0.lot_id', $lot)->assertJsonPath('data.0.annulable', true);
        $this->postJson(MC06 . "/lots/{$lot}/annuler", ['apercu' => false])->assertOk()->assertJsonCount(2, 'corbeille');
    });
});

it('double clic : une seule écriture', function (): void {
    $enr = B::file($this->ws);
    $corps = ['action' => 'creer', 'empreinte' => $this->getJson(MC06 . "/{$enr}")->json('data.empreinte')];
    $this->postJson(MC06 . "/{$enr}/valider", $corps)->assertOk();
    $avant = B::photo($this->ws);
    $this->postJson(MC06 . "/{$enr}/valider", $corps)->assertStatus(409)->assertJsonPath('erreur', 'situation_changee');
    $this->postJson(MC06 . "/{$enr}/refuser")->assertStatus(409)->assertJsonPath('erreur', 'situation_changee');
    expect(B::photo($this->ws))->toBe($avant)->and(B::dans($this->ws, fn () => DB::table('companies')->count()))->toBe(1);
});

it('409 situation_changee : la fiche, une candidate, sa protection ou la corbeille ont bougé depuis l\'affichage', function (Closure $bouger): void {
    $id = B::fiche($this->ws, ['city' => null]);
    $contact = B::contact($this->ws, $id);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $corps = ['action' => 'mettre_a_jour', 'empreinte' => $this->getJson(MC06 . "/{$enr}")->json('data.empreinte')];
    B::dans($this->ws, fn () => $bouger($this->ws, $id, $contact));
    $avant = B::photo($this->ws);
    $this->postJson(MC06 . "/{$enr}/valider", $corps)->assertStatus(409)->assertJsonPath('erreur', 'situation_changee');
    expect(B::photo($this->ws))->toBe($avant);
})->with([
    'valeur' => [fn (string $ws, int $f) => DB::table('companies')->where('id', $f)->update(['city' => 'Lyon'])],
    'origine' => [fn (string $ws, int $f) => DB::table('companies')->where('id', $f)->update(['field_origins' => '{"denomination":"declared"}'])],
    'personne' => [fn (string $ws, int $f, int $c) => DB::table('contacts')->where('id', $c)->update(['phone' => '0600000001'])],
    'corbeille' => [fn (string $ws, int $f) => DB::table('companies')->where('id', $f)->update(['deleted_at' => now()])],
    'étiquette' => [function (string $ws, int $f): void {
        $tag = DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => 'test-mc06', 'name' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_tag')->insert(['company_id' => $f, 'tag_id' => $tag, 'workspace_id' => $ws]);
    }],
]);

it('409 opposee : la file est vidée, rien d\'autre n\'est écrit ; corriger l\'adresse ne contourne pas', function (array $corps): void {
    $enr = B::file($this->ws);
    $empreinte = $this->getJson(MC06 . "/{$enr}")->json('data.empreinte');
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    $this->postJson(MC06 . "/{$enr}/valider", $corps + ['action' => 'creer', 'empreinte' => $empreinte])->assertStatus(409)->assertJsonPath('erreur', 'opposee');
    expect(B::lire($this->ws, 'reseau_enrichissements', ['id' => $enr])->charge)->toBe('{}')->and(B::dans($this->ws, fn () => DB::table('companies')->count()))->toBe(0);
    $this->getJson(MC06 . "/{$enr}")->assertOk()->assertJsonPath('data.statut', 'opposee')->assertJsonPath('data.transmis', null);
})->with(['telle quelle' => [[]], 'adresse corrigée' => [['valeurs_modifiees' => ['personne' => ['email' => 'autre@exemple.test']]]], 'adresse retirée' => [['valeurs_modifiees' => ['personne' => ['email' => null]]]]]);

it('409 opposee : c\'est la valeur CORRIGÉE qui est opposée', function (): void {
    $enr = B::file($this->ws);
    DB::table('opt_out')->insert(['phone' => '06 00 00 00 05', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    mc06Valider($this, $enr, ['valeurs_modifiees' => ['personne' => ['telephone' => '0600000005']]])->assertStatus(409)->assertJsonPath('erreur', 'opposee');
});

it('409 doublon_certain : SIREN ou adresse déjà portés, ou « créer » alors qu\'une fiche certaine existe', function (): void {
    $id = B::fiche($this->ws);
    mc06Valider($this, B::file($this->ws))->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain');
    mc06Valider($this, B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']))->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain');
    B::contact($this->ws, $id, ['last_name' => 'Autre', 'email' => 'prise@exemple.test']);
    mc06Valider($this, B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']), ['action' => 'mettre_a_jour', 'valeurs_modifiees' => ['personne' => ['email' => 'prise@exemple.test']]])
        ->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain');
});

it('nom corrigé par l\'humain : la personne opposée est retrouvée sous le nom reçu ET sous le nom corrigé', function (string $connue, bool $opposee): void {
    $id = B::fiche($this->ws);
    $contact = B::contact($this->ws, $id, ['last_name' => $connue]);
    if ($opposee) {
        B::dans($this->ws, fn () => EcartTelephone::marquerFiche($this->ws, $contact));
    }
    // Vue à la réception sous un autre nom, ou arrivée depuis : elle n'est pas parmi les candidates.
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']);
    $r = mc06Valider($this, $enr, ['action' => 'rattacher', 'cible_entreprise_id' => $id, 'valeurs_modifiees' => ['personne' => ['nom' => 'Corrigé']]]);
    if ($connue === 'Tierce' || ! $opposee) {
        expect($r->json('erreur'))->not->toBe('opposee'); // témoins : une collègue, ou personne sans refus

        return;
    }
    $r->assertStatus(409)->assertJsonPath('erreur', 'opposee');
    expect(B::dans($this->ws, fn () => DB::table('contacts')->count()))->toBe(1);
})->with(['nom reçu' => ['Exemple', true], 'nom corrigé' => ['Corrigé', true], 'collègue opposée' => ['Tierce', true], 'nom reçu, sans refus' => ['Exemple', false]]);

it('une fiche proche à la corbeille : « rattacher » à une autre reste possible, « créer » dit la vraie raison', function (): void {
    $vivante = B::fiche($this->ws, ['siren' => '987654324']);
    $jetee = B::fiche($this->ws, ['siren' => '732829320', 'deleted_at' => now()]);
    $candidats = (string) json_encode(array_map(fn (int $id): array => ['entite' => 'entreprise', 'id' => $id, 'motif' => 'nom_ville_fort', 'score' => 0.85, 'a_la_corbeille' => $id === $jetee], [$vivante, $jetee]));
    $enr = B::file($this->ws, ['candidats' => $candidats, 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);
    $avant = B::photo($this->ws);
    $r = mc06Valider($this, $enr, ['action' => 'creer'])->assertStatus(409)->assertJsonPath('erreur', 'fiche_a_la_corbeille');
    expect($r->json('message'))->toContain('à la corbeille');
    // Affichée à la corbeille, puis choisie : rien n'a « changé depuis l'affichage ».
    mc06Valider($this, $enr, ['action' => 'rattacher', 'cible_entreprise_id' => $jetee])->assertStatus(409)->assertJsonPath('erreur', 'fiche_a_la_corbeille');
    expect(B::photo($this->ws))->toBe($avant);
    mc06Valider($this, $enr, ['action' => 'rattacher', 'cible_entreprise_id' => $vivante])->assertOk();
    expect((int) B::lire($this->ws, 'contacts', ['last_name' => 'Exemple'])->company_id)->toBe($vivante);
});

it('identifiant ou adresse portés par une fiche à la corbeille : le message le dit', function (): void {
    $jetee = B::fiche($this->ws, ['deleted_at' => now()]);
    mc06Valider($this, B::file($this->ws))->assertStatus(409)->assertJsonPath('erreur', 'fiche_a_la_corbeille');
    B::contact($this->ws, $jetee, ['last_name' => 'Tierce', 'email' => 'jeanne@exemple.test', 'deleted_at' => now()]);
    mc06Valider($this, B::file($this->ws, [], [], ['siren' => '987654324']))->assertStatus(409)->assertJsonPath('erreur', 'fiche_a_la_corbeille');
});

it('créer une entreprise sans SIREN ni SIRET : 422, et le message dit quoi faire', function (): void {
    $enr = B::file($this->ws, [], [], ['siren' => null]);
    $r = mc06Valider($this, $enr)->assertStatus(422)->assertJsonPath('erreur', 'siren_requis');
    expect($r->json('message'))->toContain('SIREN')->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider');
});

it('entreprise proche qui refuse toute prospection : « créer » le dit, sans parler de doublon', function (): void {
    $id = B::fiche($this->ws, ['siren' => '987654324']);
    B::dans($this->ws, fn () => app(RegistreOppositionManuel::class)->inscrire($this->ws, 'organisation', '987654324', 'test', 'test'));
    $candidats = (string) json_encode([['entite' => 'entreprise', 'id' => $id, 'motif' => 'nom_ville_fort', 'score' => 0.85, 'a_la_corbeille' => false]]);
    mc06Valider($this, B::file($this->ws, ['candidats' => $candidats, 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer'], null))->assertStatus(409)->assertJsonPath('erreur', 'entreprise_opposee');
});

it('SIREN qui contredit le SIRET de la fiche : annoncé bloquant, et la validation est bien refusée', function (string $siret, string $effet): void {
    $id = B::fiche($this->ws, ['siren' => null, 'siret' => $siret, 'foreign_id' => 'ancrage-test-6']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null);
    $champs = array_column($this->getJson(MC06 . "/{$enr}")->assertOk()->json('data.entreprises_candidates.0.champs'), 'effet', 'champ');
    expect($champs['entreprise.siren'])->toBe($effet);
    mc06Valider($this, $enr, ['action' => 'mettre_a_jour'])->assertStatus($effet === 'bloquant' ? 409 : 200);
})->with(['contredit' => ['98765432400011', 'bloquant'], 'concorde' => [B::SIREN . '00011', 'rempli']]);

it('« mettre à jour » sans fiche candidate : refusé, jamais une création à la place', function (): void {
    $enr = B::file($this->ws);
    $avant = B::photo($this->ws);
    mc06Valider($this, $enr, ['action' => 'mettre_a_jour'])->assertStatus(422)->assertJsonPath('erreur', 'aucune_candidate');
    expect(B::photo($this->ws))->toBe($avant);
    mc06Valider($this, $enr, ['action' => 'creer'])->assertOk(); // le bon choix, lui, passe
});

it('le journal ne montre ni l\'empreinte d\'une fiche créée, ni le numéro d\'une proposition', function (): void {
    mc06Valider($this, B::file($this->ws))->assertOk();
    $id = B::fiche($this->ws, ['siren' => '987654324', 'denomination' => 'Ancien Nom']);
    mc06Valider($this, B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['siren' => '987654324']), ['action' => 'mettre_a_jour'])->assertOk();
    $gestes = collect($this->getJson(MC06 . '/journal')->assertOk()->json('data'))->pluck('gestes')->flatten(1);
    expect($gestes->where('geste', 'fiche_creee')->pluck('valeur_apres')->unique()->all())->toBe([null])
        ->and($gestes->where('geste', 'rattachement')->pluck('origine_avant', 'champ')->all())->toBe(['denomination' => null]);
});

it('accepter un conflit : valeur remplacée, tracée comme une proposition, et remontée par l\'annulation', function (): void {
    $id = B::fiche($this->ws, ['denomination' => 'Ancien Nom', 'postcode' => '69000', 'field_origins' => '{"denomination":"declared"}']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null);
    $lot = mc06Valider($this, $enr, ['action' => 'mettre_a_jour', 'champs_conflit_acceptes' => ['entreprise.denomination']])->assertOk()->json('lot_id');
    $f = B::lire($this->ws, 'companies', ['id' => $id]);
    expect($f->denomination)->toBe('Exemple SAS')->and($f->postcode)->toBe('69000')->and(json_decode($f->field_origins, true)['denomination'])->toBe('apporteur')
        ->and(B::dans($this->ws, fn () => DB::table('propositions_champs')->orderBy('id')->pluck('statut', 'champ')->all()))->toBe(['denomination' => 'acceptee', 'postcode' => 'en_attente']);
    $this->postJson(MC06 . "/lots/{$lot}/annuler", ['apercu' => false])->assertOk()->assertJsonPath('propositions_refermees', 1);
    $f = B::lire($this->ws, 'companies', ['id' => $id]);
    expect($f->denomination)->toBe('Ancien Nom')->and(json_decode($f->field_origins, true))->toBe(['denomination' => 'declared']);
});

it('valeurs corrigées : écrites à la place de celles reçues, la file garde ce qui a été transmis', function (): void {
    $enr = B::file($this->ws);
    mc06Valider($this, $enr, ['valeurs_modifiees' => ['entreprise' => ['ville' => 'Lyon', 'site_web' => null], 'personne' => ['fonction' => 'Gérante', 'telephone' => null]]])->assertOk();
    $f = B::lire($this->ws, 'companies', ['siren' => B::SIREN]);
    $c = B::lire($this->ws, 'contacts', ['company_id' => $f->id]);
    expect([$f->city, $f->website, $c->title, $c->phone])->toBe(['Lyon', null, 'Gérante', null])
        ->and(json_decode(B::lire($this->ws, 'reseau_enrichissements', ['id' => $enr])->charge, true)['entreprise']['ville'])->toBe('Paris');
});

it('la personne corrigée ne sert qu\'aux lectures d\'opposition : ni réponse, ni journal d\'audit, ni trace applicative, et elle part avec la charge', function (): void {
    $traces = [];
    Log::listen(function (MessageLogged $m) use (&$traces): void {
        $traces[] = $m->message . json_encode($m->context);
    });
    $id = B::fiche($this->ws);
    $contact = B::contact($this->ws, $id);
    B::dans($this->ws, function () use ($id): void { // protégée : la valeur corrigée n'est écrite sur aucune fiche
        $tag = DB::table('tags')->insertGetId(['workspace_id' => $this->ws, 'slug' => FichesProtegees::TAG_FEDERATIONS, 'name' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_tag')->insert(['company_id' => $id, 'tag_id' => $tag, 'workspace_id' => $this->ws]);
    });
    $enr = B::file($this->ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $r = mc06Valider($this, $enr, ['action' => 'mettre_a_jour', 'valeurs_modifiees' => ['personne' => ['email' => 'secrete@exemple.test']]])->assertOk();
    $charge = fn (): string => (string) B::lire($this->ws, 'reseau_enrichissements', ['id' => $enr])->charge;
    expect(json_decode($charge(), true)['personne_corrigee']['email'])->toBe('secrete@exemple.test');

    $lot = $r->json('lot_id');
    $reponses = [$r];
    foreach (['', '?statut=validee', '/journal', "/{$enr}"] as $suite) {
        $reponses[] = $this->getJson(MC06 . $suite)->assertOk();
    }
    foreach (["/api/v1/companies/{$id}", "/api/v1/contacts/{$contact}"] as $route) {
        $reponses[] = $this->getJson($route);
    }
    $reponses[] = $this->postJson(MC06 . "/lots/{$lot}/annuler", ['apercu' => true])->assertOk();
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'secrete@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    $reponses[] = $this->postJson(MC06 . "/lots/{$lot}/annuler", ['apercu' => false])->assertOk();
    $reponses[] = $this->getJson(MC06 . "/{$enr}")->assertOk()->assertJsonPath('data.statut', 'opposee');

    $dit = implode("\n", [...array_map(fn (TestResponse $x): string => (string) $x->getContent(), $reponses), ...$traces,
        (string) json_encode(DB::table('audit_logs')->get()->all()), (string) json_encode(B::dans($this->ws, fn () => DB::table('reseau_enrichissements_journal')->get()->all()))]);
    expect($dit)->toContain('"statut":"validee"')->not->toContain('personne_corrigee')->not->toContain('secrete@')
        ->and($charge())->toBe('{}');
});

it('« personne_corrigee » n\'est nommée que par `AppliquerEnrichissement`, qui la donne aux deux lectures d\'opposition, et par l\'avis au site, qui n\'en émet rien', function (): void {
    $trouves = [];
    foreach ([app_path(), base_path('routes'), base_path('config'), base_path('../frontend/src')] as $dossier) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (str_contains((string) file_get_contents($f->getPathname()), 'personne_corrigee')) {
                $trouves[] = $f->getFilename();
            }
        }
    }
    sort($trouves);
    expect($trouves)->toBe(['AppliquerEnrichissement.php', 'TransmissionsDeLaPersonne.php']);
});

it('409 doublon_certain : le message nomme aussi la personne déjà connue', function (): void {
    $id = B::fiche($this->ws);
    B::contact($this->ws, $id);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']);
    $message = mc06Valider($this, $enr, ['action' => 'rattacher', 'cible_entreprise_id' => $id])->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain')->json('message');
    expect($message)->toContain('identifiant')->toContain('adresse')->toContain('nom')->toContain('carnet')->toContain('Rien n\'a été écrit');
});

it('409 doublon_certain : quand on met déjà une fiche à jour, le conseil n\'est plus de la mettre à jour', function (): void {
    $id = B::fiche($this->ws);
    $contact = B::contact($this->ws, $id, ['email' => 'autre@exemple.test']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $photo = B::photo($this->ws);
    foreach ([['action' => 'mettre_a_jour'], ['action' => 'rattacher', 'cible_entreprise_id' => $id, 'cible_contact_id' => $contact]] as $choix) {
        $message = mc06Valider($this, $enr, $choix)->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain')->json('message');
        expect($message)->not->toContain('Mettez-la à jour')->toContain('Choisissez l\'autre fiche')->toContain('refusez')->toContain('Rien n\'a été écrit');
    }
    // Sur le point d'en créer une seconde, le conseil reste.
    $message = mc06Valider($this, $enr, ['action' => 'rattacher', 'cible_entreprise_id' => $id])->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain')->json('message');
    expect($message)->toContain('Mettez-la à jour')->and(B::photo($this->ws))->toBe($photo);
});

it('rattacher : la personne rejoint l\'entreprise choisie, qui n\'est pas touchée', function (): void {
    $id = B::fiche($this->ws, ['city' => null]);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']);
    $avant = (array) B::lire($this->ws, 'companies', ['id' => $id]);
    mc06Valider($this, $enr, ['action' => 'rattacher', 'cible_entreprise_id' => $id])->assertOk();
    $sans = array_flip(['updated_at', 'quality_score', 'quality_badge']);
    expect(array_diff_key((array) B::lire($this->ws, 'companies', ['id' => $id]), $sans))->toBe(array_diff_key($avant, $sans))
        ->and((int) B::lire($this->ws, 'contacts', ['last_name' => 'Exemple'])->company_id)->toBe($id);
    mc06Valider($this, B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), ['action' => 'rattacher', 'cible_entreprise_id' => $id])
        ->assertStatus(422)->assertJsonPath('erreur', 'personne_absente');
});

it('sélection multiple : un même lot, annulé d\'un coup ; le lot d\'un autre compte, ancien ou annulé est refusé', function (): void {
    Carbon::setTestNow('2026-06-01 10:00:00');
    $file = fn (int $n): int => B::file($this->ws, [], null, ['siren' => '10000000' . $n, 'denomination' => "Exemple {$n}"]);
    $lot = mc06Valider($this, $file(1))->assertOk()->json('lot_id');
    mc06Valider($this, $file(2), ['lot_id' => $lot])->assertOk()->assertJsonPath('lot_id', $lot);

    $refus = fn (string $lot) => mc06Valider($this, $file(3), ['lot_id' => $lot])->assertStatus(422)->assertJsonPath('erreur', 'lot_invalide');
    $refus((string) Str::uuid());
    $this->actingAs(B::compte($this->ws));
    $refus($lot);
    $this->actingAs($this->owner);
    Carbon::setTestNow('2026-06-01 11:00:01');
    $refus($lot);
    Carbon::setTestNow('2026-06-01 10:30:00');
    $this->postJson(MC06 . "/lots/{$lot}/annuler", ['apercu' => false])->assertOk()->assertJsonCount(2, 'corbeille');
    $refus($lot);
});

it('annuler par l\'API : aperçu obligatoire à dire, 409 déjà annulé, 410 après 90 jours', function (): void {
    Carbon::setTestNow('2026-06-01 10:00:00');
    $lot = mc06Valider($this, B::file($this->ws))->json('lot_id');
    $url = MC06 . "/lots/{$lot}/annuler";
    $this->postJson($url)->assertStatus(422);
    $avant = B::photo($this->ws);
    $this->postJson($url, ['apercu' => true])->assertOk()->assertJsonPath('apercu', true)->assertJsonCount(2, 'corbeille');
    expect(B::photo($this->ws))->toBe($avant);
    Carbon::setTestNow('2026-08-30 10:00:01');
    $this->postJson($url, ['apercu' => false])->assertStatus(410)->assertJsonPath('erreur', 'lot_trop_ancien');
    Carbon::setTestNow('2026-08-30 10:00:00');
    $this->postJson($url, ['apercu' => false])->assertOk();
    $this->postJson($url, ['apercu' => true])->assertStatus(409)->assertJsonPath('erreur', 'lot_deja_annule');
});

it('refuser : décision tracée, aucune fiche touchée ; un média ne peut être que refusé', function (): void {
    $enr = B::file($this->ws, ['type' => 'media', 'statut' => 'a_arbitrer', 'action_proposee' => 'a_arbitrer'], null, ['est_media' => true]);
    mc06Valider($this, $enr)->assertStatus(422)->assertJsonPath('erreur', 'hors_perimetre');
    $this->postJson(MC06 . "/{$enr}/refuser")->assertOk()->assertExactJson(['id' => $enr, 'statut' => 'refusee']);
    $l = B::lire($this->ws, 'reseau_enrichissements', ['id' => $enr]);
    expect($l->statut)->toBe('refusee')->and($l->decidee_par)->toBe((string) $this->owner->id)->and($l->decidee_le)->not->toBeNull()
        ->and(B::dans($this->ws, fn () => DB::table('companies')->count()))->toBe(0);
});

it('le journal : décisions les plus récentes d\'abord, avec leurs gestes, sans l\'apporteur', function (): void {
    B::apporteur();
    Carbon::setTestNow('2026-06-01 10:00:00');
    $a = B::file($this->ws);
    $lot = mc06Valider($this, $a)->json('lot_id');
    Carbon::setTestNow('2026-06-01 10:05:00');
    $b = B::file($this->ws, [], null, ['siren' => '987654321']);
    $this->postJson(MC06 . "/{$b}/refuser")->assertOk();
    $this->postJson(MC06 . "/lots/{$lot}/annuler", ['apercu' => false])->assertOk();
    B::file($this->ws); // en attente : pas une décision
    $r = $this->getJson(MC06 . '/journal')->assertOk();
    expect(array_column($r->json('data'), 'id'))->toBe([$b, $a])->and($r->json('data.0.statut'))->toBe('refusee')->and($r->json('data.0.gestes'))->toBe([])
        ->and($r->json('data.1.statut'))->toBe('annulee')->and($r->json('data.1.annulable'))->toBeFalse()->and($r->json('data.1.decidee_par'))->toBe('Compte owner')
        ->and(array_column($r->json('data.1.gestes'), 'geste'))->toContain('fiche_creee')->toContain('annulation')
        ->and($r->getContent())->not->toContain('site:apporteur')->not->toContain('Apporteur ');
});

it('422 : corps fermé, valeurs contrôlées', function (array $corps): void {
    $id = B::fiche($this->ws, ['denomination' => 'Ancien Nom']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']);
    $avant = B::photo($this->ws);
    mc06Valider($this, $enr, $corps + ['action' => 'mettre_a_jour'])->assertStatus(422);
    expect(B::photo($this->ws))->toBe($avant);
})->with([
    'action inconnue' => [['action' => 'fusionner']],
    'sans empreinte' => [['empreinte' => null]],
    'clé inconnue' => [['apporteur_ref' => 'x']],
    'créer avec une cible' => [['action' => 'creer', 'cible_entreprise_id' => 1]],
    'créer en acceptant un conflit' => [['action' => 'creer', 'champs_conflit_acceptes' => ['entreprise.denomination']]],
    'rattacher sans cible' => [['action' => 'rattacher']],
    'rattacher en acceptant un champ de l\'entreprise' => [['action' => 'rattacher', 'cible_entreprise_id' => 1, 'champs_conflit_acceptes' => ['entreprise.denomination']]],
    'cible hors des candidates' => [['cible_entreprise_id' => 999999]],
    'champ qui n\'est pas en conflit' => [['champs_conflit_acceptes' => ['entreprise.ville']]],
    'champ jamais acceptable' => [['champs_conflit_acceptes' => ['entreprise.siren']]],
    'SIREN non modifiable' => [['valeurs_modifiees' => ['entreprise' => ['siren' => '987654321']]]],
    'nom vidé' => [['valeurs_modifiees' => ['personne' => ['nom' => '']]]],
    'adresse invalide' => [['valeurs_modifiees' => ['personne' => ['email' => 'pas-une-adresse']]]],
    'valeurs mal rangées' => [['valeurs_modifiees' => ['ville' => 'Lyon']]],
    'lot mal formé' => [['lot_id' => 'x']],
]);

it('MasqueProvenanceTiers : hors du rôle owner, les fiches candidates ne diraient pas qu\'un champ vient d\'un apporteur', function (): void {
    $id = B::fiche($this->ws, ['field_origins' => '{"denomination":"apporteur","city":"collected"}']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null);
    $origines = function (?User $u) use ($enr): array {
        $u === null ? auth()->forgetGuards() : $this->actingAs($u);
        $d = B::dans($this->ws, fn () => app(SituationEnrichissement::class)->detail($this->ws, $enr));

        return array_filter(array_column($d['entreprises_candidates'][0]['champs'], 'origine_avant', 'champ'));
    };
    expect($origines($this->owner))->toBe(['entreprise.denomination' => 'apporteur', 'entreprise.ville' => 'collected'])
        ->and($origines(B::compte($this->ws, 'admin')))->toBe(['entreprise.ville' => 'collected']);
});

it('une fiche proche qui a refusé est signalée avant tout clic, les autres non', function (): void {
    $id = B::fiche($this->ws);
    $refus = B::contact($this->ws, $id, ['metadata' => json_encode(['telephone_ecarte_le' => '2026-10-01'])]);
    $libre = B::contact($this->ws, $id, ['first_name' => 'Jeanne', 'last_name' => 'Exemple-Bis']);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id, $refus, $libre), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);

    $d = $this->getJson(MC06 . "/{$enr}")->assertOk()->json('data');

    expect(array_column($d['personnes_candidates'], 'a_refuse', 'id'))->toBe([$refus => true, $libre => false])
        ->and($d['entreprises_candidates'][0]['a_refuse'])->toBeFalse();
});

it('« Transmis par » : une référence remplacée retrouve son apporteur, avec son étape', function (): void {
    $reseau = B::apporteur('site:apporteur:00000000-0000-4000-8000-0000000000b2');
    B::dans($reseau, fn () => DB::table('reseau_apporteurs')->where('reference_externe', 'site:apporteur:00000000-0000-4000-8000-0000000000b2')
        ->update(['statut' => 'en_attente', 'etape' => 'sans_suite', 'references_precedentes' => '{' . B::APPORTEUR . '}']));
    $enr = B::file($this->ws);

    $this->getJson(MC06 . "/{$enr}")->assertOk()->assertJsonPath('data.apporteur.statut', 'en_attente')->assertJsonPath('data.apporteur.etape', 'sans_suite');
});

it('un rebond dur n\'est pas signalé comme un refus de la personne, une plainte l\'est', function (string $raison, bool $refuse): void {
    $id = B::fiche($this->ws);
    $contact = B::contact($this->ws, $id, ['email' => 'jeanne@exemple.test']);
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte('jeanne@exemple.test'), 'reason' => $raison, 'source' => 'test', 'occurrences' => 1]);
    $enr = B::file($this->ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);

    $d = $this->getJson(MC06 . "/{$enr}")->assertOk()->json('data');

    expect($d['personnes_candidates'][0]['a_refuse'])->toBe($refuse);
})->with(['rebond dur' => [ListeSuppression::REBOND_DUR, false], 'plainte' => [ListeSuppression::PLAINTE, true]]);
