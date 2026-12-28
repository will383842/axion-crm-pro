<?php

/**
 * Suites de #1141, avant l'allumage. Une opposition déposée vide les transmissions de la personne dès la réception ou l'essai de validation suivants :
 * ce qu'elles seules reliaient à elle ne doit pas être perdu quand la demande est enfin traitée.
 *
 * Et la règle des adresses liées : une ligne douteuse (sans nom, initiale, adresse générique) est comptée à vérifier, jamais opposée ni marquée.
 * Données fictives.
 */

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Contacts\GestesContact;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\PersonnesIngestService;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\LecturesDuReleve;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Taxonomy;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const OLV_ANCIENNE = 'ancienne@example.test';
const OLV_NOUVELLE = 'nouvelle@example.test';
const OLV_LIEE = 'liee@example.test';
const OLV_TEL = '+33600000010';

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $this->par = B::compte($this->ws);
    $this->actingAs($this->par);
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->entreprise = B::fiche($this->ws);
    $this->carnet = 'site:carnet-interlocuteur:' . Str::uuid();
});

/** @return array<string, ?string> */
function olvPersonne(string $nom, ?string $email, ?string $tel = null): array
{
    [$prenom, $famille] = str_contains($nom, ' ') ? explode(' ', $nom, 2) : [null, $nom];

    return ['prenom' => $prenom, 'nom' => $famille, 'email' => $email, 'telephone' => $tel, 'fonction' => null];
}

/** @return int la demande, déposée et pas encore traitée */
function olvDeposer(string $email): int
{
    return (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => test()->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $email, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array<string, mixed> le bilan */
function olvTraiter(int $demande): array
{
    return test()->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result');
}

/** @return stdClass la ligne reçue */
function olvRecevoir(array $personne, int $sequence, ?string $carnet = null): stdClass
{
    $ws = test()->ws;
    $e = (string) Str::uuid();
    B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, ['event_id' => $e, 'subject_ref' => 'site:transmission:' . $e, 'carnet_ref' => $carnet ?? test()->carnet, 'apporteur_ref' => B::APPORTEUR,
        'sequence' => $sequence, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false], 'personne' => $personne, 'information_art14' => ['version' => 'information-article-14/v5']]));

    return B::lire($ws, 'reseau_enrichissements', ['event_id' => $e]);
}

function olvValider(int $id, array $choix = []): void
{
    app(AppliquerEnrichissement::class)->appliquer(test()->ws, $id, (string) test()->par->id, $choix + ['entreprise_id' => test()->entreprise, 'creer_nouvelle' => true]);
}

/** Un porteur que les fiches et la file ne connaissent pas : un candidat (la base ne les admet qu'au vivier), ou un média. */
function olvPorteurHorsFiches(string $cas, string $tel, string $nom = 'Paul Voisin'): void
{
    $vivier = fn (): string => (string) (DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => Taxonomy::VIVIER_WORKSPACE_SLUG, 'name' => 'V', 'settings' => []])->id);
    $ws = match (true) {
        str_contains($cas, 'vivier') => $vivier(),
        str_contains($cas, 'autre espace') => B::espace(),
        default => test()->ws,
    };
    $quand = ['created_at' => now(), 'updated_at' => now()];
    B::dans($ws, fn () => str_contains($cas, 'média')
        ? DB::table('media')->insert(['workspace_id' => $ws, 'name' => 'Média exemple', 'media_type' => 'presse_hebdo', 'phone' => $tel] + $quand)
        : DB::table('candidates')->insert(['workspace_id' => $ws, 'first_name' => explode(' ', $nom)[0], 'last_name' => explode(' ', $nom)[1], 'phone' => $tel, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau'] + $quand));
}

dataset('olv_hors_fiches', ['un candidat du vivier', 'un candidat du vivier, champ à deux numéros', 'un média', 'un média d’un autre espace']);
dataset('olv_roles', ['propriétaire' => false, 'rôle applicatif' => true]);

/** L'étape qui voit la demande déposée, et vide la ligne. */
function olvVider(string $geste, stdClass $ligne, array $personne): void
{
    if ($geste === 'reception') {
        expect(olvRecevoir($personne, 1768903200009)->statut)->toBe('opposee');
    } else {
        expect(fn () => olvValider((int) $ligne->id))->toThrow(EnrichissementRefuse::class);
    }
    expect([olvLigne($ligne)->statut, olvLigne($ligne)->charge])->toBe(['opposee', '{}']);
}

function olvLigne(stdClass $l): stdClass
{
    return B::lire(test()->ws, 'reseau_enrichissements', ['id' => $l->id]);
}

function olvMarquee(int $fiche): bool
{
    return str_contains((string) DB::table('contacts')->where('id', $fiche)->value('metadata'), 'telephone_ecarte_le');
}

function olvFiche(string $nom, ?string $email, ?string $tel = null, ?int $entreprise = null): int
{
    $p = olvPersonne($nom, $email, $tel);

    return B::contact(test()->ws, $entreprise ?? test()->entreprise, ['first_name' => $p['prenom'], 'last_name' => $p['nom'], 'email' => $email, 'phone' => $tel, 'person_key' => CleDePersonne::pour($email)]);
}

function olvOpposee(string $adresse): bool
{
    return DB::table('opt_out')->where('scope', 'business')->where('email_hash', ListeSuppression::empreinte($adresse))->exists();
}

dataset('olv_gestes', ['réception du même carnet' => 'reception', 'essai de validation' => 'validation']);

// ── (1) Une ligne vidée entre le dépôt et le traitement ─────────────────────

test('correction, dépôt, puis la ligne est vidée, puis traitement : la fiche refuse les appels, le collègue n’est pas touché', function (string $geste) {
    $zoe = olvFiche('Zoe Exemple', OLV_ANCIENNE, OLV_TEL);
    $collegue = olvFiche('Paul Voisin', 'collegue@example.test', '+33600000011');
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    B::dans($this->ws, fn () => (new GestesContact)->modifier($this->ws, $zoe, ['email' => OLV_NOUVELLE]));
    expect(DB::table('contacts')->where('id', $zoe)->value('email'))->toBe(OLV_NOUVELLE);

    $demande = olvDeposer(OLV_ANCIENNE);
    olvVider($geste, $ligne, olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL));
    $bilan = olvTraiter($demande);

    expect(olvMarquee($zoe))->toBeTrue()->and(olvMarquee($collegue))->toBeFalse()->and($bilan['transmissions_a_verifier'])->toBe(0);
})->with('olv_gestes');

test('le numéro n’arrive qu’avec la transmission refusée, jamais gardée : la fiche refuse les appels', function () {
    $zoe = olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    olvDeposer(OLV_ANCIENNE);
    expect(olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001)->charge)->toBe('{}')->and(olvMarquee($zoe))->toBeTrue();
});

