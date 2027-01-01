<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Sequenceur;
use App\Socle\Alertes\CourrielTransactionnel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\MembreJoignable;

/** R11 : assistant de création (brouillons, étapes, estimation, contrôles, code de validation). Fixtures exemple.test, aucun envoi réel. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const CRE_CLE = 'cle-de-test-r11-seulement-0123456789abcdef';
const CRE = '/api/v1/envoi/brouillons';

beforeEach(function () {
    config(['envoi.cles_codes_campagne' => ['1' => CRE_CLE], 'envoi.cle_codes_campagne_version' => 1]);
    $this->ws = $this->espace(true);
    $this->identiteComplete((string) $this->ws->id);
    $this->owner = $this->compte($this->ws, 'owner');
});

/** Crée un brouillon par la route (prêt = cible non vide et boîte active, sans contrôle bloquant) ; rend [id, version]. */
function creBrouillon($t, $user = null, string $nom = 'Campagne de test', bool $pret = true): array
{
    $r = $t->actingAs($user ?? $t->owner)->postJson(CRE, ['nom' => $nom])->assertCreated();
    $id = $r->json('id');
    $v = (int) $r->json('version');
    if (! $pret) {
        return [$id, $v];
    }
    $ws = $t->ws->id;
    DB::statement('SET session_replication_role = replica');
    $audience = DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'Audience ' . Str::random(5), 'member_count' => 1]);
    MembreJoignable::dansAudience($ws, (int) $audience);
    DB::statement('SET session_replication_role = origin');
    $boite = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => $ws, 'adresse' => 'boite@exemple.test', 'hote' => 'smtp.exemple.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'limite_jour' => 20]);
    DB::table('envoi_domaines')->insertOrIgnore(['workspace_id' => $ws, 'nom' => 'exemple.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']); // P-B : domaine déclaré des boîtes choisies
    $v = (int) creEtape($t, $id, $v, 1, ['cible' => ['type' => 'audience', 'reference' => (string) $audience, 'libelle' => 'Audience']])->assertOk()->json('version');
    $v = (int) creEtape($t, $id, $v, 3, ['boites' => [$boite]])->assertOk()->json('version');

    return [$id, $v];
}

function creEtape($t, string $id, int $v, int $etape, array $corps)
{
    return $t->actingAs($t->owner)->putJson(CRE . "/{$id}/etapes/{$etape}", $corps, ['If-Match' => (string) $v]);
}

/** Demande un code (courriel simulé) et rend le code à 6 chiffres lu dans le courriel. */
function creCode($t, string $id, $user = null): string
{
    Mail::fake();
    $t->actingAs($user ?? $t->owner)->postJson(CRE . "/{$id}/validation/code")->assertOk();
    $envoi = Mail::sent(CourrielTransactionnel::class)->last();
    preg_match('/\b(\d{6})\b/', $envoi->corps, $m);

    return $m[1];
}

test('401 sans session, 403 pour viewer, 403 pour admin sur écriture, 200 admin en lecture', function () {
    $this->postJson(CRE, ['nom' => 'x'])->assertUnauthorized();
    $admin = $this->compte($this->ws, 'admin');
    $viewer = $this->compte($this->ws, 'viewer');
    $this->actingAs($viewer)->getJson('/api/v1/envoi/creation/boites')->assertForbidden();
    $this->actingAs($admin)->getJson('/api/v1/envoi/creation/boites')->assertOk();
    $this->actingAs($admin)->postJson(CRE, ['nom' => 'x'])->assertForbidden();
    $this->actingAs($viewer)->postJson(CRE, ['nom' => 'x'])->assertForbidden();
});

