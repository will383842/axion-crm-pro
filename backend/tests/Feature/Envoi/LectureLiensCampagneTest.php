<?php

/*
 * ENV-L5B (écran) — lecture des messages retenus par le contrôle des liens et des autorisations passées.
 * Données fictives (example.test). Aucun envoi, aucune écriture.
 */

use App\Crm\FichesProtegees;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\Message\ControleurContenu;
use App\Envoi\Message\MessageRefuse;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Models\User;
use App\Models\Workspace;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\ConfirmationForteAccordee;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\DoublonsFixtures;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const LL_DOMAINE = 'envoi.example.test';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = llEspace();
    $this->user = llCompte($this->ws, 'owner');
    WorkspaceContext::set($this->ws);
    [$this->campagne, $this->sequence] = llCampagne($this->ws);
    config([
        'envoi.liens.mode' => 'bloquer', 'envoi.liens.site_principal' => 'principal.example.test',
        'envoi.operateurs_plateforme' => [(string) $this->user->id],
    ]);
});

function llEspace(): string
{
    return Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'll-' . Str::random(8), 'name' => 'Espace', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
}

function llCompte(string $ws, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'll-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
        'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);

    return $u;
}

/** @return array{0: string, 1: string} campagne et séquence */
function llCampagne(string $ws): array
{
    $campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert([
        'id' => $campagne, 'workspace_id' => $ws, 'nom' => 'Campagne test', 'cible' => json_encode(['type' => 'liste', 'reference' => 'r', 'libelle' => 'l']),
        'nb_etapes' => 2, 'cree_par' => 'test',
    ]);
    foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $version) {
        DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'S', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $campagne]);

    return [$campagne, $sequence];
}

/** Inscription retenue : les motifs viennent de la VRAIE porte (ou de `$motifs`), écrits comme le fait le séquenceur. */
function llRetenue($t, string $corps, array $plus = [], ?array $motifs = null): string
{
    $id = (string) Str::uuid();
    if ($motifs === null) {
        try {
            $ins = (object) ['id' => $id, 'sequence_id' => $t->sequence, 'entreprise_id' => 0, 'empreinte_adresse' => hash('sha256', $id)];
            (new GardeLiens)->exiger($t->ws, $ins, $plus['etape_courante'] ?? 1, "Subject: s\r\n\r\n{$corps}", LL_DOMAINE, []);
        } catch (MessageRefuse $e) {
            $motifs = $e->motifs;
        }
    }
    $entreprise = (int) DB::table('companies')->insertGetId(['workspace_id' => $t->ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Société fictive']);
    $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $entreprise, 'last_name' => 'Fictif']);
    DB::table('envoi_inscriptions')->insert($plus + [
        'id' => $id, 'workspace_id' => $t->ws, 'sequence_id' => $t->sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => hash('sha256', $id), 'prochaine_echeance' => now()->addHour(), 'echecs' => 1,
        'version_figee' => json_encode(['etapes' => [['sujet' => 's', 'corps' => $corps], ['sujet' => 's', 'corps' => $corps]]]),
        'derniere_erreur' => mb_substr(MotifLien::PREFIXE . implode(MotifLien::SEPARATEUR, (array) $motifs), 0, 500), 'derniere_erreur_le' => now(),
    ]);

    return $id;
}

function llLire($t, ?User $u = null)
{
    app('auth')->forgetGuards();   // plusieurs comptes dans un même test
    $t->flushSession();

    return $t->actingAs($u ?? $t->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->getJson("/api/v1/envoi/campagnes/{$t->campagne}/liens", ['Origin' => 'http://localhost']);
}

test('ENV-L5B lecture : campagne sans message retenu, forme du contrat', function () {
    $r = llLire($this)->assertOk()->assertJsonPath('retenus', [])->assertJsonPath('autorisations', [])->assertJsonPath('total_retenus', 0)
        ->assertJsonPath('mode', 'bloquer')->assertJsonPath('peut_autoriser', true)->assertJsonPath('site_principal', 'principal.example.test');
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $r->json()))->toBe([]);
});

