<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Creation\TextesProches;
use App\Models\User;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\BancCampagne;
use Tests\Support\ConfirmationForteAccordee;
use Tests\Support\EspionneFluxBanc;
use Tests\TestCase;

/**
 * Lot P-C : à la création, prévenir quand le texte ressemble trop à celui d'une autre campagne programmée ou en cours du MÊME espace, partie d'un
 * autre domaine. Une alerte, jamais un blocage. Données fictives (`*.example.test`), aucune socket ; `envoi.reel_actif` n'est JAMAIS modifiée.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const TXP = '/api/v1/envoi/brouillons';
const TXP_AUTRE_DOMAINE = 'second.example.test';
const TXP_OBJET = 'Vos exposants';
const TXP_CORPS = 'Bonjour {{prenom|Madame, Monsieur}}, nous aidons les organisateurs de salons à répondre plus vite aux questions des exposants. Seriez-vous disponible mardi prochain pour en parler dix minutes ?';
const TXP_DIFFERENT = 'Votre fédération publie chaque automne un guide des bonnes pratiques. Accepteriez-vous de relire notre chapitre consacré à la relation avec les adhérents ?';

beforeEach(function () {
    config([
        'envoi.cles_codes_campagne' => ['1' => 'cle-de-test-seulement-0123456789abcdef'], 'envoi.cle_codes_campagne_version' => 1, 'mail.auth_mailer' => 'array',
        'envoi.cle_empreinte' => 'cle-de-test-txp', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20,
    ]);
    Http::preventStrayRequests();
    Mail::fake();
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);   // jamais de DNS
    app()->forgetInstance(GardeChauffe::class);
    BancCampagne::espionnerFlux();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->banc = BancCampagne::espace();   // un domaine de prospection, UNE boîte active
    $this->ws = $this->banc->ws;
    $this->boiteB = txpBoite($this->ws, TXP_AUTRE_DOMAINE);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'owner-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    $this->actingAs($u);
});

afterEach(function () {
    expect(config('envoi.reel_actif'))->toBeFalse()->and(EspionneFluxBanc::$ouvertures)->toBe(0);
    BancCampagne::libererFlux();
    Carbon::setTestNow();
});

function txpBoite(string $ws, string $domaine): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => 'bonjour@' . $domaine, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'limite_jour' => 20]);

    return $id;
}

/** Message type validé ; rend son identifiant. */
function txpMessage(string $ws, string $objet, string $corps): string
{
    $m = app(ServiceMessagesTypes::class)->creer($ws, 'Message ' . Str::random(6), $objet, $corps, 'essai');
    app(ServiceMessagesTypes::class)->valider($ws, $m['id'], 1);

    return $m['id'];
}

/**
 * Une AUTRE campagne, posée telle quelle dans le statut voulu (déclencheurs coupés le temps de l'insertion). Reliée à sa séquence quand le statut
 * l'exige : le texte est alors celui des étapes figées.
 *
 * @param  list<string>|null  $boites  null = la boîte du second domaine
 */
function txpAutre(string $statut = 'programmee', string $corps = TXP_CORPS, ?array $boites = null, string $nom = 'Salons du printemps', ?string $ws = null, string $objet = TXP_OBJET): string
{
    $ws ??= test()->ws;
    $id = (string) Str::uuid();
    $message = txpMessage($ws, $objet, $corps);
    DB::statement('SET session_replication_role = replica');
    $sequence = null;
    if (in_array($statut, ['en_cours', 'en_pause', 'terminee', 'arretee'], true)) {
        $sequence = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => $nom, 'campagne_id' => $id]);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => $objet, 'corps' => $corps]);
    }
    DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => $nom, 'statut' => $statut, 'sequence_id' => $sequence, 'nb_etapes' => 1, 'cree_par' => 'essai',
        'cible' => json_encode(['type' => 'liste', 'reference' => '1', 'libelle' => 'x']), 'boites' => '{' . implode(',', $boites ?? [test()->boiteB]) . '}',
        'saisie' => json_encode(['contenu' => ['sequence' => [['etape' => 1, 'message_id' => $message, 'delai_jours' => 0]]]])]);
    DB::statement('SET session_replication_role = origin');

    return $id;
}

