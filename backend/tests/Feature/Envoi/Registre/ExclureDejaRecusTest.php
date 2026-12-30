<?php

use App\Crm\Emails\Dns\ResolveurDns;
use App\Envoi\Campagnes\CompteursCampagne;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Sequence\Sequenceur;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancCampagne;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\ResolveurDnsSimule;
use Tests\TestCase;

/*
 * Option « exclure_deja_recus » (cochée par défaut) : les destinataires déjà au registre pour le MÊME message sont classés « deja_recu »
 * (comptés, jamais supprimés : ni la fiche ni la ligne du registre ne bougent). Aucun envoi. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function edrLundi(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-11-16 07:00', new DateTimeZone('Europe/Paris'));
}

/**
 * @param  list<string>  $emails
 * @return array{ws: string, id: string, contacts: list<int>, message: string}
 */
function edrProgrammee(array $emails, ?bool $exclure = null): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Edr', 'slug' => 'edr-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste']);
    $contacts = [];
    foreach ($emails as $i => $email) {
        $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'discovery_source' => 'insee']));
        $contacts[] = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $i, 'email' => $email, 'email_status' => 'valid']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $service = app(ServiceMessagesTypes::class);
    $etapes = [];
    foreach ([0, 3] as $i => $d) {
        $m = $service->creer($ws, 'Etape ' . ($i + 1), 'Objet ' . ($i + 1), 'Corps ' . ($i + 1), 'le fondateur');
        $service->valider($ws, $m['id'], 1);
        $etapes[] = ['etape' => $i + 1, 'message_id' => $m['id'], 'delai_jours' => $d];
    }
    $saisie = ['contenu' => ['sequence' => $etapes], 'etapes_faites' => []] + ($exclure === null ? [] : ['exclure_deja_recus' => $exclure]);
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Liste fictive'], [], 2, $saisie, 'le fondateur');
    $depot->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-edr-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return ['ws' => $ws, 'id' => $id, 'contacts' => $contacts, 'message' => Sequenceur::empreinteMessage('Objet 1', 'Corps 1')];
}

/** Une ligne au registre, écrite comme le Sequenceur : empreinte du destinataire par EmpreinteRegistre (HMAC par espace), du message par Sequenceur::empreinteMessage. */
function edrDepart(string $ws, string $email, string $empreinteMessage, string $issue = 'parti'): void
{
    $user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $user, 'name' => 'Edr', 'email' => 'edr-' . substr($user, 0, 8) . '@example.test', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('envoi_departs')->insert(['workspace_id' => $ws, 'user_id' => $user, 'cle_depart' => 'cle-' . Str::uuid(),
        'empreinte_destinataire' => EmpreinteRegistre::calculer($ws, $email), 'empreinte_message' => $empreinteMessage, 'issue' => $issue,
        'motif_abandon' => $issue === 'abandonne' ? 'test' : null]);
}

function edrMaterialiser(array $p, int $tailleLot = MaterialisationCampagne::TAILLE_LOT): object
{
    app()->instance(ResolveurDns::class, new ResolveurDnsSimule([]));
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    $service = new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class), $tailleLot);

    return $service->materialiser($p['ws'], $p['id'], edrLundi());
}

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
});

const EDR_EMAILS = ['un@ok.example.test', 'deux@ok.example.test', 'trois@ok.example.test', 'quatre@ok.example.test'];

