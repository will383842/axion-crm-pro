<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Models\User;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\BancCampagne;
use Tests\Support\ConfirmationForteAccordee;
use Tests\Support\DoublonsFixtures;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\EspionneFluxBanc;
use Tests\TestCase;

/**
 * Recette V3-V4, R1 et R5. L'assistant crée une campagne sans boîte tant que l'envoi ne sait pas appliquer ce choix, si l'espace a une boîte
 * active ; créée puis lancée, elle reste retenue par la porte d'envoi. Le nombre d'opposés est le même aux étapes 1 et 4.
 * Données fictives (`*.example.test`), faux serveur, aucune socket ; `envoi.reel_actif` n'est JAMAIS modifiée.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const ASB = '/api/v1/envoi/brouillons';

beforeEach(function () {
    config([
        'envoi.cles_codes_campagne' => ['1' => 'cle-de-test-seulement-0123456789abcdef'], 'envoi.cle_codes_campagne_version' => 1, 'mail.auth_mailer' => 'array',
        'envoi.cle_empreinte' => 'cle-de-test-asb', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20,
    ]);
    Http::preventStrayRequests();
    Mail::fake();
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);   // jamais de DNS
    app()->forgetInstance(GardeChauffe::class);
    BancCampagne::espionnerFlux();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->banc = BancCampagne::espace();   // espace complet : identité, domaine sain, UNE boîte active, feu vert accordé
    $this->ws = $this->banc->ws;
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

/** @param array<string, mixed> $corps */
function asbEtape(int $etape, array $corps)
{
    $version = test()->getJson(ASB . '/' . test()->id)->assertOk()->json('version');

    return test()->putJson(ASB . '/' . test()->id . "/etapes/{$etape}", $corps, ['If-Match' => (string) $version]);
}

/** @return array<string, array<string, mixed>> contrôle par code */
function asbControles(): array
{
    return array_column(test()->getJson(ASB . '/' . test()->id . '/controles')->assertOk()->json('controles'), null, 'code');
}

/**
 * Brouillon rempli comme l'écran le fait (étapes 1 à 3, corps SANS boîte ni plafond), sur une liste de 2 entreprises. La campagne modèle du banc
 * fournit la liste et les messages ; ses inscriptions sont closes pour ne pas compter.
 */
function asbBrouillon(): string
{
    $t = test();
    $modele = DB::table('envoi_campagnes')->where('id', $t->banc->campagne(2, 1))->first();
    DB::table('envoi_inscriptions')->where('workspace_id', $t->ws)->update(['statut' => 'arretee', 'motif_arret' => 'essai']);
    $contenu = json_decode((string) $modele->saisie, true)['contenu'];
    $t->id = $t->postJson(ASB, ['nom' => 'Créée à l’écran'])->assertCreated()->json('id');
    asbEtape(1, ['nom' => 'Créée à l’écran', 'cible' => (array) json_decode((string) $modele->cible, true)])->assertOk();
    asbEtape(2, ['sequence' => $contenu['sequence'], 'repli' => []])->assertOk();
    asbEtape(3, ['depart_immediat' => true, 'debut_le' => null, 'jours' => ['lun', 'mar', 'mer', 'jeu', 'ven'], 'heures' => ['de' => '09:00', 'a' => '17:00']])->assertOk();

    return $t->id;
}