/** Le brouillon de l'opérateur, rempli par les routes. @param list<string>|null $boites null = la boîte du premier domaine */
function txpBrouillon(string $corps = TXP_CORPS, ?array $boites = null, string $objet = TXP_OBJET, ?array $cible = null): string
{
    $t = test();
    $t->id = $t->postJson(TXP, ['nom' => 'La mienne'])->assertCreated()->json('id');
    if ($cible !== null) {
        txpEtape(1, ['cible' => $cible])->assertOk();
    }
    txpEtape(2, ['sequence' => [['etape' => 1, 'message_id' => txpMessage($t->ws, $objet, $corps), 'delai_jours' => 0]], 'repli' => []])->assertOk();
    txpEtape(3, ['depart_immediat' => true, 'boites' => $boites ?? [$t->banc->boite]])->assertOk();

    return $t->id;
}

/** @param array<string, mixed> $corps */
function txpEtape(int $etape, array $corps)
{
    $version = test()->getJson(TXP . '/' . test()->id)->assertOk()->json('version');

    return test()->putJson(TXP . '/' . test()->id . "/etapes/{$etape}", $corps, ['If-Match' => (string) $version]);
}

/** @return array<string, string|null>|null le contrôle « textes_proches », ou null s'il n'y a rien à dire */
function txpAlerte(): ?array
{
    return array_column(test()->getJson(TXP . '/' . test()->id . '/controles')->assertOk()->json('controles'), null, 'code')['textes_proches'] ?? null;
}

// ── Prévenir ────────────────────────────────────────────────────────────────

test('même texte, deux domaines : à surveiller, avec le nom de l’autre campagne', function (string $statut) {
    txpAutre($statut);
    txpBrouillon();
    $a = txpAlerte();
    expect($a)->not->toBeNull()->and($a['etat'])->toBe('attention')->and($a['detail'])->toContain('« Salons du printemps »')->toContain('100 %')->toContain('autre domaine');
})->with(['programmee', 'en_cours', 'en_pause']);

test('seul le prénom ou un champ de fusion change : l’alerte reste', function (string $corps) {
    txpAutre();
    txpBrouillon($corps);
    expect(txpAlerte()['etat'] ?? null)->toBe('attention')->and(txpAlerte()['detail'])->toContain('« Salons du printemps »');
})->with([
    'prénom écrit en dur' => str_replace('{{prenom|Madame, Monsieur}}', 'Camille', TXP_CORPS),
    'autre champ' => str_replace('{{prenom|Madame, Monsieur}}', '{{organisation|votre entreprise}}', TXP_CORPS),
    'autre repli' => str_replace('Madame, Monsieur', 'chère lectrice', TXP_CORPS),
]);

test('domaine inconnu : l’alerte est donnée', function (string $cas) {
    // La boîte choisie n'existe plus, ou les boîtes choisies sont de deux domaines : on ne sait pas d'où la campagne part.
    txpAutre(boites: $cas === 'introuvable' ? [(string) Str::uuid()] : [$this->boiteB, $this->banc->boite]);
    txpBrouillon();
    expect(txpAlerte()['etat'] ?? null)->toBe('attention')->and(txpAlerte()['detail'])->toContain('« Salons du printemps »')->toContain('pas connu');
})->with(['introuvable', 'deux domaines']);

test('sans boîte choisie, le domaine est celui que l’envoi prendrait', function () {
    txpAutre();
    txpBrouillon(boites: []);   // partirait du premier domaine ; l'autre campagne part du second
    expect(txpAlerte()['etat'] ?? null)->toBe('attention');
    DB::table('envoi_campagnes')->where('workspace_id', $this->ws)->where('statut', 'programmee')->update(['boites' => '{}', 'version' => DB::raw('version + 1')]);
    expect(txpAlerte())->toBeNull();   // les deux partiraient du premier domaine
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['flux' => null]);
    expect(txpAlerte()['detail'] ?? '')->toContain('pas connu');   // plus aucun domaine de prospection : on ne sait pas
});

