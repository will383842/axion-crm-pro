<?php

/**
 * Une adresse à majuscule accentuée. La base compare « É » et « é » comme deux lettres : la même personne, écrite autrement dans la demande et dans une
 * fiche, doit être retrouvée partout où l'on s'oppose et où l'on efface. Les empreintes enregistrées restent celles de la forme minuscule.
 * Sous `axion_app`, données fictives.
 */

use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Outbound\TransmissionsDeLaPersonne;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\SiteGdprService;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Taxonomy;
use App\Models\Workspace;
use App\Services\Rgpd\GdprPortabilityService;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\CasNombreux;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const ACC = 'élodie@example.test';
const ACC_MAJ = 'Élodie@example.test';
const ACC_TOUT = 'ÉLODIE@EXAMPLE.TEST';
const ACC_TEL = '+33600000010';
const ACC_ECRITURES = [ACC, ACC_MAJ, ACC_TOUT];

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $espace = static fn (string $slug): string => (string) (DB::table('workspaces')->where('slug', $slug)->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'settings' => []])->id);
    $this->ws = $espace('axion-ia');
    $this->vivier = $espace(Taxonomy::VIVIER_WORKSPACE_SLUG);
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->par = B::compte($this->ws);
    $this->actingAs($this->par);
});

/** Une ligne qui n'est reliée à la personne que par son adresse, écrite ainsi : ni clé, ni empreinte. */
function accPoser(string $table, string $adresse, ?string $tel = ACC_TEL, string $nom = 'Elodie Exemple', bool $vivier = false, string $siren = B::SIREN): int
{
    [$prenom, $famille] = explode(' ', $nom);
    $ws = $vivier || $table === 'candidates' ? test()->vivier : test()->ws;
    $ligne = ['workspace_id' => $ws, 'first_name' => $prenom, 'last_name' => $famille, 'email' => $adresse, 'phone' => $tel, 'created_at' => now(), 'updated_at' => now()];

    return $table === 'contacts' ? B::contact($ws, B::fiche($ws, ['siren' => $siren]), $ligne) : B::dans($ws, fn (): int => (int) DB::table($table)->insertGetId($ligne + match ($table) {
        'candidates' => ['relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau'],
        'personnes' => ['person_key' => 'cle-' . Str::random(8), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent'],
        'journalists' => ['source' => 'test'],
    }));
}

/** @param array<string, mixed> $metadata */
function accDemande(string $adresse, string $type = 'opposition', array $metadata = []): int
{
    return (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => test()->ws, 'type' => $type, 'status' => 'pending', 'subject_email' => $adresse, 'requested_at' => now(), 'metadata' => json_encode((object) $metadata), 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array<string, mixed> le bilan */
function accTraiter(int $demande): array
{
    return B::sousRls(fn (): array => test()->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result'));
}

function accOppose(string $tel = ACC_TEL): bool
{
    return DB::table('opt_out')->where('phone', $tel)->distinct()->count('scope') === 2;
}

function accALEcart(string $table, int $id): bool
{
    $l = DB::table($table)->where('id', $id)->first();

    return ($table === 'personnes' ? $l->opposition_at : $l->deleted_at) !== null;
}

test('opposition : le numéro de la fiche est opposé, quelles que soient les deux écritures', function (string $table, string $demandee, string $enBase) {
    accPoser($table, $enBase);
    expect(accTraiter(accDemande($demandee))['transmissions_a_verifier'])->toBe(0)->and(accOppose())->toBeTrue()
        ->and(DB::table('opt_out')->whereNotNull('email_hash')->distinct()->pluck('email_hash')->all())->toBe([hash('sha256', ACC)]);
})->with(['contacts', 'journalists', 'candidates', 'personnes'])->with(ACC_ECRITURES)->with(ACC_ECRITURES);

test('effacement, console et site : la fiche est mise à l’écart et son numéro opposé, quelles que soient les deux écritures', function (string $cas, string $demandee, string $enBase) {
    [$porte, $table] = explode(' ', $cas);
    $id = accPoser($table, $enBase);
    $porte === 'console' ? accTraiter(accDemande($demandee, 'erasure')) : B::sousRls(fn () => app(SiteGdprService::class)->erase('cle-du-site', $demandee));
    expect(accALEcart($table, $id))->toBeTrue()->and(DB::table('opt_out')->where('phone', ACC_TEL)->exists())->toBe(in_array($table, ['contacts', 'personnes'], true))
        ->and(DB::table('opt_out')->whereNotNull('email_hash')->distinct()->pluck('email_hash')->all())->toBe([hash('sha256', ACC)]);
})->with(['console contacts', 'console personnes', 'console journalists', 'site contacts', 'site personnes', 'site candidates'])->with([ACC, ACC_MAJ])->with([ACC, ACC_MAJ]);

test('le site : copie complète, praticien à l’écart, et une demande en attente écrite autrement est reprise', function () {
    accPoser('contacts', ACC_MAJ);
    accPoser('personnes', ACC_MAJ);
    accPoser('candidates', ACC_MAJ);
    $praticien = B::dans($this->ws, fn (): int => (int) DB::table('health_practitioners')->insertGetId(['workspace_id' => $this->ws, 'prenom' => 'Elodie', 'nom' => 'Exemple', 'email' => ACC_MAJ, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]));
    $demande = accDemande(ACC_MAJ, 'erasure');
    $copie = B::sousRls(fn (): array => app(SiteGdprService::class)->export('cle-du-site', ACC));
    expect([count($copie['business']['contacts']), count($copie['business']['personnes']), count($copie['vivier']['candidates'])])->toBe([1, 1, 1]);
    B::sousRls(fn () => app(SiteGdprService::class)->erase('cle-du-site', ACC, 'business'));
    expect(accALEcart('health_practitioners', $praticien))->toBeTrue()->and(DB::table('rgpd_requests')->pluck('id')->all())->toBe([$demande]);
});

test('transmission gardée avec une majuscule accentuée : retrouvée par l’opposition, l’effacement et la copie', function (string $demandee, string $enBase) {
    $ligne = B::file($this->ws, [], ['prenom' => 'Elodie', 'email' => $enBase, 'telephone' => ACC_TEL]);
    $copie = B::sousRls(fn (): array => (new TransmissionsDuDemandeur)->copie($this->ws, $demandee));
    expect($copie['lignes'])->toHaveCount(1)->and($copie['a_verifier'])->toBe(0);
    expect(accTraiter(accDemande($demandee))['transmissions_a_verifier'])->toBe(0)->and(accOppose())->toBeTrue();
    expect(accTraiter(accDemande($demandee, 'erasure'))['deleted']['transmissions_apporteurs'])->toBe(1)
        ->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $ligne])->charge)->toContain(TransmissionsDuDemandeur::MARQUE);
})->with(ACC_ECRITURES)->with(ACC_ECRITURES);

test('deux noms transmis à la même adresse, écrite de deux façons : rien n’est opposé, tout est compté', function () {
    B::file($this->ws, [], ['prenom' => 'Elodie', 'email' => ACC, 'telephone' => ACC_TEL]);
    B::file($this->ws, [], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => ACC_MAJ, 'telephone' => '+33600000011']);
    expect(accTraiter(accDemande(ACC))['transmissions_a_verifier'])->toBe(2)->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
});

