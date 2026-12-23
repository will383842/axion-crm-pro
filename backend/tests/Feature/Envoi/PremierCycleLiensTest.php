<?php

/*
 * Surveillance des liens AVANT le premier cycle : l'hôte de désinscription et ceux du pied de message sont inscrits dès qu'une campagne est
 * programmée, avec ceux du corps. Données fictives (`*.example.test`), faux serveur, faux résolveurs, aucune socket ; `envoi.reel_actif` intouché.
 */

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Dns\ResolveurDns as ResolveurAdresses;
use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\ListesNoires\ResolveurDns;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Sequenceur;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\BancCampagne;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const PCL_SITE = 'principal.example.test';
const PCL_STOP = 'app.example.test';
const PCL_PIED = 'mentions.example.test';

beforeEach(function () {
    config([
        'envoi.cle_empreinte' => 'cle-de-test-pcl', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://' . PCL_STOP, 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20,
        'envoi.liens.mode' => 'bloquer', 'envoi.liens.site_principal' => PCL_SITE, 'envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true,
    ]);
    Http::preventStrayRequests();
    Http::fake(fn () => Http::response('', 200));
    Mail::fake();
    pclListes();
    app()->instance(ResolveurAdresses::class, new class implements ResolveurAdresses
    {
        public function a(string $nom): array
        {
            return $nom === 'muet.example.test' ? [] : ['93.184.215.14'];
        }

        public function aaaa(string $nom): array
        {
            return [];
        }

        public function txt(string $nom): array
        {
            return [];
        }

        public function mx(string $nom): array
        {
            return [];
        }

        public function ptr(string $ip): array
        {
            return [];
        }

        public function politiqueMtaSts(string $domaine): ?string
        {
            return null;
        }
    });
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
});

/** Faux résolveur des listes noires : rien n'est listé, sauf `$reponses` (`null` = panne DNS). @param array<string, list<string>|null> $reponses */
function pclListes(array $reponses = []): void
{
    app()->instance(ResolveurDns::class, new class($reponses) implements ResolveurDns
    {
        /** @param array<string, list<string>|null> $r */
        public function __construct(private array $r) {}

        public function adresses(): array
        {
            return ['127.0.0.1'];
        }

        public function interroger(string $nom): array
        {
            $r = $this->r + ['dbltest.com.dbl.spamhaus.org' => ['127.0.1.2'], 'test.surbl.org.multi.surbl.org' => ['127.0.0.126']];

            return array_key_exists($nom, $r) ? ($r[$nom] ?? throw new RuntimeException('panne')) : [];
        }
    });
}

/** @return list<string> */
function pclHotes(string $ws): array
{
    return array_map('strval', DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->orderBy('hote')->pluck('hote')->all());
}

/** Nouvelle version de l'identité : le pied de message porte ce bloc d'information. */
function pclPied(string $ws, string $bloc, string $adresse = '1 rue de l\'Exemple, 00000 Ville-Test'): void
{
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'Banc Expediteur', 'forme' => 'SAS', 'adresse_postale' => $adresse,
        'signature' => 'Equipe', 'lien_rendez_vous' => null, 'bloc_information' => $bloc], 'banc');
}

/** Campagne validée, PAS encore préparée : ni séquence ni inscription. */
function pclProgrammee(string $ws, string $corps): string
{
    $m = app(ServiceMessagesTypes::class)->creer($ws, 'Etape', 'Objet', $corps, 'banc');
    app(ServiceMessagesTypes::class)->valider($ws, $m['id'], 1);
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer(
        $ws,
        'Campagne',
        ['type' => 'liste', 'reference' => '1', 'libelle' => 'L'],
        [],
        1,
        ['contenu' => ['sequence' => [['etape' => 1, 'message_id' => $m['id'], 'delai_jours' => 0]]], 'etapes_faites' => []],
        'banc',
    );
    $depot->transitionner($ws, $id, 'a_valider', 1, 'banc', 'banc', 'cle-pcl-' . Str::random(12));

    return $id;
}