test('texte trop court ou illisible : à surveiller, sans prétendre qu’il ressemble', function (string $cas) {
    txpAutre(corps: $cas === 'autre trop court' ? 'Oui ?' : TXP_CORPS);
    txpBrouillon($cas === 'mien trop court' ? 'Oui ?' : TXP_DIFFERENT);
    if ($cas === 'mien illisible') {   // message type introuvable
        DB::table('envoi_campagnes')->where('id', $this->id)->update(['version' => DB::raw('version + 1'), 'saisie' => json_encode(['contenu' => ['sequence' => [['etape' => 1, 'message_id' => (string) Str::uuid(), 'delai_jours' => 0]]]])]);
    } elseif ($cas === 'autre illisible') {
        DB::table('envoi_campagnes')->where('workspace_id', $this->ws)->where('statut', 'programmee')->update(['version' => DB::raw('version + 1'), 'saisie' => json_encode(['contenu' => ['sequence' => 'abîmée']])]);
    }
    $a = txpAlerte();
    expect($a)->not->toBeNull()->and($a['etat'])->toBe('attention')->and($a['detail'])->toContain('pas pu être comparé')->not->toContain('ressemble');
})->with(['mien trop court', 'mien illisible', 'autre trop court', 'autre illisible']);

test('la relance d’une campagne compte aussi', function () {
    txpAutre();
    txpBrouillon(TXP_DIFFERENT, objet: 'Votre guide annuel');
    expect(txpAlerte())->toBeNull();
    $premier = DB::table('envoi_campagnes')->where('id', $this->id)->value('saisie');
    $sequence = json_decode((string) $premier, true)['contenu']['sequence'];
    txpEtape(2, ['sequence' => [...$sequence, ['etape' => 2, 'message_id' => txpMessage($this->ws, TXP_OBJET, TXP_CORPS), 'delai_jours' => 3]], 'repli' => []])->assertOk();
    expect(txpAlerte()['detail'] ?? '')->toContain('« Salons du printemps »');
});

