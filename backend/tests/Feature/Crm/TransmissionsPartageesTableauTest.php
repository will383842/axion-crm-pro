<?php

/**
 * MC-08 — TABLEAU À PLUSIEURS PERSONNES : une adresse, un standard ou une clé de fiche partagés ne relient jamais deux personnes.
 * Voie × ce que chacun a de fiche × ligne vidée ou non × chemin (direct, rattrapage). Données fictives (`example.test`), aucun envoi réel.
 *
 * Jeanne et Paul : la même adresse de cabinet, chacun son adresse et son numéro. Au même standard que Paul : un collègue sans adresse connue.
 * Ailleurs : un homonyme de Paul.
 */

use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Envoi\Conformite\ImportOppositions;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MC8P_CABINET = 'cabinet@example.test';
const MC8P_PAUL = 'paul@example.test';
const MC8P_JEANNE = 'jeanne@example.test';
const MC8P_TEL_PAUL = '+33199000010';
const MC8P_TEL_JEANNE = '+33199000020';

beforeEach(function () {
    $this->travelTo(now('Europe/Paris')->setTime(12, 0));
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $this->autre = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'autre', 'name' => 'Autre', 'settings' => []])->id;
    $utilisateur = User::create(['id' => (string) Str::uuid(), 'email' => 'console@example.test', 'name' => 'Console', 'password_hash' => 'x', 'current_workspace_id' => $this->espace, 'first_login_completed_at' => now()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace);
    $utilisateur->assignRole('owner');
    $this->actingAs($utilisateur);
    config(['crm.outbound.transmissions_enabled' => true, 'crm.ingest.business_workspace' => 'axion-ia', 'envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789',
        'crm.ingest.hmac_secret' => str_repeat('fixture-', 6), 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.person_key.secret' => str_repeat('p', 32)]);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->refs = new ArrayObject; // transmission → son nom dans le test
});

function mc8pDans(Closure $f, ?string $ws = null): mixed
{
    return WorkspaceContext::run($ws ?? test()->espace, $f);
}

/** Une transmission dans la file, connue du test sous `$cle`. */
function mc8pFile(string $cle, string $nom, ?string $email, ?string $tel, ?string $ws = null, array $plus = [], ?string $carnet = null): string
{
    [$prenom, $famille] = explode(' ', $nom, 2);
    $ref = 'site:transmission:' . Str::uuid();
    mc8pDans(fn () => DB::table('reseau_enrichissements')->insert($plus + ['workspace_id' => $ws ?? test()->espace, 'event_id' => (string) Str::uuid(), 'subject_ref' => $ref, 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
        'type' => 'entreprise_interlocuteur', 'candidats' => '[]', 'action_proposee' => 'creer', 'statut' => 'a_valider', 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now(),
        'charge' => json_encode(['sequence' => 1, 'carnet_ref' => $carnet ?? 'site:carnet-interlocuteur:' . Str::uuid(), 'entreprise' => ['siren' => '123456782', 'denomination' => 'Exemple SAS', 'est_media' => false],
            'personne' => ['prenom' => $prenom, 'nom' => $famille, 'email' => $email, 'telephone' => $tel]])]), $ws);
    test()->refs[$ref] = $cle;

    return $ref;
}

function mc8pEntreprise(?string $tel = null): int
{
    return mc8pDans(fn (): int => (int) DB::table('companies')->insertGetId(['workspace_id' => test()->espace, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Exemple ' . Str::random(6), 'phone' => $tel, 'discovery_source' => 'test',
        'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
}

function mc8pContact(string $nom, ?string $email, ?string $tel, array $plus = []): int
{
    [$prenom, $famille] = explode(' ', $nom, 2);

    return mc8pDans(fn (): int => (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => test()->espace, 'company_id' => mc8pEntreprise(), 'first_name' => $prenom, 'last_name' => $famille, 'email' => $email, 'phone' => $tel,
        'person_key' => CleDePersonne::pour($email), 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
}

function mc8pJournaliste(string $nom, ?string $email, ?string $tel = null): int
{
    [$prenom, $famille] = explode(' ', $nom, 2);

    return (int) DB::table('journalists')->insertGetId(['workspace_id' => test()->espace, 'first_name' => $prenom, 'last_name' => $famille, 'email' => $email, 'phone' => $tel, 'source' => 'ours', 'opt_out' => false, 'created_at' => now(), 'updated_at' => now()]);
}

function mc8pProspect(string $nom, ?string $email, ?string $tel): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => test()->espace, 'domaine' => substr($id, 0, 8) . '.example.test']);
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => test()->espace, 'site_id' => $id, 'url' => "https://annuaire.example/{$id}", 'moteur' => 'http', 'nom' => $nom, 'telephone' => $tel,
        'email_empreinte' => $email === null ? null : ListeSuppression::empreinte($email)]);

    return $id;
}

function mc8pGeste(string $voie, string $valeur): void
{
    $ws = test()->espace;
    $rgpd = static function (string $type) use ($ws, $valeur): void {
        $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => $type, 'status' => 'pending', 'subject_email' => $valeur, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        test()->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk();
    };
    match ($voie) {
        'art21' => $rgpd('opposition'),
        'art17' => $rgpd('erasure'),
        'registre' => mc8pDans(fn () => (new RegistreOppositionManuel)->inscrire($ws, 'adresse', $valeur, 'demande fictive', 'test')),
        'import' => mc8pDans(function () use ($ws, $valeur): void {
            $import = new ImportOppositions;
            $csv = "inconnue@example.test\n{$valeur}\n";
            $import->confirmer($ws, 'u1', $csv, $import->simuler($ws, 'u1', $csv)['jeton']);
        }),
        'stop' => app(EnregistrerOpposition::class)->executer($ws, InscriptionsEnvoi::creer($ws, $valeur), EnregistrerOpposition::CANAL_PAGE),
        'presse' => test()->postJson("/api/v1/journalists/{$valeur}/opt-out")->assertOk(),
        'presse_effacement' => test()->deleteJson("/api/v1/journalists/{$valeur}")->assertNoContent(),
        'refus_appel' => app(CanauxContact::class)->ecarter($ws, (string) CleDePersonne::pour($valeur), 'telephone', (string) Str::uuid()),
        'prospect' => mc8pDans(fn () => DB::transaction(fn () => EcritureProspect::opposer($ws, $valeur, 'appel'))),
        'numero' => mc8pDans(fn () => (new OppositionParCanal)->inscrireTelephone($ws, $valeur, 'demande fictive', (string) Str::uuid())),
    };
}

/** Le geste, par ce chemin ; puis un rattrapage, qui n'ajoute rien après un geste direct. */
function mc8pJouer(string $voie, string $valeur, bool $panne): void
{
    config(['crm.outbound.transmissions_enabled' => ! $panne]);
    mc8pGeste($voie, $valeur);
    config(['crm.outbound.transmissions_enabled' => true]);
    if (! $panne) {
        $direct = mc8pRecus();
    }
    test()->travel(1)->minutes();
    test()->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
    if (! $panne) {
        expect(mc8pRecus())->toBe($direct, 'le rattrapage qui suit un geste direct n’ajoute rien');
    }
}

/** @return array<string, string> transmission → ce que le site a reçu, dans l'ordre ; rien reçu : absente */
function mc8pRecus(): array
{
    $r = [];
    foreach (TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->orderBy('id')->get(['event_type', DB::raw("payload ->> 'subject_ref' AS ref")]) as $e) {
        $cle = test()->refs[$e->ref];
        $r[$cle] = isset($r[$cle]) ? $r[$cle] . '+' . $e->event_type : $e->event_type;
    }
    ksort($r);

    return $r;
}

/** @param  list<string>  $cles */
function mc8pAttendu(string $type, array $cles): array
{
    $r = array_fill_keys($cles, $type);
    ksort($r);

    return $r;
}

/** Jeanne et Paul à la même adresse de cabinet, un collègue, un homonyme. */
function mc8pCabinet(bool $fiches, string $telJeanne = MC8P_TEL_JEANNE): void
{
    if ($fiches) {
        foreach (['Jeanne Dupuis' => [MC8P_JEANNE, $telJeanne], 'Paul Voisin' => [MC8P_PAUL, MC8P_TEL_PAUL]] as $nom => [$email, $tel]) {
            mc8pContact($nom, MC8P_CABINET, $tel);
            mc8pContact($nom, $email, $tel);
        }
    }
    mc8pFile('jeanne cabinet', 'Jeanne Dupuis', MC8P_CABINET, $telJeanne);
    mc8pFile('paul cabinet', 'Paul Voisin', MC8P_CABINET, MC8P_TEL_PAUL);
    mc8pFile('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, $telJeanne);
    mc8pFile('collegue', 'Marc Collet', null, MC8P_TEL_PAUL);
    mc8pFile('homonyme', 'Paul Voisin', 'homonyme@example.test', '+33199000099');
}

const MC8P_ELLES = ['jeanne', 'jeanne cabinet'];
const MC8P_LUI = ['paul', 'paul cabinet'];
/** Voie → [ce qu'elle reçoit, type direct, type au rattrapage]. */
const MC8P_VOIES = [
    'art21' => ['consent_optout', 'consent_optout'], 'art17' => ['erasure', 'erasure'], 'registre' => ['consent_optout', 'consent_optout'], 'import' => ['consent_optout', 'consent_optout'],
    'stop' => ['consent_optout', 'consent_optout'], 'presse' => ['consent_optout', 'consent_optout'], 'presse_effacement' => ['erasure', 'consent_optout'],
    'refus_appel' => ['consent_optout', 'consent_optout'], 'prospect' => ['consent_optout', 'consent_optout'],
];

dataset('mc8p_voies', function () {
    foreach (MC8P_VOIES as $voie => $types) {
        foreach ([true, false] as $fiches) {
            foreach ([false, true] as $panne) {
                if ($voie !== 'refus_appel' || $fiches) {
                    yield "{$voie} · fiches " . ($fiches ? 'présentes' : 'absentes') . ' · ' . ($panne ? 'rattrapage' : 'direct') => [$voie, $types[(int) $panne], $fiches, $panne];
                }
            }
        }
    }
});

test('Paul s’oppose par sa propre adresse : ses deux transmissions, jamais celles de Jeanne, du collègue ni de l’homonyme', function (string $voie, string $type, bool $fiches, bool $panne) {
    mc8pCabinet($fiches);
    $valeur = match (true) {
        str_starts_with($voie, 'presse') => (string) mc8pJournaliste('Paul Voisin', MC8P_PAUL, '01 99 00 00 10'),
        $voie === 'prospect' => mc8pProspect('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL),
        default => MC8P_PAUL,
    };
    mc8pJouer($voie, $valeur, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu($type, MC8P_LUI));
})->with('mc8p_voies');

test('l’adresse ET le standard partagés : Paul seul encore', function (string $voie, string $type, bool $fiches, bool $panne) {
    mc8pCabinet($fiches, MC8P_TEL_PAUL);
    $valeur = match (true) {
        str_starts_with($voie, 'presse') => (string) mc8pJournaliste('Paul Voisin', MC8P_PAUL, '01 99 00 00 10'),
        $voie === 'prospect' => mc8pProspect('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL),
        default => MC8P_PAUL,
    };
    mc8pJouer($voie, $valeur, $panne);
    // Limite écrite au contrat : la clé et le numéro partagés, le CRM a marqué les fiches des deux, rien ne dit plus qui a refusé. Compté, jamais deviné.
    if ($voie === 'refus_appel' && $panne) {
        expect(mc8pRecus())->toBe([]);
        $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01'])->expectsOutputToContain('0 à rattraper, 0 rattrapées, 4 exclues')->assertExitCode(0)->run();

        return;
    }
    expect(mc8pRecus())->toBe(mc8pAttendu($type, MC8P_LUI));
})->with('mc8p_voies');

test('le geste est fait à l’adresse du cabinet, sans nom : au plus les lignes de cette adresse, et jamais un effacement', function (string $voie, bool $fiches, bool $panne) {
    mc8pCabinet($fiches);
    $journal = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $m) use (&$journal): void {
        $journal[] = $m->message;
    });
    mc8pJouer($voie, MC8P_CABINET, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu('consent_optout', ['jeanne cabinet', 'paul cabinet']))
        ->and(in_array('crm.outbound.transmission_effacement_a_traiter', $journal, true))->toBe($voie === 'art17');
})->with(['art. 21' => 'art21', 'art. 17' => 'art17', 'registre' => 'registre', 'import' => 'import', 'STOP' => 'stop'])->with(['fiches présentes' => true, 'fiches absentes' => false])->with(['direct' => false, 'rattrapage' => true]);

test('le geste est fait à l’adresse du cabinet, avec un nom : la seule personne nommée', function (string $voie, bool $panne) {
    mc8pCabinet(false);
    mc8pJouer($voie, $voie === 'prospect' ? mc8pProspect('Paul Voisin', MC8P_CABINET, null) : (string) mc8pJournaliste('Paul Voisin', MC8P_CABINET), $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu($voie === 'presse_effacement' && ! $panne ? 'erasure' : 'consent_optout', MC8P_LUI));
})->with(['presse', 'presse_effacement', 'prospect'])->with(['direct' => false, 'rattrapage' => true]);

test('une fiche à l’adresse du cabinet et une transmission sous un autre nom : on ne sait pas qui écrit', function (bool $panne) {
    mc8pContact('Paul Voisin', MC8P_CABINET, MC8P_TEL_PAUL);
    mc8pFile('jeanne cabinet', 'Jeanne Dupuis', MC8P_CABINET, MC8P_TEL_JEANNE);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pJouer('art17', MC8P_CABINET, $panne);
    expect(mc8pRecus())->toBe(['jeanne cabinet' => 'consent_optout']);
})->with(['direct' => false, 'rattrapage' => true]);

test('refus d’appel sur la clé du cabinet, que deux fiches portent : la marque les ferme toutes les deux, le site l’apprend pour toutes les deux', function (bool $panne) {
    mc8pCabinet(true);
    mc8pJouer('refus_appel', MC8P_CABINET, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu('consent_optout', [...MC8P_ELLES, ...MC8P_LUI]));
})->with(['direct' => false, 'rattrapage' => true]);

// ── Lignes vidées ───────────────────────────────────────────────────────────

/** Ferme le carnet de chacune : la ligne est vidée. */
function mc8pVider(string ...$cles): void
{
    foreach ($cles as $cle) {
        $ref = array_search($cle, test()->refs->getArrayCopy(), true);
        $carnet = (string) DB::table('reseau_enrichissements')->where('subject_ref', $ref)->selectRaw("charge ->> 'carnet_ref' AS c")->value('c');
        mc8pDans(fn () => app(ReseauEnrichissementIngest::class)->ecarterCarnet(test()->espace, $carnet));
        // Mise de côté par l'opposition (28/12), une ligne garde son contenu : le cas « vidée » est posé ici, des lignes vides restent en base.
        mc8pDans(fn () => DB::table('reseau_enrichissements')->where('subject_ref', $ref)->where('statut', 'opposee')->update(['charge' => '{}', 'candidats' => '[]']));
        expect(DB::table('reseau_enrichissements')->where('subject_ref', $ref)->value('charge'))->toBe('{}');
    }
}

test('Jeanne puis Paul s’opposent, toutes les lignes sont vidées ; Paul demande son effacement : lui seul', function (bool $fiches, bool $panne) {
    mc8pCabinet($fiches);
    mc8pGeste('art21', MC8P_JEANNE);
    mc8pGeste('art21', MC8P_PAUL);
    mc8pVider(...MC8P_ELLES, ...MC8P_LUI);
    $this->travel(1)->minutes();
    mc8pJouer('art17', MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(['jeanne' => 'consent_optout', 'jeanne cabinet' => 'consent_optout', 'paul' => 'consent_optout+erasure', 'paul cabinet' => 'consent_optout+erasure']);
})->with(['fiches présentes' => true, 'fiches absentes' => false])->with(['direct' => false, 'rattrapage' => true]);

test('la ligne de Jeanne est vidée ; un effacement à l’adresse du cabinet ne part ni pour elle ni pour Paul', function (bool $panne) {
    mc8pCabinet(false);
    mc8pGeste('art21', MC8P_JEANNE);
    mc8pVider(...MC8P_ELLES);
    mc8pJouer('art17', MC8P_CABINET, $panne);
    expect(mc8pRecus())->toBe(['jeanne' => 'consent_optout', 'jeanne cabinet' => 'consent_optout', 'paul cabinet' => 'consent_optout']);
})->with(['direct' => false, 'rattrapage' => true]);

test('une seule personne à cette adresse, sa ligne vidée : son effacement part, avec ou sans clé d’empreinte des numéros', function (bool $panne, ?string $cle) {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => $cle]);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pFile('jeanne bis', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pGeste('art21', MC8P_JEANNE);
    mc8pVider('jeanne', 'jeanne bis');
    mc8pJouer('art17', MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe(['jeanne' => 'consent_optout+erasure', 'jeanne bis' => 'consent_optout+erasure']);
})->with(['direct' => false, 'rattrapage' => true])->with(['avec clé' => str_repeat('k', 32), 'sans clé' => null]);

// ── Noms voisins, ligne sans nom, transmission mal rattachée ────────────────

test('une initiale à la même adresse : la même personne, sauf si deux personnes y répondent', function (bool $deux, bool $panne) {
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pFile('jeanne cabinet', 'Jeanne Dupuis', MC8P_CABINET, MC8P_TEL_JEANNE);
    mc8pFile('initiale', 'J. Dupuis', MC8P_CABINET, null);
    if ($deux) {
        mc8pFile('julien', 'Julien Dupuis', MC8P_CABINET, null);
    }
    mc8pJouer('art17', MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu('erasure', $deux ? MC8P_ELLES : [...MC8P_ELLES, 'initiale']));
})->with(['une seule' => false, 'deux' => true])->with(['direct' => false, 'rattrapage' => true]);

test('une ligne sans nom à l’adresse partagée, reliée à la fiche de Jeanne, ne la relie pas à Paul', function (bool $panne) {
    mc8pCabinet(false);
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_CABINET, MC8P_TEL_JEANNE);
    DB::table('personnes')->insert(['workspace_id' => $this->espace, 'person_key' => CleDePersonne::pour(MC8P_CABINET), 'email' => MC8P_CABINET, 'email_hash' => ListeSuppression::empreinte(MC8P_CABINET), 'contact_id' => $fiche,
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']);
    mc8pJouer('art17', MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu('erasure', MC8P_LUI));
})->with(['direct' => false, 'rattrapage' => true]);

test('une transmission rattachée à la fiche d’une autre puis ANNULÉE ne suit pas cette fiche ; validée, oui', function (string $statut, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    $ref = mc8pFile('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, plus: ['statut' => $statut, 'cible_contact_id' => $fiche, 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()]);
    mc8pDans(fn () => DB::table('contacts_provenances_tiers')->insert(['workspace_id' => $this->espace, 'contact_id' => $fiche, 'origine' => 'apporteur', 'reference_externe' => $ref, 'created_at' => now(), 'updated_at' => now()]));
    mc8pJouer('art17', MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe($statut === 'annulee' ? [] : ['paul' => 'erasure']);
})->with(['annulee', 'validee'])->with(['direct' => false, 'rattrapage' => true]);

// ── Un identifiant de fiche ne dispense jamais de comparer les noms ─────────

/** Une ligne de la lettre ou de la presse à ce nom (nul : sans nom), reliée à cette fiche. */
function mc8pReliee(string $table, ?string $nom, string $email, int $fiche, ?string $tel = null): int
{
    if ($table === 'journalists') {
        $id = mc8pJournaliste((string) $nom, $email, $tel);
        DB::table('journalists')->where('id', $id)->update(['contact_id' => $fiche]);

        return $id;
    }
    [$prenom, $famille] = $nom === null ? [null, null] : explode(' ', $nom, 2);

    return (int) DB::table('personnes')->insertGetId(['workspace_id' => test()->espace, 'person_key' => CleDePersonne::pour($email), 'email' => $email, 'email_hash' => ListeSuppression::empreinte($email), 'phone' => $tel, 'first_name' => $prenom, 'last_name' => $famille,
        'contact_id' => $fiche, 'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']);
}

/** Une transmission décidée sur cette fiche : la file garde la cible, la fiche garde la provenance. */
function mc8pDecidee(string $cle, string $nom, string $email, ?string $tel, int $fiche, string $statut, bool $videe = false): string
{
    $ref = mc8pFile($cle, $nom, $email, $tel, plus: ['statut' => $statut, 'cible_contact_id' => $fiche, 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()]);
    mc8pDans(fn () => DB::table('contacts_provenances_tiers')->insert(['workspace_id' => test()->espace, 'contact_id' => $fiche, 'origine' => 'apporteur', 'reference_externe' => $ref, 'created_at' => now(), 'updated_at' => now()]));
    if ($videe) { // ce que fait l'annulation d'un lot dont la personne s'est opposée : la cible reste
        mc8pDans(fn () => DB::table('reseau_enrichissements')->where('subject_ref', $ref)->update(['statut' => 'opposee', 'charge' => '{}', 'lot_id' => ReseauEnrichissementIngest::empreinteCarnet('site:carnet-interlocuteur:' . Str::uuid())]));
    }

    return $ref;
}

dataset('mc8p_droits', ['art. 17' => 'art17', 'art. 21' => 'art21']);
dataset('mc8p_chemins', ['direct' => false, 'rattrapage' => true]);

function mc8pType(string $voie): string
{
    return $voie === 'art17' ? 'erasure' : 'consent_optout';
}

test('une ligne de lettre ou de presse au nom de Paul, reliée à la fiche de Jeanne, ne relie pas Paul et Jeanne', function (string $table, string $adresse, string $qui, string $voie, bool $panne) {
    mc8pCabinet(false);
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_CABINET, MC8P_TEL_JEANNE);
    mc8pReliee($table, 'Paul Voisin', $adresse, $fiche, MC8P_TEL_PAUL);
    mc8pJouer($voie, $qui === 'Paul' ? MC8P_PAUL : MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), $qui === 'Paul' ? MC8P_LUI : MC8P_ELLES));
})->with(['personnes', 'journalists'])->with(['à l’adresse du cabinet' => MC8P_CABINET, 'à la sienne' => MC8P_PAUL])->with(['geste de Paul' => 'Paul', 'geste de Jeanne' => 'Jeanne'])->with('mc8p_droits')->with('mc8p_chemins');

test('console presse : le geste sur Paul, relié à la fiche de Jeanne, ne dit rien d’elle au site', function (string $voie, bool $panne) {
    mc8pCabinet(false);
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pJouer($voie, (string) mc8pReliee('journalists', 'Paul Voisin', MC8P_PAUL, $fiche), $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu($voie === 'presse_effacement' && ! $panne ? 'erasure' : 'consent_optout', MC8P_LUI));
})->with(['presse', 'presse_effacement'])->with('mc8p_chemins');

test('témoin : la ligne reliée est à son nom, à une initiale près, ou sans nom ; elle relie toujours ses deux adresses', function (?string $nom, string $depuis, string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pReliee('personnes', $nom, 'jeanne.lettre@example.test', $fiche);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pFile('jeanne lettre', 'Jeanne Dupuis', 'jeanne.lettre@example.test', null);
    mc8pJouer($voie, $depuis, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), ['jeanne', 'jeanne lettre']));
})->with(['même nom' => 'Dupuis Jeanne', 'initiale' => 'J. Dupuis', 'sans nom' => null])->with(['depuis la fiche' => MC8P_JEANNE, 'depuis la lettre' => 'jeanne.lettre@example.test'])->with('mc8p_droits')->with('mc8p_chemins');

test('la transmission de Paul, annulée sur la fiche de Jeanne, ne relie pas Paul et Jeanne', function (string $qui, string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pDecidee('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, $fiche, 'annulee');
    mc8pFile('paul bis', 'Paul Voisin', MC8P_PAUL, null);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pJouer($voie, $qui === 'Paul' ? MC8P_PAUL : MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), $qui === 'Paul' ? ['paul', 'paul bis'] : ['jeanne']));
})->with(['geste de Paul' => 'Paul', 'geste de Jeanne' => 'Jeanne'])->with('mc8p_droits')->with('mc8p_chemins');