/** Validée par code, préparée, lancée : par les routes et la commande réelles. */
function asbLancee(): string
{
    $t = test();
    $id = asbBrouillon();
    $t->postJson(ASB . "/{$id}/validation/code")->assertOk();
    preg_match('/\b(\d{6})\b/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);
    $t->postJson(ASB . "/{$id}/valider", ['code' => $m[1]])->assertOk();
    // Les minutes d'annulation se comptent à l'heure de la base : on recule la validation journalisée au lieu d'attendre.
    DB::statement('SET session_replication_role = replica');
    DB::table('envoi_campagnes_journal')->where('campagne_id', $id)->where('transition', 'a_valider>programmee')->update(['cree_le' => DB::raw("cree_le - interval '10 minutes'")]);
    DB::statement('SET session_replication_role = origin');
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    try {
        app(MaterialisationCampagne::class)->materialiser($t->ws, $id, BancCampagne::jour('07:00'));
    } finally {
        MaterialisationCampagne::$niveauTolere = 0;
    }
    ConfirmationForteAccordee::poser(app());   // le code à 6 chiffres a ses propres tests (`ConfirmationForteEnvoiTest`)
    $t->postJson("/api/v1/envoi/campagnes/{$id}/lancer")->assertOk()->assertJsonPath('statut', 'en_cours')->assertJsonPath('envoi_ferme', true);

    return $id;
}

/**
 * Un cycle comme en production (`SourceExpeditionDb::sequenceurPour`, garde de chauffe réelle), mais avec une porte LOCALE ouverte et un faux
 * serveur : ce qui retient alors le message n'est plus l'interrupteur, c'est la boîte. Rend le nombre d'appels au faux serveur.
 */
function asbCyclePorteOuverte(DateTimeImmutable $t): int
{
    Carbon::setTestNow($t);
    app(DepotChauffe::class)->noterBattement($t);
    $ws = test()->ws;
    $faux = new FauxServeurEnvoi;
    $passerelle = new PasserelleLocale($faux, new DepotSocleDb, fn (): bool => true, 50, fn (): DateTimeImmutable => $t, '', 300, fn (): ?string => WorkspaceContext::current(), app(GardeChauffe::class));
    DB::table('envoi_domaines')->where('workspace_id', $ws)->update(['dmarc_verifie_le' => $t->format('c'), 'spf_verifie_le' => $t->format('c'), 'dkim_verifie_le' => $t->format('c')]);
    WorkspaceContext::run($ws, fn () => app(SourceExpeditionDb::class)->sequenceurPour($ws, $passerelle, new LecteurFicheDb, 'prospection')->executer($ws, $t));

    return $faux->appels;
}

function asbMessagesPartis(): int
{
    return DB::table('envoi_messages')->where('workspace_id', test()->ws)->where('statut', 'envoye')->count()
        + DB::table('envoi_messages_envoyes')->where('workspace_id', test()->ws)->count();
}

// ── R1 : créer ──────────────────────────────────────────────────────────────

test('aucune boîte choisie, une boîte active dans l’espace : à surveiller, avec une phrase claire, et rien ne bloque', function () {
    asbBrouillon();
    expect(RaisonBlocage::reglagesAppliques())->toBeFalse();
    $r = $this->getJson(ASB . "/{$this->id}/controles")->assertOk();
    $boites = array_column($r->json('controles'), null, 'code')['boites_pretes'];
    expect($boites['etat'])->toBe('attention')->and($boites['detail'])->toContain('1 boîte active')->toContain('au moment du départ')
        ->and($boites['detail'])->not->toContain('Choisissez')->and($r->json('bloquants'))->toBe(0);
});

test('aucune boîte active : toujours bloquant, et la validation est refusée', function (string $cas) {
    asbBrouillon();
    match ($cas) {
        'en pause' => DB::table('envoi_boites')->where('workspace_id', $this->ws)->update(['etat' => 'en_pause', 'pause_motif' => 'suspension_manuelle', 'pause_le' => now()]),
        // La seule boîte active est celle d'un AUTRE espace.
        'd’un autre espace' => (function (): void {
            DB::table('envoi_boites')->where('workspace_id', $this->ws)->update(['etat' => 'en_pause']);
            $ailleurs = BancCampagne::espace();
            expect(DB::table('envoi_boites')->where('workspace_id', $ailleurs->ws)->where('etat', 'active')->count())->toBe(1);
        })(),
    };
    $c = asbControles()['boites_pretes'];
    expect($c['etat'])->toBe('bloquant')->and($c['detail'])->toContain('Aucune boîte active');
    $this->postJson(ASB . "/{$this->id}/validation/code")->assertStatus(422)->assertJsonPath('error', 'controles_bloquants');
    expect(DB::table('envoi_campagnes')->where('id', $this->id)->value('statut'))->toBe('brouillon');
})->with(['en pause', 'd’un autre espace']);

test('une boîte CHOISIE garde ses règles : en pause, inconnue ou d’un autre espace, toujours bloquant', function (string $cas) {
    asbBrouillon();
    $ailleurs = BancCampagne::espace();
    $id = (string) Str::uuid();
    if ($cas === 'en pause') {
        DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $this->ws, 'adresse' => 'autre@' . BancCampagne::DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'etat' => 'en_pause']);
    } elseif ($cas === 'd’un autre espace') {
        $id = $ailleurs->boite;
    }
    asbEtape(3, ['depart_immediat' => true, 'boites' => [$id]])->assertOk();
    expect(asbControles()['boites_pretes'])->toMatchArray(['etat' => 'bloquant', 'detail' => 'Une boîte choisie est introuvable ou en pause.']);
})->with(['en pause', 'inconnue', 'd’un autre espace']);