test('deux lignes d’un carnet : l’adresse opposée est sur l’une, le numéro de la fiche sur l’autre ; l’autre adresse est fermée aussi', function (string $geste) {
    $zoe = olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE), 1768903200001);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_LIEE, OLV_TEL), 1768903200002);
    $demande = olvDeposer(OLV_ANCIENNE);
    olvVider($geste, $ligne, olvPersonne('Zoe Exemple', OLV_ANCIENNE));
    olvTraiter($demande);
    expect(olvMarquee($zoe))->toBeTrue()->and(olvOpposee(OLV_LIEE))->toBeTrue()->and(olvOpposee(OLV_NOUVELLE))->toBeFalse();
})->with('olv_gestes');

test('lot annulé entre le dépôt et le traitement : la fiche que la ligne reliait refuse les appels', function () {
    $zoe = olvFiche('Zoe Exemple', null, OLV_TEL);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    app(AppliquerEnrichissement::class)->appliquer($this->ws, (int) $ligne->id, (string) $this->par->id, ['entreprise_id' => $this->entreprise, 'contact_id' => $zoe, 'valeurs' => ['personne' => ['email' => OLV_NOUVELLE]]]);
    $demande = olvDeposer(OLV_ANCIENNE);
    app(AnnulerLotEnrichissement::class)->annuler($this->ws, (string) olvLigne($ligne)->lot_id, $this->par);
    expect(olvLigne($ligne)->charge)->toBe('{}');
    olvTraiter($demande);
    expect(olvMarquee($zoe))->toBeTrue();
});

test('vider ne marque que la personne qui s’oppose', function (string $cas) {
    $jeanne = olvFiche('Jeanne Exemple', 'jeanne@example.test', OLV_TEL);
    $paul = olvFiche('Paul Voisin', 'paul@example.test', '+33600000011');
    $ligne = olvRecevoir(olvPersonne('Jeanne Exemple', $cas === 'adresse partagée' ? OLV_ANCIENNE : 'autre@example.test', OLV_TEL), 1768903200001);
    if ($cas === 'le carnet passe de Paul à Jeanne') { // Paul s'oppose : le carnet se ferme, la fiche de Jeanne n'est pas à lui
        $ligne = olvRecevoir(olvPersonne('Paul Voisin', OLV_ANCIENNE, '+33600000011'), 1768903200002);
        olvDeposer(OLV_ANCIENNE);
    } elseif ($cas === 'adresse partagée') { // deux noms à l'adresse : on ne sait pas qui refuse
        olvRecevoir(olvPersonne('Paul Voisin', OLV_ANCIENNE, '+33600000011'), 1768903200002, 'site:carnet-interlocuteur:' . Str::uuid());
        olvDeposer(OLV_ANCIENNE);
    } elseif ($cas === 'entreprise opposée') {
        app(RegistreOppositionManuel::class)->inscrire($this->ws, 'organisation', B::SIREN, 'refus', 'test');
    } else { // désinscription d'un e-mail : ce n'est pas un refus d'appel
        DB::table('opt_out')->insert(['scope' => 'lettre', 'email_hash' => ListeSuppression::empreinte('autre@example.test'), 'source' => 'test', 'created_at' => now()]);
    }
    $journal = [];
    Log::listen(function (MessageLogged $e) use (&$journal): void {
        $journal[] = json_encode([$e->message, $e->context]);
    });
    expect(fn () => olvValider((int) $ligne->id))->toThrow(EnrichissementRefuse::class);
    expect(olvLigne($ligne)->charge)->toBe('{}')->and(olvMarquee($jeanne))->toBeFalse()->and(olvMarquee($paul))->toBe($cas === 'le carnet passe de Paul à Jeanne')
        // Au doute, le nombre est dit au moment où l'on vide : après, il n'y a plus rien à compter.
        ->and(str_contains(implode("\n", $journal), 'rgpd.transmissions_a_verifier'))->toBe(in_array($cas, ['adresse partagée', 'le carnet passe de Paul à Jeanne'], true))
        ->and(implode("\n", $journal))->not->toContain('example.test')->not->toContain('Exemple');
})->with(['le carnet passe de Paul à Jeanne', 'adresse partagée', 'entreprise opposée', 'désinscription']);