test('exclure_deja_recus par défaut : « parti » ET « en_cours » pour le même message sont classés deja_recu, rien n\'est supprimé', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    $meme = $p['message'];
    edrDepart($p['ws'], EDR_EMAILS[0], $meme, 'parti');
    edrDepart($p['ws'], EDR_EMAILS[1], $meme, 'en_cours');
    edrDepart($p['ws'], EDR_EMAILS[2], $meme, 'abandonne');                       // abandonné : n'a rien reçu
    edrDepart($p['ws'], EDR_EMAILS[3], Sequenceur::empreinteMessage('Autre objet', 'Autre corps'));   // un AUTRE message
    $r = edrMaterialiser($p);
    $c = $r->compteurs;
    expect($c['deja_recu'])->toBe(2)->and($c['membres'])->toBe(4)->and($c['retenus'])->toBe(2)->and($r->inscrits)->toBe(2)
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $p['ws'])->pluck('contact_id')->map(fn ($i) => (int) $i)->sort()->values()->all())
        ->toBe([$p['contacts'][2], $p['contacts'][3]])
        ->and(DB::table('contacts')->where('workspace_id', $p['ws'])->count())->toBe(4)
        ->and(DB::table('envoi_departs')->where('workspace_id', $p['ws'])->count())->toBe(4);
});

test('exclure_deja_recus = false (décoché) : les mêmes destinataires sont inscrits, aucun deja_recu', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS, false);
    edrDepart($p['ws'], EDR_EMAILS[0], $p['message']);
    $r = edrMaterialiser($p);
    expect($r->compteurs)->not->toHaveKey('deja_recu')->and($r->inscrits)->toBe(4);
});

test('le registre d\'un AUTRE espace ne classe personne', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    $autre = edrProgrammee(['x@ok.example.test']);
    edrDepart($autre['ws'], EDR_EMAILS[0], $p['message']);
    expect(edrMaterialiser($p)->inscrits)->toBe(4);
});

test('dupliquer : l\'option décochée est mémorisée dans la copie ; cochée (défaut), la saisie ne change pas ; non booléen = 422', function () {
    $ws = (string) Str::uuid();
    $espace = Workspace::create(['id' => $ws, 'slug' => 'edr-' . Str::random(8), 'name' => 'Espace Edr', 'settings' => ['produits' => ['envoi' => 'actif']]]);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'owner-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]), 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace->id);
    $u->assignRole('owner');
    $source = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $source, 'workspace_id' => $espace->id, 'nom' => 'Source', 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'L']),
        'boites' => '{' . Str::uuid() . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    $saisie = fn (array $corps) => json_decode((string) DB::table('envoi_campagnes')->where('id', $this->actingAs($u)->postJson("/api/v1/envoi/campagnes/{$source}/dupliquer", $corps)->assertCreated()->json('id'))->value('saisie'), true);
    expect($saisie(['nom' => 'A']))->toBe(['objet' => 'Bonjour'])
        ->and($saisie(['nom' => 'B', 'exclure_deja_recus' => true]))->toBe(['objet' => 'Bonjour'])
        ->and($saisie(['nom' => 'C', 'exclure_deja_recus' => false]))->toBe(['objet' => 'Bonjour', 'exclure_deja_recus' => false]);
    $this->actingAs($u)->postJson("/api/v1/envoi/campagnes/{$source}/dupliquer", ['nom' => 'D', 'exclure_deja_recus' => 'oui'])->assertStatus(422);
});

test('contrat des empreintes : celles du registre (HMAC par espace, gabarit figé), jamais un sha256 nu ni une empreinte d\'un autre espace', function () {
    $ws1 = (string) Str::uuid();
    $ws2 = (string) Str::uuid();
    expect(EmpreinteRegistre::calculer($ws1, 'un@ok.example.test'))->toMatch('/^[0-9a-f]{64}$/')->not->toBe(hash('sha256', 'un@ok.example.test'))
        ->not->toBe(EmpreinteRegistre::calculer($ws2, 'un@ok.example.test'))
        ->and(Sequenceur::empreinteMessage('Objet 1', 'Corps 1'))->toBe(hash('sha256', 'sequence|7|Objet 1|Corps 1'));
});

test('« abandonne » n\'a rien reçu : il n\'est pas compté, même pour le même message', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    edrDepart($p['ws'], EDR_EMAILS[0], $p['message'], 'abandonne');
    $r = edrMaterialiser($p);
    expect($r->compteurs)->not->toHaveKey('deja_recu')->and($r->inscrits)->toBe(4);
});

