<?php

/**
 * Recette par l'écran, section 6 (U2, U3, m3, m4, m5) : ce que les écrans de suivi lisent vraiment. Les départs, réponses, STOP et rebonds passent par
 * la vraie chaîne (`BancCampagne`) ; les écrans sont lus par leur route, SOUS LE RÔLE APPLICATIF (RLS). Données fictives, aucun réseau, aucun envoi réel.
 */

use App\Envoi\Campagnes\CompteursCampagne;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Retours\AppliquerRetour;
use App\Models\User;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use App\Support\MasquageCoordonnees;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BancCampagne;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const SR = '/api/v1/envoi/';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config([
        'envoi.cle_empreinte' => 'cle-de-test-sr', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20,
    ]);
    Http::preventStrayRequests();
    Mail::fake();
});

afterEach(fn () => Carbon::setTestNow());

function srCompte(string $ws, string $role = 'admin'): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test', 'password_hash' => 'x',
        'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);

    return $u;
}

function srLire(TestCase $t, User $u, string $uri): TestResponse
{
    return BancCampagne::sous('app', fn () => $t->actingAs($u)->getJson(SR . $uri));
}

/** Un rebond rendu par le serveur d'envoi (Kumo), tel que `TirageEvenements` le range. */
function srRebondServeur(string $ws, string $injection, string $type = 'rebond_dur'): void
{
    static $n = 0;
    DB::table('envoi_evenements_serveur')->insert(['workspace_id' => $ws, 'source' => 'kumo-1', 'epoque' => str_repeat('a', 16), 'sequence' => ++$n, 'event_id' => 'e' . $n, 'type' => $type, 'id_injection' => $injection, 'recu_le' => now()]);
}

/** Campagne de 7 personnes : une en attente, puis réponse, STOP, rebond serveur, rebond mou, arrêt d'entreprise, et une seulement servie. */
function srMonter(): array
{
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire); // jamais de DNS
    app()->forgetInstance(GardeChauffe::class);
    app()->forgetInstance(AppliquerRetour::class);
    $banc = BancCampagne::espace();
    $banc->avecChauffe = true; // la vraie garde de chauffe : c'est elle qui compte les départs
    $id = $banc->campagne(7, 2, 3);
    $i = [];
    foreach (range(1, 7) as $r) {
        $i[$r] = $banc->inscriptionDe($r);
    }
    BancCampagne::sous('app', fn () => $banc->lancer($id));
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['boite_id' => $banc->boite]); // posée par `ChoixBoite` en production
    DB::table('envoi_inscriptions')->where('id', $i[1]->id)->update(['prochaine_echeance' => BancCampagne::jour('10:00', 1)->format('c')]);
    foreach (['10:00', '11:00', '12:00', '13:00', '14:00', '15:00'] as $heure) { // l'étalement décale certains départs de quelques minutes
        Carbon::setTestNow(BancCampagne::jour($heure));
        app(DepotChauffe::class)->noterBattement(BancCampagne::jour($heure));
        BancCampagne::sous('app', fn () => $banc->tic(BancCampagne::jour($heure)));
    }
    expect($banc->messagesEnvoyes(1))->toHaveCount(6);
    Carbon::setTestNow(BancCampagne::jour('16:00'));
    $a = array_map(fn ($x) => $banc->adresseInscrite($x), $i);
    $m = array_map(fn ($r) => $r === 1 ? '' : $banc->messageId($i[$r]->id), array_combine(range(1, 7), range(1, 7)));
    BancCampagne::sous('app', fn () => $banc->releve($banc->reponse($m[2], $a[2]), $banc->stop($m[3], $a[3]), $banc->rebondMou($m[5], $a[5])));
    srRebondServeur($banc->ws, $banc->idInjectionRegistre($i[4]->id));
    DB::table('envoi_inscriptions')->where('id', $i[6]->id)->update(['statut' => 'arretee', 'motif_arret' => 'entreprise_arretee', 'arretee_le' => now()]);

    return [$banc, $id, $i, $a];
}