test('le marquage échoue pour de bon : l’erreur remonte, la ligne n’est pas vidée, et l’essai suivant marque la fiche', function (string $geste, string $colonne) {
    $zoe = olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    olvDeposer(OLV_ANCIENNE);
    $avant = olvLigne($ligne);
    // Une VRAIE erreur SQL, sur la fiche seule ou sur l'inscription du numéro.
    DB::statement($colonne === 'marque' ? "ALTER TABLE contacts ADD CONSTRAINT zz_olv CHECK (metadata ->> 'telephone_ecarte_le' IS NULL) NOT VALID" : 'ALTER TABLE envoi_oppositions_registre ADD CONSTRAINT zz_olv CHECK (false) NOT VALID');
    $essai = fn () => $geste === 'reception' ? olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200009) : olvValider((int) $ligne->id);
    expect($essai)->toThrow(QueryException::class);
    expect(olvLigne($ligne))->toEqual($avant)->and(DB::table('reseau_enrichissements')->count())->toBe(1)->and(olvMarquee($zoe))->toBeFalse();

    DB::statement('ALTER TABLE ' . ($colonne === 'marque' ? 'contacts' : 'envoi_oppositions_registre') . ' DROP CONSTRAINT zz_olv');
    olvVider($geste, $ligne, olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL));
    expect(olvMarquee($zoe))->toBeTrue();
})->with('olv_gestes')->with(['marque', 'registre']);

test('l’humain corrige l’adresse reçue en celle qui s’oppose : même marque et même opposition, que la demande soit déposée avant ou après', function (bool $avant) {
    $zoe = olvFiche('Zoe Exemple', null, OLV_TEL);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_LIEE, OLV_TEL), 1768903200001);
    $valider = fn () => app(AppliquerEnrichissement::class)->appliquer($this->ws, (int) $ligne->id, (string) $this->par->id, ['entreprise_id' => $this->entreprise, 'contact_id' => $zoe, 'valeurs' => ['personne' => ['email' => OLV_ANCIENNE]]]);
    $avant || $valider();
    $demande = olvDeposer(OLV_ANCIENNE);
    if ($avant) {
        expect($valider)->toThrow(EnrichissementRefuse::class);
        expect([olvLigne($ligne)->statut, olvLigne($ligne)->charge])->toBe(['opposee', '{}']);
    }
    olvTraiter($demande);
    expect(olvMarquee($zoe))->toBeTrue()->and(olvOpposee(OLV_LIEE))->toBeTrue();
})->with(['avant' => true, 'après' => false]);

test('transmission refusée à une adresse où l’on connaît quelqu’un d’autre : la fiche de celui qui arrive n’est pas marquée', function () {
    $jeanne = olvFiche('Jeanne Exemple', OLV_ANCIENNE);
    $paul = olvFiche('Paul Voisin', 'paul@example.test', OLV_TEL);
    $demande = olvDeposer(OLV_ANCIENNE);
    expect(olvRecevoir(olvPersonne('Paul Voisin', OLV_ANCIENNE, OLV_TEL), 1768903200001)->charge)->toBe('{}');
    olvTraiter($demande);
    expect(olvMarquee($paul))->toBeFalse()->and(olvMarquee($jeanne))->toBeTrue();
});

test('vider inscrit aussi le numéro de la fiche au registre : une autre fiche ne pourra pas le reprendre', function (string $geste) {
    olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    olvDeposer(OLV_ANCIENNE);
    expect(B::dans($this->ws, fn (): bool => NumeroOppose::parmi($this->ws, [OLV_TEL])))->toBeFalse();
    olvVider($geste, $ligne, olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL));
    expect(B::dans($this->ws, fn (): bool => NumeroOppose::parmi($this->ws, [OLV_TEL])))->toBeTrue();
})->with('olv_gestes');

test('sous le rôle de l’application aussi : la réception marque la fiche', function () {
    $zoe = olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    olvDeposer(OLV_ANCIENNE);
    B::sousRls(fn (): stdClass => olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE), 1768903200002));
    expect(olvMarquee($zoe))->toBeTrue();
});

// ── (3) Une ligne douteuse à une adresse liée ───────────────────────────────