test('le compteur deja_recu se cumule sur plusieurs lots (lots de 2)', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    $meme = $p['message'];
    foreach ([0, 1, 2] as $i) {
        edrDepart($p['ws'], EDR_EMAILS[$i], $meme);
    }
    $r = edrMaterialiser($p, 2);
    expect($r->compteurs['deja_recu'])->toBe(3)->and($r->compteurs['membres'])->toBe(4)->and($r->compteurs['retenus'])->toBe(1)->and($r->inscrits)->toBe(1);
});

test('registre illisible : refus réessayable « registre_indisponible », aucune inscription, rien de supprimé', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    DB::beginTransaction();   // point de sauvegarde : la requête en échec n'abîme pas la transaction du test
    $refus = null;
    try {
        DB::statement('ALTER TABLE envoi_departs RENAME TO envoi_departs_indispo');
        edrMaterialiser($p);
    } catch (MaterialisationRefusee $e) {
        $refus = $e;
    } finally {
        DB::rollBack();   // annule aussi le renommage
    }
    expect($refus)->not->toBeNull()->and($refus->motif)->toBe('registre_indisponible')->and($refus->reessayable)->toBeTrue()
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $p['ws'])->count())->toBe(0)
        ->and(DB::table('contacts')->where('workspace_id', $p['ws'])->count())->toBe(4);
});

test('dupliquer SANS garder les messages : le choix de la case est quand même gardé (décochée = false écrit ; cochée = clé absente, donc exclusion)', function () {
    [$u, $ws] = edrProprietaire();
    $source = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $source, 'workspace_id' => $ws, 'nom' => 'Source', 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'L']),
        'boites' => '{' . Str::uuid() . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    foreach ([[true, []], [false, ['exclure_deja_recus' => false]]] as $i => [$exclure, $attendu]) {
        $copie = $this->actingAs($u)->postJson("/api/v1/envoi/campagnes/{$source}/dupliquer", ['nom' => 'M' . $i, 'garder_messages' => false, 'exclure_deja_recus' => $exclure])->assertCreated()->json('id');
        expect(json_decode((string) DB::table('envoi_campagnes')->where('id', $copie)->value('saisie'), true))->toBe($attendu);
    }
});

test('de bout en bout : après un VRAI départ (Sequenceur + faux serveur), une 2e campagne sur la même cible et le même message classe tout le monde « deja_recu »', function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-edr', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20]);
    $banc = BancCampagne::espace();
    edrSansDelai($banc->ws);
    $a = $banc->campagne(2, 1);
    $banc->lancer($a);
    $banc->tic(BancCampagne::jour('10:00'));
    expect($banc->serveur->appels)->toBe(2)->and(DB::table('envoi_departs')->where('workspace_id', $banc->ws)->where('issue', 'parti')->count())->toBe(2);

    $b = $banc->campagneSurMemeCible($a);
    $c = json_decode((string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $b)->value('compteurs'), true);
    expect($c['deja_recu'])->toBe(2)->and($c['retenus'])->toBe(0)->and($c['membres'])->toBe(2)
        ->and(DB::table('envoi_inscriptions')->where('sequence_id', DB::table('envoi_campagnes')->where('id', $b)->value('sequence_id'))->count())->toBe(0)
        ->and(DB::table('contacts')->where('workspace_id', $banc->ws)->count())->toBe(2);
});

/** Ces essais portent sur « déjà reçu CE message » : le délai entre deux campagnes, réglable, est mis à zéro (essayé par `FamilleCampagneTest`). */
function edrSansDelai(string $ws): void
{
    foreach (['envoi.delai_entreprise_jours', 'envoi.delai_personne_jours'] as $cle) {
        DB::table('envoi_reglages')->insert(['workspace_id' => $ws, 'cle' => $cle, 'valeur' => '0', 'auteur' => 'banc']);
    }
}

