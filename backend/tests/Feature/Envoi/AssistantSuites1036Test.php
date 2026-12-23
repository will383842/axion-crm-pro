<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures;

/** Suites de la relecture de #1036 : date de départ passée, et « Exclure aussi » réellement appliqué. Données fictives, aucun envoi. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const AS36 = '/api/v1/envoi/brouillons';
const AS36_DEPART = ['depart_immediat' => false, 'debut_le' => '2027-01-20T13:30:00.000Z', 'jours' => ['mer'], 'heures' => ['de' => '09:00', 'a' => '17:00']];

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-12 08:00:00', 'UTC'));
    config(['envoi.cles_codes_campagne' => ['1' => 'cle-de-test-seulement-0123456789abcdef'], 'envoi.cle_codes_campagne_version' => 1]);
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    $this->actingAs($this->owner);
    $this->id = $this->postJson(AS36, ['nom' => 'Essai'])->assertCreated()->json('id');
});
afterEach(fn () => Carbon::setTestNow());

/** @param array<string, mixed> $corps */
function as36Etape(int $etape, array $corps)
{
    $version = test()->getJson(AS36 . '/' . test()->id)->assertOk()->json('version');

    return test()->putJson(AS36 . '/' . test()->id . "/etapes/{$etape}", $corps, ['If-Match' => (string) $version]);
}

/** @return array<string, array<string, mixed>> contrôle par code */
function as36Controles(): array
{
    return array_column(test()->getJson(AS36 . '/' . test()->id . '/controles')->assertOk()->json('controles'), null, 'code');
}

/** Une liste de fiches fictives, une adresse nominative chacune. @param array<string, array<string, mixed>> $fiches adresse => colonnes de la fiche */
function as36Liste(array $fiches): int
{
    $ws = test()->ws->id;
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(5)]);
    foreach ($fiches as $email => $plus) {
        $co = (int) DB::table('companies')->insertGetId($plus + ['workspace_id' => $ws, 'siren' => DoublonsFixtures::siren(), 'denomination' => 'Autre maison']);
        DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $co, 'email' => $email]);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $co, 'origine' => 'coche']);
    }

    return $liste;
}

/** Nom, site, adresse et adresse générale exclus, une fiche gardée. */
function as36Cinq(): int
{
    return as36Liste([
        'jean.nom@un.example.test' => ['denomination' => 'SOCIÉTÉ FICTIVE SAS'],
        'jean.site@deux.example.test' => ['website' => 'https://www.exclu.example/accueil'],
        'jean.adresse@mail.exclu.example' => [],
        'jean.generale@quatre.example.test' => ['email_generic' => 'contact@exclu.example'],
        'jean.garde@cinq.example.test' => ['denomination' => 'Fictivement vôtre'],
    ]);
}

const AS36_EXCLUS = ['societe fictive', 'exclu.example'];

/** @return array<string, mixed> */
function as36Cible(int $liste, array $exclusions = AS36_EXCLUS): array
{
    return ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Liste', 'exclusions_libres' => $exclusions];
}

/** Écrit la saisie sans passer par l'assistant (brouillon d'avant ce contrôle). */
function as36Force(array $cible): void
{
    $s = json_decode((string) DB::table('envoi_campagnes')->where('id', test()->id)->value('saisie'), true);
    $s['contenu']['cible'] = $cible;
    DB::table('envoi_campagnes')->where('id', test()->id)->update(['saisie' => json_encode($s), 'version' => DB::raw('version + 1')]);
}

// ── 1. Date de départ passée ────────────────────────────────────────────────

test('étape 3 : date passée refusée, à l’heure de Paris, et rien n’est écrit', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-20 13:30:00', 'UTC'));
    $r = as36Etape(3, AS36_DEPART)->assertStatus(422)->assertJsonPath('error', 'depart_passe');
    expect($r->json('message'))->toContain('20/01/2027 à 14:30')->toContain('heure de Paris')
        ->and($this->getJson(AS36 . "/{$this->id}")->json('contenu'))->toBe([]);
    // Départ immédiat : la date envoyée avec n'est pas gardée, elle n'est donc pas jugée.
    as36Etape(3, ['depart_immediat' => true] + AS36_DEPART)->assertOk();
});

test('une date sans fuseau est lue à l’heure de Paris', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-20 13:29:00', 'UTC'));
    as36Etape(3, ['debut_le' => '2027-01-20T14:30:00'] + AS36_DEPART)->assertOk();
    as36Etape(3, ['debut_le' => '2027-01-20T14:28:00'] + AS36_DEPART)->assertStatus(422)->assertJsonPath('error', 'depart_passe');
});

test('une date relative (« tomorrow ») est refusée : elle changerait à chaque lecture', function () {
    as36Etape(3, ['debut_le' => 'tomorrow'] + AS36_DEPART)->assertStatus(422)->assertJsonPath('error', 'validation');
});