test('U2 : fonction de recherche absente (code servi avant la migration) : erreur générique, ni texte de la base ni valeur cherchée', function () {
    config(['app.debug' => true]); // même là
    $banc = BancCampagne::espace();
    $id = app(DepotCampagnes::class)->creer($banc->ws, 'Campagne fictive', ['type' => 'etiquette', 'reference' => 'zz', 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    $u = srCompte($banc->ws, 'owner');
    DB::statement('DROP FUNCTION public.contacts_portant_adresse');
    $r = srLire($this, $u, "campagnes/{$id}/destinataires?q=valeurcherchee")->assertStatus(503)->assertJsonPath('error', 'lecture_impossible');
    expect(array_keys($r->json()))->toBe(['error', 'message'])
        ->and($r->getContent())->not->toMatch('/SQLSTATE|SELECT|contacts_portant|valeurcherchee/i')->not->toContain($banc->ws)->not->toContain($id);
});

test('U2 : les 7 personnes de la campagne sont listées avec leur état réel, sous RLS et au contrat', function () {
    [$banc, $id, $i, $a] = srMonter();
    $u = srCompte($banc->ws, 'owner');
    $r = srLire($this, $u, "campagnes/{$id}/destinataires")->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/destinataires', 'get', 200, $r->json()))->toBe([]);
    $l = collect($r->json('data'))->keyBy('id');
    $etats = array_map(fn ($x) => $l[$x->id]['etat'], $i);
    expect($etats)->toBe([1 => 'a_envoyer', 2 => 'a_repondu', 3 => 'desinscrit', 4 => 'rebond_dur', 5 => 'rebond_mou', 6 => 'relances_annulees', 7 => 'envoye'])
        ->and($r->json('meta.total'))->toBe(7)->and($r->json('non_affichees'))->toBe(0)
        ->and($r->json('groupes'))->toBe(['en_file' => 1, 'partis' => 1, 'refuses' => 2, 'ont_repondu' => 1, 'arretes' => 1, 'exclus' => 1])
        ->and($l[$i[7]->id])->toMatchArray(['adresse' => $a[7], 'nom' => 'Nom7', 'organisation' => 'Societe banc 7', 'etape' => 1, 'campagne_id' => $id])
        ->and($l[$i[1]->id])->toMatchArray(['etape' => 0, 'dernier_evenement_le' => null])
        ->and($l[$i[6]->id]['motif'])->toContain('même entreprise');
    foreach (['refuses' => [4, 5], 'en_file' => [1], 'exclus' => [3]] as $g => $rangs) {
        $f = srLire($this, $u, "campagnes/{$id}/destinataires?groupe={$g}")->assertOk();
        expect(collect($f->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect($rangs)->map(fn ($x) => $i[$x]->id)->sort()->values()->all())
            ->and($f->json('meta.total'))->toBe(count($rangs))->and($f->json('groupes.partis'))->toBe(1);
    }
    expect(srLire($this, $u, "campagnes/{$id}/destinataires?etat=envoye")->json('data.0.id'))->toBe($i[7]->id)
        ->and(srLire($this, $u, "campagnes/{$id}/destinataires?q=" . urlencode('SOCIÉTE banc 7'))->json('data.*.id'))->toBe([$i[7]->id]);
});

test('U2 : pages sans doublon ni oubli, une seule lecture par page quel que soit le nombre de personnes', function () {
    [$banc, $id] = srMonter();
    $u = srCompte($banc->ws);
    $vus = [];
    foreach ([1, 2, 3] as $p) {
        $r = srLire($this, $u, "campagnes/{$id}/destinataires?par_page=3&page={$p}")->assertOk();
        expect($r->json('meta'))->toBe(['page' => $p, 'par_page' => 3, 'total' => 7, 'pages' => 3]);
        array_push($vus, ...$r->json('data.*.id'));
    }
    expect($vus)->toHaveCount(7)->and(array_unique($vus))->toHaveCount(7);
    $n = 0;
    DB::listen(function ($q) use (&$n) {
        $n += (int) str_contains($q->sql, 'envoi_inscriptions');
    });
    srLire($this, $u, "campagnes/{$id}/destinataires?par_page=100")->assertOk();
    expect($n)->toBe(1);
});

test('U2 : une personne effacée ou en corbeille n’est pas réaffichée, ni comptée dans un filtre ; l’écran sait combien manquent', function () {
    [$banc, $id, $i, $a] = srMonter();
    DB::table('contacts')->where('id', $i[7]->contact_id)->update(['deleted_at' => now()]);
    DB::table('companies')->where('id', $i[2]->entreprise_id)->update(['deleted_at' => now()]);
    $r = srLire($this, srCompte($banc->ws, 'owner'), "campagnes/{$id}/destinataires")->assertOk();
    expect($r->json('data'))->toHaveCount(5)->and($r->json('non_affichees'))->toBe(2)->and($r->json('groupes.partis'))->toBe(0)
        ->and($r->getContent())->not->toContain($a[7])->not->toContain('Nom7')->not->toContain('Nom2"');
});

test('U2 : sans le droit de voir les coordonnées, l’adresse est masquée et ne se devine pas par la recherche ; un autre espace ne lit rien', function () {
    [$banc, $id, $i, $a] = srMonter();
    $u = srCompte($banc->ws);
    $u->roles()->first()->revokePermissionTo(MasquageCoordonnees::PERMISSION);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $u = User::findOrFail($u->id);
    $r = srLire($this, $u, "campagnes/{$id}/destinataires")->assertOk();
    expect($r->json('data'))->toHaveCount(7)->and($r->getContent())->not->toContain($a[7])
        ->and(collect($r->json('data'))->firstWhere('id', $i[7]->id)['adresse'])->toBe(MasquageCoordonnees::email($a[7]))
        ->and(srLire($this, $u, "campagnes/{$id}/destinataires?q=" . urlencode($a[7]))->json('data'))->toBe([]);
    $autre = BancCampagne::espace();
    BancCampagne::sous('app', fn () => $this->actingAs(srCompte($autre->ws, 'owner'))->getJson(SR . "campagnes/{$id}/destinataires"))->assertNotFound();
});

test('U3 : une personne servie sans retour est trouvée dans les départs, un essai est nommé, une adresse voisine ne l’est pas', function () {
    [$banc, $id, $i, $a] = srMonter();
    $u = srCompte($banc->ws);
    $r = srLire($this, $u, 'envois/chercher?adresse=' . urlencode(strtoupper($a[7])))->assertOk();
    expect(ContratOpenApiEnvoi::ecarts('pilotage.yaml', 'RechercheEnvoi', $r->json()))->toBe([])
        ->and($r->json('data'))->toHaveCount(1)->and($r->json('data.0'))->toMatchArray(['classe' => 'depart', 'boite' => 'contact@' . BancCampagne::DOMAINE, 'campagne' => 'Campagne banc', 'etape' => 1])
        ->and($r->json('echecs'))->toBeNull();
    // Départ ET retour, dans la même liste ; la boîte par son adresse, jamais son identifiant.
    $deux = srLire($this, $u, 'envois/chercher?adresse=' . urlencode($a[2]))->assertOk();
    expect($deux->json('data.*.classe'))->toBe(['reponse_humaine', 'depart'])->and($deux->getContent())->not->toContain($banc->boite);
    expect(srLire($this, $u, 'envois/chercher?adresse=' . urlencode($a[1]))->json())->toBe(['data' => []]) // en attente : rien n'est parti
        ->and(srLire($this, $u, 'envois/chercher?adresse=' . urlencode('x' . $a[7]))->json())->toBe(['data' => []]);

    // Départ commencé, issue inconnue : dit incertain, jamais tu ni affirmé parti.
    $auteur = srCompte($banc->ws, 'owner');
    DB::table('envoi_departs')->insert(['workspace_id' => $banc->ws, 'user_id' => $auteur->id, 'cle_depart' => 'k-incertain', 'empreinte_destinataire' => EmpreinteRegistre::calculer($banc->ws, 'doute@exemple.test'), 'empreinte_message' => str_repeat('b', 64)]);
    expect(srLire($this, $u, 'envois/chercher?adresse=doute@exemple.test')->json('data.*.classe'))->toBe(['depart_incertain']);

    // Essai aux témoins : traces laissées par `EssaiTemoins` (injection réservée, puis message noté parti).
    $temoin = 'temoin@exemple.test';
    $inj = (string) Str::uuid();
    DB::table('envoi_injections_locales')->insert(['workspace_id' => $banc->ws, 'id_injection' => $inj, 'adaptateur' => 'faux', 'cle_idempotence' => 'temoin-2026-11-10-' . substr((string) EmpreinteTemoin::pourDecision($temoin), 0, 32)]);
    expect(srLire($this, $u, 'envois/chercher?adresse=' . $temoin)->json('data'))->toBe([]); // réservé, jamais parti
    DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $banc->ws, 'message_id_empreinte' => hash('sha256', 'essai'), 'id_injection' => $inj, 'empreinte_destinataire' => ListeSuppression::empreinte($temoin)]);
    expect(srLire($this, $u, 'envois/chercher?adresse=' . $temoin)->json('data.*.classe'))->toBe(['essai_temoin']);
    $autre = BancCampagne::espace();
    expect(BancCampagne::sous('app', fn () => $this->actingAs(srCompte($autre->ws))->getJson(SR . 'envois/chercher?adresse=' . urlencode($a[7])))->json())->toBe(['data' => []]);
});

test('U3 : une lecture en échec est dite, l’autre reste rendue ; jamais « rien » par défaut', function () {
    [$banc, , , $a] = srMonter();
    $u = srCompte($banc->ws);
    config(['envoi.cle_empreinte_personnes' => '']);
    $r = srLire($this, $u, 'envois/chercher?adresse=' . urlencode($a[2]))->assertOk();
    expect($r->json('echecs'))->toBe(['departs', 'retours'])->and($r->json('data.*.classe'))->toBe(['reponse_humaine']) // sans cette clé, les refus rendus par la passerelle ne se lisent pas non plus
        ->and(ContratOpenApiEnvoi::ecarts('pilotage.yaml', 'RechercheEnvoi', $r->json()))->toBe([]);
    config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']);
    DB::statement('ALTER TABLE envoi_evenements RENAME COLUMN classe TO classe_absente');
    $r = srLire($this, $u, 'envois/chercher?adresse=' . urlencode($a[7]))->assertOk();
    expect($r->json('echecs'))->toBe(['retours'])->and($r->json('data.*.classe'))->toBe(['depart']);
});

test('m3 : seules les personnes contactées par la campagne comptent comme désinscrites, et le taux suit', function () {
    [$banc, $id, $i] = srMonter();
    // Deux personnes opposées sans avoir été contactées : la garde du départ, et une opposition tracée avant le départ.
    DB::table('envoi_inscriptions')->where('id', $i[1]->id)->update(['statut' => 'arretee', 'motif_arret' => 'garde:opposition']);
    $c = srLire($this, srCompte($banc->ws), "campagnes/{$id}")->assertOk()->json('compteurs');
    expect($c['oppositions'])->toBe(2)->and($c['desinscriptions'])->toBe(1)->and($c['touches'])->toBe(6)
        ->and($c['taux_desinscription'])->toEqual(round(1 / 6, 4))->and((new CompteursCampagne)->pour($banc->ws, $id)['taux_desinscription'])->toEqual(round(1 / 6, 4));
    $l = collect(srLire($this, srCompte($banc->ws), "campagnes/{$id}/destinataires?groupe=exclus")->json('data'))->keyBy('id');
    expect($l)->toHaveCount(2)->and($l[$i[1]->id]['motif'])->toContain('rien ne lui a été envoyé');
});

test('m4 : fiches boîte et domaine, listes et Résultats comptent les vrais départs et les vrais refus', function () {
    [$banc, , $i, $a] = srMonter();
    // Le même rebond rendu aussi par la relève : compté une fois.
    $verp = BancCampagne::verp($banc->idInjectionRegistre($i[4]->id));
    BancCampagne::sous('app', fn () => $banc->releve($banc->rebondDur(null, $a[4], $verp)));
    $u = srCompte($banc->ws, 'owner');
    $r = srLire($this, $u, 'boites/' . $banc->boite)->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/boites/{id}', 'get', 200, $r->json()))->toBe([])
        ->and($r->json('boite.envoyes_aujourdhui'))->toBe(6)->and($r->json('boite.taux_refus'))->toEqual(33.3)
        ->and($r->json('jours'))->toHaveCount(30)
        ->and($r->json('jours.29'))->toBe(['jour' => '2026-11-16', 'envoyes' => 6, 'remis' => 4, 'rebonds_durs' => 1, 'rebonds_mous' => 1, 'plaintes' => 0, 'reponses' => 1])
        ->and(collect($r->json('derniers_refus'))->pluck('adresse')->sort()->values()->all())->toBe(collect([$a[4], $a[5]])->sort()->values()->all());
    $d = DB::table('envoi_domaines')->where('workspace_id', $banc->ws)->value('id');
    $f = srLire($this, $u, 'domaines/' . $d)->assertOk();
    expect($f->json('jours.29'))->toBe($r->json('jours.29'))->and(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/domaines/{id}', 'get', 200, $f->json()))->toBe([]);
    expect(srLire($this, $u, 'boites')->json('data.0.envoyes_aujourdhui'))->toBe(6)->and(srLire($this, $u, 'boites/adresses')->json('data.0.envoyes_aujourdhui'))->toBe(6);
    $parBoite = collect(srLire($this, $u, 'resultats?par=boite')->json('data'))->keyBy('cle');
    expect($parBoite[$banc->boite]['libelle'])->toBe('contact@' . BancCampagne::DOMAINE)->and($parBoite[$banc->boite]['envoyes'])->toBe(6)
        ->and(collect(srLire($this, $u, 'resultats?par=domaine')->json('data'))->firstWhere('cle', BancCampagne::DOMAINE)['envoyes'])->toBe(6);
    // Personne en corbeille : le refus reste compté, elle n'est plus nommée.
    DB::table('contacts')->where('id', $i[4]->contact_id)->update(['deleted_at' => now()]);
    $r = srLire($this, $u, 'boites/' . $banc->boite);
    expect($r->json('jours.29.rebonds_durs'))->toBe(1)->and($r->getContent())->not->toContain($a[4]);
});

test('m5 : la politique DMARC affichée est celle qui a été lue ; sinon inconnue', function (?string $lue, string $unique, ?string $attendu) {
    $banc = BancCampagne::espace();
    if ($lue !== null) {
        DB::table('envoi_domaines_parametres_dns')->insert(['workspace_id' => $banc->ws, 'domaine' => BancCampagne::DOMAINE, 'role' => 'dmarc', 'valeur_lue' => $lue, 'points' => json_encode(['dmarc_unique' => $unique]), 'controle_le' => now()]);
    }
    $u = srCompte($banc->ws);
    expect(srLire($this, $u, 'domaines')->assertOk()->json('data.0.dmarc'))->toBe($attendu);
})->with([
    'jamais lu' => [null, 'ok', null], 'none' => ['v=DMARC1; p=none; rua=mailto:x@exemple.test', 'ok', 'none'], 'reject' => ['v=DMARC1;P=Reject', 'ok', 'reject'],
    'quarantine' => ['v=DMARC1; p = quarantine ; pct=100', 'ok', 'quarantine'], 'illisible' => ['v=DMARC1; rua=mailto:x@exemple.test', 'ok', null],
    'deux enregistrements' => ['v=DMARC1; p=reject', 'ko', null], 'sous-domaine à politique propre' => ['v=DMARC1; p=reject; sp=none', 'ok', null],
]);

test('m5 : « Tester la connexion » lit vraiment les contacts et rend un résultat clair, même en échec', function () {
    $banc = BancCampagne::espace();
    $banc->campagne(3, 1);
    DB::table('contacts')->where('workspace_id', $banc->ws)->limit(1)->update(['deleted_at' => now()]);
    $u = srCompte($banc->ws, 'owner');
    $tester = fn (): TestResponse => BancCampagne::sous('app', fn () => $this->actingAs($u)->postJson(SR . 'reglages/connexion-crm/tester'));
    $r = $tester()->assertOk();
    expect($r->json('etat'))->toBe('vert')->and($r->json('contacts_vus'))->toBe(DB::table('contacts')->where('workspace_id', $banc->ws)->whereNull('deleted_at')->count())
        ->and(ContratOpenApiEnvoi::ecarts('conformite.yaml', 'ConnexionCrm', $r->json()))->toBe([]);
    DB::statement('ALTER TABLE contacts RENAME COLUMN deleted_at TO retire_le');
    expect($tester()->assertOk()->json('etat'))->toBe('rouge');
});

/** Une personne de la population « personnes », opposée depuis le site (une date, aucun motif), inscrite à la campagne. */
function srPersonneOpposee(BancCampagne $banc, string $inscriptionModele, string $a): int
{
    DB::table('envoi_reglages')->insert(['workspace_id' => $banc->ws, 'cle' => 'envoi.population_personnes', 'valeur' => 'true', 'auteur' => 'test']);
    $p = (int) DB::table('personnes')->insertGetId(['workspace_id' => $banc->ws, 'person_key' => 'cle-sr', 'email' => $a, 'email_hash' => ListeSuppression::empreinte($a), 'first_name' => 'Zoe', 'last_name' => 'Effacable',
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => now()->subDay()]);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $banc->ws, 'sequence_id' => DB::table('envoi_inscriptions')->where('id', $inscriptionModele)->value('sequence_id'), 'population' => 'personnes', 'personne_id' => $p,
        'empreinte_adresse' => ListeSuppression::empreinte($a), 'statut' => 'arretee', 'motif_arret' => 'garde:opposition', 'prochaine_echeance' => now(), 'version_figee' => '{}']);

    return $p;
}

