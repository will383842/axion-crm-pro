<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Creation\AssistantCreation;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\OriginesJeu;

/** Suites de la relecture de #1036 : date de départ passée, et « Exclure aussi » réellement appliqué. Données fictives, aucun envoi. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const AS36 = '/api/v1/envoi/brouillons';
const AS36_DEPART = ['depart_immediat' => false, 'debut_le' => '2027-01-20T13:30:00.000Z', 'jours' => ['mer'], 'heures' => ['de' => '09:00', 'a' => '17:00']];

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-12 08:00:00', 'UTC'));
    config(['envoi.cles_codes_campagne' => ['1' => 'cle-de-test-seulement-0123456789abcdef'], 'envoi.cle_codes_campagne_version' => 1]);
    $this->ws = $this->espace(true);
    $this->identiteComplete((string) (is_string($this->ws) ? $this->ws : $this->ws->id));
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
        $co = (int) DB::table('companies')->insertGetId(O::fiche($ws, $plus + ['workspace_id' => $ws, 'denomination' => 'Autre maison']));
        DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $co, 'email' => $email, 'email_status' => 'valid']);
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
    DB::table('envoi_domaines')->insertOrIgnore(['workspace_id' => $t->ws->id, 'nom' => 'exemple.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']); // P-B : domaine déclaré des boîtes choisies
    as36Etape(1, ['cible' => as36Cible(as36Cinq())])->assertOk();
    as36Etape(3, AS36_DEPART + ['boites' => [$boite]])->assertOk();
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
    DB::table('contacts')->insert(['workspace_id' => $this->ws->id, 'company_id' => $co, 'first_name' => 'P', 'last_name' => 'Second', 'email' => 'b.deux@autre.example.test', 'email_status' => 'valid']);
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

// ── Relecture de #1053 ──────────────────────────────────────────────────────

/** Demande un code (le compteur « 3 codes en 15 minutes » suit l'heure de la base) ; rend le dernier reçu. */
function as36Code(): string
{
    test()->postJson(AS36 . '/' . test()->id . '/validation/code')->assertOk();
    preg_match('/\b(\d{6})\b/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);

    return $m[1];
}

function as36Statut(): string
{
    return (string) DB::table('envoi_campagnes')->where('id', test()->id)->value('statut');
}

test('exclusions : l’effet est dit élément par élément, avec un avertissement pour celui qui n’écarte personne', function () {
    $liste = as36Cinq();
    $cible = as36Cible($liste, ['societe fictive', 'introuvable', '*.exclu.example']);
    as36Etape(1, ['cible' => $cible])->assertOk();
    $e = $this->postJson(AS36 . "/{$this->id}/cible/estimation", $cible)->assertOk();
    expect($e->json('exclusions_par_element'))->toBe([
        ['element' => 'societe fictive', 'ecartees' => 1, 'restent_contactees' => 0], ['element' => 'introuvable', 'ecartees' => 0, 'restent_contactees' => 0], ['element' => '*.exclu.example', 'ecartees' => 3, 'restent_contactees' => 0],
    ]);
    $c = as36Controles()['exclusions_saisies'];
    expect($c['etat'])->toBe('attention')->and($c['detail'])->toContain('4 personne')->toContain('« societe fictive » : 1')->toContain('« introuvable » n\'écarte personne')->toContain('« *.exclu.example » : 3');
});

test('exclusions : sans rien de saisi, aucun effet par élément n’est annoncé', function () {
    $cible = as36Cible(as36Cinq(), []);
    as36Etape(1, ['cible' => $cible])->assertOk();
    expect($this->postJson(AS36 . "/{$this->id}/cible/estimation", $cible)->assertOk()->json())->not->toHaveKey('exclusions_par_element');
});

test('exclusions : un élément qui ne touche que des personnes déjà opposées n’est pas compté comme actif', function () {
    $liste = as36Liste(['a.un@exclu.example' => [], 'b.deux@autre.example.test' => []]);
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email' => 'a.un@exclu.example', 'email_hash' => ListeSuppression::empreinte('a.un@exclu.example'), 'reason' => 'manual', 'source' => 'test']);
    $cible = as36Cible($liste, ['exclu.example']);
    as36Etape(1, ['cible' => $cible])->assertOk();
    $e = $this->postJson(AS36 . "/{$this->id}/cible/estimation", $cible)->assertOk();
    expect($e->json('exclusions.opposition'))->toBe(1)->and($e->json('exclusions_par_element.0.ecartees'))->toBe(0);
});

test('exclusion mal formée à l’étape 1 : le message dit pourquoi, rien n’est écrit', function () {
    $liste = as36Cinq();
    $r = as36Etape(1, ['cible' => as36Cible($liste, ['societe fictive', 'exclu.example autre.example'])])->assertStatus(422)->assertJsonPath('error', 'exclusions_illisibles');
    expect($r->json('message'))->toContain('n° 2')->toContain('domaine seul')->and($this->getJson(AS36 . "/{$this->id}")->json('contenu'))->toBe([]);
});

test('code demandé, date passée, page rouverte : nouvelle date enregistrée, ancien code refusé, nouveau code accepté', function () {
    $ancien = as36CodeDemande();
    Carbon::setTestNow(Carbon::parse('2027-01-20 13:31:00', 'UTC'));
    // Page rouverte (ou « Retour ») : aucun geste de validation n'a été refait, la campagne attend toujours.
    expect($this->getJson(AS36 . "/{$this->id}")->assertOk()->json())->toMatchArray(['statut' => 'a_valider', 'campagne_id' => null])->and(as36Controles()['depart_passe']['etat'])->toBe('bloquant');
    as36Etape(3, AS36_DEPART)->assertStatus(422)->assertJsonPath('error', 'depart_passe');   // même date : le motif, pas un 409
    expect(as36Statut())->toBe('a_valider');
    as36Etape(3, ['debut_le' => '2027-01-25T13:30:00.000Z'] + AS36_DEPART)->assertOk()->assertJsonPath('statut', 'brouillon')->assertJsonPath('contenu.debut_le', '2027-01-25T13:30:00.000Z');
    expect(DB::table('envoi_campagnes_journal')->where('campagne_id', $this->id)->where('transition', 'a_valider>brouillon')->count())->toBe(1);

    $nouveau = as36Code();
    if ($ancien !== $nouveau) {
        $this->postJson(AS36 . "/{$this->id}/valider", ['code' => $ancien])->assertStatus(422)->assertJsonPath('error', 'code_invalide');
    }
    $this->postJson(AS36 . "/{$this->id}/valider", ['code' => $nouveau])->assertOk();
    expect(as36Statut())->toBe('programmee');
});

test('retour au brouillon, par quelque chemin que ce soit : aucun ancien code ne reste vivant', function (string $chemin) {
    $code = as36CodeDemande();
    $url = AS36 . "/{$this->id}";
    if ($chemin === 'annulation') {
        $this->postJson("{$url}/valider", ['code' => $code])->assertOk();
        DB::table('envoi_campagne_codes')->insert(['workspace_id' => $this->ws->id, 'campagne_id' => $this->id, 'empreinte' => str_repeat('a', 64), 'cle_version' => 1, 'expire_le' => DB::raw("now() + interval '9 minutes'")]);
        Carbon::setTestNow();   // les 5 minutes se comptent depuis le journal, à l'heure de la base
        $this->postJson("/api/v1/envoi/campagnes/{$this->id}/annuler-validation")->assertOk();
    } elseif ($chemin === 'date passée') {
        Carbon::setTestNow(Carbon::parse('2027-01-20 13:31:00', 'UTC'));
        $this->postJson("{$url}/valider", ['code' => $code])->assertStatus(422);
    } else {
        Carbon::setTestNow(Carbon::parse('2027-01-20 13:31:00', 'UTC'));
        as36Etape(1, ['nom' => 'Autre nom'])->assertOk();
    }
    expect(as36Statut())->toBe('brouillon')
        ->and(DB::table('envoi_campagne_codes')->where('campagne_id', $this->id)->whereNull('consomme_le')->where('tentatives', '<', 5)->count())->toBe(0);
})->with(['annulation', 'date passée', 'étape corrigée']);

test('campagne à valider, date encore à venir : figée, le code reste valable ; date passée : seul son auteur la rouvre', function () {
    $code = as36CodeDemande();
    as36Etape(1, ['nom' => 'Trop tôt'])->assertStatus(409)->assertJsonPath('error', 'campagne_figee');
    Carbon::setTestNow(Carbon::parse('2027-01-20 13:31:00', 'UTC'));
    $this->actingAs($this->compte($this->ws, 'owner'));
    as36Etape(1, ['nom' => 'Pris par un autre'])->assertStatus(409)->assertJsonPath('error', 'campagne_figee');
    Carbon::setTestNow(Carbon::parse('2027-01-12 08:00:00', 'UTC'));
    $this->actingAs($this->owner);
    $this->postJson(AS36 . "/{$this->id}/valider", ['code' => $code])->assertOk();
});

test('dupliquer en gardant la cible : le filtre d’origine suit aussi, la copie ne vise pas plus large', function () {
    OriginesJeu::allumer();
    OriginesJeu::ouvrir($this->ws->id);
    as36Etape(1, ['cible' => as36Cible(as36Cinq()) + ['origine' => ['reseaux' => ['linkedin'], 'mots' => ['mot-a']]]])->assertOk();
    $copie = $this->postJson("/api/v1/envoi/campagnes/{$this->id}/dupliquer", ['nom' => 'Copie', 'garder_cible' => true, 'garder_messages' => false])->assertCreated()->json('id');
    expect($this->getJson(AS36 . "/{$copie}")->json('contenu.cible.origine'))->toBe(['reseaux' => ['linkedin'], 'mots' => ['mot-a']]);
});

test('campagne programmée : aucune étape ne se modifie', function () {
    $this->postJson(AS36 . "/{$this->id}/valider", ['code' => as36CodeDemande()])->assertOk();
    as36Etape(1, ['nom' => 'Trop tard'])->assertStatus(409)->assertJsonPath('error', 'campagne_figee');
});

test('dupliquer en gardant la cible seule : les exclusions suivent', function (bool $messages) {
    as36Etape(1, ['cible' => as36Cible(as36Cinq())])->assertOk();
    $this->id = $this->postJson("/api/v1/envoi/campagnes/{$this->id}/dupliquer", ['nom' => 'Copie', 'garder_cible' => true, 'garder_messages' => $messages])->assertCreated()->json('id');
    expect($this->getJson(AS36 . "/{$this->id}")->json('contenu.cible'))->toMatchArray(['type' => 'liste', 'exclusions_libres' => AS36_EXCLUS])
        ->and((new SelectionDestinataires)->lot($this->ws->id, $this->id, 'entreprises')->compteurs)->toMatchArray(['retenus' => 1, 'saisies' => 4]);
})->with(['sans les messages' => false, 'avec les messages' => true]);

test('code et validation : la cible est lue AVANT le verrou de l’espace, jamais pendant', function (string $geste) {
    $code = as36CodeDemande();
    $ordre = [];
    DB::listen(function ($q) use (&$ordre) {
        if (str_contains($q->sql, 'pg_advisory_xact_lock') && str_starts_with((string) ($q->bindings[0] ?? ''), 'envoi_campagnes_espace:')) {
            $ordre[] = 'verrou';
        } elseif (str_contains($q->sql, 'listes_manuelles_membres')) {
            $ordre[] = 'cible';
        }
    });
    $r = $geste === 'valider' ? $this->postJson(AS36 . "/{$this->id}/valider", ['code' => $code]) : $this->postJson(AS36 . "/{$this->id}/validation/code");
    $r->assertOk();
    $verrou = array_search('verrou', $ordre, true);
    $avant = array_slice($ordre, 0, (int) $verrou);
    // Après le verrou, seul le résumé rendu une fois la transaction close compte encore la cible.
    expect($avant)->toContain('cible')->and(array_slice($ordre, (int) $verrou + 1))->toHaveCount($geste === 'valider' ? 1 : 0);
})->with(['valider', 'code']);

test('brouillon changé pendant la lecture de la cible : refus, jamais un code pour un contenu non contrôlé', function () {
    as36CodeDemande();
    $avant = DB::table('envoi_campagne_codes')->where('campagne_id', $this->id)->count();
    $fait = false;
    DB::listen(function ($q) use (&$fait) {
        if (! $fait && str_contains($q->sql, 'listes_manuelles_membres')) {
            $fait = true;
            DB::table('envoi_campagnes')->where('id', test()->id)->update(['version' => DB::raw('version + 1')]);
        }
    });
    $this->postJson(AS36 . "/{$this->id}/validation/code")->assertStatus(409)->assertJsonPath('error', 'conflit_version');
    expect(DB::table('envoi_campagne_codes')->where('campagne_id', $this->id)->count())->toBe($avant);
});

// ── Plus de 500 fiches : la cible se lit en plusieurs lots ──────────────────

/** Liste de 600 fiches (deux lots) : `$exclues($k)` dit si la fiche n° k (dès 0) est au domaine exclu.example. */
function as36Grande(\Closure $exclues): int
{
    $fiches = [];
    for ($k = 0; $k < 600; $k++) {
        $fiches["p{$k}@" . ($exclues($k) ? 'exclu.example' : 'garde.example.test')] = [];
    }
    DB::statement('SET session_replication_role = replica');
    $liste = as36Liste($fiches);
    DB::statement('SET session_replication_role = origin');

    return $liste;
}

/** Assistant dont l'horloge est injectée ; le délai SQL réel (3 s) est élargi : un runner lent n'est pas ce qu'on mesure ici. */
function as36Assistant(?\Closure $horloge = null): void
{
    app()->bind(AssistantCreation::class, fn ($app) => new AssistantCreation($app->make(DepotCampagnes::class), $horloge ?? static fn (): int => 0, selection: new SelectionDestinataires(delaiSqlMs: 600_000)));
}

test('plus de 500 fiches : un dernier élément qui écarte 10 personnes ou plus au 1er lot n’arrête pas la lecture, les effets se cumulent', function () {
    $liste = as36Grande(static fn (int $k): bool => $k < 12 || $k >= 590);   // 12 au 1er lot, 10 au 2e
    as36Assistant();
    $cible = as36Cible($liste, ['introuvable', 'exclu.example']);
    as36Etape(1, ['cible' => $cible])->assertOk();
    $e = $this->postJson(AS36 . "/{$this->id}/cible/estimation", $cible)->assertOk();
    expect($e->json('complet'))->toBeTrue()->and($e->json('total'))->toBe(600)->and($e->json('restant'))->toBe(578)->and($e->json('exclusions.saisies'))->toBe(22)
        ->and(array_column($e->json('exclusions_par_element'), 'ecartees', 'element'))->toBe(['introuvable' => 0, 'exclu.example' => 22]);
});

test('plus de 500 fiches : un dernier élément sans effet ne neutralise pas l’échéance, la lecture s’arrête au 2e lot', function () {
    $liste = as36Grande(static fn (int $k): bool => $k < 12);
    $appels = 0;
    as36Assistant(function () use (&$appels): int {
        return ++$appels === 1 ? 0 : 4_000_000_000;
    });
    $cible = as36Cible($liste, ['exclu.example', 'introuvable']);
    as36Etape(1, ['cible' => $cible])->assertOk();
    $appels = 0;
    $e = $this->postJson(AS36 . "/{$this->id}/cible/estimation", $cible)->assertOk();
    expect($e->json('complet'))->toBeFalse()->and($e->json('total'))->toBe(500)->and($e->json('restant'))->toBe(488)
        ->and(array_column($e->json('exclusions_par_element'), 'ecartees'))->toBe([12, 0]);
});

test('plus de 500 fiches toutes exclues : contrôle bloquant, jamais « ok »', function () {
    $liste = as36Grande(static fn (int $k): bool => true);
    as36Assistant();
    as36Etape(1, ['cible' => as36Cible($liste, ['exclu.example'])])->assertOk();
    $c = as36Controles();
    expect($c['cible_non_vide']['etat'])->toBe('bloquant')->and($c['exclusions_saisies']['detail'])->toContain('600 personne')->toContain('« exclu.example » : 600')->not->toContain('premières examinées');
});

// ── Une adresse exclue, l'entreprise contactée par une autre ────────────────

/** Une fiche à deux adresses, la première exclue. Rend [liste, fiche]. @return array{0: int, 1: int} */
function as36DeuxAdresses(): array
{
    $liste = as36Liste(['a.un@exclu.example' => []]);
    $co = (int) DB::table('contacts')->where('email', 'a.un@exclu.example')->value('company_id');
    DB::table('contacts')->insert(['workspace_id' => test()->ws->id, 'company_id' => $co, 'first_name' => 'P', 'last_name' => 'Second', 'email' => 'b.deux@autre.example.test', 'email_status' => 'valid']);

    return [$liste, $co];
}

/** @return array{0: array<string, mixed>, 1: array<string, mixed>} estimation, contrôle « Exclure aussi » */
function as36Effet(int $liste): array
{
    $cible = as36Cible($liste, ['exclu.example']);
    as36Etape(1, ['cible' => $cible])->assertOk();

    return [test()->postJson(AS36 . '/' . test()->id . '/cible/estimation', $cible)->assertOk()->json(), as36Controles()['exclusions_saisies']];
}

test('adresse exclue mais entreprise contactée par une autre : dit, jamais « Personne de plus n’est écarté »', function () {
    [$liste] = as36DeuxAdresses();
    [$e, $c] = as36Effet($liste);
    expect($e['restant'])->toBe(1)->and($e['exclusions_par_element'])->toBe([['element' => 'exclu.example', 'ecartees' => 1, 'restent_contactees' => 1]])
        ->and($c['etat'])->toBe('attention')
        ->and($c['detail'])->toContain('« exclu.example » : 1, mais 1 entreprise(s) reste(nt) contactée(s) par une autre adresse')->not->toContain('Personne de plus');
});

test('deux contacts choisis un à un dans la même entreprise, un seul exclu : l’entreprise reste contactée, dit aussi', function () {
    [$liste, $co] = as36DeuxAdresses();
    DB::table('listes_manuelles_membres')->where('liste_id', $liste)->update(['retire_le' => now()]);
    foreach (DB::table('contacts')->where('company_id', $co)->orderBy('id')->pluck('id') as $contact) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws->id, 'liste_id' => $liste, 'contact_id' => $contact, 'origine' => 'coche']);
    }
    [$e, $c] = as36Effet($liste);
    // Une unité par entreprise : la personne exclue n'est pas un retrait de plus, l'entreprise reste contactée par sa collègue.
    expect($e['restant'])->toBe(1)->and($e['exclusions']['saisies'])->toBe(0)->and($e['exclusions_par_element'][0])->toMatchArray(['ecartees' => 1, 'restent_contactees' => 1])
        ->and($c['etat'])->toBe('attention')->and($c['detail'])->toContain('aucune entreprise ne l\'est en entier')->toContain('reste(nt) contactée(s) par une autre adresse');
});