test('ENV-L5B lecture : regroupe par ensemble d\'hôtes, avec les hôtes EXACTS qu\'attend le forçage', function () {
    llRetenue($this, 'Voir https://envoi.example.test/offre');
    llRetenue($this, 'Voir https://envoi.example.test/offre');
    llRetenue($this, 'Voir https://partenaire.example.test/a et https://envoi.example.test/b');
    $r = llLire($this)->assertOk()->assertJsonPath('total_retenus', 3)->assertJsonCount(2, 'retenus');
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $r->json()))->toBe([]);

    [$a, $b] = $r->json('retenus');
    expect($a['messages'])->toBe(2)->and($a['etape'])->toBe(1)->and($a['hotes'])->toBe([LL_DOMAINE])
        ->and($a['motifs'])->toBe([['code' => 'premier_message', 'hote' => null]])
        ->and($a['autorisable'])->toBeTrue()->and($a['autorise'])->toBeFalse()->and($a['raison_refus'])->toBeNull()
        ->and($b['hotes'])->toBe([LL_DOMAINE, 'partenaire.example.test'])
        ->and($b['motifs'])->toContain(['code' => 'hors_domaine', 'hote' => 'partenaire.example.test']);

    // Le geste avec ces hôtes : la porte s'ouvre vraiment, et la lecture le dit.
    ConfirmationForteAccordee::poser(app());
    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens",
        ['motif' => 'Lien voulu par le responsable', 'hotes' => $b['hotes']],
        ['Origin' => 'http://localhost'],
    )->assertCreated();
    $apres = llLire($this)->assertOk();
    expect($apres->json('retenus.0.autorise'))->toBeFalse()->and($apres->json('retenus.1.autorise'))->toBeTrue();
    $apres->assertJsonPath('autorisations.0.hotes', $b['hotes'])->assertJsonPath('autorisations.0.motif', 'Lien voulu par le responsable')
        ->assertJsonPath('autorisations.0.par', 'Compte Test')->assertJsonPath('autorisations.0.en_vigueur', true);
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $apres->json()))->toBe([]);

    // Compte de l'auteur supprimé depuis : la trace garde son nom et le dit.
    $lecteur = llCompte($this->ws, 'owner');
    DB::table('users')->where('id', $this->user->id)->update(['deleted_at' => now()]);
    llLire($this, $lecteur)->assertOk()->assertJsonPath('autorisations.0.par', 'Compte Test (compte supprimé)');
    DB::table('users')->where('id', $this->user->id)->update(['deleted_at' => null]);

    // Contenu réécrit : l'autorisation reste tracée mais ne vaut plus.
    DB::table('envoi_campagnes')->where('id', $this->campagne)->update(['saisie' => json_encode(['objet' => 'réécrit']), 'version' => 4]);
    llLire($this)->assertJsonPath('autorisations.0.en_vigueur', false)->assertJsonPath('retenus.1.autorise', false);
});

test('ENV-L5B lecture : jamais autorisable (raccourcisseur, site principal, hôte variable)', function (string $corps, string $raison, ?array $motifs) {
    llRetenue($this, $corps, [], $motifs);
    llLire($this)->assertOk()->assertJsonPath('retenus.0.autorisable', false)->assertJsonPath('retenus.0.raison_refus', $raison);
})->with([
    'raccourcisseur' => ['https://bit.ly/x', 'motif_interdit', null],
    'site principal' => ['https://principal.example.test/x', 'site_principal', null],
    'site principal, refusé par le contrôle du contenu' => ['https://principal.example.test/x', 'site_principal', ['Lien ou adresse vers axion-ia.com (domaine principal) interdit : utiliser le domaine d\'envoi.']],
    'hôte bâti avec une variable' => ['https://{{ville|paris}}.envoi.example.test/x', 'hotes_incertains', ['Lien dans le premier message à froid.']],
]);