test('adresse liée portée par une ligne douteuse : comptée à vérifier, jamais opposée, et la ligne n’est pas marquée', function (string $cas, bool $ailleurs) {
    $id = (int) olvRecevoir(olvPersonne('Jeanne Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001)->id;
    $liee = $cas === 'adresse de service' ? 'contact@example.test' : OLV_LIEE;
    olvValider($id, ['valeurs' => ['personne' => ['email' => $liee]]]);
    $jeanne = (int) olvLigne((object) ['id' => $id])->cible_contact_id;
    $ws = $ailleurs ? B::espace() : $this->ws;
    $autre = $ailleurs ? B::fiche($ws) : B::fiche($ws, ['siren' => '732829320', 'denomination' => 'Ailleurs']);
    $contact = null;
    match ($cas) {
        'initiale' => $contact = B::contact($ws, $autre, ['first_name' => 'J.', 'last_name' => 'Exemple', 'email' => $liee, 'phone' => OLV_TEL, 'person_key' => CleDePersonne::pour($liee)]),
        'nom seul' => $contact = B::contact($ws, $autre, ['first_name' => null, 'last_name' => 'Exemple', 'email' => $liee, 'person_key' => CleDePersonne::pour($liee)]),
        'sans nom' => B::dans($ws, fn () => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => CleDePersonne::pour($liee), 'email' => $liee, 'email_hash' => ListeSuppression::empreinte($liee), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent'])),
        'initiale au vivier' => (function () use ($liee): void {
            $vivier = (string) (DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => Taxonomy::VIVIER_WORKSPACE_SLUG, 'name' => 'V', 'settings' => []])->id);
            B::dans($vivier, fn () => DB::table('candidates')->insert(['workspace_id' => $vivier, 'first_name' => 'J', 'last_name' => 'Exemple', 'email' => $liee, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau', 'created_at' => now(), 'updated_at' => now()]));
        })(),
        'adresse d’une entreprise' => B::dans($ws, fn () => DB::table('companies')->where('id', $autre)->update(['email_generic' => $liee])),
        'adresse d’un média' => B::dans($ws, fn () => DB::table('media')->insert(['workspace_id' => $ws, 'name' => 'Média exemple', 'media_type' => 'presse_hebdo', 'email' => $liee, 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()])),
        'transmission à une initiale' => B::file($ws, [], olvPersonne('J Exemple', $liee)),
        'fiche à une initiale, née de sa propre transmission' => (function () use ($ws, $autre, $liee, &$contact): void {
            $contact = B::contact($ws, $autre, ['first_name' => 'J.', 'last_name' => 'Exemple', 'email' => $liee, 'phone' => '+33600000012', 'person_key' => CleDePersonne::pour($liee)]);
            B::file($ws, ['statut' => 'validee', 'cible_contact_id' => $contact, 'cible_entreprise_id' => $autre, 'decidee_le' => now(), 'decidee_par' => (string) Str::uuid(), 'lot_id' => (string) Str::uuid()], olvPersonne('J Exemple', $liee, '+33600000012'));
        })(),
        'adresse de service' => null,
    };
    $r = olvTraiter(olvDeposer(OLV_ANCIENNE));
    expect(olvOpposee($liee))->toBeFalse()->and($r['adresses_liees'])->toBe(0)->and($r['transmissions_a_verifier'])->toBe($ailleurs && str_contains($cas, 'transmission') ? 2 : 1) // l'adresse, et la transmission de l'autre espace
        ->and(olvMarquee($jeanne))->toBeTrue() // elle, sa transmission la désigne
        ->and($contact !== null && olvMarquee($contact))->toBeFalse()->and(DB::table('opt_out')->where('phone', '+33600000012')->exists())->toBeFalse();
})->with(['initiale', 'nom seul', 'sans nom', 'initiale au vivier', 'adresse d’une entreprise', 'adresse d’un média', 'transmission à une initiale', 'fiche à une initiale, née de sa propre transmission', 'adresse de service'])->with(['même espace' => false, 'autre espace' => true]);

test('adresse liée que seules des lignes à son nom entier portent, dans un ordre ou l’autre : opposée', function () {
    $id = (int) olvRecevoir(olvPersonne('Jeanne Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001)->id;
    olvValider($id, ['valeurs' => ['personne' => ['email' => OLV_LIEE]]]);
    $ws = B::espace();
    B::contact($ws, B::fiche($ws), ['first_name' => 'EXEMPLE', 'last_name' => 'Jeanne', 'email' => OLV_LIEE]);
    $r = olvTraiter(olvDeposer(OLV_ANCIENNE));
    expect(olvOpposee(OLV_LIEE))->toBeTrue()->and([$r['adresses_liees'], $r['transmissions_a_verifier']])->toBe([1, 0]);
});

// ── (4) Même ordre de verrous que les autres portes ─────────────────────────

test('opposition par la console : le registre s’écrit après les verrous, comme pour un effacement', function (string $type) {
    olvFiche('Jeanne Exemple', OLV_ANCIENNE, OLV_TEL);
    $demande = olvDeposer(OLV_ANCIENNE);
    DB::table('rgpd_requests')->where('id', $demande)->update(['type' => $type]);
    $ordre = [];
    DB::listen(function ($q) use (&$ordre): void {
        str_contains($q->sql, 'pg_advisory_xact_lock') && in_array('contacts.adresse|' . ListeSuppression::empreinte(OLV_ANCIENNE), $q->bindings, true) && $ordre[] = 'adresse';
        str_contains($q->sql, 'FROM contacts') && str_contains($q->sql, 'FOR NO KEY UPDATE') && $ordre[] = 'fiches';
        str_starts_with($q->sql, 'insert into "opt_out"') && $ordre[] = 'registre';
    });
    olvTraiter($demande);
    expect(array_slice(array_values(array_unique($ordre)), 0, 3))->toBe(['adresse', 'fiches', 'registre'])->and(olvOpposee(OLV_ANCIENNE))->toBeTrue();
})->with(['opposition', 'erasure']);

// ── (5) Suites du verdict de #1176 ──────────────────────────────────────────

test('numéro connu de la seule ligne vidée : refusé partout, une fiche importée plus tard ne sera pas appelée, et rien ne reste sur la ligne', function (string $geste, bool $rls, bool $ailleurs) {
    $autre = B::espace();
    $ailleurs && B::contact($autre, B::fiche($autre), ['first_name' => 'Zoe', 'last_name' => 'Exemple', 'phone' => OLV_TEL]); // sa fiche, mais pas dans l'espace de la ligne
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, '06 00 00 00 10'), 1768903200001);
    olvDeposer(OLV_ANCIENNE);
    $vider = fn () => olvVider($geste, $ligne, olvPersonne('Zoe Exemple', OLV_ANCIENNE));
    $rls ? B::sousRls($vider) : $vider();
    foreach ([$this->ws, $autre] as $ws) {
        expect(B::dans($ws, fn (): bool => NumeroOppose::parmi($ws, [OLV_TEL])))->toBeTrue();
    }
    expect(DB::table('opt_out')->where('phone', OLV_TEL)->orderBy('scope')->pluck('scope')->all())->toBe(['business', 'vivier'])
        ->and(json_encode(DB::table('reseau_enrichissements')->get()))->not->toContain('Zoe')->not->toContain('00 00 10')->not->toContain('000010')->not->toContain('example.test');
})->with('olv_gestes')->with(['propriétaire' => false, 'rôle applicatif' => true])->with(['aucune fiche' => false, 'fiche ailleurs' => true]);

test('numéro de la ligne vidée qu’une autre personne porte : jamais refusé, compté à vérifier, et l’autre n’est pas marquée', function (string $cas, bool $rls) {
    [$paul, $tel] = [null, $cas === 'standard d’une entreprise' || str_contains($cas, 'média') ? '+33199000010' : OLV_TEL];
    $ailleurs = B::espace();
    match ($cas) {
        'sa fiche' => $paul = olvFiche('Paul Voisin', 'paul@example.test', $tel),
        'sa fiche dans un autre espace' => $paul = B::contact($ailleurs, B::fiche($ailleurs), ['first_name' => 'Paul', 'last_name' => 'Voisin', 'phone' => $tel]),
        'un journaliste' => B::dans($this->ws, fn () => DB::table('journalists')->insert(['workspace_id' => $this->ws, 'first_name' => 'Paul', 'last_name' => 'Voisin', 'phone' => $tel, 'created_at' => now(), 'updated_at' => now()])),
        'une autre transmission' => olvRecevoir(olvPersonne('Paul Voisin', 'paul@example.test', $tel), 1768903200001, 'site:carnet-interlocuteur:' . Str::uuid()),
        'une transmission d’un autre espace' => B::file($ailleurs, [], olvPersonne('Paul Voisin', 'paul@example.test', $tel)),
        'standard d’une entreprise' => B::dans($this->ws, fn () => DB::table('companies')->where('id', $this->entreprise)->update(['phone' => $tel])),
        default => olvPorteurHorsFiches($cas, str_contains($cas, 'deux numéros') || str_contains($cas, 'autre espace') ? '01 99 00 00 99 / 0' . substr($tel, 3) : '0033' . substr($tel, 3)), // seul ou au milieu d'un champ
    };
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, $tel), 1768903200002);
    olvDeposer(OLV_ANCIENNE);
    $comptes = [];
    Log::listen(function (MessageLogged $e) use (&$comptes): void {
        $e->message === 'rgpd.transmissions_a_verifier' && $comptes[] = $e->context['transmissions'];
    });
    $vider = fn () => olvVider('validation', $ligne, []);
    $rls ? B::sousRls($vider) : $vider();
    expect($comptes)->toBe([1])->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()
        ->and(DB::table('envoi_oppositions_registre')->where('portee', 'telephone')->exists())->toBeFalse()->and($paul !== null && olvMarquee($paul))->toBeFalse();
})->with(['sa fiche', 'sa fiche dans un autre espace', 'un journaliste', 'une autre transmission', 'une transmission d’un autre espace', 'standard d’une entreprise', 'un candidat du vivier', 'un candidat du vivier, champ à deux numéros', 'un média', 'un média d’un autre espace'])->with(['propriétaire' => false, 'rôle applicatif' => true]);

test('demande traitée AVANT que la ligne soit vidée : le numéro qu’un candidat ou un média porte aussi n’est pas refusé, il est compté ; l’opposition est écrite', function (string $cas, bool $rls) {
    $tel = str_contains($cas, 'média') ? '+33199000010' : OLV_TEL;
    olvPorteurHorsFiches($cas, $tel);
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, $tel), 1768903200001);
    $demande = olvDeposer(OLV_ANCIENNE);
    $bilan = $rls ? B::sousRls(fn (): array => olvTraiter($demande)) : olvTraiter($demande);
    expect($bilan['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()->and(olvOpposee(OLV_ANCIENNE))->toBeTrue();
})->with('olv_hors_fiches')->with('olv_roles');

test('sa propre candidature au même numéro ne le laisse pas ouvert', function (bool $avant) {
    olvPorteurHorsFiches('un candidat du vivier', OLV_TEL, 'Zoe Exemple');
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    $demande = olvDeposer(OLV_ANCIENNE);
    $avant ? olvTraiter($demande) : olvVider('validation', $ligne, []);
    expect(DB::table('opt_out')->where('phone', OLV_TEL)->count())->toBe(2);
})->with(['traitée avant' => true, 'ligne vidée' => false]);

test('un même numéro laissé ouvert n’est compté qu’une fois, même si la transmission qui arrive l’apporte aussi', function () {
    olvRecevoir(olvPersonne('Paul Voisin', 'paul@example.test', OLV_TEL), 1768903200001, 'site:carnet-interlocuteur:' . Str::uuid());
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, '06 00 00 00 10'), 1768903200002);
    olvDeposer(OLV_ANCIENNE);
    $comptes = [];
    Log::listen(function (MessageLogged $e) use (&$comptes): void {
        $e->message === 'rgpd.transmissions_a_verifier' && $comptes[] = $e->context['transmissions'];
    });
    expect(olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200009)->charge)->toBe('{}')->and($comptes)->toBe([1]);
});

