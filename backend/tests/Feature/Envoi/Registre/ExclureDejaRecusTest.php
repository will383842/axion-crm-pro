<?php

use App\Crm\Emails\Dns\ResolveurDns;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Registre\DejaRecus;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ResolveurDnsSimule;
use Tests\TestCase;

/*
 * Option « exclure_deja_recus » (cochée par défaut) : les destinataires déjà au registre pour le MÊME message sont classés « deja_recu »
 * (comptés, jamais supprimés : ni la fiche ni la ligne du registre ne bougent). Aucun envoi. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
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
        $e = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => F::siren(), 'denomination' => 'Société fictive', 'discovery_source' => 'insee']);
        $contacts[] = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $i, 'email' => $email]);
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

    return ['ws' => $ws, 'id' => $id, 'contacts' => $contacts, 'message' => $etapes[0]['message_id']];
}

/** Une ligne au registre : le destinataire `$email` a reçu (ou non) le message d'empreinte `$empreinteMessage`. */
function edrDepart(string $ws, string $email, string $empreinteMessage, string $issue = 'parti'): void
{
    $user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $user, 'name' => 'Edr', 'email' => 'edr-' . substr($user, 0, 8) . '@example.test', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('envoi_departs')->insert(['workspace_id' => $ws, 'user_id' => $user, 'cle_depart' => 'cle-' . Str::uuid(),
        'empreinte_destinataire' => ListeSuppression::empreinte($email), 'empreinte_message' => $empreinteMessage, 'issue' => $issue,
        'motif_abandon' => $issue === 'abandonne' ? 'test' : null]);
}

function edrMaterialiser(array $p): object
{
    app()->instance(ResolveurDns::class, new ResolveurDnsSimule([]));
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    $service = new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class));

    return $service->materialiser($p['ws'], $p['id'], edrLundi());
}

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
});

const EDR_EMAILS = ['un@ok.example.test', 'deux@ok.example.test', 'trois@ok.example.test', 'quatre@ok.example.test'];

test('exclure_deja_recus par défaut : « parti » ET « en_cours » pour le même message sont classés deja_recu, rien n\'est supprimé', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    $meme = DejaRecus::empreinteMessage($p['message']);
    edrDepart($p['ws'], EDR_EMAILS[0], $meme, 'parti');
    edrDepart($p['ws'], EDR_EMAILS[1], $meme, 'en_cours');
    edrDepart($p['ws'], EDR_EMAILS[2], $meme, 'abandonne');                       // abandonné : n'a rien reçu
    edrDepart($p['ws'], EDR_EMAILS[3], DejaRecus::empreinteMessage((string) Str::uuid()));   // un AUTRE message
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
    edrDepart($p['ws'], EDR_EMAILS[0], DejaRecus::empreinteMessage($p['message']));
    $r = edrMaterialiser($p);
    expect($r->compteurs)->not->toHaveKey('deja_recu')->and($r->inscrits)->toBe(4);
});

test('le registre d\'un AUTRE espace ne classe personne', function () {
    config(['envoi.plafond_jour' => 20]);
    $p = edrProgrammee(EDR_EMAILS);
    $autre = edrProgrammee(['x@ok.example.test']);
    edrDepart($autre['ws'], EDR_EMAILS[0], DejaRecus::empreinteMessage($p['message']));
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