test('U2 : une personne opposée PUIS effacée n’est plus nommée, quelle que soit la trace laissée ; opposée seulement, elle reste listée', function (string $trace) {
    [$banc, $id, $i] = srMonter();
    $a = 'opposee.effacee@exemple.test';
    $p = srPersonneOpposee($banc, $i[1]->id, $a);
    $demande = ['workspace_id' => $banc->ws, 'subject_email' => $a];
    $refus = ['email_hash' => ListeSuppression::empreinte($a), 'scope' => 'business', 'source' => 'gdpr_erasure', 'created_at' => now()];
    // Ce qui n'est PAS un effacement : demande rejetée, demande d'opposition, opposition (art. 21) de même source.
    DB::table('rgpd_requests')->insert([$demande + ['type' => 'erasure', 'status' => 'rejected'], $demande + ['type' => 'opposition', 'status' => 'done']]);
    DB::table('opt_out')->insert($refus + ['reason' => 'gdpr_art21']);
    $u = srCompte($banc->ws, 'owner');
    $lire = fn () => srLire($this, $u, "campagnes/{$id}/destinataires")->assertOk();
    expect($lire()->getContent())->toContain('Effacable')->and($lire()->json('non_affichees'))->toBe(0);
    match ($trace) {
        // Comme la console : la demande de l'espace, puis le vrai service. L'adresse étant déjà opposée, il ne laisse aucune nouvelle ligne de refus.
        'vrai effacement' => [DB::table('rgpd_requests')->insert($demande + ['type' => 'erasure', 'status' => 'processing']), app(GdprErasureService::class)->erase($a)],
        // Demandé dans un AUTRE espace, adresse déjà refusée dans les deux univers : ici ni demande, ni nouveau refus, ni fiche liée, ni abonnement. Seul
        // le motif posé par `MiseAEcart::personnes` le dit.
        'vrai effacement, autre espace' => [DB::table('opt_out')->insert(['scope' => 'vivier', 'reason' => 'gdpr_art21'] + $refus), BancCampagne::sous('app', fn () => app(GdprErasureService::class)->erase($a))],
        'motif de la personne' => DB::table('personnes')->where('id', $p)->update(['opposition_motif' => 'demande_effacement']),
        'motif opposée puis effacée' => DB::table('personnes')->where('id', $p)->update(['opposition_motif' => 'opposition_puis_effacement']),
        'demande traitée' => DB::table('rgpd_requests')->insert($demande + ['type' => 'erasure', 'status' => 'done']),
        'liste des refus' => DB::table('opt_out')->insert($refus + ['reason' => 'gdpr_art17']),
        'fiche liée' => DB::table('contacts')->where('id', $i[1]->contact_id)->update(['email' => $a, 'deleted_at' => now(), 'metadata' => json_encode(['motif' => 'demande_effacement'])]),
        'abonnement' => DB::table('abonnements')->insert(['workspace_id' => $banc->ws, 'personne_id' => $p, 'canal' => 'lettre', 'statut' => 'desabonne', 'motif_desabonnement' => 'demande_effacement', 'dernier_evenement_at' => now()]),
    };
    $r = $lire();
    expect($r->getContent())->not->toContain('Effacable')->not->toContain($a)->and($r->json('non_affichees'))->toBe($trace === 'fiche liée' ? 2 : 1);
})->with(['vrai effacement', 'vrai effacement, autre espace', 'motif de la personne', 'motif opposée puis effacée', 'demande traitée', 'liste des refus', 'fiche liée', 'abonnement']);