test('vieux brouillon dont la date est passée : contrôle bloquant et code refusé', function () {
    as36Etape(3, AS36_DEPART)->assertOk();
    expect(as36Controles())->not->toHaveKey('depart_passe');
    Carbon::setTestNow(Carbon::parse('2027-01-21 08:00:00', 'UTC'));
    expect(as36Controles()['depart_passe'])->toMatchArray(['etat' => 'bloquant'])
        ->and(as36Controles()['depart_passe']['detail'])->toContain('20/01/2027 à 14:30');
    $this->postJson(AS36 . "/{$this->id}/validation/code")->assertStatus(422)->assertJsonPath('error', 'depart_passe');
    expect(DB::table('envoi_campagne_codes')->where('campagne_id', $this->id)->count())->toBe(0);
});

/** Brouillon validable, daté du 20 janvier 14 h 30, code demandé ; rend le code. */
function as36CodeDemande(): string
{
    $t = test();
    $boite = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => $t->ws->id, 'adresse' => 'boite@exemple.test', 'hote' => 'smtp.exemple.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'limite_jour' => 20]);
    as36Etape(1, ['cible' => as36Cible(as36Cinq())])->assertOk();
    as36Etape(3, AS36_DEPART + ['boites' => [$boite], 'plafond_jour' => 10])->assertOk();
    Mail::fake();
    $t->postJson(AS36 . "/{$t->id}/validation/code")->assertOk();
    preg_match('/\b(\d{6})\b/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);

    return $m[1];
}

test('date passée entre le code et la validation : jamais programmée, rendue au brouillon pour choisir une nouvelle date', function (string $geste) {
    $code = as36CodeDemande();
    Carbon::setTestNow(Carbon::parse('2027-01-20 13:31:00', 'UTC'));
    $r = $geste === 'valider' ? $this->postJson(AS36 . "/{$this->id}/valider", ['code' => $code]) : $this->postJson(AS36 . "/{$this->id}/validation/code");
    $r->assertStatus(422)->assertJsonPath('error', 'depart_passe');
    expect(DB::table('envoi_campagnes')->where('id', $this->id)->value('statut'))->toBe('brouillon');
    as36Etape(3, ['debut_le' => '2027-01-25T13:30:00.000Z'] + AS36_DEPART)->assertOk();   // l'étape se corrige aussitôt
})->with(['valider', 'redemander un code']);

test('date encore à venir : la validation programme la campagne', function () {
    $code = as36CodeDemande();
    $this->postJson(AS36 . "/{$this->id}/valider", ['code' => $code])->assertOk();
    expect(DB::table('envoi_campagnes')->where('id', $this->id)->value('statut'))->toBe('programmee');
});

test('dupliquer : la date de départ n’est pas recopiée, la copie en demande une', function () {
    as36Etape(3, AS36_DEPART)->assertOk();
    $copie = $this->postJson("/api/v1/envoi/campagnes/{$this->id}/dupliquer", ['nom' => 'Copie'])->assertCreated()->json('id');
    $contenu = $this->getJson(AS36 . "/{$copie}")->assertOk()->json('contenu');
    expect($contenu)->not->toHaveKey('debut_le')->toMatchArray(['depart_immediat' => false, 'jours' => ['mer']])
        ->and($this->getJson(AS36 . "/{$this->id}")->json('contenu'))->toHaveKey('debut_le');
    $this->id = $copie;
    expect(as36Controles()['depart_a_choisir']['etat'])->toBe('bloquant');
});

// ── 2. « Exclure aussi » ────────────────────────────────────────────────────

test('exclusions : estimation, contrôle et sélection écartent les mêmes personnes', function () {
    $liste = as36Cinq();
    as36Etape(1, ['cible' => as36Cible($liste)])->assertOk();
    $e = $this->postJson(AS36 . "/{$this->id}/cible/estimation", as36Cible($liste))->assertOk();
    expect($e->json('restant'))->toBe(1)->and($e->json('exclusions.saisies'))->toBe(4)->and($e->json('exclusions_evaluees'))->toBeTrue();

    $c = as36Controles();
    expect($c['exclusions_saisies'])->toMatchArray(['etat' => 'ok'])->and($c['exclusions_saisies']['detail'])->toContain('4 personne')
        ->and($c['cible_non_vide']['etat'])->toBe('ok');

    $lot = (new SelectionDestinataires)->lot($this->ws->id, $this->id, 'entreprises');
    expect($lot->compteurs)->toMatchArray(['membres' => 5, 'retenus' => 1, 'saisies' => 4])
        ->and(DB::table('contacts')->where('id', $lot->destinataires[0]->contactId)->value('email'))->toBe('jean.garde@cinq.example.test');
});

test('exclusions : appliquées aussi à « tous les contacts »', function () {
    as36Cinq();
    $cible = ['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous', 'exclusions_libres' => AS36_EXCLUS];
    as36Etape(1, ['cible' => $cible])->assertOk();
    $e = $this->postJson(AS36 . "/{$this->id}/cible/estimation", $cible)->assertOk();
    expect($e->json('restant'))->toBe(1)->and($e->json('exclusions.saisies'))->toBe(4);
});

test('exclusions : un contact choisi un à un est jugé par la même règle', function () {
    $liste = as36Cinq();
    DB::statement('UPDATE listes_manuelles_membres m SET contact_id = (SELECT c.id FROM contacts c WHERE c.company_id = m.company_id), company_id = NULL WHERE m.liste_id = ?', [$liste]);
    as36Etape(1, ['cible' => as36Cible($liste)])->assertOk();
    expect((new SelectionDestinataires)->lot($this->ws->id, $this->id, 'entreprises')->compteurs)->toMatchArray(['membres' => 5, 'retenus' => 1, 'saisies' => 4]);
});

test('exclusions : une seule personne au domaine exclu, l’entreprise garde ses autres adresses', function () {
    $liste = as36Liste(['a.un@exclu.example' => []]);
    $co = (int) DB::table('contacts')->where('email', 'a.un@exclu.example')->value('company_id');
    DB::table('contacts')->insert(['workspace_id' => $this->ws->id, 'company_id' => $co, 'first_name' => 'P', 'last_name' => 'Second', 'email' => 'b.deux@autre.example.test']);
    as36Etape(1, ['cible' => as36Cible($liste)])->assertOk();
    $lot = (new SelectionDestinataires)->lot($this->ws->id, $this->id, 'entreprises');
    expect(DB::table('contacts')->where('id', $lot->destinataires[0]->contactId)->value('email'))->toBe('b.deux@autre.example.test');
});

test('exclusions qui ne laissent personne : contrôle bloquant ; exclusions sans effet : dit', function () {
    $liste = as36Cinq();
    as36Etape(1, ['cible' => as36Cible($liste, ['example.test', 'exclu.example'])])->assertOk();
    expect(as36Controles()['cible_non_vide'])->toMatchArray(['etat' => 'bloquant']);
    as36Etape(1, ['cible' => as36Cible($liste, ['introuvable'])])->assertOk();
    expect(as36Controles()['exclusions_saisies'])->toMatchArray(['etat' => 'attention']);
});

test('exclusion illisible à l’étape 1 : refusée, l’ancienne cible reste', function () {
    $liste = as36Cinq();
    as36Etape(1, ['cible' => as36Cible($liste)])->assertOk();
    $r = as36Etape(1, ['cible' => as36Cible($liste, ['personne@exclu.example'])])->assertStatus(422)->assertJsonPath('error', 'exclusions_illisibles');
    expect($r->json('message'))->toContain('Exclure aussi')->not->toContain('personne@')
        ->and($this->getJson(AS36 . "/{$this->id}")->json('contenu.cible.exclusions_libres'))->toBe(AS36_EXCLUS);
});

test('exclusion illisible déjà enregistrée : estimation, contrôle et sélection bloquent, jamais d’envoi à toute la cible', function () {
    $liste = as36Cinq();
    as36Etape(1, ['cible' => as36Cible($liste)])->assertOk();
    as36Force(as36Cible($liste, ['?']));
    $this->postJson(AS36 . "/{$this->id}/cible/estimation", as36Cible($liste))->assertStatus(422)->assertJsonPath('error', 'exclusions_illisibles');
    expect(as36Controles()['exclusions_saisies'])->toMatchArray(['etat' => 'bloquant'])
        ->and(fn () => (new SelectionDestinataires)->lot($this->ws->id, $this->id, 'entreprises'))->toThrow(SelectionRefusee::class, 'Exclure aussi');
    $c = DB::table('envoi_campagnes')->where('id', $this->id)->first();
    $c->statut = 'programmee';   // validée avant ce contrôle : le suivi dit pourquoi rien ne se prépare
    $b = WorkspaceContext::run($this->ws->id, fn () => (new RaisonBlocage)->pour($this->ws->id, [$c]))[$this->id];
    expect($b['code'])->toBe('preparation_bloquee')->and($b['message'])->toContain('Exclure aussi');
});

test('« revérifier les anciennes » n’est plus un réglage : jamais gardé dans la cible', function () {
    as36Etape(1, ['cible' => as36Cible(as36Cinq()) + ['reverifier_anciennes' => false]])->assertOk();
    expect($this->getJson(AS36 . "/{$this->id}")->json('contenu.cible'))->not->toHaveKey('reverifier_anciennes');
    as36Force(['reverifier_anciennes' => true] + as36Cible(as36Cinq()));
    expect((string) $this->getJson(AS36 . "/{$this->id}")->getContent())->not->toContain('reverifier_anciennes');
});