// ── R1 : rien ne part ───────────────────────────────────────────────────────

test('créée, validée, préparée, lancée : la porte fermée la retient, aucun message', function () {
    $id = asbLancee();
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('statut', 'active')->count())->toBe(2);
    Carbon::setTestNow(BancCampagne::jour('10:00'));   // inscriptions dues, dans la fenêtre : seule la porte retient
    $faux = app(FauxServeurEnvoi::class);
    Artisan::call('envoi:cycle');
    expect(Artisan::output())->toContain('porte fermée')->and($faux->appels)->toBe(0)->and(asbMessagesPartis())->toBe(0);

    // La vraie passerelle, appelée directement par le séquenceur : elle refuse aussi, sans toucher au serveur.
    $partis = WorkspaceContext::run($this->ws, fn () => app(SourceExpeditionDb::class)->sequenceurPour($this->ws, app(ServeurEnvoi::class), new LecteurFicheDb, 'prospection')->executer($this->ws, BancCampagne::jour('10:00')));
    expect($partis)->not->toHaveKey('envoye')->and($faux->appels)->toBe(0)->and(asbMessagesPartis())->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('statut', 'active')->count())->toBe(2);   // retenue, pas perdue

    $fiche = $this->getJson("/api/v1/envoi/campagnes/{$id}")->assertOk();
    expect($fiche->json('campagne.envoi_ferme'))->toBeTrue()->and($fiche->json('campagne.envoyes'))->toBe(0)->and($fiche->json('campagne.blocage'))->toBeNull();
});

test('même porte ouverte (faux serveur) : aucune boîte utilisable, aucun message', function (string $cas) {
    asbLancee();
    if ($cas === 'd’un autre espace') {
        BancCampagne::espace();   // une boîte active, mais ailleurs
        Carbon::setTestNow(BancCampagne::jour('10:00'));
    }
    DB::table('envoi_boites')->where('workspace_id', $this->ws)->update(['etat' => 'en_pause']);
    expect(fn () => asbCyclePorteOuverte(BancCampagne::jour('10:00')))->toThrow(RuntimeException::class, 'aucun expéditeur')
        ->and(asbMessagesPartis())->toBe(0);
})->with(['en pause', 'd’un autre espace']);

test('même porte ouverte (faux serveur) : boîte en chauffe au bout de son quota, aucun message ; témoin : le quota libre laisse passer', function () {
    asbLancee();
    $t = BancCampagne::jour('10:00');
    DB::statement('SAVEPOINT temoin');
    expect(asbCyclePorteOuverte($t))->toBe(2);   // témoin : c'est bien le quota qui retient ci-dessous
    DB::statement('ROLLBACK TO SAVEPOINT temoin');
    app(DepotChauffe::class)->incrementer($this->ws, $this->banc->boite, JourEnvoi::de($t), Fournisseur::AUTRE, 'envoyes', 300);
    expect(asbCyclePorteOuverte($t))->toBe(0)->and(asbMessagesPartis())->toBe(0);
});

test('la passerelle réelle refuse toute injection tant que l’envoi est fermé', function () {
    asbLancee();
    $faux = app(FauxServeurEnvoi::class);
    $this->banc->tic(BancCampagne::jour('10:00'));   // banc : porte locale et faux serveur, pour obtenir un VRAI message de cette campagne
    $message = $this->banc->injectes[0];
    expect(fn () => WorkspaceContext::run($this->ws, fn () => app(ServeurEnvoi::class)->injecter($message)))->toThrow(EnvoiRefuse::class)
        ->and($faux->appels)->toBe(0);
});

