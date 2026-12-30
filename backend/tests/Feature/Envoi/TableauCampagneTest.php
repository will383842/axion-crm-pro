<?php

use App\Envoi\Campagnes\BilanCampagne;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * Tableau de campagne : cible gardée au début de la préparation, « Visés, Retenus, Partis, Écartés », passages de la famille,
 * nouvelles entreprises, journal en phrases, export. Chaque comportement passe par la vraie préparation. Données fictives. Aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

/** @return array{User, string} compte fictif et son espace (produit Envoi actif) */
function tcampCompte(string $role = 'owner'): array
{
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'tab-' . Str::random(8), 'name' => 'Tableau', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    $user = User::create(['id' => (string) Str::uuid(), 'email' => 'c-' . Str::random(8) . '@exemple.test', 'name' => 'Camille Essai',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]), 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $user->assignRole($role);

    return [$user, (string) $ws];
}

/** @param  array<string, mixed>  $contact  @return array{int, int} [entreprise, contact] */
function tcampFiche(string $ws, array $contact = []): array
{
    $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société ' . Str::random(6), 'discovery_source' => 'insee']));

    return [$e, tcampContact($ws, $e, $contact)];
}

/** @param  array<string, mixed>  $contact */
function tcampContact(string $ws, int $entreprise, array $contact = []): int
{
    return (int) DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Prenom',
        'last_name' => 'Nom' . Str::random(8), 'email' => 'p.' . Str::lower(Str::random(10)) . '@societe.example.test', 'email_status' => 'valid']);
}

/** @param  list<int>  $entreprises */
function tcampListe(string $ws, array $entreprises, ?int $liste = null): int
{
    $liste ??= (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }

    return $liste;
}

/** Une campagne programmée par le chemin légal. */
function tcampCampagne(string $ws, string $type, int $reference, ?string $auteur = null): string
{
    $s = app(ServiceMessagesTypes::class);
    $texte = Str::random(8);
    $m = $s->creer($ws, "Message {$texte}", "Objet {$texte}", "Corps {$texte}", 'le fondateur');
    $s->valider($ws, $m['id'], 1);
    $id = app(DepotCampagnes::class)->creer(
        $ws,
        'Campagne fictive',
        ['type' => $type, 'reference' => (string) $reference, 'libelle' => 'Cible fictive'],
        [],
        1,
        ['contenu' => ['sequence' => [['etape' => 1, 'message_id' => $m['id'], 'delai_jours' => 0]]], 'etapes_faites' => []],
        'le fondateur',
    );
    tcampProgrammer($ws, $id, 1, $auteur);

    return $id;
}

/** La validation est datée d'il y a dix minutes : la fenêtre d'annulation est close. */
function tcampProgrammer(string $ws, string $id, int $version, ?string $auteur = null): void
{
    app(DepotCampagnes::class)->transitionner($ws, $id, 'a_valider', $version, $auteur ?? 'le fondateur', 'test', 'cle-tab-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => $version + 2]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => $auteur ?? 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);
}

function tcampPreparer(string $ws, string $id): void
{
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    (new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class)))
        ->materialiser($ws, $id, new DateTimeImmutable('2026-11-16 07:00', new DateTimeZone('Europe/Paris')));
}

function tcampOpposer(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'source' => 'user_request', 'created_at' => now()]);
}

function tcampAdresse(int $contact): string
{
    return (string) DB::table('contacts')->where('id', $contact)->value('email');
}

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Carbon::setTestNow(Carbon::parse('2026-11-16 07:00:00', 'Europe/Paris'));
    config(['envoi.plafond_jour' => 20]);
    [$this->user, $this->ws] = tcampCompte();
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
});

test('cible figée 1 : écrite une fois au début de la préparation, avec critères, réglage, délais et auteur, sans aucune adresse', function () {
    [$a, $ca] = tcampFiche($this->ws);
    $audience = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'Boulangers de essai@societe.example.test', 'refreshed_at' => now(), 'member_count' => 1,
        'criteria' => json_encode(['and' => [['field' => 'nom_contient', 'value' => 'quelqu.un@societe.example.test']]]), 'destinataires_mode' => 'nominatives', 'destinataires_fonctions' => '{}']);
    DB::table('audience_members')->insert(['audience_id' => $audience, 'workspace_id' => $this->ws, 'company_id' => $a, 'contact_id' => $ca]);
    $id = tcampCampagne($this->ws, 'audience', $audience, (string) $this->user->id);

    tcampPreparer($this->ws, $id);
    DB::table('email_audiences')->where('id', $audience)->update(['name' => 'Renommé', 'criteria' => '{}']);
    tcampPreparer($this->ws, $id);

    $lignes = DB::table('envoi_campagnes_cibles_figees')->where('campagne_id', $id)->get();
    expect($lignes)->toHaveCount(1);
    $f = $lignes[0];
    expect($f->type)->toBe('audience')->and($f->nom)->toBe('Boulangers de adresse masquée')->and($f->membres)->toBe(1)
        ->and($f->delai_entreprise_jours)->toBe(90)->and($f->delai_personne_jours)->toBe(90)->and($f->auteur)->toBe((string) $this->user->id)
        ->and((array) json_decode($f->reglage, true))->toBe(['mode' => 'nominatives', 'fonctions' => [], 'personnes_cochees' => false])
        ->and($f->criteres . $f->nom . $f->reglage . $f->exclusions)->not->toContain('@');
});