test('POST brouillons : statut brouillon, version 1, sans séquence, réponse conforme au contrat', function () {
    $r = $this->actingAs($this->owner)->postJson(CRE, ['nom' => 'Ma campagne'])->assertCreated();
    expect(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Brouillon', $r->json()))->toBe([]);
    $ligne = DB::table('envoi_campagnes')->where('id', $r->json('id'))->first();
    expect($ligne->statut)->toBe('brouillon')->and($ligne->sequence_id)->toBeNull()->and($ligne->cree_par)->toBe($this->owner->id)
        ->and($r->headers->get('ETag'))->toBe('"1"');
    $this->actingAs($this->owner)->postJson(CRE, ['nom' => ''])->assertStatus(422);
});

test('GET brouillon : conforme ; autre espace = 404', function () {
    [$id] = creBrouillon($this);
    $r = $this->actingAs($this->owner)->getJson(CRE . "/{$id}")->assertOk();
    expect(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Brouillon', $r->json()))->toBe([]);
    $autre = $this->compte($this->espace(true), 'owner');
    $this->actingAs($autre)->getJson(CRE . "/{$id}")->assertNotFound();
});

test('PUT étape : If-Match obligatoire (428), version périmée 409, succès incrémente la version', function () {
    [$id, $v] = creBrouillon($this, null, 'x', false);
    $this->actingAs($this->owner)->putJson(CRE . "/{$id}/etapes/3", ['depart_immediat' => true])->assertStatus(428);
    creEtape($this, $id, $v, 3, ['depart_immediat' => true])->assertOk()->assertJsonPath('version', $v + 1)->assertHeader('ETag', '"' . ($v + 1) . '"');
    creEtape($this, $id, $v, 3, ['depart_immediat' => false])->assertStatus(409);   // même version lue deux fois
    $r = $this->actingAs($this->owner)->getJson(CRE . "/{$id}")->assertOk();
    expect($r->json('contenu.depart_immediat'))->toBeTrue()->and($r->json('etapes_faites'))->toBe([3]);
});

test('PUT étape 1 : cible sans adresse, type connu ; étape 2 : 3 messages au plus ; étape hors 1-5 refusée', function () {
    [$id, $v] = creBrouillon($this, null, 'x', false);
    creEtape($this, $id, $v, 1, ['cible' => ['type' => 'liste', 'reference' => 'a@exemple.test', 'libelle' => 'x']])->assertStatus(422);
    creEtape($this, $id, $v, 1, ['cible' => ['type' => 'inconnu', 'reference' => '1', 'libelle' => 'x']])->assertStatus(422);
    $quatre = array_map(fn ($i) => ['etape' => $i, 'message_id' => (string) Str::uuid(), 'delai_jours' => $i === 1 ? 0 : 3], [1, 2, 3, 4]);
    creEtape($this, $id, $v, 2, ['sequence' => $quatre])->assertStatus(422);
    creEtape($this, $id, $v, 6, [])->assertNotFound();
    $r = creEtape($this, $id, $v, 1, ['nom' => 'Renommée', 'cible' => ['type' => 'liste', 'reference' => '12', 'libelle' => 'Ma liste']])->assertOk();
    expect($r->json('nom'))->toBe('Renommée')->and(DB::table('envoi_campagnes')->where('id', $id)->value('cible'))->toContain('Ma liste');
});

test('PUT étape 2 : une relance part au moins 1 jour ouvré après, le premier message reste à 0', function () {
    [$id, $v] = creBrouillon($this, null, 'x', false);
    $etapes = static fn (array $delais): array => array_map(fn (int $d, int $i): array => ['etape' => $i + 1, 'message_id' => (string) Str::uuid(), 'delai_jours' => $d], $delais, array_keys($delais));
    foreach ([[0, 0], [0, 3, 0]] as $delais) {
        creEtape($this, $id, $v, 2, ['sequence' => $etapes($delais)])->assertStatus(422)->assertJsonPath('error', 'validation')
            ->assertJsonPath('message', 'Une relance part au moins 1 jour ouvré après le message précédent. Rien n\'a été enregistré.');
    }
    creEtape($this, $id, $v, 2, ['sequence' => $etapes([0, 1, 60])])->assertOk();
});

test('PUT étape sur une campagne qui n’est plus un brouillon : 409', function () {
    [$id, $v] = creBrouillon($this);
    creCode($this, $id);
    creEtape($this, $id, $v + 1, 3, ['plafond_jour' => 5])->assertStatus(409);
});

test('estimation : comptage libellé « estimation », borné à la cible demandée ; 100 000 fiches sous la limite de temps', function () {
    [$id] = creBrouillon($this, null, 'x', false);
    $ws = $this->ws->id;
    DB::statement('SET session_replication_role = replica');
    $audience = DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'Audience R11', 'member_count' => 0, 'refreshed_at' => now()]);
    DB::statement('INSERT INTO audience_members (audience_id, company_id, workspace_id) SELECT ?, g, ? FROM generate_series(1, 100000) g', [$audience, $ws]);
    DB::statement('SET session_replication_role = origin');
    $debut = microtime(true);
    $r = $this->actingAs($this->owner)->postJson(CRE . "/{$id}/cible/estimation", ['type' => 'audience', 'reference' => (string) $audience])->assertOk();
    expect(microtime(true) - $debut)->toBeLessThan(5.0)
        ->and($r->json('total'))->toBe(100000)->and($r->json('estimation'))->toBeTrue()
        ->and($r->json('restant'))->toBe($r->json('total') - $r->json('exclus'));
    $inconnue = $this->actingAs($this->owner)->postJson(CRE . "/{$id}/cible/estimation", ['type' => 'audience', 'reference' => '999999'])->assertOk();
    expect($inconnue->json('total'))->toBe(0);
});