test('U2 : adresse de la fiche changée depuis : jamais présentée comme l’adresse servie', function () {
    [$banc, $id, $i] = srMonter();
    DB::table('contacts')->where('id', $i[7]->contact_id)->update(['email' => 'nouvelle@exemple.test']);
    $r = srLire($this, srCompte($banc->ws, 'owner'), "campagnes/{$id}/destinataires");
    expect(collect($r->json('data'))->firstWhere('id', $i[7]->id)['adresse'])->toBe('')->and($r->getContent())->not->toContain('nouvelle@');
});

test('U3 : un départ abandonné n’est pas un message parti ; un rebond rendu par la passerelle est montré, une seule fois', function () {
    [$banc, , $i, $a] = srMonter();
    $u = srCompte($banc->ws, 'owner');
    DB::table('envoi_departs')->insert(['workspace_id' => $banc->ws, 'user_id' => $u->id, 'cle_depart' => 'k-ab', 'issue' => 'abandonne', 'motif_abandon' => 'refus', 'empreinte_destinataire' => EmpreinteRegistre::calculer($banc->ws, 'ab@exemple.test'), 'empreinte_message' => str_repeat('c', 64)]);
    expect(srLire($this, $u, 'envois/chercher?adresse=ab@exemple.test')->json())->toBe(['data' => []]);
    $inj = $banc->idInjectionRegistre($i[4]->id);
    DB::table('envoi_evenements_serveur')->insert(['workspace_id' => $banc->ws, 'source' => 'kumo-2', 'epoque' => str_repeat('b', 16), 'sequence' => 1, 'event_id' => 'r1', 'type' => 'rebond_dur', 'id_injection' => $inj,
        'empreinte_destinataire' => EmpreinteRegistre::calculer($banc->ws, $a[4]), 'recu_le' => now()]);
    $classes = fn () => collect(srLire($this, $u, 'envois/chercher?adresse=' . urlencode($a[4]))->json('data.*.classe'))->sort()->values()->all();
    expect($classes())->toBe(['depart', 'rebond_dur']);
    $verp = BancCampagne::verp($inj);
    BancCampagne::sous('app', fn () => $banc->releve($banc->rebondDur(null, $a[4], $verp)));
    expect($classes())->toBe(['depart', 'rebond_dur']);
});