test('beaucoup de campagnes proches : trois noms au plus, et la limite de lecture est dite', function () {
    foreach (range(1, 5) as $i) {
        $modele = txpAutre(nom: "Vague {$i}");
    }
    txpBrouillon();
    expect(txpAlerte()['detail'])->toContain('« Vague ')->toContain('et 2 autres campagnes')->not->toContain('les plus récentes');
    DB::statement('SET session_replication_role = replica');
    DB::statement("INSERT INTO envoi_campagnes (workspace_id, nom, statut, nb_etapes, cree_par, cible, boites, saisie)
        SELECT workspace_id, 'Vague ' || g, statut, nb_etapes, cree_par, cible, boites, saisie FROM envoi_campagnes, generate_series(6, 201) g WHERE id = ?", [$modele]);
    DB::statement('SET session_replication_role = origin');
    expect(txpAlerte()['detail'])->toContain('et 197 autres campagnes')->toContain('Seules les 200 campagnes les plus récentes');
});

// ── Se taire ────────────────────────────────────────────────────────────────

test('textes vraiment différents : rien', function () {
    txpAutre();
    txpBrouillon(TXP_DIFFERENT, objet: 'Votre guide annuel');
    expect(txpAlerte())->toBeNull();
});

test('même domaine : rien, même si le texte est identique ou trop court', function (string $corps) {
    txpAutre(corps: $corps, boites: [txpBoite($this->ws, strtoupper(BancCampagne::DOMAINE))]);   // autre boîte, même domaine, autre casse
    txpBrouillon($corps);
    expect(txpAlerte())->toBeNull();
})->with([TXP_CORPS, 'Oui ?']);

test('campagne terminée, arrêtée ou pas encore validée : non comparée', function (string $statut) {
    txpAutre($statut);
    txpBrouillon();
    expect(txpAlerte())->toBeNull();
})->with(['terminee', 'arretee', 'brouillon', 'a_valider']);

test('la campagne n’est jamais comparée à elle-même', function () {
    $id = txpAutre();
    $c = DB::table('envoi_campagnes')->where('id', $id)->first();
    expect(app(TextesProches::class)->detail($this->ws, $c))->toBeNull();
});

test('campagne d’un autre espace : jamais lue', function (bool $roleApplicatif, string $statut) {
    $ailleurs = BancCampagne::espace();
    txpAutre($statut, ws: $ailleurs->ws, boites: [txpBoite($ailleurs->ws, 'ailleurs.example.test')], nom: 'Secret d’un autre espace');
    txpBrouillon();
    $c = DB::table('envoi_campagnes')->where('id', $this->id)->first();
    if ($roleApplicatif) {   // rôle non-propriétaire : la RLS s'applique. Sans lui, seul le filtre écrit dans la requête protège.
        DB::statement('SET LOCAL ROLE axion_app');
        WorkspaceContext::clear();
    }
    try {
        $detail = app(TextesProches::class)->detail($this->ws, $c);
        $temoin = app(TextesProches::class)->detail($ailleurs->ws, $c);   // vue de l'autre espace, la même campagne EST trouvée
    } finally {
        if ($roleApplicatif) {
            DB::statement('RESET ROLE');
        }
    }
    expect($detail)->toBeNull()->and($temoin)->toContain('Secret d’un autre espace');
})->with(['rôle axion_app' => true, 'rôle propriétaire' => false])->with(['programmee', 'en_cours']);

// ── Ne rien bloquer ─────────────────────────────────────────────────────────

/** Brouillon prêt à valider, sur une vraie liste de 2 entreprises. */
function txpPret(): string
{
    $t = test();
    $modele = DB::table('envoi_campagnes')->where('id', $t->banc->campagne(2, 1))->first();
    DB::table('envoi_inscriptions')->where('workspace_id', $t->ws)->update(['statut' => 'arretee', 'motif_arret' => 'essai']);

    return txpBrouillon(boites: [], cible: (array) json_decode((string) $modele->cible, true));
}

/** Code demandé puis saisi, par les routes. */
function txpValider(string $id): void
{
    test()->postJson(TXP . "/{$id}/validation/code")->assertOk();
    preg_match('/\b(\d{6})\b/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);
    test()->postJson(TXP . "/{$id}/valider", ['code' => $m[1]])->assertOk();
    expect(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('programmee');
}

test('la comparaison échoue : alerte prudente à l’écran, et la validation ne l’appelle jamais', function (string $panne) {
    txpAutre();
    $appels = 0;
    app()->bind(TextesProches::class, function () use (&$appels, $panne): never {
        $appels++;
        if ($panne === 'erreur SQL') {
            DB::select('SELECT 1 / 0');   // annule la transaction en cours si rien ne l'isole
        }
        throw new RuntimeException('panne simulée');
    });
    $id = txpPret();   // création et étapes
    expect($appels)->toBe(0);
    $r = $this->getJson(TXP . "/{$id}/controles")->assertOk()->assertJsonPath('bloquants', 0);
    $a = array_column($r->json('controles'), null, 'code')['textes_proches'];
    expect($appels)->toBe(1)->and($a['etat'])->toBe('attention')->and($a['detail'])->toContain('Comparaison impossible')->not->toContain('panne');

    txpValider($id);
    expect($appels)->toBe(1);
})->with(['exception', 'erreur SQL']);

test('l’alerte ne bloque ni la validation ni le lancement', function () {
    txpAutre();
    $id = txpPret();
    expect(txpAlerte()['etat'] ?? null)->toBe('attention');
    $this->getJson(TXP . "/{$id}/controles")->assertOk()->assertJsonPath('bloquants', 0);

    txpValider($id);

    // Les minutes d'annulation se comptent à l'heure de la base : on recule la validation journalisée au lieu d'attendre.
    DB::statement('SET session_replication_role = replica');
    DB::table('envoi_campagnes_journal')->where('campagne_id', $id)->where('transition', 'a_valider>programmee')->update(['cree_le' => DB::raw("cree_le - interval '10 minutes'")]);
    DB::statement('SET session_replication_role = origin');
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    try {
        app(MaterialisationCampagne::class)->materialiser($this->ws, $id, BancCampagne::jour('07:00'));
    } finally {
        MaterialisationCampagne::$niveauTolere = 0;
    }
    ConfirmationForteAccordee::poser(app());
    $this->postJson("/api/v1/envoi/campagnes/{$id}/lancer")->assertOk()->assertJsonPath('statut', 'en_cours');
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('statut', 'active')->count())->toBe(2);   // les mêmes destinataires qu'avant
});