test('l’autre adresse est opposée ou invalide : l’entreprise n’est plus contactée, l’écran ne le prétend pas', function (string $cas) {
    [$liste] = as36DeuxAdresses();
    $empreinte = ListeSuppression::empreinte('b.deux@autre.example.test');
    $cas === 'opposée'
        ? DB::table('email_suppressions')->insert(['scope' => 'business', 'email' => 'b.deux@autre.example.test', 'email_hash' => $empreinte, 'reason' => 'manual', 'source' => 'test'])
        : DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws->id, 'empreinte_adresse' => $empreinte, 'verdict' => 'invalide', 'motif' => 'inexistant', 'verifie_le' => now(), 'source' => 'test']);
    [$e, $c] = as36Effet($liste);
    expect($e['restant'])->toBe(0)->and($e['exclusions_par_element'][0]['restent_contactees'])->toBe(0)->and($c['detail'])->not->toContain('autre adresse');
})->with(['opposée', 'invalide']);

test('plus de 500 fiches : l’adresse exclue au 1er lot, l’autre retenue au 2e, l’entreprise compte une seule fois', function () {
    $liste = as36Grande(static fn (int $k): bool => $k === 0);
    $co = (int) DB::table('contacts')->where('email', 'p0@exclu.example')->value('company_id');
    DB::table('listes_manuelles_membres')->where('company_id', $co)->update(['contact_id' => DB::table('contacts')->where('company_id', $co)->value('id'), 'company_id' => null]);
    $second = DB::table('contacts')->insertGetId(['workspace_id' => $this->ws->id, 'company_id' => $co, 'first_name' => 'P', 'last_name' => 'Second', 'email' => 'second@garde.example.test', 'email_status' => 'valid']);
    DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws->id, 'liste_id' => $liste, 'contact_id' => $second, 'origine' => 'coche']);
    DB::statement('ANALYZE listes_manuelles_membres, contacts, companies');   // table remplie d'un coup : sans statistiques, le plan est très lent
    as36Assistant();
    [$e] = as36Effet($liste);
    expect($e['total'])->toBe(601)->and($e['exclusions_par_element'][0])->toMatchArray(['ecartees' => 1, 'restent_contactees' => 1]);
});

