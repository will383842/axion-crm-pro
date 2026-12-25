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
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Taxonomy;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