// ── R5 : un seul nombre d'opposés ───────────────────────────────────────────

test('liste d’entreprises : le nombre d’opposés de l’étape 4 est celui de l’étape 1', function () {
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $this->ws, 'nom' => 'Opposés']);
    foreach (range(1, 8) as $i) {
        $e = (int) DB::table('companies')->insertGetId(O::fiche($this->ws, ['workspace_id' => $this->ws, 'denomination' => "Société {$i}", 'email_generic' => "contact{$i}@generique.example.test"]));
        DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $e, 'first_name' => 'P', 'last_name' => "N{$i}", 'email' => "p{$i}@nominatif.example.test", 'email_status' => 'valid']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
        if ($i <= 4) {   // la PERSONNE est opposée, pas l'adresse générale : l'ancien compte de l'étape 4 l'ignorait
            (new RegistreOppositionManuel)->inscrire($this->ws, 'adresse', "p{$i}@nominatif.example.test", 'test', 'test');
        }
    }
    $cible = ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Opposés'];
    $this->id = $this->postJson(ASB, ['nom' => 'R5'])->assertCreated()->json('id');
    asbEtape(1, ['cible' => $cible])->assertOk();
    $e = $this->postJson(ASB . "/{$this->id}/cible/estimation", $cible)->assertOk();
    expect($e->json('exclusions.opposition'))->toBe(4)->and($e->json('restant'))->toBe(4);
    $c = asbControles();
    expect($c['opposition_retiree'])->toMatchArray(['etat' => 'attention'])->and($c['opposition_retiree']['detail'])->toStartWith('4 personnes opposées')
        ->and($c['cible_non_vide']['etat'])->toBe('ok');
});

test('étape 1 annonce personne de joignable : l’étape 4 bloque, avec le même compte', function () {
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $this->ws, 'nom' => 'Sans adresse']);
    $e = (int) DB::table('companies')->insertGetId(['workspace_id' => $this->ws, 'siren' => DoublonsFixtures::siren(), 'denomination' => 'Sans contact']);
    DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    $cible = ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Sans adresse'];
    $this->id = $this->postJson(ASB, ['nom' => 'R5 bis'])->assertCreated()->json('id');
    asbEtape(1, ['cible' => $cible])->assertOk();
    expect($this->postJson(ASB . "/{$this->id}/cible/estimation", $cible)->assertOk()->json('restant'))->toBe(0);
    $c = asbControles();
    expect($c['cible_non_vide']['etat'])->toBe('bloquant')->and($c['cible_non_vide']['detail'])->toContain('joignable')->and($c['opposition_retiree']['etat'])->toBe('ok');
});

// ── Relecture de #1156 : une copie se valide par son auteur ─────────────────

test('copie de campagne : son auteur la valide, un autre propriétaire non', function () {
    $source = asbBrouillon();
    $auteur = auth()->user();
    $autre = User::create(['id' => (string) Str::uuid(), 'email' => 'autre-' . Str::random(6) . '@exemple.test', 'name' => $auteur->name,   // même nom affiché
        'password_hash' => $auteur->password_hash, 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    $autre->assignRole('owner');
    $this->id = $this->actingAs($autre)->postJson("/api/v1/envoi/campagnes/{$source}/dupliquer", ['nom' => 'Copie'])->assertCreated()->json('id');
    expect(DB::table('envoi_campagnes')->where('id', $this->id)->value('cree_par'))->toBe($autre->id)
        // Le journal des gestes garde le nom affiché, comme pour les autres gestes.
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'campagne.dupliquer')->value('auteur'))->toBe($autre->name);

    $this->actingAs($auteur)->postJson(ASB . "/{$this->id}/validation/code")->assertForbidden();
    $this->actingAs($autre)->postJson(ASB . "/{$this->id}/validation/code")->assertOk();
    preg_match('/\b(\d{6})\b/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);
    $this->postJson(ASB . "/{$this->id}/valider", ['code' => $m[1]])->assertOk();
    expect(DB::table('envoi_campagnes')->where('id', $this->id)->value('statut'))->toBe('programmee')->and(asbMessagesPartis())->toBe(0);
});