test('ENV-L5B lecture : tous les motifs du contrôleur ont un code', function () {
    config(['envoi.liens.hotes_listes' => ['liste.example.test']]);
    // Trois messages : le séquenceur coupe la dernière erreur à 500 caractères.
    llRetenue($this, 'https://bit.ly/x https://click.example.test/x');
    llRetenue($this, 'https://liste.example.test/x https://192.0.2.1/x');
    llRetenue($this, 'https://ailleurs.example.test/x https://principal.example.test/x');
    llRetenue($this, 'https://envoi.example.test/x', [], ['La variable « ville » produit un lien : interdit.']);
    $codes = collect(llLire($this)->assertOk()->json('retenus'))->flatMap(fn (array $g) => array_column($g['motifs'], 'code'))->unique()->sort()->values()->all();
    expect($codes)->toBe(['hors_domaine', 'illisible', 'liste_noire', 'premier_message', 'raccourcisseur', 'site_principal', 'traqueur', 'variable']);
});

test('ENV-L5B lecture : ni un refus sans lien, ni un message parti depuis, ni une inscription arrêtée', function () {
    llRetenue($this, 'Bonjour', [], ['Le mot « Grenoble » est interdit dans le message.']);
    llRetenue($this, 'https://envoi.example.test/x', ['statut' => 'arretee', 'motif_arret' => 'opposition']);
    $partie = llRetenue($this, 'https://envoi.example.test/x', ['derniere_erreur_le' => now()->subDay(), 'etape_courante' => 2]);
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $partie, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<a@envoi.example.test>', 'maj_le' => now()]);
    llLire($this)->assertOk()->assertJsonPath('retenus', [])->assertJsonPath('total_retenus', 0);
});

test('ENV-L5B lecture : lien du pied de message compté dans les hôtes', function () {
    DB::table('envoi_identite_versions')->insert([
        'workspace_id' => $this->ws, 'raison_sociale' => 'Société fictive', 'forme' => 'SAS', 'adresse_postale' => '1 rue Fictive', 'signature' => 's',
        'bloc_information' => 'Vos droits : https://droits.example.test/rgpd', 'auteur' => 'test',
    ]);
    llRetenue($this, 'https://envoi.example.test/x', [], ['Hôte hors du domaine d\'envoi : « droits.example.test ».', 'Lien dans le premier message à froid.']);
    llLire($this)->assertJsonPath('retenus.0.hotes', ['droits.example.test', LL_DOMAINE])->assertJsonPath('retenus.0.autorisable', true);
});

test('ENV-L5B lecture : droits et espace', function () {
    llRetenue($this, 'https://envoi.example.test/x');
    config(['envoi.operateurs_plateforme' => []]);
    llLire($this)->assertOk()->assertJsonPath('peut_autoriser', false);      // propriétaire mais pas opérateur
    $admin = llCompte($this->ws, 'admin');
    config(['envoi.operateurs_plateforme' => [(string) $admin->id]]);
    llLire($this, $admin)->assertOk()->assertJsonPath('peut_autoriser', false); // opérateur mais pas propriétaire
    llLire($this, llCompte($this->ws, 'viewer'))->assertForbidden();
    llLire($this, llCompte(llEspace(), 'owner'))->assertNotFound();
});

test('ENV-L5B lecture : aucune écriture, et chaque table filtre l\'espace', function () {
    llRetenue($this, 'https://envoi.example.test/x');
    $source = (string) file_get_contents(base_path('app/Envoi/Liens/LectureLiens.php'));
    expect($source)->not->toContain('->insert(')->not->toContain('->update(')->not->toContain('->delete(')
        ->and(ControleurLiens::empreinteHotes([LL_DOMAINE]))->toHaveLength(64);
    DB::flushQueryLog();
    DB::enableQueryLog();
    llLire($this)->assertOk();
    $lues = array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/from "?envoi_/', $q['query']) === 1);
    DB::disableQueryLog();
    expect($lues)->not->toBe([]);
    foreach ($lues as $q) {
        expect($q['query'])->toContain('workspace_id')->and($q['bindings'])->toContain($this->ws);
    }
});

// --- par le VRAI séquenceur (relecture de #1046) ---------------------------------------------------------------------------

const LL_STOP = 'desinscription.example.test';