/**
 * `DB::transaction()` ne rejoue qu'une transaction de premier niveau. Celle du test en est déjà une, et ces lignes ne se suppriment jamais : le geste se croit
 * donc au premier niveau, sur un point de sauvegarde.
 */
function olvAuPremierNiveau(Closure $geste): void
{
    $vrai = DB::connection()->getPdo();
    DB::connection()->setPdo(new class($vrai) extends PDO
    {
        public function __construct(private readonly PDO $vrai) {}

        public function beginTransaction(): bool
        {
            return $this->vrai->exec('SAVEPOINT olv_haut') !== false;
        }

        public function commit(): bool
        {
            return $this->vrai->exec('RELEASE SAVEPOINT olv_haut') !== false;
        }

        public function rollBack(): bool
        {
            return $this->vrai->exec('ROLLBACK TO SAVEPOINT olv_haut') !== false;
        }

        public function inTransaction(): bool
        {
            return true;
        }

        public function exec(string $statement): int|false
        {
            return $this->vrai->exec($statement);
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return $this->vrai->prepare($query, $options);
        }
    });
    try {
        $geste();
    } finally {
        DB::connection()->setPdo($vrai);
        (fn () => $this->transactions = 1)->call(DB::connection());
    }
}

test('interblocage pendant une validation : elle est rejouée seule, et aboutit', function (string $ou) {
    $zoe = olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    $validee = ['statut' => 'validee', 'cible_contact_id' => $zoe, 'cible_entreprise_id' => $this->entreprise, 'decidee_le' => now(), 'decidee_par' => (string) Str::uuid(), 'lot_id' => (string) Str::uuid()];
    $ou === 'fiche déjà validée' && B::file($this->ws, $validee, olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL)); // sa fiche est alors marquée en premier
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    olvDeposer(OLV_ANCIENNE);
    DB::unprepared("CREATE SEQUENCE olv_essais; CREATE FUNCTION pg_temp.olv_blocage() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF nextval('olv_essais') = 1 THEN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END IF; RETURN NEW; END \$\$;
        CREATE TRIGGER olv_blocage BEFORE UPDATE ON contacts FOR EACH ROW EXECUTE FUNCTION pg_temp.olv_blocage()");
    olvAuPremierNiveau(fn () => olvVider('validation', $ligne, []));
    expect(olvMarquee($zoe))->toBeTrue()->and((int) DB::selectOne('SELECT last_value AS n FROM olv_essais')->n)->toBeGreaterThan(1);
})->with(['fiche au même numéro', 'fiche déjà validée']);