// ── Suites du verdict de #1053 ──────────────────────────────────────────────

/** Fiche à deux adresses (exclue, partagée) et autre fiche du même lot qui porte l'adresse partagée. Rend la liste. */
function as36Partagee(bool $autreEnPremier): int
{
    $partagee = 'commune@partage.example.test';
    $liste = as36Liste($autreEnPremier ? [$partagee => [], 'a.un@exclu.example' => []] : ['a.un@exclu.example' => [], $partagee => []]);
    $co = (int) DB::table('contacts')->where('email', 'a.un@exclu.example')->value('company_id');
    DB::table('contacts')->insert(['workspace_id' => test()->ws->id, 'company_id' => $co, 'first_name' => 'P', 'last_name' => 'Second', 'email' => $partagee, 'email_status' => 'valid']);

    return $liste;
}

test('autre adresse partagée avec une autre fiche du lot : elle reçoit le message, l’entreprise reste contactée', function (bool $autreEnPremier) {
    [$e, $c] = as36Effet(as36Partagee($autreEnPremier));
    expect($e['restant'])->toBe(1)->and($e['exclusions']['doublon'])->toBe(1)
        ->and($e['exclusions_par_element'][0])->toMatchArray(['ecartees' => 1, 'restent_contactees' => 1])
        ->and($c['etat'])->toBe('attention')->and($c['detail'])->toContain('par une autre adresse que celle exclue');
})->with(['l’autre fiche passe avant' => true, 'l’autre fiche passe après' => false]);