test('premier cycle : après un passage favorable des listes et de la sonde, le premier message part sans attente', function (string $mode) {
    $banc = BancCampagne::espace();
    $id = $banc->campagne(2, 1);
    BancCampagne::sous($mode, fn () => $banc->lancer($id));
    Carbon::setTestNow(BancCampagne::jour('09:50'));
    BancCampagne::sous($mode, function () {
        $this->artisan('envoi:liens:listes')->assertSuccessful();
        $this->artisan('envoi:liens:sonde')->assertSuccessful();
    });
    expect(pclHotes($banc->ws))->toBe([PCL_STOP, PCL_SITE])->and($banc->messagesEnvoyes())->toHaveCount(0);

    Carbon::setTestNow(BancCampagne::jour('10:00'));
    expect(BancCampagne::sous($mode, fn () => $banc->tic(BancCampagne::jour('10:00'))))->toBe([Sequenceur::ENVOYE => 2])
        ->and($banc->serveur->appels)->toBe(2)->and($banc->injectes[0]->corps)->toContain(PCL_STOP)
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->whereNotNull('derniere_erreur')->count())->toBe(0);
})->with(['app', 'proprio']);

test('premier cycle, liens dans le corps et le pied (autorisés) : tous contrôlés d’avance, ce sont EXACTEMENT ceux du message parti', function () {
    $banc = BancCampagne::espace();
    pclPied($banc->ws, 'Source publique (article 14 du RGPD) : https://' . PCL_PIED . '/vie-privee', "1 rue de l'Exemple\nwww.adresse.example.test/plan");
    $modele = $banc->campagne(1, 1);
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['statut' => 'arretee', 'motif_arret' => 'essai']);
    $id = $banc->campagneSurMemeCible($modele, textes: [['Objet lien', 'Bonjour {{prenom|vous}}, voir https://offre.example.test/a']]);
    $banc->lancer($id);
    // Un lien au premier mail à froid est retenu tant qu'un opérateur ne l'a pas autorisé : ce n'est pas ce qu'on mesure ici.
    $operateur = (string) Str::uuid();
    config(['envoi.operateurs_plateforme' => [$operateur]]);
    $hotes = ['offre.example.test', PCL_PIED, 'www.adresse.example.test'];
    DB::table('envoi_liens_forcages')->insert(['workspace_id' => $banc->ws, 'campagne_id' => $id, 'campagne_version' => 1, 'empreinte_hotes' => ControleurLiens::empreinteHotes($hotes),
        'empreinte_contenu' => GardeLiens::empreinteContenu($banc->ws, $id), 'hotes' => json_encode($hotes), 'motif' => 'Essai fictif du banc', 'force_par' => $operateur]);
    Carbon::setTestNow(BancCampagne::jour('09:50'));
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    $this->artisan('envoi:liens:sonde')->assertSuccessful();
    $inscrits = pclHotes($banc->ws);

    Carbon::setTestNow(BancCampagne::jour('10:00'));
    expect($banc->tic(BancCampagne::jour('10:00')))->toBe([Sequenceur::ENVOYE => 1]);
    $portes = ControleurLiens::hotesDuMessage($banc->injectes[0]->corps)['liens'];
    sort($portes);
    expect(array_values(array_diff($inscrits, [PCL_SITE])))->toBe($portes)->toContain(PCL_PIED)->toContain(PCL_STOP);
});

test('campagne programmée mais pas encore préparée : corps, pied et désinscription sont déjà contrôlés ; avant la validation, rien', function () {
    $banc = BancCampagne::espace();
    pclPied($banc->ws, 'Article 14 : https://' . PCL_PIED . '/x');
    $id = pclProgrammee($banc->ws, 'Voir https://{{organisation|offre}}.example.test/a');
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    expect(pclHotes($banc->ws))->toBe([PCL_SITE]);

    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    $avant = [DB::table('envoi_sequences')->count(), DB::table('envoi_messages')->count(), DB::table('envoi_liens_desinscription')->count()];
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    // L'hôte bâti avec une variable est lu avec son repli, comme dans le message.
    expect(pclHotes($banc->ws))->toBe([PCL_STOP, PCL_PIED, 'offre.example.test', PCL_SITE])
        ->and([DB::table('envoi_sequences')->count(), DB::table('envoi_messages')->count(), DB::table('envoi_liens_desinscription')->count()])->toBe($avant); // lecture seule
});

test('cloisonné par espace : le pied d’un espace n’est jamais inscrit chez un autre, ni chez un espace sans campagne', function () {
    $a = BancCampagne::espace();
    pclPied($a->ws, 'Article 14 : https://' . PCL_PIED . '/x');
    $b = BancCampagne::espace();
    pclPied($b->ws, 'Article 14 : https://autre.example.test/x');
    $a->campagne(1, 1);
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    expect(pclHotes($a->ws))->toBe([PCL_STOP, PCL_PIED, PCL_SITE])->and(pclHotes($b->ws))->toBe([PCL_SITE]);
});