test('un autre nom à la même adresse, écrite autrement : le numéro reste un doute, compté', function (string $table, bool $vivier) {
    accPoser('journalists', ACC, ACC_TEL, 'Paul Voisin');
    accPoser($table, ACC_MAJ, '', vivier: $vivier);
    expect(accTraiter(accDemande(ACC))['transmissions_a_verifier'])->toBe(1)->and(accOppose())->toBeFalse();
})->with(['candidature' => ['candidates', true], 'abonnée' => ['personnes', false], 'abonnée au vivier' => ['personnes', true]]);

test('l’autre adresse de la personne, qu’un tiers porte avec une majuscule accentuée : jamais opposée, comptée', function (string $cas) {
    $autre = static fn (string $a): string => str_replace('lodie', 'milie', $a);
    match ($cas) {
        'candidat' => accPoser('candidates', $autre(ACC_MAJ), null, 'Paul Voisin'),
        'presse' => accPoser('journalists', $autre(ACC_MAJ), null, 'Paul Voisin'),
        'presse, une initiale' => accPoser('journalists', $autre(ACC_MAJ), null, 'E Exemple'),
        'transmission, une initiale' => B::file($this->ws, [], ['prenom' => 'E', 'email' => $autre(ACC_MAJ), 'telephone' => null]),
        'entreprise' => B::fiche($this->ws, ['email_generic' => $autre(ACC_MAJ)]),
        'média' => B::dans($this->ws, fn () => DB::table('media')->insert(['workspace_id' => $this->ws, 'name' => 'Média exemple', 'media_type' => 'presse_hebdo', 'email' => $autre(ACC_MAJ), 'created_at' => now(), 'updated_at' => now()])),
        'témoin' => null,
    };
    $id = B::file($this->ws, [], ['prenom' => 'Elodie', 'email' => ACC, 'telephone' => null]);
    B::dans($this->ws, fn () => DB::update("UPDATE reseau_enrichissements SET charge = charge || jsonb_build_object('personne_corrigee', charge -> 'personne' || ?::jsonb) WHERE id = ?", [json_encode(['email' => $autre(ACC)]), $id]));
    $bilan = accTraiter(accDemande(ACC));
    expect(DB::table('opt_out')->where('email_hash', hash('sha256', $autre(ACC)))->exists())->toBe($cas === 'témoin')->and($bilan['transmissions_a_verifier'])->toBe($cas === 'témoin' ? 0 : 1);
})->with(['candidat', 'presse', 'presse, une initiale', 'transmission, une initiale', 'entreprise', 'média', 'témoin']);