test('U3 : un rebond temporaire rendu par la passerelle est montré dans la recherche', function () {
    [$banc, , $i, $a] = srMonter();
    DB::table('envoi_evenements_serveur')->insert(['workspace_id' => $banc->ws, 'source' => 'kumo-2', 'epoque' => str_repeat('c', 16), 'sequence' => 1, 'event_id' => 'm1', 'type' => 'rebond_mou', 'id_injection' => $banc->idInjectionRegistre($i[7]->id),
        'empreinte_destinataire' => EmpreinteRegistre::calculer($banc->ws, $a[7]), 'recu_le' => now()]);
    expect(collect(srLire($this, srCompte($banc->ws), 'envois/chercher?adresse=' . urlencode($a[7]))->assertOk()->json('data.*.classe'))->sort()->values()->all())->toBe(['depart', 'rebond_mou']);
});

test('U2 : un refus définitif du serveur d’envoi porte son propre texte, jamais celui d’un contrôle avant le départ', function () {
    [$banc, $id, $i] = srMonter();
    DB::table('envoi_inscriptions')->where('id', $i[6]->id)->update(['motif_arret' => 'garde:refus_definitif_du_serveur']);
    $l = collect(srLire($this, srCompte($banc->ws), "campagnes/{$id}/destinataires")->assertOk()->json('data'))->keyBy('id');
    expect($l[$i[6]->id])->toMatchArray(['etat' => 'relances_annulees', 'motif' => 'Refusé définitivement par le serveur d’envoi']);
});