/** Campagne A réellement jouée par le Sequenceur vers le faux serveur (2 personnes, 1 étape). @return array{0: BancCampagne, 1: string} */
function edrCampagneJouee(?Closure $avantTic = null): array
{
    config(['envoi.cle_empreinte' => 'cle-de-test-edr', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20]);
    $banc = BancCampagne::espace();
    edrSansDelai($banc->ws);
    $a = $banc->campagne(2, 1);
    $banc->lancer($a);
    if ($avantTic !== null) {
        $avantTic($banc);
    }
    $banc->tic(BancCampagne::jour('10:00'));

    return [$banc, $a];
}

/** @return array<string, int> */
function edrCompteurs(string $campagne): array
{
    return json_decode((string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $campagne)->value('compteurs'), true);
}

test('de bout en bout : un message DIFFÉRENT n\'écarte personne', function () {
    [$banc, $a] = edrCampagneJouee();
    expect($banc->serveur->appels)->toBe(2);
    $b = $banc->campagneSurMemeCible($a, 'Autre message', [['Un autre objet', 'Un autre corps']]);
    expect(edrCompteurs($b))->not->toHaveKey('deja_recu')->and(edrCompteurs($b)['retenus'])->toBe(2);
});

test('de bout en bout : un départ ABANDONNÉ par le Sequenceur (refus certain avant envoi) ne compte pas', function () {
    [$banc, $a] = edrCampagneJouee(function (BancCampagne $banc): void {
        $banc->incident = EnvoiRefuse::opposition();
    });
    expect(DB::table('envoi_departs')->where('workspace_id', $banc->ws)->pluck('issue')->unique()->values()->all())->toBe(['abandonne']);
    $b = $banc->campagneSurMemeCible($a);
    expect(edrCompteurs($b))->not->toHaveKey('deja_recu');
});

test('de bout en bout : les départs d\'un AUTRE espace n\'ont aucun effet', function () {
    [$banc] = edrCampagneJouee();
    $autre = BancCampagne::espace();
    // Mêmes adresses et même message que l'espace déjà servi, mais aucun départ dans CET espace.
    $adresses = DB::table('contacts')->where('workspace_id', $banc->ws)->orderBy('id')->pluck('email')->all();
    $premiere = $autre->campagne(2, 1);
    $ids = DB::table('contacts')->where('workspace_id', $autre->ws)->orderBy('id')->pluck('id')->all();
    foreach ($ids as $i => $id) {
        DB::table('contacts')->where('id', $id)->update(['email' => $adresses[$i]]);
    }
    $b = $autre->campagneSurMemeCible($premiere);
    expect(edrCompteurs($b))->not->toHaveKey('deja_recu');
});

test('clé d\'empreinte absente : refus clair et réessayable, rien n\'est inscrit', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    config(['envoi.cle_empreinte_personnes' => '']);
    $refus = null;
    try {
        edrMaterialiser($p);
    } catch (MaterialisationRefusee $e) {
        $refus = $e;
    }
    expect($refus)->not->toBeNull()->and($refus->motif)->toBe('registre_indisponible')->and($refus->reessayable)->toBeTrue()
        ->and($refus->getMessage())->toContain('ENVOI_CLE_EMPREINTE_PERSONNES')->toContain('clé secrète')->toContain('repartira seule')
        ->and($refus->getMessage())->not->toContain('Lecture du registre')->not->toContain('Configuration invalide')
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $p['ws'])->count())->toBe(0);
});

/** @return array{0: User, 1: string} un propriétaire et son espace (un espace neuf si $ws est nul) */
function edrProprietaire(?string $ws = null): array
{
    $espace = $ws !== null ? Workspace::findOrFail($ws)
        : Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'edr-' . Str::random(8), 'name' => 'Espace Edr', 'settings' => ['produits' => ['envoi' => 'actif']]]);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'owner-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]), 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace->id);
    $u->assignRole('owner');

    return [$u, (string) $espace->id];
}