test('demande en attente écrite avec la majuscule : la validation la voit, et elle retient que la transmission a été vidée', function () {
    $demande = accDemande(ACC_MAJ);
    expect((new StatutOpposition)->pourLignes($this->ws, [['email' => ACC, 'siren' => null]])[0]['motifs'])->toContain('art21')
        ->and((new StatutOpposition)->derniersRefus($this->ws, [ACC])['adresses'][0])->not->toBeNull();
    $ligne = B::file($this->ws, [], ['prenom' => 'Elodie', 'email' => ACC, 'telephone' => null]);
    B::sousRls(fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->ws, $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class));
    expect(json_decode((string) DB::table('rgpd_requests')->where('id', $demande)->value('metadata'), true))->toBe(['transmission_videe' => true])
        ->and(B::dans($this->ws, fn () => DB::select(...TransmissionsDuDemandeur::traces($this->ws, ACC))[0]->depuis))->not->toBeNull();
});

test('demande en attente, candidature d’un autre nom à la même adresse écrite autrement : la demande le retient quand la ligne est vidée', function () {
    $demande = accDemande(ACC);
    accPoser('candidates', ACC_MAJ, null, 'Paul Voisin');
    $ligne = B::file($this->ws, [], ['prenom' => 'Elodie', 'email' => ACC, 'telephone' => null]);
    B::sousRls(fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->ws, $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class));
    expect(json_decode((string) DB::table('rgpd_requests')->where('id', $demande)->value('metadata'), true))->toBe(['transmission_videe' => true, 'autre_nom_a_l_adresse' => true]);
});

test('le contact relié à une fiche presse écrite autrement est verrouillé avant toute écriture', function () {
    $contact = accPoser('contacts', 'ailleurs@example.test', null, 'Paul Voisin');
    $presse = accPoser('journalists', ACC_MAJ);
    B::dans($this->ws, fn () => DB::table('journalists')->where('id', $presse)->update(['contact_id' => $contact]));
    $verrous = [];
    DB::listen(function ($q) use (&$verrous): void {
        str_contains($q->sql, 'FROM contacts') && str_ends_with($q->sql, 'AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE') && $verrous[] = $q->bindings[1];
    });
    accTraiter(accDemande(ACC));
    expect($verrous)->toContain('{' . $contact . '}');
});