test('interblocage pendant la dernière marque : la cause elle-même remonte, à toute porte', function () {
    olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    DB::unprepared("CREATE FUNCTION pg_temp.olv_blocage() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END \$\$;
        CREATE TRIGGER olv_blocage BEFORE UPDATE ON contacts FOR EACH ROW EXECUTE FUNCTION pg_temp.olv_blocage()");
    $erreur = rescue(fn () => DB::transaction(fn () => EcartTelephone::marquerPorteurs([OLV_TEL], null, PersonneDuRefus::parNoms(['Zoe Exemple'], [OLV_ANCIENNE]), videe: $this->ws)), fn (Throwable $e): Throwable => $e, report: false);
    expect($erreur->getMessage())->toContain('deadlock detected');
});

test('refusée parce qu’une fiche connue s’oppose, la ligne corrigée par l’humain ferme aussi l’adresse corrigée', function () {
    olvFiche('Zoe Exemple', OLV_ANCIENNE, OLV_TEL);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_LIEE, OLV_TEL), 1768903200001);
    $demande = olvDeposer(OLV_ANCIENNE);
    expect(fn () => olvValider((int) $ligne->id, ['valeurs' => ['personne' => ['email' => OLV_NOUVELLE]]]))->toThrow(EnrichissementRefuse::class);
    olvTraiter($demande);
    expect([olvOpposee(OLV_LIEE), olvOpposee(OLV_NOUVELLE)])->toBe([true, true]);
});

