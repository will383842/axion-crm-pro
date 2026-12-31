<?php

use App\Envoi\Campagnes\BilanCampagne;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SuiviFamille;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Sequence\Sequenceur;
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
use Tests\Support\AuteurRegistre;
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
    // « depuis » : la date que la base a posée au début de la préparation (son horloge, pas Carbon).
    $debut = (string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->value('cree_le');
    $attendu = (new DateTimeImmutable($debut))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    expect($r->json('nombre'))->toBe(1)->and($r->json('complet'))->toBeTrue()->and($r->json('depuis'))->toBe($attendu);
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

/** Le premier message de chaque inscrit est parti à cette date : au registre, l'inscription est finie. */
function tcampPartir(string $ws, string $id, string $le): void
{
    $auteur = AuteurRegistre::pour($ws);
    $sequence = (string) DB::table('envoi_campagnes')->where('id', $id)->value('sequence_id');
    foreach (DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->get() as $i) {
        $depart = (string) Str::uuid();
        DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws, 'user_id' => $auteur, 'cle_depart' => 'zz-' . $depart,
            'empreinte_destinataire' => hash('sha256', 'd' . $depart), 'empreinte_message' => hash('sha256', 'm' . $depart), 'issue' => 'parti']);
        DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd' . $depart),
            'parti_le' => $le, 'origine' => 'campagne', 'entreprise_id' => $i->entreprise_id, 'contact_id' => $i->contact_id,
            'campagne_id' => $id, 'sequence_id' => $sequence, 'inscription_id' => $i->id, 'etape' => 1]);
    }
    DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->update(['statut' => 'terminee']);
}

/** La copie « pour les nouveaux », validée puis prête à être préparée. */
function tcampPassage(string $ws, string $source): string
{
    $copie = (string) app(GestesCampagne::class)->dupliquer($ws, $source, ['nom' => 'Passage', 'garder_cible' => true, 'garder_messages' => true, 'meme_campagne' => true], 'le fondateur', null)->id;
    tcampProgrammer($ws, $copie, 1);

    return $copie;
}

test('histoire : 30 entreprises, trois passages, oppositions et déjà contactées : les nombres tombent juste, et « nouvelles » annonce le passage suivant', function () {
    $this->actingAs($this->user);
    $f = array_map(fn (): array => tcampFiche($this->ws), range(1, 30));
    $ids = array_column($f, 0);
    $liste = tcampListe($this->ws, array_slice($ids, 0, 12));
    tcampOpposer(tcampAdresse($f[0][1]));
    DB::table('contacts')->where('id', $f[1][1])->update(['email_status' => 'unknown']);
    DB::table('companies')->where('id', $ids[2])->update(['lifecycle_stage' => 'client']);
    // Une AUTRE campagne a écrit aux fiches 13 et 14 il y a un mois.
    $autre = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$ids[12], $ids[13]]));
    tcampPreparer($this->ws, $autre);
    tcampPartir($this->ws, $autre, '2026-10-16 10:00:00+02');

    $lire = function (string $id): array {
        $b = $this->getJson("/api/v1/envoi/campagnes/{$id}")->assertOk()->json('bilan');
        $motifs = array_filter(array_column($b['motifs'], 'nombre', 'cle'));
        expect($b['vises'])->toBe($b['retenus'] + $b['ecartes'])->and(array_sum($motifs))->toBe($b['ecartes'])->and($motifs)->not->toHaveKey('autre');

        return [$b['vises'], $b['retenus'], $motifs];
    };
    $nouveaux = fn (string $id): int => $this->getJson("/api/v1/envoi/campagnes/{$id}/nouveaux")->assertOk()->json('nombre');

    $un = tcampCampagne($this->ws, 'liste', $liste);
    tcampPreparer($this->ws, $un);
    expect($lire($un))->toBe([12, 9, ['opposition' => 1, 'adresse_non_verifiee' => 1, 'protegee' => 1]]);
    tcampPartir($this->ws, $un, '2026-11-01 10:00:00+01');

    tcampListe($this->ws, array_slice($ids, 12, 9), $liste);
    DB::table('contacts')->where('id', $f[1][1])->update(['email_status' => 'valid']);
    tcampOpposer(tcampAdresse($f[14][1]));
    $annonce = $nouveaux($un);
    $deux = tcampPassage($this->ws, $un);
    tcampPreparer($this->ws, $deux);
    expect($lire($deux))->toBe([21, 7, ['opposition' => 2, 'deja_contactee' => 11, 'protegee' => 1]])->and($annonce)->toBe(7);
    tcampPartir($this->ws, $deux, '2026-11-08 10:00:00+01');

    tcampListe($this->ws, array_slice($ids, 21, 9), $liste);
    DB::table('contacts')->where('id', $f[22][1])->update(['email' => null]);
    DB::table('companies')->where('id', $ids[23])->update(['legal_form' => '9220']);
    $annonce = $nouveaux($un);
    expect($nouveaux($deux))->toBe($annonce);
    $trois = tcampPassage($this->ws, $deux);
    tcampPreparer($this->ws, $trois);
    expect($lire($trois))->toBe([30, 7, ['opposition' => 2, 'deja_contactee' => 18, 'protegee' => 1, 'sans_adresse' => 1, 'type_non_ouvert' => 1]])->and($annonce)->toBe(7);
});