test('ligne vidée : la fiche d’un autre nom à la même adresse, écrite autrement, est notée', function () {
    $presse = accPoser('journalists', ACC_MAJ, null, 'Paul Voisin');
    $contact = accPoser('contacts', ACC_MAJ, null, 'Paul Voisin');
    $reliee = accPoser('journalists', 'ailleurs@example.test', null, 'Paul Voisin');
    B::dans($this->ws, fn () => DB::table('journalists')->where('id', $reliee)->update(['contact_id' => $contact]));
    $candidat = accPoser('candidates', ACC_MAJ, null, 'Paul Voisin');
    $notes = B::sousRls(fn (): array => TransmissionsDuDemandeur::fichesDUnAutreNom(['personne' => ['prenom' => 'Elodie', 'nom' => 'Exemple', 'email' => ACC]]));
    expect($notes['fiches_d_un_autre_nom'])->toEqualCanonicalizing(["presse:{$presse}", "presse:{$reliee}", "candidature:{$candidat}"]);
});

test('fiches d’organisation, numéro de la personne et import d’un registre : même adresse', function () {
    $generique = B::fiche($this->ws, ['email_generic' => ACC_MAJ]);
    $canaux = B::fiche($this->ws, ['siren' => '732829320', 'signals' => json_encode(['contact_channels' => ['emails' => [ACC_MAJ]]])]);
    expect(array_column(EffacementCoordonneesFiches::fichesPortant(ACC, [], $this->ws), 'id'))->toEqualCanonicalizing([$generique, $canaux]);
    B::contact($this->ws, $generique, ['email' => ACC_MAJ, 'phone' => ACC_TEL]);
    expect(EffacementCoordonneesFiches::numerosPersonnels([ACC_TEL], ACC, [], $this->ws))->toBe([ACC_TEL])
        ->and((new TransmissionsDeLaPersonne)->empreintesConcernees([hash('sha256', ACC)], [ACC]))->toBe([hash('sha256', ACC)]);
});

/**
 * Trois lettres dont la majuscule s'écrit avec d'autres lettres : l'écriture « tout en majuscules » est alors l'adresse d'une autre personne.
 * Chaque cas : l'adresse de la demande, celle du voisin.
 */
const ACC_VOISINS = [
    'eszett' => ['strauß@example.test', 'strauss@example.test'],
    'i sans point' => ['ılgaz@example.test', 'ilgaz@example.test'],
    'ligature' => ['ﬁona@example.test', 'fiona@example.test'],
];
const ACC_TEL_VOISIN = '+33600000011';

/** @return array{0: int, 1: string} la fiche du voisin, telle qu'elle est en base */
function accVoisin(string $table, string $adresse): array
{
    $id = accPoser($table, $adresse, ACC_TEL_VOISIN, 'Paul Voisin', siren: '732829320');

    return [$id, accLigne($table, $id)];
}

function accLigne(string $table, int $id): string
{
    return (string) json_encode(DB::table($table)->where('id', $id)->first());
}

/** Rien du voisin n'est au registre des refus : ni son numéro, ni son adresse. */
function accVoisinLibre(string $adresse): bool
{
    return DB::table('opt_out')->where(fn ($q) => $q->where('phone', ACC_TEL_VOISIN)->orWhere('email_hash', hash('sha256', $adresse)))->doesntExist();
}

test('lettre dont la majuscule est une autre adresse, opposition : la personne est opposée, son voisin jamais', function (string $table, string $lettre, bool $connue) {
    [$demandee, $autre] = ACC_VOISINS[$lettre];
    $connue && accPoser($table, $demandee);
    [$voisin, $avant] = accVoisin($table, $autre);
    expect(accTraiter(accDemande($demandee))['transmissions_a_verifier'])->toBe(0)->and(accOppose())->toBe($connue)
        ->and(DB::table('opt_out')->whereNotNull('email_hash')->distinct()->pluck('email_hash')->all())->toBe([hash('sha256', $demandee)])
        ->and(accVoisinLibre($autre))->toBeTrue()->and(accLigne($table, $voisin))->toBe($avant);
})->with(['contacts', 'journalists', 'candidates', 'personnes'])->with(array_keys(ACC_VOISINS))->with(['connue' => true, 'inconnue' => false]);