/**
 * Range la table des espaces : celui de la personne en premier, ou en dernier. `espaces()` les lit sans tri, donc dans l'ordre où PostgreSQL les a rangés, et
 * un nettoyage automatique de la base le change. Or chaque espace lu avant le sien l'est à nouveau une fois sa transmission connue : 3 requêtes de plus à la
 * réception, 6 aux deux autres gestes.
 */
function olvRangerEspaces(bool $dernier): void
{
    $ws = test()->ws;
    DB::unprepared('CREATE INDEX olv_rang ON workspaces ((id ' . ($dernier ? '=' : '<>') . " '{$ws}'), id); CLUSTER workspaces USING olv_rang");
    $espaces = EffacementCoordonneesFiches::espaces();
    expect($dernier ? end($espaces) : $espaces[0])->toBe($ws);
}

test('nombre de requêtes plafonné, quel que soit le geste', function (string $geste, int $espaces, int $enPremier, int $enDernier, bool $dernier) {
    olvFiche('Zoe Exemple', OLV_NOUVELLE, OLV_TEL);
    for ($i = 1; $i < $espaces; $i++) {
        B::espace();
    }
    olvRangerEspaces($dernier);
    PersonnesIngestService::colonnesDemandePresentes(); // deux lectures du catalogue, faites une fois par processus : le premier essai ne les paie plus
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    $demande = olvDeposer(OLV_ANCIENNE);
    $geste === 'effacement' && DB::table('rgpd_requests')->where('id', $demande)->update(['type' => 'erasure']);
    Queue::fake([RecalculerJoignabiliteJob::class]); // le recalcul de la joignabilité tourne dans la file, après le geste : ses lectures ne sont pas celles jugées ici
    $n = 0;
    DB::listen(function () use (&$n): void {
        $n++;
    });
    $geste === 'réception' ? olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200009) : olvTraiter($demande);
    // En plus, quel que soit le nombre d'espaces : la liste des fiches entreprise (trois) et son rangement (une) ; à l'opposition, la ligne mise de côté (quatre) ; à l'effacement, le compte déjà fermé marqué lui aussi (une) et le nom de l’apporteur vidé dans l’espace du réseau (huit dans `ApporteursDuDemandeur::effacer`, trois autour).
    $n -= ['réception' => 0, 'effacement' => 16, 'opposition' => 8][$geste];
    expect($n)->toBeLessThanOrEqual(($dernier ? $enDernier : $enPremier) + $espaces - 1); // la marge : moins d'une requête par espace
})->with([ // nombres mesurés, espace lu en premier puis en dernier ; avant la mémoire du relevé : 383, 911 et 2 891 ; 565, 1 369 et 4 384 ; 593, 1 425 et 4 545
    ['réception', 1, 197, 200], ['réception', 5, 445, 460], ['réception', 20, 1375, 1435], ['opposition', 1, 337, 343], ['opposition', 5, 893, 923], ['opposition', 20, 2978, 3098],
    ['effacement', 1, 359, 365], ['effacement', 5, 951, 981], ['effacement', 20, 3171, 3291],
])->with(['son espace lu en premier' => false, 'son espace lu en dernier' => true]);

test('une lecture ne sert qu’à son relevé : ce qui est écrit entre deux relevés est vu, et l’espace est rendu', function () {
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    $relever = fn (): array => (new TransmissionsDuDemandeur(opposition: true))->relever($this->ws, OLV_ANCIENNE);
    expect($relever()['adresses'])->toBe([]);
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_LIEE, OLV_TEL), 1768903200002);
    expect($relever()['adresses'])->toBe([OLV_LIEE])->and(WorkspaceContext::current())->toBeNull();
    // Une panne pendant le relevé : rien ne reste en mémoire, l'espace est rendu, la transaction de l'appelant sert encore.
    expect(fn () => LecturesDuReleve::pendant(fn () => LecturesDuReleve::dans($this->ws, fn (): array => LecturesDuReleve::lire('SELECT 1 / 0', []))))->toThrow(QueryException::class);
    expect(LecturesDuReleve::enCours())->toBeFalse()->and(WorkspaceContext::current())->toBeNull()
        ->and(DB::selectOne("SELECT current_setting('app.current_workspace_id', true) AS e")->e)->toBe('')->and(olvLigne($ligne)->statut)->toBe('remplacee');
});

test('la même question dans deux espaces n’a pas la même réponse, qui reçoit une ligne n’en change pas la mémoire, et un échec avalé rend l’espace', function () {
    $autre = B::espace();
    $ou = fn (): stdClass => LecturesDuReleve::lire("SELECT current_setting('app.current_workspace_id', true) AS e", [])[0];
    B::dans($this->ws, fn () => LecturesDuReleve::pendant(function () use ($autre, $ou): void {
        expect($ou()->e)->toBe($this->ws)->and(LecturesDuReleve::dans($autre, $ou)->e)->toBe($autre)->and($ou()->e)->toBe($this->ws);
        $ou()->e = 'changée';
        expect($ou()->e)->toBe($this->ws);
        rescue(fn () => LecturesDuReleve::dans($autre, function (): never {
            LecturesDuReleve::lire('SELECT 1 AS neuve', []);
            throw new RuntimeException('avalée');
        }), report: false);
        expect($ou()->e)->toBe($this->ws)->and(LecturesDuReleve::lire("SELECT current_setting('app.current_workspace_id', true) AS f", [])[0]->f)->toBe($this->ws);
    }));
});