test('désinscription par domaine : l’hôte de chaque domaine de prospection qui a une boîte active, aucun autre', function () {
    config(['envoi.desinscription_par_domaine' => true, 'envoi.desinscription_prefixe' => 'lien']);
    $banc = BancCampagne::espace();
    foreach (['second' => ['prospection', 'active'], 'pause' => ['prospection', 'en_pause'], 'reseau' => ['reseau', 'active']] as $nom => [$flux, $etat]) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $banc->ws, 'nom' => $nom . '.example.test', 'achete_le' => '2026-01-01', 'flux' => $flux]);
        DB::table('envoi_boites')->insert(['workspace_id' => $banc->ws, 'adresse' => 'contact@' . $nom . '.example.test', 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'etat' => $etat]);
    }
    $banc->campagne(1, 1);
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    expect(pclHotes($banc->ws))->toBe(['lien.' . BancCampagne::DOMAINE, 'lien.second.example.test', PCL_SITE]);
});

test('lien de désinscription non calculable : dit et journalisé, les autres hôtes sont contrôlés quand même', function () {
    config(['envoi.desinscription_hotes' => ['app' => '', 'api' => '']]);
    Log::spy();
    $banc = BancCampagne::espace();
    pclPied($banc->ws, 'Article 14 : https://' . PCL_PIED . '/x');
    $banc->campagne(1, 1);
    expect(Artisan::call('envoi:liens:listes'))->toBe(0)->and(Artisan::output())->toContain('lien de désinscription')->toContain('1 espace');
    expect(pclHotes($banc->ws))->toBe([PCL_PIED, PCL_SITE]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => str_starts_with($m, 'envoi.liens_desinscription_non_calculable') && $c['workspace_id'] === $banc->ws)->once();
});

// ── Les commandes nomment les hôtes à regarder ──────────────────────────────

test('envoi:liens:listes nomme les hôtes listés et douteux ; compteurs et codes de retour inchangés', function () {
    $banc = BancCampagne::espace();
    (new DepotHotesLiens)->enregistrer($banc->ws, ['liste.example.test', 'doute.example.test', 'sain.example.test']);
    pclListes(['liste.example.test.dbl.spamhaus.org' => ['127.0.1.2']]);
    expect(Artisan::call('envoi:liens:listes'))->toBe(0);
    $lignes = explode("\n", trim(Artisan::output()));
    expect($lignes[0])->toBe('listés=1 non_listés=3 douteux=0')->and($lignes[1])->toBe('hôtes listés : liste.example.test (dbl.spamhaus.org 127.0.1.2)')->and($lignes)->toHaveCount(2);

    pclListes(['doute.example.test.multi.surbl.org' => null]);
    expect(Artisan::call('envoi:liens:listes'))->toBe(1);
    $lignes = explode("\n", trim(Artisan::output()));
    expect($lignes[0])->toBe('listés=0 non_listés=3 douteux=1')->and($lignes[1])->toBe('hôtes douteux : doute.example.test (multi.surbl.org : erreur DNS)')->and($lignes)->toHaveCount(2);

    pclListes();
    expect(Artisan::call('envoi:liens:listes'))->toBe(0)->and(trim(Artisan::output()))->toBe('listés=0 non_listés=4 douteux=0');
});

test('envoi:liens:sonde nomme les hôtes sans réponse ; compteurs et codes de retour inchangés', function () {
    $banc = BancCampagne::espace();
    (new DepotHotesLiens)->enregistrer($banc->ws, ['muet.example.test', 'sain.example.test']);
    expect(Artisan::call('envoi:liens:sonde'))->toBe(0);
    $lignes = explode("\n", trim(Artisan::output()));
    expect($lignes[0])->toBe('joignables=2 sans_réponse=1')->and($lignes[1])->toBe('hôtes sans réponse : muet.example.test (dns_sans_adresse)')->and($lignes)->toHaveCount(2);
    DB::table('envoi_liens_hotes')->where('hote', 'muet.example.test')->update(['vu_le' => now()->subDays(100)]);
    expect(Artisan::call('envoi:liens:sonde'))->toBe(0)->and(trim(Artisan::output()))->toBe('joignables=2 sans_réponse=0');
});