test('cible figée 2 : ajout seul, cloisonnée par espace, aucune adresse admise par la base', function () {
    [$a] = tcampFiche($this->ws);
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a]));
    tcampPreparer($this->ws, $id);

    foreach (['update envoi_campagnes_cibles_figees set nom = \'autre\'', 'delete from envoi_campagnes_cibles_figees'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'ajout seulement');
    }
    $copie = (array) DB::table('envoi_campagnes_cibles_figees')->first();
    unset($copie['id']);
    $autre = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a]));
    expect(fn () => DB::transaction(fn () => DB::table('envoi_campagnes_cibles_figees')->insert(['campagne_id' => $autre, 'nom' => 'x@societe.example.test'] + $copie)))
        ->toThrow(QueryException::class, 'sans_adresse');
    [, $ailleurs] = tcampCompte();
    $role = (string) config('database.connections.pgsql_app.username', 'axion_app');
    $vues = WorkspaceContext::run($ailleurs, fn () => DB::transaction(function () use ($role): int {
        DB::statement('SET LOCAL ROLE "' . $role . '"');
        $n = DB::table('envoi_campagnes_cibles_figees')->count();
        DB::statement('RESET ROLE');

        return $n;
    }));
    expect($vues)->toBe(0);
});

test('bilan : chaque motif de la sélection est rangé, et les écartés sont tous expliqués', function () {
    $ranges = array_merge(BilanCampagne::HORS_MOTIFS, ...array_values(array_column(BilanCampagne::GROUPES, 1)));
    expect(array_values(array_diff(SelectionDestinataires::MOTIFS, $ranges)))->toBe([])
        ->and(BilanCampagne::GROUPES)->toHaveCount(6);

    [$a] = tcampFiche($this->ws);
    [$b, $cb] = tcampFiche($this->ws);
    [$c] = tcampFiche($this->ws, ['email_status' => 'unknown']);
    tcampContact($this->ws, $a);
    tcampOpposer(tcampAdresse($cb));
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a, $b, $c]));
    tcampPreparer($this->ws, $id);

    $r = $this->actingAs($this->user)->getJson('/api/v1/envoi/campagnes/' . $id)->assertOk();
    $bilan = $r->json('bilan');
    $motifs = array_column($bilan['motifs'], 'nombre', 'cle');
    expect($bilan['vises'])->toBe(3)->and($bilan['retenus'])->toBe(1)->and($bilan['ecartes'])->toBe(2)->and($bilan['partis'])->toBe(0)
        ->and($motifs['opposition'])->toBe(1)->and($motifs['adresse_non_verifiee'])->toBe(1)->and(array_sum($motifs))->toBe(2)
        ->and($motifs)->not->toHaveKey('autre')->and($bilan['provisoire'])->toBeFalse()
        ->and($r->json('cible_figee.type'))->toBe('liste')->and($r->json('cible_figee.membres'))->toBe(3);
});

test('bilan : un compteur inconnu reste visible sous « Autre raison »', function () {
    $b = BilanCampagne::depuis(['membres' => 5, 'inscrits' => 2, 'opposition' => 1, 'motif_de_demain' => 2], 'en_cours', 0);
    expect($b['ecartes'])->toBe(3)->and(array_column($b['motifs'], 'nombre', 'cle')['autre'])->toBe(2)->and($b['provisoire'])->toBeTrue()
        ->and(BilanCampagne::depuis([], 'en_cours', 0))->toBeNull();
});