// ── (6) Un numéro partagé reste ouvert, et lui seul ─────────────────────────

/** @return list<string> les numéros opposés, dans les deux portées */
function olvNumerosOpposes(): array
{
    return DB::table('opt_out')->whereNotNull('phone')->groupBy('phone')->havingRaw('count(DISTINCT scope) = 2')->orderBy('phone')->pluck('phone')->all();
}

test('numéro lu sur SA fiche : opposé même si un candidat ou un média le porte aussi', function (string $lien, string $cas, bool $rls) {
    $tel = $cas === 'un média' ? '+33199000010' : OLV_TEL;
    if ($lien === 'trouvée par l’adresse') {
        $fiche = olvFiche('Zoe Exemple', OLV_ANCIENNE, $tel);
        olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, $tel), 1768903200001);
    } else { // l'humain a corrigé l'adresse : la fiche ne porte que la nouvelle
        $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, $tel), 1768903200001);
        olvValider((int) $ligne->id, ['valeurs' => ['personne' => ['email' => OLV_NOUVELLE]]]);
        $fiche = (int) olvLigne($ligne)->cible_contact_id;
        $lien === 'à la corbeille' && DB::table('contacts')->where('id', $fiche)->update(['deleted_at' => now()]);
    }
    olvPorteurHorsFiches($cas, $tel);
    $demande = olvDeposer(OLV_ANCIENNE);
    $bilan = $rls ? B::sousRls(fn (): array => olvTraiter($demande)) : olvTraiter($demande);
    expect(olvNumerosOpposes())->toBe([$tel])->and(olvMarquee($fiche))->toBeTrue()->and($bilan['transmissions_a_verifier'])->toBe(0);
})->with(['trouvée par l’adresse', 'reliée par une transmission validée', 'à la corbeille'])->with(['un candidat du vivier', 'un média'])->with('olv_roles');

test('un numéro laissé ouvert n’empêche jamais d’opposer les autres', function (string $geste, string $partage) {
    [$sien, $autre] = $partage === 'le premier' ? ['+33600000022', '+33600000011'] : ['+33600000011', '+33600000022'];
    olvPorteurHorsFiches('un candidat du vivier', $autre);
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, '+33600000011'), 1768903200001);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, '+33600000022'), 1768903200002);
    $demande = olvDeposer(OLV_ANCIENNE);
    $geste === 'traitement' ? olvTraiter($demande) : olvVider('validation', $ligne, []);
    expect(olvNumerosOpposes())->toBe([$sien]);
})->with(['traitement', 'ligne vidée'])->with(['le premier', 'le second']);

test('un numéro laissé ouvert compte une fois, même si deux adresses de la personne s’opposent', function () {
    olvPorteurHorsFiches('un candidat du vivier', OLV_TEL);
    olvRecevoir(olvPersonne('Zoe Exemple', OLV_ANCIENNE, OLV_TEL), 1768903200001);
    $ligne = olvRecevoir(olvPersonne('Zoe Exemple', OLV_LIEE, OLV_TEL), 1768903200002);
    olvDeposer(OLV_ANCIENNE);
    olvDeposer(OLV_LIEE);
    $comptes = [];
    Log::listen(function (MessageLogged $e) use (&$comptes): void {
        $e->message === 'rgpd.transmissions_a_verifier' && $comptes[] = $e->context['transmissions'];
    });
    olvVider('validation', $ligne, []);
    expect($comptes)->toBe([1])->and(olvNumerosOpposes())->toBe([]);
});

test('erreur SQL pendant un relevé : c’est elle qui remonte, pas l’échec de l’espace qu’on rend', function () {
    expect(fn () => LecturesDuReleve::pendant(fn () => LecturesDuReleve::dans($this->ws, fn (): array => LecturesDuReleve::lire('SELECT 1 / 0', []))))->toThrow(QueryException::class, 'division by zero');
});

test('le carnet de Paul passe à Marie, refusée à l’arrivée : à la même adresse, on ne sait pas qui s’oppose ; chacun à la sienne, on le sait', function (bool $memeAdresse, bool $rls) {
    olvRecevoir(olvPersonne('Paul Voisin', OLV_ANCIENNE, '+33600000011'), 1768903200001);
    olvDeposer(OLV_ANCIENNE);
    $memeAdresse || olvDeposer(OLV_LIEE);
    $comptes = [];
    Log::listen(function (MessageLogged $e) use (&$comptes): void {
        $e->message === 'rgpd.transmissions_a_verifier' && $comptes[] = $e->context['transmissions'];
    });
    $arrive = fn (): stdClass => olvRecevoir(olvPersonne('Marie Exemple', $memeAdresse ? OLV_ANCIENNE : OLV_LIEE, OLV_TEL), 1768903200002);
    expect(($rls ? B::sousRls($arrive) : $arrive())->charge)->toBe('{}')->and(olvNumerosOpposes())->toBe($memeAdresse ? [] : [OLV_TEL, '+33600000011'])->and($comptes)->toBe($memeAdresse ? [2] : []);
})->with(['même adresse' => true, 'autre adresse' => false])->with('olv_roles');