test('lettre dont la majuscule est une autre adresse, effacement console et site : la fiche du voisin ne bouge pas', function (string $porte, string $table, string $lettre, bool $connue) {
    [$demandee, $autre] = ACC_VOISINS[$lettre];
    $id = $connue ? accPoser($table, $demandee) : null;
    [$voisin, $avant] = accVoisin($table, $autre);
    $porte === 'console' ? accTraiter(accDemande($demandee, 'erasure')) : B::sousRls(fn () => app(SiteGdprService::class)->erase('cle-du-site', $demandee));
    // Les candidatures ne sont écartées que par le site, la presse que par la console : déjà ainsi, quelle que soit l'écriture.
    $ecarte = ! in_array("{$porte} {$table}", ['console candidates', 'site journalists'], true);
    expect(accLigne($table, $voisin))->toBe($avant)->and(accVoisinLibre($autre))->toBeTrue()
        ->and($id === null || accALEcart($table, $id) === $ecarte)->toBeTrue();
})->with(['console', 'site'])->with(['contacts', 'journalists', 'candidates', 'personnes'])->with(array_keys(ACC_VOISINS))->with(['connue' => true, 'inconnue' => false]);

test('lettre dont la majuscule est une autre adresse, copie console et site : rien du voisin n’y est', function (string $porte, string $table, string $lettre, bool $connue) {
    [$demandee, $autre] = ACC_VOISINS[$lettre];
    $connue && accPoser($table, $demandee);
    accVoisin($table, $autre);
    if ($porte === 'console') {
        $jeton = accTraiter(accDemande($demandee, 'access'))['token'];
        $copie = B::sousRls(fn (): array => json_decode((string) app(GdprPortabilityService::class)->retrieve($jeton), true));
        expect($copie['a_verifier']['fiches'] ?? 0)->toBe(0);
        $livrees = $copie[$table];
    } else {
        $copie = B::sousRls(fn (): array => app(SiteGdprService::class)->export('cle-du-site', $demandee));
        $livrees = $copie['business'][$table] ?? $copie['vivier'][$table] ?? null;
    }
    expect(json_encode($copie, JSON_UNESCAPED_UNICODE))->not->toContain($autre)->not->toContain('Voisin')->not->toContain(substr(ACC_TEL_VOISIN, 1));
    // La copie du site ne lit pas la presse, et celle de la console ne lit que son espace, donc pas le vivier : déjà ainsi.
    in_array("{$porte} {$table}", ['console candidates', 'site journalists'], true) || expect($livrees)->toHaveCount((int) $connue);
})->with(['console', 'site'])->with(['contacts', 'journalists', 'candidates', 'personnes'])->with(array_keys(ACC_VOISINS))->with(['connue' => true, 'inconnue' => false]);

test('accent au milieu, tout en majuscules : opposition et effacement retrouvent la fiche', function (string $table, string $demandee, string $enBase) {
    $id = accPoser($table, $enBase);
    expect(accTraiter(accDemande($demandee))['transmissions_a_verifier'])->toBe(0)->and(accOppose())->toBeTrue();
    $table === 'candidates' ? B::sousRls(fn () => app(SiteGdprService::class)->erase('cle-du-site', $demandee)) : accTraiter(accDemande($demandee, 'erasure'));
    expect(accALEcart($table, $id))->toBeTrue()
        ->and(DB::table('opt_out')->whereNotNull('email_hash')->distinct()->pluck('email_hash')->all())->toBe([hash('sha256', 'amélie@example.test')]);
})->with(['contacts', 'journalists', 'candidates', 'personnes'])->with([['amélie@example.test', 'AMÉLIE@EXAMPLE.TEST'], ['AMÉLIE@EXAMPLE.TEST', 'amélie@example.test']]);