test('contrôles : 7 contrôles dans l’ordre du contrat, boîtes absentes = bloquant, jamais « ok » sans preuve', function () {
    [$id] = creBrouillon($this, null, 'x', false);
    $r = $this->actingAs($this->owner)->getJson(CRE . "/{$id}/controles")->assertOk();
    expect($r->json('controles'))->toHaveCount(7);
    foreach ($r->json('controles') as $c) {
        expect(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Controle', $c))->toBe([]);
    }
    $par = array_column($r->json('controles'), 'etat', 'code');
    expect($par['boites_pretes'])->toBe('bloquant')->and($par['cible_non_vide'])->toBe('bloquant')
        ->and($par['opposition_retiree'])->not->toBe('ok')->and($par['domaines_sains'])->not->toBe('ok')
        ->and($r->json('bloquants'))->toBe(count(array_filter($par, fn ($e) => $e === 'bloquant')));
});

test('contrôles : « Domaines sains » dit quand le domaine est trop jeune, et la date où il sera prêt', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 10:00:00', 'UTC'));
    [$id, $v] = creBrouillon($this);
    $domaines = fn () => collect($this->actingAs($this->owner)->getJson(CRE . "/{$id}/controles")->assertOk()->json('controles'))->firstWhere('code', 'domaines_sains');
    expect($domaines()['detail'])->not->toContain('trop jeune');

    DB::table('envoi_domaines')->where('workspace_id', $this->ws->id)->update(['achete_le' => '2026-12-20']);
    $jeune = $domaines();
    // Ajouté le 20/12 : la porte d'envoi exige 21 jours calendaires, soit le 10/01/2027.
    expect($jeune['etat'])->toBe('attention')->and($jeune['detail'])->toContain('exemple.test')->toContain('trop jeune')->toContain('10/01/2027')
        ->and(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Controle', $jeune))->toBe([]);

    // Sans boîte choisie, c'est le premier domaine prêt qui expédie : il est jugé de même.
    creEtape($this, $id, $v, 3, ['boites' => []])->assertOk();
    expect($domaines()['detail'])->toContain('exemple.test')->toContain('10/01/2027');

    // La veille de la date : encore trop jeune ; le jour dit : plus rien à signaler.
    Carbon::setTestNow(Carbon::parse('2027-01-09 10:00:00', 'UTC'));
    expect($domaines()['detail'])->toContain('trop jeune');
    Carbon::setTestNow(Carbon::parse('2027-01-10 10:00:00', 'UTC'));
    expect($domaines()['detail'])->not->toContain('trop jeune');
    Carbon::setTestNow();
});

test('apercu : rendu sans envoi ; test : 409 envoi_ferme_palier_0 sans aucun effet', function () {
    [$id] = creBrouillon($this);
    Mail::fake();
    $avant = DB::table('envoi_campagnes')->count();
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/test", ['etape' => 1])->assertStatus(409)->assertJsonPath('error', 'envoi_ferme_palier_0');
    Mail::assertNothingSent();
    expect(DB::table('envoi_campagnes')->count())->toBe($avant)->and($this->resolutions)->toBe(0);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/apercu", ['etape' => 1])->assertStatus(422)->assertJsonPath('error', 'etape_inconnue');   // F2a-2 : plus de 501 ; ce brouillon n'a pas de séquence
});

test('destinataires-exemples : 3 fiches au plus, champs du contrat seulement ; cibles et boîtes conformes', function () {
    $ws = $this->ws->id;
    DB::statement('SET session_replication_role = replica');
    foreach ([1, 2, 3, 4, 5] as $i) {
        DB::table('contacts')->insert(['id' => $i, 'workspace_id' => $ws, 'company_id' => 100 + $i, 'first_name' => "Prenom{$i}", 'last_name' => "Nom{$i}", 'email' => "p{$i}@exemple.test"]);
    }
    DB::statement('SET session_replication_role = origin');
    $r = $this->actingAs($this->owner)->getJson('/api/v1/envoi/creation/destinataires-exemples')->assertOk();
    expect($r->json('data'))->toHaveCount(3);
    foreach ($r->json('data') as $d) {
        expect(ContratOpenApiEnvoi::ecarts('creation.yaml', 'DestinataireExemple', $d))->toBe([])->and(array_keys($d))->toEqualCanonicalizing(['id', 'libelle', 'prenom', 'organisation']);
    }
    expect(json_encode($r->json()))->not->toContain('@');
    $this->actingAs($this->owner)->getJson('/api/v1/envoi/creation/cibles')->assertOk()->assertJsonStructure(['data']);
    $b = $this->actingAs($this->owner)->getJson('/api/v1/envoi/creation/boites')->assertOk();
    expect($b->json('data'))->toBe([]);
});

test('code : envoyé à l’adresse de connexion de l’auteur seulement, gardé en empreinte HMAC, 3 par 15 minutes', function () {
    [$id] = creBrouillon($this);
    $code = creCode($this, $id);
    Mail::assertSent(CourrielTransactionnel::class, fn ($m) => $m->hasTo($this->owner->email) && count($m->to) === 1);
    $ligne = DB::table('envoi_campagne_codes')->where('campagne_id', $id)->first();
    expect($ligne->empreinte)->toBe(DepotCampagnes::empreinteCode($code, 1))->and(json_encode($ligne))->not->toContain($code)
        ->and(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('a_valider');
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/validation/code")->assertOk();
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/validation/code")->assertOk();
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/validation/code")->assertStatus(429);
    // un autre propriétaire de l’espace n’est pas l’auteur : refus, aucun courriel
    $autre = $this->compte($this->ws, 'owner');
    Mail::fake();
    $this->actingAs($autre)->postJson(CRE . "/{$id}/validation/code")->assertForbidden();
    Mail::assertNothingSent();
});

test('valider : sans code 422, mauvais code puis 5 tentatives = verrou même avec le bon code', function () {
    [$id] = creBrouillon($this);
    $code = creCode($this, $id);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", [])->assertStatus(422);
    $faux = $code === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => $faux])->assertStatus(422);
    }
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => $code])->assertStatus(422);
    expect(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('a_valider');
});