test('passages et nouvelles entreprises : la famille seule, et le compte suit la sélection réelle', function () {
    [$a] = tcampFiche($this->ws);
    $liste = tcampListe($this->ws, [$a]);
    $id = tcampCampagne($this->ws, 'liste', $liste);
    $url = "/api/v1/envoi/campagnes/{$id}";
    $this->actingAs($this->user)->getJson("{$url}/nouveaux")->assertStatus(409)->assertJsonPath('error', 'preparation_non_terminee');
    tcampPreparer($this->ws, $id);
    expect($this->getJson("{$url}/nouveaux")->assertOk()->json('nombre'))->toBe(0);

    [$n] = tcampFiche($this->ws);
    [$o, $co] = tcampFiche($this->ws);
    [$v, $cv] = tcampFiche($this->ws);
    DB::table('contacts')->where('id', $cv)->update(['email_status' => 'unknown']);
    tcampOpposer(tcampAdresse($co));
    tcampListe($this->ws, [$n, $o, $v], $liste);

    $r = $this->getJson("{$url}/nouveaux")->assertOk();
    expect($r->json('nombre'))->toBe(1)->and($r->json('complet'))->toBeTrue()->and($r->json('depuis'))->toStartWith('2026-');
    expect(DB::table('envoi_inscriptions')->count())->toBe(1); // compter n'inscrit personne

    Carbon::setTestNow(Carbon::now()->addMinute());
    $copie = app(GestesCampagne::class)->dupliquer($this->ws, $id, ['nom' => 'Aux nouveaux', 'garder_cible' => true, 'garder_messages' => true, 'meme_campagne' => true], 'le fondateur', null);
    app(GestesCampagne::class)->dupliquer($this->ws, $id, ['nom' => 'Autre campagne', 'garder_cible' => true, 'garder_messages' => true, 'meme_campagne' => false], 'le fondateur', null);
    $passages = $this->getJson("{$url}/passages")->assertOk()->json('data');
    expect(array_column($passages, 'nom'))->toBe(['Campagne fictive', 'Aux nouveaux'])
        ->and(array_column($passages, 'retenus'))->toBe([1, 0])->and(array_column($passages, 'courant'))->toBe([true, false])
        ->and($passages[1]['id'])->toBe((string) $copie->id);
});

test('journal : des phrases simples, le nom du compte, la cible et le frein', function () {
    [$a] = tcampFiche($this->ws);
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a]), (string) $this->user->id);
    Carbon::setTestNow(Carbon::now()->addMinute());
    tcampPreparer($this->ws, $id);

    $phrases = array_column($this->actingAs($this->user)->getJson("/api/v1/envoi/campagnes/{$id}/journal")->assertOk()->json('data'), 'phrase');

    expect($phrases)->toContain('Camille Essai a demandé la validation.', 'Camille Essai a validé la campagne.')
        ->and(implode(' ', $phrases))->toContain('Préparation commencée sur la liste')->toContain('90 jours par entreprise')->not->toContain((string) $this->user->id)->not->toContain('@');
});

test('export : droits, oppositions filtrées, journal, autre espace', function () {
    [$a, $ca] = tcampFiche($this->ws);
    [$b, $cb] = tcampFiche($this->ws);
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a, $b]));
    tcampPreparer($this->ws, $id);
    tcampOpposer(tcampAdresse($cb));
    $url = "/api/v1/envoi/campagnes/{$id}/destinataires/export";

    $reponse = $this->actingAs($this->user)->get($url)->assertOk();
    $csv = $reponse->streamedContent();
    expect($csv)->toContain('Prénom;Nom;Adresse')->toContain(tcampAdresse($ca))->not->toContain(tcampAdresse($cb))
        ->and($reponse->headers->get('X-Lignes-Exclues'))->toBe('1');
    $trace = DB::table('business_events')->where('workspace_id', $this->ws)->where('action', 'envoi.campagne.export')->first();
    expect($trace)->not->toBeNull()->and($trace->context)->not->toContain('@');

    [$admin, $espaceAdmin] = tcampCompte('admin');
    $this->actingAs($admin)->get($url)->assertNotFound(); // la campagne d'un autre espace
    foreach (['operator', 'viewer'] as $role) {
        [$autre] = tcampCompte($role);
        $this->actingAs($autre)->getJson($url)->assertForbidden();
        $this->actingAs($autre)->getJson("/api/v1/envoi/campagnes/{$id}/journal")->assertForbidden();
    }
    $this->actingAs($admin)->getJson("/api/v1/envoi/campagnes/{$id}/passages")->assertNotFound();
});

test('contrat : la fiche et les quatre lectures suivent campagnes.yaml', function () {
    [$a] = tcampFiche($this->ws);
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a]));
    tcampPreparer($this->ws, $id);
    $this->actingAs($this->user);
    $fiche = $this->getJson("/api/v1/envoi/campagnes/{$id}")->assertOk();
    foreach (['BilanCampagne' => $fiche->json('bilan'), 'CibleFigee' => $fiche->json('cible_figee'),
        'PassageCampagne' => $this->getJson("/api/v1/envoi/campagnes/{$id}/passages")->json('data.0'),
        'NouvellesEntreprises' => $this->getJson("/api/v1/envoi/campagnes/{$id}/nouveaux")->json(),
        'LigneJournalCampagne' => $this->getJson("/api/v1/envoi/campagnes/{$id}/journal")->json('data.0')] as $schema => $valeur) {
        expect(ContratOpenApiEnvoi::ecarts('campagnes.yaml', $schema, $valeur))->toBe([], $schema);
    }
});