test('autre adresse partagée mais invalide : personne ne la reçoit, l’entreprise n’est pas dite contactée', function () {
    $liste = as36Partagee(true);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws->id, 'empreinte_adresse' => ListeSuppression::empreinte('commune@partage.example.test'), 'verdict' => 'invalide', 'motif' => 'inexistant', 'verifie_le' => now(), 'source' => 'test']);
    [$e] = as36Effet($liste);
    expect($e['restant'])->toBe(0)->and($e['exclusions_par_element'][0]['restent_contactees'])->toBe(0);
});

test('très grande cible, lecture partielle, tous les membres examinés exclus : « attention » avec une phrase claire, jamais « ok », sans bloquer', function () {
    $liste = as36Grande(static fn (int $k): bool => $k < 500);   // le 1er lot entier, seul lu
    $appels = 0;
    as36Assistant(function () use (&$appels): int {
        return ++$appels * 4_000_000_000;
    });
    as36Etape(1, ['cible' => as36Cible($liste, ['exclu.example'])])->assertOk();
    $c = as36Controles()['cible_non_vide'];
    expect($c['etat'])->toBe('attention')->and($c['detail'])->toContain('500')->toContain('examinées')->toContain('Exclure aussi');
});

test('lecture partielle qui garde du monde : la cible reste « ok »', function () {
    $liste = as36Grande(static fn (int $k): bool => $k < 499);
    $appels = 0;
    as36Assistant(function () use (&$appels): int {
        return ++$appels * 4_000_000_000;
    });
    as36Etape(1, ['cible' => as36Cible($liste, ['exclu.example'])])->assertOk();
    expect(as36Controles()['cible_non_vide'])->toMatchArray(['etat' => 'ok', 'detail' => null]);
});