/**
 * Campagne EN COURS avec un destinataire échu par corps de message, puis un passage du vrai `Sequenceur::executer()`. Rien n'est écrit à
 * la main dans `derniere_erreur`. Le composeur applique le vrai contrôle du contenu et pose un en-tête de désinscription ; aucun envoi
 * (serveur simulé, qui ne doit recevoir aucun message).
 */
function llParLeSequenceur($t, string $corps, bool $relance = false): void
{
    $quand = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));   // lundi, dans la fenêtre
    $avant = $quand->modify('-3 days')->format('c');
    FonctionsEspace::regler($t->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($t->ws, 'test-lecture-liens');
    DB::table('envoi_domaines')->insert(['workspace_id' => $t->ws, 'nom' => LL_DOMAINE, 'achete_le' => '2026-01-01', 'dmarc_verifie_le' => $quand->format('c'), 'spf_verifie_le' => $quand->format('c'), 'dkim_verifie_le' => $quand->format('c')]);

    $t->campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $t->campagne, 'workspace_id' => $t->ws, 'nom' => 'Campagne réelle', 'cible' => json_encode(['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous']), 'nb_etapes' => 1, 'cree_par' => 'test']);
    foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $version) {
        DB::table('envoi_campagnes')->where('id', $t->campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $t->sequence = LienCampagneSequence::creerSequence(DB::connection(), $t->ws, $t->campagne, 1, ['fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->where('sequence_id', $t->sequence)->update(['corps' => $corps]);
    DB::table('envoi_campagnes')->where('id', $t->campagne)->update(['sequence_id' => $t->sequence, 'version' => 4]);
    DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $t->campagne, 'workspace_id' => $t->ws, 'sequence_id' => $t->sequence]);
    DB::table('envoi_campagnes_materialisations')->where('campagne_id', $t->campagne)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => json_encode(['inscrits' => 1, 'membres' => 1, 'retenus' => 1])]);
    DB::table('envoi_campagnes')->where('id', $t->campagne)->update(['statut' => 'en_cours', 'version' => 5]);
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $t->sequence, 'geste' => 'reprise', 'auteur' => 'test']);

    $email = 'dest-' . Str::lower(Str::random(6)) . '@cible.example.test';
    $entreprise = DoublonsFixtures::fiche($t->ws, 'Société fictive', ['country_code' => 'FR', 'first_info_at' => $avant]);
    DoublonsFixtures::lier($t->ws, $entreprise, DoublonsFixtures::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
    $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $entreprise, 'last_name' => 'Fictif', 'email' => $email, 'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => $avant, 'source' => 'test']);
    $ins = (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $t->sequence, $contact, $quand);
    if ($relance) {   // une réponse antérieure : relance, donc aucun motif de niveau 2 ne masque l'état de l'hôte
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $t->ws, 'inscription_id' => $ins, 'entreprise_id' => $entreprise, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'evenement' => 'reponse']);
    }

    $composeur = new class implements ComposeurSequence
    {
        public function composer(DemandeComposition $d): string
        {
            (new ControleurContenu)->exiger([$d->corps]);

            return "Subject: {$d->sujet}\r\nList-Unsubscribe: <https://" . LL_STOP . "/d/jeton>, <mailto:stop@envoi.example.test>\r\n\r\n{$d->corps}\r\nhttps://" . LL_STOP . '/d/jeton';
        }
    };
    $faux = new FauxServeurEnvoi;
    $bilan = (new Sequenceur(
        new PasserelleLocale($faux, new DepotSocleDb, true, 300, fn () => $quand, $t->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        $composeur,
        new ParametresExpedition(LL_DOMAINE, 'from@' . LL_DOMAINE, 'Société fictive'),
    ))->executer($t->ws, $quand);
    expect($bilan)->toBe([Sequenceur::REPORTE => 1])->and($faux->appels)->toBe(0);
}