test('nouvelles entreprises : une personne qui a déjà reçu CE message par une autre campagne n\'est pas annoncée', function () {
    [$a] = tcampFiche($this->ws);
    $liste = tcampListe($this->ws, [$a]);
    $id = tcampCampagne($this->ws, 'liste', $liste);
    tcampPreparer($this->ws, $id);
    tcampPartir($this->ws, $id, '2026-11-01 10:00:00+01');
    [$b, $cb] = tcampFiche($this->ws);
    tcampListe($this->ws, [$b], $liste);
    $etape = DB::table('envoi_sequence_etapes')->where('sequence_id', DB::table('envoi_campagnes')->where('id', $id)->value('sequence_id'))->where('rang', 1)->first();
    DB::table('envoi_departs')->insert(['id' => $d = (string) Str::uuid(), 'workspace_id' => $this->ws, 'user_id' => AuteurRegistre::pour($this->ws), 'cle_depart' => 'zz-' . $d,
        'empreinte_destinataire' => EmpreinteRegistre::calculer($this->ws, tcampAdresse($cb)), 'empreinte_message' => Sequenceur::empreinteMessage($etape->sujet, $etape->corps), 'issue' => 'parti']);
    $annonce = $this->actingAs($this->user)->getJson("/api/v1/envoi/campagnes/{$id}/nouveaux")->assertOk()->json('nombre');
    $copie = tcampPassage($this->ws, $id);
    tcampPreparer($this->ws, $copie);
    expect(DB::table('envoi_inscriptions')->where('sequence_id', DB::table('envoi_campagnes')->where('id', $copie)->value('sequence_id'))->count())->toBe($annonce)->and($annonce)->toBe(0);
});

test('cible figée 3 : la base refuse toute adresse, dans chaque colonne de texte, même accentuée ou sans point ; le rôle applicatif ne peut que lire et ajouter', function () {
    [$a] = tcampFiche($this->ws);
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a]));
    $base = ['workspace_id' => $this->ws, 'campagne_id' => $id, 'type' => 'liste', 'nom' => 'x', 'delai_entreprise_jours' => 90, 'delai_personne_jours' => 90, 'auteur' => 'le fondateur'];
    foreach (['nom', 'auteur', 'criteres', 'reglage', 'exclusions'] as $colonne) {
        foreach (['x@societe.example.test', 'rené@societe.example.test', 'x@société.example.test', 'x@localhost', '"x y"@societe.example.test'] as $adresse) {
            $valeur = in_array($colonne, ['nom', 'auteur'], true) ? $adresse : json_encode(['v' => [$adresse]]);
            expect(fn () => DB::transaction(fn () => DB::table('envoi_campagnes_cibles_figees')->insert([$colonne => $valeur] + $base)))->toThrow(QueryException::class, 'sans_adresse');
        }
    }
    DB::table('envoi_campagnes_cibles_figees')->insert($base);
    $role = '"' . config('database.connections.pgsql_app.username', 'axion_app') . '"';
    foreach (["update envoi_campagnes_cibles_figees set nom = 'autre'", 'delete from envoi_campagnes_cibles_figees', 'truncate envoi_campagnes_cibles_figees',
        'alter table envoi_campagnes_cibles_figees disable trigger all', 'drop table envoi_campagnes_cibles_figees'] as $sql) {
        expect(fn () => WorkspaceContext::run($this->ws, fn () => DB::transaction(function () use ($role, $sql): void {
            DB::statement("SET LOCAL ROLE {$role}");
            DB::statement($sql);
        })))->toThrow(QueryException::class);
    }
    [, $ailleurs] = tcampCompte();
    expect(fn () => WorkspaceContext::run($ailleurs, fn () => DB::transaction(function () use ($role, $base): void {
        DB::statement("SET LOCAL ROLE {$role}");
        DB::table('envoi_campagnes_cibles_figees')->insert($base);
    })))->toThrow(QueryException::class, 'row-level security');
});