test('valider : code expiré refusé (10 minutes)', function () {
    [$id] = creBrouillon($this);
    creCode($this, $id);
    app(DepotCampagnes::class)->emettreCode($this->ws->id, $id, '424242', -1);   // déjà expiré
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => '424242'])->assertStatus(422);
    expect(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('a_valider');
});

test('valider : bon code = programmée sans séquence ni inscription ; second usage du même code refusé', function () {
    [$id] = creBrouillon($this);
    $code = creCode($this, $id);
    $r = $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => $code])->assertOk();
    expect(ContratOpenApiEnvoi::ecarts('commun.yaml', 'CampagneResume', $r->json('campagne')))->toBe([]);
    $ligne = DB::table('envoi_campagnes')->where('id', $id)->first();
    expect($ligne->statut)->toBe('programmee')->and($ligne->sequence_id)->toBeNull()
        ->and(Carbon::parse($r->json('annulable_jusqua'))->diffInSeconds(now(), true))->toBeLessThanOrEqual(300)
        ->and(DB::table('envoi_sequences')->count())->toBe(0)->and(DB::table('envoi_inscriptions')->count())->toBe(0);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => $code])->assertStatus(409);
    expect($this->resolutions)->toBe(0);
});

test('annuler-validation : dans les 5 minutes retour brouillon ; après 5 minutes 409', function () {
    [$id] = creBrouillon($this);
    $code = creCode($this, $id);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => $code])->assertOk();
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/campagnes/{$id}/annuler-validation")->assertOk()->assertJsonPath('id', $id);
    expect(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('brouillon');

    [$id2] = creBrouillon($this);
    $code2 = creCode($this, $id2);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id2}/valider", ['code' => $code2])->assertOk();
    Carbon::setTestNow(now()->addMinutes(6));
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/campagnes/{$id2}/annuler-validation")->assertStatus(409);
    Carbon::setTestNow();
    expect(DB::table('envoi_campagnes')->where('id', $id2)->value('statut'))->toBe('programmee');
});