test('témoin : annulée sur la fiche de la même personne, sous une autre adresse, elle la relie encore', function (string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pDecidee('jeanne ailleurs', 'Jeanne Dupuis', 'jeanne.bis@example.test', null, $fiche, 'annulee');
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pJouer($voie, 'jeanne.bis@example.test', $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), ['jeanne', 'jeanne ailleurs']));
})->with('mc8p_droits')->with('mc8p_chemins');

test('annulée puis vidée, elle garde sa cible et n’a plus de nom : au plus une opposition, jamais un effacement', function (string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pDecidee('sans nom', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, $fiche, 'annulee', videe: true);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pJouer($voie, MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe(['jeanne' => mc8pType($voie), 'sans nom' => 'consent_optout']);
    expect(DB::table('crm_outbound_events')->whereRaw("payload ->> 'subject_ref' = ?", [array_search('sans nom', $this->refs->getArrayCopy(), true)])->selectRaw("payload ->> 'personne_empreintes' AS e")->value('e'))->toBe('[]');
})->with('mc8p_droits')->with('mc8p_chemins');

test('Paul s’est opposé, sa transmission annulée sur la fiche de Jeanne est vidée ; il demande son effacement : lui seul', function (bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    $ref = mc8pDecidee('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, $fiche, 'annulee');
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pGeste('art21', MC8P_PAUL);
    mc8pDans(fn () => DB::table('reseau_enrichissements')->where('subject_ref', $ref)->update(['statut' => 'opposee', 'charge' => '{}']));
    $this->travel(1)->minutes();
    mc8pJouer('art17', MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(['paul' => 'consent_optout+erasure']);
})->with('mc8p_chemins');

test('validée sur la fiche d’un autre nom : la transmission suit la fiche, les deux personnes restent deux', function (string $qui, string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_CABINET, MC8P_TEL_JEANNE);
    mc8pDecidee('paul cabinet', 'Paul Voisin', MC8P_CABINET, MC8P_TEL_PAUL, $fiche, 'validee');
    mc8pFile('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pJouer($voie, $qui === 'Paul' ? MC8P_PAUL : MC8P_JEANNE, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), $qui === 'Paul' ? MC8P_LUI : ['jeanne', 'paul cabinet']));
})->with(['geste de Paul' => 'Paul', 'geste de Jeanne' => 'Jeanne'])->with('mc8p_droits')->with('mc8p_chemins');

test('geste sans nom à l’adresse du cabinet : la transmission de Paul annulée sur la fiche de Jeanne, d’une autre adresse, n’en est pas', function (string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_CABINET, MC8P_TEL_JEANNE);
    mc8pDecidee('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, $fiche, 'annulee');
    mc8pDecidee('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE, $fiche, 'validee');
    mc8pFile('marc cabinet', 'Marc Collet', MC8P_CABINET, null);
    mc8pJouer($voie, MC8P_CABINET, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu('consent_optout', ['jeanne', 'marc cabinet']));
})->with('mc8p_droits')->with('mc8p_chemins');

test('fiche à la corbeille : son identifiant ne vaut pas mieux', function (string $voie, bool $panne) {
    $fiche = mc8pContact('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE, ['deleted_at' => now()->subDay()]);
    mc8pReliee('journalists', 'Paul Voisin', MC8P_PAUL, $fiche);
    mc8pDecidee('paul', 'Paul Voisin', MC8P_PAUL, null, $fiche, 'annulee');
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, null);
    mc8pJouer($voie, MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), ['paul']));
})->with('mc8p_droits')->with('mc8p_chemins');

test('prospects fusionnés à la main sous deux noms : le refus vaut pour les deux, un effacement ne passe jamais de l’un à l’autre', function (string $voie, bool $panne) {
    $jeanne = mc8pProspect('Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    $paul = mc8pProspect('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL);
    DB::table('commerciaux_collectes')->where('id', $paul)->update(['fusionnee_dans' => $jeanne]);
    mc8pFile('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL);
    mc8pFile('jeanne', 'Jeanne Dupuis', MC8P_JEANNE, MC8P_TEL_JEANNE);
    mc8pJouer($voie, $voie === 'prospect' ? $jeanne : MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu(mc8pType($voie), $voie === 'prospect' ? ['jeanne', 'paul'] : ['paul']));
})->with(['prospect', 'art17', 'art21'])->with('mc8p_chemins');

test('import : une adresse gardée avec une majuscule est retrouvée comme les autres', function (string $ou, bool $panne) {
    mc8pFile('paul', 'Paul Voisin', null, MC8P_TEL_PAUL);
    match ($ou) {
        'journaliste' => mc8pJournaliste('Paul Voisin', 'Paul@Example.test', MC8P_TEL_PAUL),
        'corbeille' => mc8pContact('Paul Voisin', 'Paul@Example.test', MC8P_TEL_PAUL, ['deleted_at' => now()->subDay()]),
        'santé' => DB::table('health_practitioners')->insert(['workspace_id' => $this->espace, 'prenom' => 'Paul', 'nom' => 'Voisin', 'email' => 'Paul@Example.test', 'phone' => MC8P_TEL_PAUL, 'source' => 'annuaire_sante']),
    };
    mc8pJouer('import', MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(['paul' => 'consent_optout']);
})->with(['journaliste', 'corbeille', 'santé'])->with('mc8p_chemins');

test('limite écrite : un numéro seul, qu’une adresse inconnue a aussi opposé, ne dit plus de qui il s’agit', function (bool $panne) {
    mc8pFile('paul', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('inconnue@example.test'), 'phone' => MC8P_TEL_PAUL, 'scope' => 'business', 'source' => 'site:test', 'created_at' => now()]);
    mc8pJouer('numero', MC8P_TEL_PAUL, $panne);
    expect(mc8pRecus())->toBe([])->and(file_get_contents(base_path('../docs/contrats/reseau-transmissions-sortant-v1.md')))->toContain('Un numéro seul que le registre d\'opposition lie déjà à une adresse inconnue');
})->with('mc8p_chemins');

// ── Un numéro seul ──────────────────────────────────────────────────────────

test('opposition par numéro seul : signalée si une seule personne le porte, dans son espace seulement', function (string $porteurs, array $attendu, bool $panne) {
    mc8pFile('paul', 'Paul Voisin', MC8P_PAUL, '01 99 00 00 10');
    mc8pFile('paul bis', 'Paul Voisin', MC8P_PAUL, null);
    mc8pFile('ailleurs', 'Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, $this->autre);
    match ($porteurs) {
        'collègue transmis' => mc8pFile('collegue', 'Marc Collet', null, MC8P_TEL_PAUL),
        'collègue en fiche' => mc8pContact('Marc Collet', null, MC8P_TEL_PAUL),
        'collègue prospect' => mc8pProspect('Marc Collet', null, MC8P_TEL_PAUL),
        'collègue à la même adresse' => mc8pContact('Marc Collet', MC8P_PAUL, MC8P_TEL_PAUL),
        'standard' => mc8pEntreprise(MC8P_TEL_PAUL),
        'sa fiche et sa ligne de presse' => [mc8pContact('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL), mc8pJournaliste('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL)],
        default => null,
    };
    mc8pJouer('numero', '01.99.00.00.10', $panne);
    expect(mc8pRecus())->toBe(mc8pAttendu('consent_optout', $attendu));
})->with([
    'personne d’autre' => ['personne', ['paul', 'paul bis']],
    'sa fiche et sa ligne de presse' => ['sa fiche et sa ligne de presse', ['paul', 'paul bis']],
    'collègue transmis' => ['collègue transmis', []],
    'collègue en fiche' => ['collègue en fiche', []],
    'collègue prospect' => ['collègue prospect', []],
    'collègue à la même adresse' => ['collègue à la même adresse', []],
    'standard d’entreprise' => ['standard', []],
])->with(['direct' => false, 'rattrapage' => true]);

// ── Import du registre ──────────────────────────────────────────────────────

test('import : une adresse connue d’un journaliste, d’un prospect ou d’une fiche à la corbeille retrouve la transmission au numéro seul', function (string $ou, bool $panne) {
    mc8pFile('paul', 'Paul Voisin', null, MC8P_TEL_PAUL);
    mc8pFile('collegue', 'Marc Collet', null, MC8P_TEL_PAUL);
    match ($ou) {
        'journaliste' => mc8pJournaliste('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL),
        'prospect' => mc8pProspect('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL),
        'corbeille' => mc8pContact('Paul Voisin', MC8P_PAUL, MC8P_TEL_PAUL, ['deleted_at' => now()->subDay()]),
        'santé' => DB::table('health_practitioners')->insert(['workspace_id' => $this->espace, 'prenom' => 'Paul', 'nom' => 'Voisin', 'email' => MC8P_PAUL, 'phone' => MC8P_TEL_PAUL, 'source' => 'annuaire_sante']),
    };
    mc8pJouer('import', MC8P_PAUL, $panne);
    expect(mc8pRecus())->toBe(['paul' => 'consent_optout']);
})->with(['journaliste', 'prospect', 'corbeille', 'santé'])->with(['direct' => false, 'rattrapage' => true]);

test('rattrapage avec le rôle de l’application, que la RLS limite à un espace : le même résultat', function (string $voie) {
    mc8pCabinet(true);
    $valeur = match ($voie) {
        'presse' => (string) mc8pJournaliste('Paul Voisin', MC8P_CABINET, '01 99 00 00 10'),
        'numero' => '01 99 00 00 77',
        default => MC8P_PAUL,
    };
    $voie === 'numero' && mc8pFile('seule', 'Luce Seule', null, '+33199000077');
    config(['crm.outbound.transmissions_enabled' => false]);
    mc8pGeste($voie, $valeur);
    config(['crm.outbound.transmissions_enabled' => true]);
    DB::statement('SET ROLE axion_app');
    expect(DB::table('contacts')->count())->toBe(0); // témoin : hors d'un espace, la RLS cache tout
    try {
        $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
    } finally {
        DB::statement('RESET ROLE');
    }
    expect(mc8pRecus())->toBe(mc8pAttendu($voie === 'art17' ? 'erasure' : 'consent_optout', $voie === 'numero' ? ['seule'] : MC8P_LUI));
})->with(['art17', 'presse', 'refus_appel', 'numero']);

test('éteint : le numéro seul et la fiche partagée n’écrivent ni ne lisent rien pour le site', function () {
    mc8pCabinet(true);
    config(['crm.outbound.transmissions_enabled' => false]);
    $lues = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$lues): void {
        $lues += str_contains($sql, 'reseau_enrichissements') ? 1 : 0;
    });
    mc8pGeste('numero', MC8P_TEL_PAUL);
    mc8pGeste('refus_appel', MC8P_CABINET);
    mc8pGeste('import', MC8P_PAUL);
    expect($lues)->toBe(0)->and(mc8pRecus())->toBe([]);
});