test('campagne NEUVE : l\'assistant enregistre la case décochée, la rend, et la recocher retire la clé', function () {
    [$u, $ws] = edrProprietaire();
    $this->actingAs($u);
    $brouillon = $this->postJson('/api/v1/envoi/brouillons', ['nom' => 'Neuve'])->assertCreated();
    $id = $brouillon->json('id');
    $saisie = fn () => json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('saisie'), true);
    $etape = fn (int $version, array $corps) => $this->putJson("/api/v1/envoi/brouillons/{$id}/etapes/1", $corps, ['If-Match' => (string) $version]);
    expect($brouillon->json('contenu'))->not->toHaveKey('exclure_deja_recus');

    $r = $etape((int) $brouillon->json('version'), ['exclure_deja_recus' => false])->assertOk();
    expect($r->json('contenu.exclure_deja_recus'))->toBeFalse()->and($saisie()['exclure_deja_recus'])->toBeFalse();

    $r = $etape((int) $r->json('version'), ['exclure_deja_recus' => true])->assertOk();
    expect($r->json('contenu'))->not->toHaveKey('exclure_deja_recus')->and($saisie())->not->toHaveKey('exclure_deja_recus');

    $etape((int) $r->json('version'), ['exclure_deja_recus' => 'non'])->assertStatus(422);
});

test('dupliquer une campagne décochée en laissant la case cochée : la copie exclut de nouveau', function () {
    [$u, $ws] = edrProprietaire();
    $source = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $source, 'workspace_id' => $ws, 'nom' => 'Source', 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'L']),
        'boites' => '{' . Str::uuid() . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour', 'exclure_deja_recus' => false]), 'cree_par' => 'responsable']);
    $copie = $this->actingAs($u)->postJson("/api/v1/envoi/campagnes/{$source}/dupliquer", ['nom' => 'Copie', 'exclure_deja_recus' => true])->assertCreated()->json('id');
    expect(json_decode((string) DB::table('envoi_campagnes')->where('id', $copie)->value('saisie'), true))->toBe(['objet' => 'Bonjour']);
});

test('écran de la campagne : le suivi rend le nombre de personnes écartées car elles ont déjà reçu', function () {
    [$banc, $a] = edrCampagneJouee();
    $b = $banc->campagneSurMemeCible($a);
    expect(app(CompteursCampagne::class)->pour($banc->ws, $b)['preparation']['deja_recu'])->toBe(2)
        ->and(app(CompteursCampagne::class)->pour($banc->ws, $a)['preparation'])->not->toHaveKey('deja_recu');
});

/** Campagne brouillon rendue « programmee » puis préparée, comme le banc. @return array<string, int> les compteurs de préparation */
function edrPreparer(BancCampagne $banc, string $id): array
{
    $depot = app(DepotCampagnes::class);
    $depot->transitionner($banc->ws, $id, 'a_valider', (int) DB::table('envoi_campagnes')->where('id', $id)->value('version'), 'banc', 'banc', 'cle-edr-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => DB::raw('version + 1')]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $banc->ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'banc', 'motif' => 'banc',
        'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    try {
        app(MaterialisationCampagne::class)->materialiser($banc->ws, $id, BancCampagne::jour('07:00'));
    } finally {
        MaterialisationCampagne::$niveauTolere = 0;
    }

    return edrCompteurs($id);
}

/** « Une autre campagne » : « la même » n'écrirait à personne deux fois, case cochée ou non. @param  array{garder_messages?: bool, exclure_deja_recus?: bool}  $options */
function edrCopier(BancCampagne $banc, string $source, array $options): string
{
    return (string) app(GestesCampagne::class)->dupliquer($banc->ws, $source, $options + ['nom' => 'Copie', 'garder_cible' => true, 'garder_messages' => true, 'meme_campagne' => false], 'banc', null)->id;
}