test('aucune route de création n’appelle le Séquenceur ni le serveur d’envoi', function () {
    $this->app->bind(Sequenceur::class, fn () => throw new \RuntimeException('Sequenceur interdit'));
    [$id, $v] = creBrouillon($this);
    $code = creCode($this, $id);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/valider", ['code' => $code])->assertOk();
    expect($this->resolutions)->toBe(0);
});

test('code et valider refusés (422) tant qu’un contrôle est bloquant', function () {
    [$id] = creBrouillon($this, null, 'x', false);
    $this->actingAs($this->owner)->postJson(CRE . "/{$id}/validation/code")->assertStatus(422)->assertJsonPath('error', 'controles_bloquants');
});

test('deux valider CONCURRENTS avec le même code = un seul succès (processus réels, deux connexions)', function () {
    $proprio = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $camp = (string) Str::uuid();
    $boite = (string) Str::uuid();
    $auteur = 'auteur-concurrent';
    $proprio->table('workspaces')->insert(['id' => $ws, 'slug' => 'zz-vc-' . substr($ws, 0, 6), 'name' => 'Concurrence valider', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $proprio->statement("SET session_replication_role = 'replica'");
    $audience = $proprio->table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'Concurrence', 'member_count' => 1]);
    MembreJoignable::dansAudience($ws, (int) $audience, 'pgsql_owner');
    $proprio->statement("SET session_replication_role = 'origin'");
    $proprio->table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => $ws, 'adresse' => 'boite@exemple.test', 'hote' => 'smtp.exemple.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    $proprio->table('envoi_domaines')->insertOrIgnore(['workspace_id' => $ws, 'nom' => 'exemple.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']); // P-B : domaine déclaré des boîtes choisies
    $proprio->table('envoi_identite_versions')->insert(['workspace_id' => $ws, 'raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l’Exemple',
        'signature' => '', 'bloc_information' => 'Source publique (article 14 du RGPD).', 'auteur' => 'test']); // identité complète : exigée pour valider
    $contenu = ['cible' => ['type' => 'audience', 'reference' => (string) $audience, 'libelle' => 'x'], 'plafond_jour' => 5];
    $proprio->table('envoi_campagnes')->insert(['id' => $camp, 'workspace_id' => $ws, 'nom' => 'x', 'cible' => json_encode(['type' => 'audience', 'reference' => (string) $audience, 'libelle' => 'x']),
        'boites' => '{' . $boite . '}', 'nb_etapes' => 1, 'saisie' => json_encode(['contenu' => $contenu, 'etapes_faites' => [1, 3]]), 'cree_par' => $auteur]);
    $proprio->table('envoi_campagnes')->where('id', $camp)->update(['statut' => 'a_valider', 'version' => 2]);
    $proprio->table('envoi_campagne_codes')->insert(['workspace_id' => $ws, 'campagne_id' => $camp, 'empreinte' => DepotCampagnes::empreinteCode('424242', 1), 'cle_version' => 1, 'expire_le' => now()->addMinutes(10)]);
    putenv('ENVOI_CLES_CODES_CAMPAGNE=' . json_encode(['1' => CRE_CLE]));
    try {
        $depart = microtime(true) + 4;
        $procs = $tubes = [];
        foreach ([1, 2, 3] as $i) {
            $procs[$i] = proc_open([PHP_BINARY, base_path('tests/Support/campagne-valider-concurrent.php'), $ws, $auteur, $camp, '424242', sprintf('%.4F', $depart)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes[$i]);
        }
        $reussites = 0;
        foreach ($procs as $i => $p) {
            $sortie = stream_get_contents($tubes[$i][1]) . stream_get_contents($tubes[$i][2]);
            $code = proc_close($p);
            expect($code)->toBeIn([0, 3], $sortie);
            $reussites += $code === 0 ? 1 : 0;
        }
        expect($reussites)->toBe(1)
            ->and($proprio->table('envoi_campagnes')->where('id', $camp)->value('statut'))->toBe('programmee')
            ->and($proprio->table('envoi_campagnes_journal')->where('campagne_id', $camp)->where('transition', 'a_valider>programmee')->count())->toBe(1);
    } finally {
        putenv('ENVOI_CLES_CODES_CAMPAGNE');
        $proprio->statement("SET session_replication_role = 'replica'");
        foreach (['envoi_campagnes_journal', 'envoi_campagne_codes', 'envoi_campagnes', 'envoi_boites', 'envoi_domaines', 'envoi_identite_versions', 'audience_members', 'email_audiences', 'contacts', 'companies'] as $t) {
            $proprio->table($t)->where('workspace_id', $ws)->delete();
        }
        $proprio->table('workspaces')->where('id', $ws)->delete();
        $proprio->statement("SET session_replication_role = 'origin'");
    }
});

test('JJ-PL : le plafond par jour d’une campagne n’est pas appliqué par l’envoi, il est refusé à la saisie avec la raison', function () {
    [$id, $v] = creBrouillon($this, null, 'x', false);
    $r = creEtape($this, $id, $v, 3, ['plafond_jour' => 10])->assertStatus(422);
    expect((string) $r->json('message'))->toContain('plafond par jour')->toContain('pas pris en charge');
    expect((int) DB::table('envoi_campagnes')->where('id', $id)->value('version'))->toBe($v);
    creEtape($this, $id, $v, 3, ['plafond_jour' => null])->assertOk();
});

/* ───────── Recette D1 et D7 ───────── */

function creControle($t, string $id, string $code): array
{
    return collect($t->actingAs($t->owner)->getJson(CRE . "/{$id}/controles")->assertOk()->json('controles'))->firstWhere('code', $code);
}

test('D1 : l’assistant dit s’il manque le bloc d’information ; complet, le contrôle est vert', function () {
    $this->identiteComplete((string) $this->ws->id, ''); // le bloc d'information manque
    [$id] = creBrouillon($this);
    $avant = creControle($this, $id, 'identite_expediteur');
    // Recette U6 d4 : rien ne partira, c'est donc un bloquant, affiché comme tel et compté.
    expect($avant['etat'])->toBe('bloquant')->and($avant['detail'])->toContain('bloc d’information')->toContain('rien ne partira');
    expect($this->actingAs($this->owner)->getJson(CRE . "/{$id}/controles")->json('bloquants'))->toBeGreaterThan(0);

    app(DepotReglages::class)->enregistrerIdentite($this->ws->id, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l’Exemple',
        'signature' => '', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
    expect(creControle($this, $id, 'identite_expediteur')['etat'])->toBe('ok');
});

test('D1 : un bloc d’information avec un passage « [à compléter » n’est pas enregistré', function (string $passage) {
    $identite = ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l’Exemple', 'signature' => '',
        'lien_desinscription' => true, 'lien_rendez_vous' => null, 'bloc_information' => 'Vos données viennent de ' . $passage . ' : la source].'];
    $this->actingAs($this->owner)->putJson('/api/v1/envoi/reglages/identite', $identite)->assertStatus(422);
})->with([
    'tel que proposé' => ['[à compléter'],
    'en majuscules' => ['[À COMPLÉTER'],
    'sans accents' => ['[a completer'],
    'accents décomposés' => ["[a\u{300} comple\u{301}ter"],
    'avec une espace' => ["[ à\u{a0}compléter"],
]);

test('D7 : le contexte donne le vrai plafond du jour des boîtes choisies et sa montée de chauffe', function () {
    [$id] = creBrouillon($this);
    $boite = DB::table('envoi_boites')->where('workspace_id', $this->ws->id)->value('id');
    $r = $this->actingAs($this->owner)->getJson('/api/v1/envoi/creation/contexte?boites[]=' . $boite)->assertOk()->json('rythme');

    // Un brouillon d'avant le refus à la saisie (JJ-PL) porte encore son plafond : le contrôle le compare au même nombre.
    DB::table('envoi_campagnes')->where('id', $id)->update(['saisie' => DB::raw("jsonb_set(saisie, '{contenu,plafond_jour}', '10')"), 'version' => DB::raw('version + 1')]);

    // Boîte neuve : 10 par jour les cinq premiers jours d'envoi, puis 18, puis 25.
    expect($r['par_jour'])->toBe(10)->and($r['domaine'])->toBe('exemple.test')
        ->and(array_slice($r['jours'], 0, 6))->toBe([10, 10, 10, 10, 10, 18])->and($r['jours'])->toHaveCount(20)
        ->and(creControle($this, $id, 'plafond_respecte')['etat'])->toBe('ok');
});

test('destinataires-exemples : le libellé montre l’entreprise, sans prénom ni adresse', function () {
    $ws = $this->ws->id;
    DB::statement('SET session_replication_role = replica');
    DB::table('companies')->insert(['id' => 201, 'workspace_id' => $ws, 'siren' => '200000001', 'denomination' => 'Atelier Exemple', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}']);
    foreach ([1 => 201, 2 => 999] as $i => $entreprise) {
        DB::table('contacts')->insert(['id' => $i, 'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => "Prenom{$i}", 'last_name' => "Nom{$i}", 'email' => "p{$i}@exemple.test"]);
    }
    DB::statement('SET session_replication_role = origin');
    $r = $this->actingAs($this->owner)->getJson('/api/v1/envoi/creation/destinataires-exemples')->assertOk();
    expect(array_column($r->json('data'), 'libelle'))->toBe(['Atelier Exemple', 'Contact sans entreprise']);
});