test('une entreprise devenue hors des types admis est dite en clair', function () {
    [$banc, $id, $i] = srMonter();
    DB::table('envoi_inscriptions')->where('id', $i[6]->id)->update(['motif_arret' => 'garde:' . EnvoiAutorise::SEGMENT_INCONNU]);
    $l = collect(srLire($this, srCompte($banc->ws), "campagnes/{$id}/destinataires")->assertOk()->json('data'))->keyBy('id');
    expect($l[$i[6]->id])->toMatchArray(['etat' => 'relances_annulees', 'motif' => 'Type d’entreprise non ouvert aux campagnes']);
});

test('U3 : sans la clé des témoins, seuls les essais manquent : les vrais départs restent montrés, et l’échec est dit', function () {
    [$banc, , , $a] = srMonter();
    config(['envoi.cle_empreinte' => '']);
    $r = srLire($this, srCompte($banc->ws), 'envois/chercher?adresse=' . urlencode($a[7]))->assertOk();
    expect($r->json('data.*.classe'))->toBe(['depart'])->and($r->json('echecs'))->toBe(['departs']);
});

test('m4 : chauffe et SMTP direct décrivent les mêmes messages (le plus grand, jamais la somme) ; un refus tombe au jour de Paris', function () {
    [$banc, , $i] = srMonter();
    foreach (range(1, 4) as $n) {
        DB::table('envoi_injections_smtp')->insert(['workspace_id' => $banc->ws, 'boite_id' => $banc->boite, 'cle_idempotence' => "smtp-{$n}", 'etat' => 'accepte', 'cree_le' => now()]);
    }
    Carbon::setTestNow(BancCampagne::jour('00:30', 1)); // encore le 16 en UTC, déjà le 17 à Paris
    srRebondServeur($banc->ws, $banc->idInjectionRegistre($i[7]->id));
    $j = collect(srLire($this, srCompte($banc->ws, 'owner'), 'boites/' . $banc->boite)->json('jours'))->keyBy('jour');
    expect($j['2026-11-16']['envoyes'])->toBe(6)->and($j['2026-11-16']['rebonds_durs'])->toBe(1)->and($j['2026-11-17']['rebonds_durs'])->toBe(1);
});