/** Les étapes 1 (cible et case) et 2 (messages) de l'assistant, avec les messages et la cible de $modele. @param  array<string, mixed>  $case */
function edrAssistant(BancCampagne $banc, string $id, string $modele, array $case = []): void
{
    $m = DB::table('envoi_campagnes')->where('id', $modele)->first();
    $assistant = app(AssistantCreation::class);
    $version = (int) DB::table('envoi_campagnes')->where('id', $id)->value('version');
    [, $version] = $assistant->enregistrerEtape($banc->ws, $id, 1, $version, ['cible' => json_decode((string) $m->cible, true)] + $case);
    $assistant->enregistrerEtape($banc->ws, $id, 2, $version, ['sequence' => json_decode((string) $m->saisie, true)['contenu']['sequence']]);
}

test('relecture 1 : A partie, copie B décochée, copie C de B COCHÉE : C exclut les 2 personnes', function () {
    [$banc, $a] = edrCampagneJouee();
    $b = edrCopier($banc, $a, ['exclure_deja_recus' => false]);
    $c = edrCopier($banc, $b, ['exclure_deja_recus' => true]);
    $compteurs = edrPreparer($banc, $c);
    expect($compteurs['deja_recu'] ?? 0)->toBe(2)->and($compteurs['inscrits'])->toBe(0);
});

test('relecture 2 : copie décochée SANS les messages, puis le même message remis par l\'assistant : les 2 personnes sont inscrites', function () {
    [$banc, $a] = edrCampagneJouee();
    // Case laissée cochée : tout le monde est écarté (rien n'est inscrit, donc la suite repart du même état).
    $c = edrCopier($banc, $a, ['garder_messages' => false, 'exclure_deja_recus' => true]);
    edrAssistant($banc, $c, $a);
    expect(edrPreparer($banc, $c)['deja_recu'] ?? 0)->toBe(2);

    $b = edrCopier($banc, $a, ['garder_messages' => false, 'exclure_deja_recus' => false]);
    edrAssistant($banc, $b, $a);
    $compteurs = edrPreparer($banc, $b);
    expect($compteurs)->not->toHaveKey('deja_recu')->and($compteurs['inscrits'])->toBe(2);
});

test('relecture 3 : campagne NEUVE, case décochée dans l\'assistant : les 2 personnes sont inscrites ; sans toucher à la case, elles sont écartées', function () {
    [$banc, $a] = edrCampagneJouee();
    $neuve = fn (): string => (string) app(AssistantCreation::class)->creer($banc->ws, 'banc', 'Neuve')['id'];
    $defaut = $neuve();
    edrAssistant($banc, $defaut, $a);
    expect(edrPreparer($banc, $defaut)['deja_recu'] ?? 0)->toBe(2);

    $decochee = $neuve();
    edrAssistant($banc, $decochee, $a, ['exclure_deja_recus' => false]);
    $compteurs = edrPreparer($banc, $decochee);
    expect($compteurs)->not->toHaveKey('deja_recu')->and($compteurs['inscrits'])->toBe(2);
});

test('relecture 4 : l\'API de la campagne rend le compteur « Ont déjà reçu ce message »', function () {
    [$banc, $a] = edrCampagneJouee();
    $b = $banc->campagneSurMemeCible($a);
    [$u] = edrProprietaire($banc->ws);
    expect($this->actingAs($u)->getJson("/api/v1/envoi/campagnes/{$b}")->assertOk()->json('preparation.deja_recu'))->toBe(2);
});

test('case décochée : les personnes sont inscrites, mais GardeDepart arrête le même message au départ (aucun second envoi)', function () {
    [$banc, $a] = edrCampagneJouee();
    $b = edrCopier($banc, $a, ['exclure_deja_recus' => false]);
    expect(edrPreparer($banc, $b)['inscrits'])->toBe(2);
    $banc->lancer($b);
    $banc->tic(BancCampagne::jour('11:00'));
    $sequence = DB::table('envoi_campagnes')->where('id', $b)->value('sequence_id');
    expect($banc->serveur->appels)->toBe(2)
        ->and(DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->pluck('motif_arret')->all())->toBe([Sequenceur::MOTIF_DEJA_RECU, Sequenceur::MOTIF_DEJA_RECU])
        ->and(DB::table('contacts')->where('workspace_id', $banc->ws)->count())->toBe(2);
});