test('export : une personne qui a refusé n\'y est pas, même si sa fiche a changé d\'adresse ; aucune cellule ne devient une formule', function () {
    [$a] = tcampFiche($this->ws, ['first_name' => '=1+1', 'last_name' => 'a\\";=HYPERLINK("x")']);
    [$b, $cb] = tcampFiche($this->ws, ['last_name' => 'Refus']);
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a, $b]));
    tcampPreparer($this->ws, $id);
    tcampOpposer(tcampAdresse($cb));
    DB::table('contacts')->where('id', $cb)->update(['email' => 'nouvelle@societe.example.test']);
    $r = $this->actingAs($this->user)->get("/api/v1/envoi/campagnes/{$id}/destinataires/export")->assertOk();
    $csv = $r->streamedContent();
    // Lu comme un tableur : seuls les guillemets doublés échappent.
    $lignes = array_map(static fn (string $l): array => str_getcsv($l, ';', '"', ''), array_filter(explode("\n", $csv)));
    foreach (array_merge(...array_slice($lignes, 1)) as $cellule) {
        expect($cellule)->not->toMatch('/^[=+\-@\t\r]/');
    }
    expect(array_unique(array_map('count', $lignes)))->toBe([8])
        ->and($csv)->not->toContain('Refus')->and($r->headers->get('X-Lignes-Exclues'))->toBe('1')
        ->and(DB::table('business_events')->where('action', 'envoi.campagne.export')->value('actor_user_id'))->toBe((string) $this->user->id);
});

test('nouvelles entreprises : le compte s\'arrête à temps et le dit, il ne prétend jamais avoir tout lu', function () {
    $liste = tcampListe($this->ws, array_map(fn (): int => tcampFiche($this->ws)[0], range(1, 2)));
    $id = tcampCampagne($this->ws, 'liste', $liste);
    tcampPreparer($this->ws, $id);
    $ids = [];
    for ($i = 0; $i < 201; $i++) { // un lot entier, puis d'autres
        $ids[] = tcampFiche($this->ws)[0];
    }
    tcampListe($this->ws, $ids, $liste);

    $arrete = (new SuiviFamille(new SelectionDestinataires, 0.0))->nouveaux($this->ws, $id);
    $complet = (new SuiviFamille(new SelectionDestinataires, 60.0))->nouveaux($this->ws, $id);

    expect($arrete['complet'])->toBeFalse()->and($arrete['nombre'])->toBe(198)
        ->and($complet['complet'])->toBeTrue()->and($complet['nombre'])->toBe(201);
});

test('cible figée 4 : les campagnes exclues à l\'assistant sont gardées avec la cible ; un délai à zéro se lit « aucun délai » au journal', function () {
    [$a] = tcampFiche($this->ws);
    $liste = tcampListe($this->ws, [$a]);
    $exclue = tcampCampagne($this->ws, 'liste', $liste);
    foreach (['entreprise' => '0', 'personne' => '1'] as $qui => $jours) {
        DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => "envoi.delai_{$qui}_jours", 'valeur' => $jours, 'auteur' => 'le fondateur']);
    }
    $id = tcampCampagne($this->ws, 'liste', $liste);
    DB::statement("UPDATE envoi_campagnes SET saisie = saisie || jsonb_build_object('exclure_campagnes', jsonb_build_array(?::text)), version = version + 1 WHERE id = ?", [$exclue, $id]);
    tcampPreparer($this->ws, $id);

    $f = DB::table('envoi_campagnes_cibles_figees')->where('campagne_id', $id)->first();
    $phrases = array_column($this->actingAs($this->user)->getJson("/api/v1/envoi/campagnes/{$id}/journal")->assertOk()->json('data'), 'phrase');

    expect(json_decode($f->exclusions, true)['campagnes_exclues'] ?? null)->toBe([$exclue])
        ->and(implode(' ', $phrases))->toContain('Délai entre deux campagnes : aucun délai par entreprise, 1 jour par personne.');
});

test('journal : le nom d\'un compte mis à la corbeille n\'est plus montré', function () {
    [$a] = tcampFiche($this->ws);
    [$parti] = tcampCompte();
    $id = tcampCampagne($this->ws, 'liste', tcampListe($this->ws, [$a]), (string) $parti->id);
    DB::table('users')->where('id', $parti->id)->update(['name' => 'Compte Parti', 'deleted_at' => now()]);

    $phrases = implode(' ', array_column($this->actingAs($this->user)->getJson("/api/v1/envoi/campagnes/{$id}/journal")->assertOk()->json('data'), 'phrase'));

    expect($phrases)->toContain('Un compte supprimé a validé la campagne.')->not->toContain('Compte Parti');
});