test('volume : 4 000 destinataires dans un CRM de 15 000 fiches, page et fiches boîte lues vite sous le rôle applicatif', function () {
    [$banc, $id, $i] = srMonter();
    $seq = DB::table('envoi_inscriptions')->where('id', $i[1]->id)->value('sequence_id');
    DB::statement('ALTER TABLE contacts DISABLE TRIGGER USER');
    DB::statement("INSERT INTO companies (id, workspace_id, siren, denomination, discovery_source) SELECT 9000000 + g, ?::uuid, lpad((900000000 + g)::text, 9, '0'), 'Volume ' || g, 'insee' FROM generate_series(1, 15000) g", [$banc->ws]);
    DB::statement('ANALYZE companies'); // sans quoi la clé étrangère des contacts balaie la table à chaque ligne
    DB::statement("INSERT INTO contacts (id, workspace_id, company_id, first_name, last_name, email) SELECT 9000000 + g, ?::uuid, 9000000 + g, 'P', 'Volume' || g, 'v' || g || '@volume.example.test' FROM generate_series(1, 15000) g", [$banc->ws]);
    DB::statement("INSERT INTO envoi_inscriptions (workspace_id, sequence_id, contact_id, entreprise_id, empreinte_adresse, prochaine_echeance, version_figee, boite_id)
        SELECT ?::uuid, ?::uuid, 9000000 + g, 9000000 + g, empreinte_adresse_sql('v' || g || '@volume.example.test'), now(), '{}', ?::uuid FROM generate_series(1, 4000) g", [$banc->ws, $seq, $banc->boite]);
    DB::statement("INSERT INTO envoi_messages (workspace_id, inscription_id, etape, statut, message_id, id_injection)
        SELECT workspace_id, id, 1, 'envoye', 'vol-' || contact_id || '@example.test', gen_random_uuid()::text FROM envoi_inscriptions WHERE workspace_id = ? AND contact_id > 9000000", [$banc->ws]);
    DB::statement("INSERT INTO envoi_evenements_serveur (workspace_id, source, epoque, sequence, event_id, type, id_injection, recu_le)
        SELECT workspace_id, 'vol', repeat('b', 16), row_number() OVER (), 'v' || row_number() OVER (), CASE WHEN row_number() OVER () % 50 = 0 THEN 'rebond_dur' ELSE 'livre' END, id_injection, now() FROM envoi_messages WHERE workspace_id = ? AND message_id LIKE 'vol-%'", [$banc->ws]);
    foreach (['companies', 'contacts', 'envoi_inscriptions', 'envoi_messages', 'envoi_evenements_serveur'] as $t) {
        DB::statement("ANALYZE {$t}");
    }
    $u = srCompte($banc->ws, 'owner');
    foreach (["campagnes/{$id}/destinataires?par_page=25&page=100" => 1000, 'boites/' . $banc->boite => 1000] as $uri => $max) {
        $t = microtime(true);
        $r = srLire($this, $u, $uri)->assertOk();
        $ms = (microtime(true) - $t) * 1000;
        expect($ms)->toBeLessThan($max, $uri);
    }
    expect(srLire($this, $u, "campagnes/{$id}/destinataires")->json('groupes.refuses'))->toBe(82);
});