test('ENV-L5B lecture : ce que le vrai séquenceur retient est vu par l\'écran, avec son motif', function (string $corps, bool $relance, ?array $hote, array $motif, ?string $raison) {
    config(['envoi.liens.sonde_active' => true]);
    $sain = ['joignable_le' => now(), 'sonde_statut' => 'joignable', 'sonde_controle_le' => now()];
    foreach ([LL_DOMAINE, LL_STOP, 'principal.example.test'] as $h) {
        DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => $h] + (($hote[$h] ?? []) + $sain));
    }
    llParLeSequenceur($this, $corps, $relance);
    $r = llLire($this)->assertOk()->assertJsonPath('total_retenus', 1);
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $r->json()))->toBe([])
        ->and($r->json('retenus.0.motifs'))->toBe([$motif])
        ->and($r->json('retenus.0.raison_refus'))->toBe($raison)->and($r->json('retenus.0.autorisable'))->toBe($raison === null);
    if ($motif['hote'] !== null) {
        expect($r->json('retenus.0.hotes'))->toContain($motif['hote']);
    }
})->with([
    'lien à froid, autorisable' => ['Voir https://envoi.example.test/a', false, null, ['code' => 'premier_message', 'hote' => null], null],
    'site principal' => ['Voir https://principal.example.test/a', true, null, ['code' => 'site_principal', 'hote' => 'principal.example.test'], 'site_principal'],
    'refus du contrôle du contenu' => ['Voir https://axion-ia.com', false, null, ['code' => 'site_principal', 'hote' => null], 'site_principal'],
    'hôte suspendu' => ['Voir https://envoi.example.test/a', true, [LL_DOMAINE => ['suspendu_le' => '2026-11-15 10:00:00+00']], ['code' => 'hote_suspendu', 'hote' => LL_DOMAINE], 'hote_suspendu'],
    'lien de désinscription mort' => ['Bonjour', false, [LL_STOP => ['sonde_statut' => 'injoignable']], ['code' => 'lien_injoignable', 'hote' => LL_STOP], 'lien_injoignable'],
    'hôte sans contrôle récent' => ['Voir https://envoi.example.test/a', true, [LL_DOMAINE => ['joignable_le' => '2026-01-01 00:00:00+00']], ['code' => 'controle_en_attente', 'hote' => LL_DOMAINE], 'controle_en_attente'],
]);

test('ENV-L5B lecture : l\'ancien préfixe et le nouveau sont lus tous les deux', function () {
    $texte = MotifLien::PremierMessage->texte();
    llRetenue($this, 'https://envoi.example.test/x', ['derniere_erreur' => 'App\Envoi\Message\MessageRefuse : ' . $texte]);
    llRetenue($this, 'https://envoi.example.test/x', ['derniere_erreur' => 'Contenu refusé : ' . $texte]);
    llLire($this)->assertOk()->assertJsonPath('total_retenus', 2)->assertJsonCount(1, 'retenus');
});

test('ENV-L5B lecture : le mode affiché est le mode RÉEL (« avertir » ne vaut plus en envoi réel)', function (string $regle, bool $reel, string $affiche) {
    config(['envoi.liens.mode' => $regle, 'envoi.reel_actif' => $reel]);
    llLire($this)->assertOk()->assertJsonPath('mode', $affiche);
})->with([['avertir', false, 'avertir'], ['avertir', true, 'bloquer'], ['bloquer', false, 'bloquer']]);

test('ENV-L5B contrat : les codes de motifs du contrat sont ceux de MotifLien, et chaque texte écrit se relit', function () {
    $contrat = Yaml::parseFile(base_path('openapi/envoi/campagnes.yaml'));
    $codes = $contrat['components']['schemas']['LiensRetenus']['properties']['motifs']['items']['properties']['code']['enum'];
    expect($codes)->toBe([...array_column(MotifLien::cases(), 'value'), 'autre']);
    foreach (MotifLien::cases() as $motif) {
        expect(MotifLien::depuis($motif->texte('x.example.test')))->toBe($motif);
    }
    expect(MotifLien::depuis('Le mot « Grenoble » est interdit dans le message.'))->toBeNull();
});

test('ENV-L5B lecture : dit si la surveillance des listes noires est allumée (sinon aucune reprise d\'hôte suspendu)', function (bool $active) {
    config(['envoi.liens.surveillance_active' => $active]);
    llLire($this)->assertOk()->assertJsonPath('surveillance_active', $active);
})->with([true, false]);
