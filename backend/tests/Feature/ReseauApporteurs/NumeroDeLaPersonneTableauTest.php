<?php

/**
 * Le numéro d'une personne qui s'oppose, quand un candidat ou un média porte le même. Une règle, sur tous les croisements :
 *  - lu sur une fiche à elle (contact, `personnes`, presse, candidature), n'importe où, vivier et corbeille compris : il est opposé, partout ;
 *  - connu d'une transmission seule : opposé si personne d'autre ne le porte ; sinon laissé ouvert et compté.
 *
 * Joué sous les deux rôles : sous celui de l'application, une lecture faite hors de l'espace ne voit que l'espace courant. Données fictives.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Rgpd\DureesTransmissions;
use App\Crm\Taxonomy;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\CasNombreux;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const NPT_ADRESSE = 'zoe@example.test';
const NPT_ZOE = ['prenom' => 'Zoe', 'nom' => 'Exemple', 'email' => NPT_ADRESSE, 'fonction' => null];

beforeEach(function (): void {
    B::ouvrir();
    // Le vidage demande ces tables en `NOWAIT` : un nettoyage automatique de PostgreSQL le ferait garder la ligne, au hasard. Ce verrou l'écarte.
    DB::statement('LOCK TABLE ' . (new ReflectionClassConstant(DureesTransmissions::class, 'A_FERMER'))->getValue() . ' IN SHARE MODE');
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $espace = static fn (string $slug): string => (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'settings' => []])->id;
    $this->vivier = (string) (DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id') ?? $espace(Taxonomy::VIVIER_WORKSPACE_SLUG));
    $this->espaces = ['courant' => $espace('axion-ia'), 'autre' => $espace('autre'), 'vivier' => $this->vivier];
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->par = B::compte($this->espaces['courant']);
    $this->actingAs($this->par);
});

/** Un candidat (la base ne les admet qu'au vivier) ou un média (de l'espace donné) porte ce numéro. */
function nptPorteur(string $porteur, string $tel, string $espace): void
{
    $quand = ['created_at' => now(), 'updated_at' => now()];
    $porteur === 'candidat' && B::dans(test()->vivier, fn () => DB::table('candidates')->insert(['workspace_id' => test()->vivier, 'first_name' => 'Paul', 'last_name' => 'Voisin', 'phone' => $tel, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau'] + $quand));
    $porteur === 'média' && B::dans($espace, fn () => DB::table('media')->insert(['workspace_id' => $espace, 'name' => 'Média exemple', 'media_type' => 'presse_hebdo', 'phone' => $tel] + $quand));
}

function nptJournaliste(string $ws, string $nom, ?string $email, string $tel, bool $corbeille = false, ?int $contact = null): int
{
    [$prenom, $famille] = explode(' ', $nom);

    return B::dans($ws, fn (): int => (int) DB::table('journalists')->insertGetId(['workspace_id' => $ws, 'first_name' => $prenom, 'last_name' => $famille, 'email' => $email, 'phone' => $tel, 'contact_id' => $contact, 'deleted_at' => $corbeille ? now() : null, 'created_at' => now(), 'updated_at' => now()]));
}

function nptCandidature(string $nom, string $email, string $tel, bool $corbeille = false): int
{
    [$prenom, $famille] = explode(' ', $nom);

    return B::dans(test()->vivier, fn (): int => (int) DB::table('candidates')->insertGetId(['workspace_id' => test()->vivier, 'first_name' => $prenom, 'last_name' => $famille, 'email' => $email, 'phone' => $tel, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau', 'deleted_at' => $corbeille ? now() : null, 'created_at' => now(), 'updated_at' => now()]));
}

/** @return array{demande: int, ligne: ?int} */
function nptPoser(string $lieu, string $ou, bool $corbeille, bool $transmise, string $tel): array
{
    $ws = test()->espaces[$ou];
    $fiche = fn (string $email): int => B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'phone' => $tel, 'email' => $email, 'person_key' => CleDePersonne::pour($email), 'deleted_at' => $corbeille ? now() : null]);
    $ligne = null;
    match ($lieu) {
        'demande seule' => null,
        'fiche par l’adresse' => $fiche(NPT_ADRESSE),
        // Validée sous une adresse corrigée : la fiche ne porte que la nouvelle.
        'fiche reliée' => B::file($ws, ['statut' => 'validee', 'cible_contact_id' => $fiche('nouvelle@example.test'), 'decidee_le' => now(), 'decidee_par' => (string) test()->par->id, 'lot_id' => (string) Str::uuid()], ['telephone' => $tel] + NPT_ZOE),
        'personnes' => B::dans($ws, fn () => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => CleDePersonne::pour(NPT_ADRESSE), 'email' => NPT_ADRESSE, 'email_hash' => ListeSuppression::empreinte(NPT_ADRESSE), 'first_name' => 'Zoe', 'last_name' => 'Exemple', 'phone' => $tel,
            'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent'])),
        'presse' => nptJournaliste($ws, 'Zoe Exemple', NPT_ADRESSE, $tel, $corbeille),
        'presse reliée' => nptJournaliste($ws, 'Zoe Exemple', null, $tel, $corbeille, B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'email' => NPT_ADRESSE, 'person_key' => CleDePersonne::pour(NPT_ADRESSE)])),
        'candidature' => nptCandidature('Zoe Exemple', NPT_ADRESSE, $tel, $corbeille),
        'transmission seule' => $ligne = B::file($ws, [], ['telephone' => $tel] + NPT_ZOE),
    };
    $transmise && $ligne = B::file(test()->espaces['courant'], [], ['telephone' => $tel] + NPT_ZOE);

    return ['ligne' => $ligne, 'demande' => (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => test()->espaces['courant'], 'type' => 'opposition', 'status' => 'pending', 'subject_email' => NPT_ADRESSE, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()])];
}

dataset('npt_cas', function (): Generator {
    $lieux = ['fiche par l’adresse' => ['courant', 'autre'], 'fiche reliée' => ['courant', 'autre'], 'personnes' => ['courant', 'autre', 'vivier'], 'presse' => ['courant', 'autre'], 'presse reliée' => ['courant', 'autre'], 'candidature' => ['vivier'], 'transmission seule' => ['courant', 'autre']];
    foreach ($lieux as $lieu => $ous) {
        foreach ($ous as $ou) {
            foreach (in_array($lieu, ['personnes', 'transmission seule'], true) ? [false] : [false, true] as $corbeille) {
                foreach (['aucun', 'candidat', 'média'] as $porteur) {
                    // `transmise` : une ligne de l'espace courant donne aussi le numéro ; `vidée` : elle est vidée avant le traitement.
                    foreach ($lieu === 'transmission seule' ? ($ou === 'courant' ? ['traitée', 'vidée'] : ['traitée']) : ['traitée', 'transmise', 'vidée'] as $geste) {
                        foreach (['propriétaire', 'applicatif'] as $role) {
                            yield implode(', ', array_filter([$lieu, $ou, $corbeille ? 'corbeille' : '', $porteur, $geste, $role])) => [$lieu, $ou, $corbeille, $porteur, $geste, $role];
                        }
                    }
                }
            }
        }
    }
});

test('numéro lu sur une fiche de la personne : opposé ; connu d’une transmission seule et porté par un autre : compté', function (string $lieu, string $ou, bool $corbeille, string $porteur, string $geste, string $role) {
    $tel = $porteur === 'média' ? '+33199000010' : '+33600000010';
    ['demande' => $demande, 'ligne' => $ligne] = nptPoser($lieu, $ou, $corbeille, $geste !== 'traitée' && $lieu !== 'transmission seule', $tel);
    nptPorteur($porteur, $tel, $this->espaces['autre']);
    $bilan = [];
    $jouer = function () use ($geste, $ligne, $demande, &$bilan): void {
        if ($geste === 'vidée') {
            expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
            expect(B::lire($this->espaces['courant'], 'reseau_enrichissements', ['id' => $ligne])->charge)->toBe('{}');
        }
        $bilan = $this->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result');
    };
    $role === 'applicatif' ? B::sousRls($jouer) : $jouer();
    $ouvert = $lieu === 'transmission seule' && $porteur !== 'aucun';
    expect(DB::table('opt_out')->where('phone', $tel)->distinct()->count('scope'))->toBe($ouvert ? 0 : 2)
        ->and($bilan['transmissions_a_verifier'])->toBe($ouvert && $geste === 'traitée' ? 1 : 0) // vidée : déjà compté, au journal
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->distinct()->count('scope'))->toBe(2);
})->with('npt_cas');

test('ligne vidée, pas encore traitée : le numéro d’une fiche d’un autre espace est déjà opposé', function (string $lieu, string $porteur, string $role) {
    $tel = $porteur === 'média' ? '+33199000010' : '+33600000010';
    ['ligne' => $ligne] = nptPoser($lieu === 'personnes au vivier' ? 'personnes' : $lieu, $lieu === 'personnes au vivier' ? 'vivier' : 'autre', false, true, $tel);
    nptPorteur($porteur, $tel, $this->espaces['courant']);
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    expect(DB::table('opt_out')->where('phone', $tel)->distinct()->count('scope'))->toBe(2);
})->with(['fiche par l’adresse', 'fiche reliée', 'personnes', 'personnes au vivier', 'presse', 'presse reliée', 'candidature'])->with(['candidat', 'média'])->with(['propriétaire', 'applicatif']);

test('deux numéros, portés par deux autres dans deux espaces : les deux restent ouverts', function (string $role) {
    foreach (['candidat' => '+33600000010', 'média' => '+33199000010'] as $porteur => $tel) {
        ['demande' => $demande] = nptPoser('transmission seule', 'courant', false, false, $tel);
        nptPorteur($porteur, $tel, $this->espaces['courant']);
    }
    $traiter = fn (): array => $this->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result');
    $bilan = $role === 'applicatif' ? B::sousRls($traiter) : $traiter();
    expect(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()->and($bilan['transmissions_a_verifier'])->toBe(2);
})->with(['propriétaire', 'applicatif']);

/** Traite la demande sous ce rôle. @return array<string, mixed> le bilan */
function nptTraiter(int $demande, string $role): array
{
    $traiter = fn (): array => test()->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result');

    return $role === 'applicatif' ? B::sousRls($traiter) : $traiter();
}

test('deux numéros portés aussi par d’autres, un seul sur sa fiche : lui seul est opposé', function (string $lieu, string $role) {
    nptPoser($lieu, $lieu === 'candidature' ? 'vivier' : 'autre', false, false, '+33600000010');
    ['demande' => $demande] = nptPoser('transmission seule', 'courant', false, false, '+33600000011');
    foreach (['+33600000010', '+33600000011'] as $tel) {
        nptPorteur('candidat', $tel, $this->espaces['autre']);
    }
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)
        ->and(DB::table('opt_out')->whereNotNull('phone')->distinct()->pluck('phone')->all())->toBe(['+33600000010']);
})->with(['fiche par l’adresse', 'fiche reliée', 'personnes', 'presse', 'candidature'])->with(['propriétaire', 'applicatif']);

test('le numéro de sa fiche écrit autrement que dans la transmission est le même', function (string $lieu, string $ecrit, string $geste) {
    nptPoser($lieu, $lieu === 'candidature' ? 'vivier' : 'autre', false, false, $ecrit);
    ['demande' => $demande, 'ligne' => $ligne] = nptPoser('transmission seule', 'courant', false, false, '+33600000010');
    nptPorteur('candidat', '+33600000010', $this->espaces['autre']);
    if ($geste === 'vidée') {
        expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    } else {
        expect(nptTraiter($demande, 'applicatif')['transmissions_a_verifier'])->toBe(0);
    }
    expect(DB::table('opt_out')->where('phone', '+33600000010')->distinct()->count('scope'))->toBe(2);
})->with(['fiche par l’adresse', 'personnes', 'presse', 'candidature'])->with(['06 00 00 00 10', '0033600000010'])->with(['traitée', 'vidée']);

test('presse ou candidature d’une AUTRE personne au même numéro : ne suffit pas, et elle n’est jamais marquée', function (string $lieu, string $role) {
    $ws = $this->espaces['courant'];
    $paul = B::contact($ws, B::fiche($ws), ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => 'paul@example.test']);
    $lieu === 'presse' ? nptJournaliste($ws, 'Paul Voisin', 'paul@example.test', '+33600000010', false, $paul) : nptCandidature('Paul Voisin', 'paul@example.test', '+33600000010');
    nptPorteur('média', '+33600000010', $ws);
    ['demande' => $demande] = nptPoser('transmission seule', 'courant', false, false, '+33600000010');
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()
        ->and(DB::table('contacts')->where('id', $paul)->value('metadata'))->not->toContain('telephone_ecarte_le');
})->with(['presse', 'candidature'])->with(['propriétaire', 'applicatif']);

test('à son adresse, une fiche presse ou une candidature d’un autre nom : un doute, compté, pas opposé', function (string $lieu, string $role) {
    $ws = $this->espaces['courant'];
    B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'email' => NPT_ADRESSE, 'phone' => '+33600000011', 'person_key' => CleDePersonne::pour(NPT_ADRESSE)]);
    $lieu === 'presse' ? nptJournaliste($this->espaces['autre'], 'Paul Voisin', NPT_ADRESSE, '+33600000010') : nptCandidature('Paul Voisin', NPT_ADRESSE, '+33600000010');
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->where('phone', '+33600000010')->exists())->toBeFalse();
})->with(['presse', 'candidature'])->with(['propriétaire', 'applicatif']);

test('numéro de la seule transmission, qu’un contact d’un autre nom porte : ni opposé ni marqué, mais compté', function (string $role) {
    $ws = $this->espaces['autre'];
    $paul = B::contact($ws, B::fiche($ws), ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => 'paul@example.test', 'phone' => '+33600000010']);
    ['demande' => $demande] = nptPoser('transmission seule', 'courant', false, false, '+33600000010');
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()
        ->and(DB::table('contacts')->where('id', $paul)->value('metadata'))->not->toContain('telephone_ecarte_le');
})->with(['propriétaire', 'applicatif']);

// ── Une adresse que deux personnes partagent (rédaction, couple) ────────────

const NPT_PAUL = '+33600000020';
const NPT_MARIE = '+33600000021';

function nptPersonneVivier(string $nom, string $tel): void
{
    [$prenom, $famille] = explode(' ', $nom);
    B::dans(test()->vivier, fn () => DB::table('personnes')->insert(['workspace_id' => test()->vivier, 'person_key' => CleDePersonne::pour(NPT_ADRESSE), 'email' => NPT_ADRESSE, 'email_hash' => ListeSuppression::empreinte(NPT_ADRESSE), 'first_name' => $prenom, 'last_name' => $famille, 'phone' => $tel,
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']));
}

test('adresse partagée, rien ne dit qui s’oppose : le numéro de l’autre n’est jamais opposé, il est compté', function (string $cas, string $geste, string $role) {
    $ws = $this->espaces['courant'];
    [$opposes, $comptes] = match ($cas) {
        'presse de Paul, candidature de Marie' => (function () use ($ws): array {
            nptJournaliste($ws, 'Paul Voisin', NPT_ADRESSE, NPT_PAUL);
            nptCandidature('Marie Exemple', NPT_ADRESSE, NPT_MARIE);

            return [[], 2];
        })(),
        'presse de Paul dans un autre espace et à la corbeille, candidature de Marie' => (function (): array {
            nptJournaliste($this->espaces['autre'], 'Paul Voisin', NPT_ADRESSE, NPT_PAUL, true);
            nptCandidature('Marie Exemple', NPT_ADRESSE, NPT_MARIE);

            return [[], 2];
        })(),
        'presse de Paul, candidature de Marie sans numéro' => (function () use ($ws): array {
            nptJournaliste($ws, 'Paul Voisin', NPT_ADRESSE, NPT_PAUL);
            nptCandidature('Marie Exemple', NPT_ADRESSE, '');

            return [[], 1];
        })(),
        'presse de Paul, Marie dans `personnes` au vivier' => (function () use ($ws): array {
            nptJournaliste($ws, 'Paul Voisin', NPT_ADRESSE, NPT_PAUL);
            nptPersonneVivier('Marie Exemple', '');

            return [[], 1];
        })(),
        'deux candidatures, celle de Marie sans numéro' => (function (): array {
            nptCandidature('Paul Voisin', NPT_ADRESSE, NPT_PAUL);
            nptCandidature('Marie Exemple', NPT_ADRESSE, '');

            return [[], 1];
        })(),
        'candidature de Paul, Marie dans `personnes` au vivier' => (function (): array {
            nptCandidature('Paul Voisin', NPT_ADRESSE, NPT_PAUL);
            nptPersonneVivier('Marie Exemple', NPT_MARIE); // `personnes` à l'adresse demandée : opposé, comme avant

            return [[NPT_MARIE], 1];
        })(),
    };
    $ligne = $geste === 'traitée' ? null : B::file($ws, [], ['prenom' => 'Marie', 'nom' => 'Exemple', 'email' => NPT_ADRESSE, 'telephone' => null, 'fonction' => null]);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $geste === 'traitée' || ($role === 'applicatif' ? B::sousRls($vider) : $vider());
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
    $bilan = nptTraiter($demande, $role);
    expect(DB::table('opt_out')->whereNotNull('phone')->distinct()->pluck('phone')->all())->toBe($opposes)->and($bilan['transmissions_a_verifier'])->toBe($comptes)
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->distinct()->count('scope'))->toBe(2);
})->with(['presse de Paul, candidature de Marie', 'presse de Paul dans un autre espace et à la corbeille, candidature de Marie', 'presse de Paul, candidature de Marie sans numéro', 'presse de Paul, Marie dans `personnes` au vivier', 'deux candidatures, celle de Marie sans numéro', 'candidature de Paul, Marie dans `personnes` au vivier'])
    ->with(['traitée', 'ligne de Marie vidée avant'])->with(['propriétaire', 'applicatif']);

test('presse ou candidature sous une initiale, à son adresse : un doute, compté, pas opposé', function (string $lieu, string $role) {
    $ws = $this->espaces['courant'];
    B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'email' => NPT_ADRESSE, 'person_key' => CleDePersonne::pour(NPT_ADRESSE)]);
    $lieu === 'presse' ? nptJournaliste($ws, 'Z Exemple', NPT_ADRESSE, NPT_PAUL) : nptCandidature('Z Exemple', NPT_ADRESSE, NPT_PAUL);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
})->with(['presse', 'candidature'])->with(['propriétaire', 'applicatif']);

test('ligne vidée : la candidature d’un AUTRE nom à la même adresse ne rend pas le numéro à la personne', function (string $role) {
    nptCandidature('Paul Voisin', NPT_ADRESSE, NPT_PAUL);
    ['ligne' => $ligne] = nptPoser('transmission seule', 'courant', false, false, NPT_PAUL);
    $comptes = [];
    Log::listen(function (MessageLogged $e) use (&$comptes): void {
        $e->message === 'rgpd.transmissions_a_verifier' && $comptes[] = $e->context['transmissions'];
    });
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    expect($comptes)->toBe([1])->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
})->with(['propriétaire', 'applicatif']);

test('candidature trouvée par la seule clé qui vient de son adresse : elle est à elle', function (string $role) {
    $id = nptCandidature('Zoe Exemple', 'ailleurs@example.test', NPT_PAUL);
    B::dans($this->vivier, fn () => DB::table('candidates')->where('id', $id)->update(['email' => null, 'person_key' => CleDePersonne::pour(NPT_ADRESSE)]));
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    nptTraiter($demande, $role);
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->distinct()->count('scope'))->toBe(2);
})->with(['propriétaire', 'applicatif']);

test('fiche presse à la corbeille : son contact relié n’est pas verrouillé ; vivante, il l’est', function (bool $corbeille) {
    $ws = $this->espaces['courant'];
    $contact = B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'email' => 'autre@example.test']);
    nptJournaliste($ws, 'Zoe Exemple', NPT_ADRESSE, NPT_PAUL, $corbeille, $contact);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $verrous = [];
    DB::listen(function ($q) use (&$verrous): void {
        str_ends_with($q->sql, 'AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE') && str_contains($q->sql, 'FROM contacts') && $verrous[] = $q->bindings[1];
    });
    nptTraiter($demande, 'propriétaire');
    expect($verrous)->not->toBe([])->and(in_array('{' . $contact . '}', $verrous, true))->toBe(! $corbeille);
})->with(['corbeille' => true, 'vivante' => false]);

// ── La transmission de la personne disparaît avant le traitement ────────────

/** Marie (ou Paul) n'est connue que par une transmission : vidée à la validation, ou refusée à l'arrivée. Rien ne dira plus son nom. */
function nptEffacerSaTrace(string $geste, ?string $telephone, string $role, string $qui = 'Marie Exemple', string $ou = 'courant'): void
{
    $ws = test()->espaces[$ou];
    [$prenom, $nom] = explode(' ', $qui);
    $marie = ['prenom' => $prenom, 'nom' => $nom, 'email' => NPT_ADRESSE, 'telephone' => $telephone, 'fonction' => null];
    $e = (string) Str::uuid();
    $ligne = $geste === 'vidée' ? B::file($ws, [], $marie) : null;
    $agir = $geste === 'vidée'
        ? fn () => expect(rescue(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, (int) $ligne, (string) test()->par->id), fn (Throwable $e) => $e->motif ?? $e->getMessage(), report: false))->toBe(EnrichissementRefuse::OPPOSEE)
        : fn () => expect(B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, ['event_id' => $e, 'subject_ref' => 'site:transmission:' . $e, 'carnet_ref' => 'site:carnet-interlocuteur:' . $e, 'apporteur_ref' => B::APPORTEUR, 'sequence' => 1768903200001,
            'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false], 'personne' => $marie, 'information_art14' => ['version' => 'information-article-14/v5']])))->toBe('opposee');
    $role === 'applicatif' ? B::sousRls($agir) : $agir();
    expect(json_encode(DB::table('reseau_enrichissements')->pluck('charge')))->not->toContain($prenom);
}

function nptFicheDe(string $nom, string $lieu, string $tel): void
{
    match ($lieu) {
        'presse' => nptJournaliste(test()->espaces['courant'], $nom, NPT_ADRESSE, $tel),
        'presse d’un autre espace' => nptJournaliste(test()->espaces['autre'], $nom, NPT_ADRESSE, $tel),
        'candidature' => nptCandidature($nom, NPT_ADRESSE, $tel),
    };
}

test('sa transmission a disparu avant le traitement : le numéro de l’autre, à la même adresse, reste ouvert et compte', function (string $lieu, string $geste, ?string $sien, string $role) {
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $geste === 'vidée' || DB::table('rgpd_requests')->where('id', $demande)->update(['metadata' => '[]']); // comme une demande de la console, sans détail
    nptEffacerSaTrace($geste, $sien, $role);
    // La demande ne garde que des oui ou non : ni nom, ni coordonnée.
    expect(json_decode((string) DB::table('rgpd_requests')->where('id', $demande)->value('metadata'), true))->toBe(['transmission_videe' => true, 'autre_nom_a_l_adresse' => true]);
    $bilan = nptTraiter($demande, $role);
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse()->and($bilan['transmissions_a_verifier'])->toBe(1)
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->distinct()->count('scope'))->toBe(2);
})->with(['presse', 'presse d’un autre espace', 'candidature'])->with(['vidée', 'refusée à l’arrivée'])->with(['Marie avec numéro' => NPT_MARIE, 'sans numéro' => null])->with(['propriétaire', 'applicatif']);

test('fiche créée après la demande, quand la transmission a disparu : un doute ; antérieure, au seul nom connu : opposée', function (string $lieu, string $geste, bool $apres, string $role) {
    $this->travelTo(now()->subHour());
    $apres || nptFicheDe('Marie Exemple', $lieu, NPT_PAUL);
    $this->travel(10)->minutes();
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    nptEffacerSaTrace($geste, null, $role);
    $this->travel(10)->minutes();
    $apres && nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    $bilan = nptTraiter($demande, $role);
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBe(! $apres)->and($bilan['transmissions_a_verifier'])->toBe($apres ? 1 : 0);
})->with(['presse', 'candidature'])->with(['vidée', 'refusée à l’arrivée'])->with(['après' => true, 'avant' => false])->with(['propriétaire', 'applicatif']);

test('fiche créée après la demande, sans aucune transmission disparue : la règle ordinaire', function (string $lieu) {
    $this->travelTo(now()->subHour());
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $this->travel(10)->minutes();
    nptFicheDe('Zoe Exemple', $lieu, NPT_PAUL);
    expect(nptTraiter($demande, 'applicatif')['transmissions_a_verifier'])->toBe(0)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->distinct()->count('scope'))->toBe(2);
})->with(['presse', 'candidature']);

test('Marie au vivier, connue par sa seule empreinte ou sa seule clé : son nom compte', function (string $par, string $role) {
    nptJournaliste($this->espaces['courant'], 'Paul Voisin', NPT_ADRESSE, NPT_PAUL);
    nptPersonneVivier('Marie Exemple', '');
    B::dans($this->vivier, fn () => DB::table('personnes')->where('last_name', 'Exemple')->update(['email' => null] + ($par === 'clé' ? ['email_hash' => null] : ['person_key' => 'autre-cle'])));
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
})->with(['empreinte', 'clé'])->with(['propriétaire', 'applicatif']);

test('ligne vidée : une candidature à une initiale ne rend pas à la personne un numéro qu’un autre porte', function (string $role) {
    nptCandidature('Z Exemple', NPT_ADRESSE, NPT_PAUL);
    nptPorteur('média', NPT_PAUL, $this->espaces['autre']);
    ['ligne' => $ligne] = nptPoser('transmission seule', 'courant', false, false, NPT_PAUL);
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    expect(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
})->with(['propriétaire', 'applicatif']);

test('deux personnes transmises à la même adresse, vidées l’une après l’autre : aucun des deux numéros n’est opposé', function (bool $marieDAbord, string $ordre, string $role) {
    $ws = $this->espaces['courant'];
    $ligne = fn (string $prenom, string $nom, string $tel): int => B::file($ws, [], ['prenom' => $prenom, 'nom' => $nom, 'email' => NPT_ADRESSE, 'telephone' => $tel, 'fonction' => null]);
    $lignes = [$ligne('Marie', 'Exemple', NPT_MARIE), $ligne('Paul', 'Voisin', NPT_PAUL)];
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $vider = function () use ($ws, $lignes, $marieDAbord): void {
        foreach ($marieDAbord ? $lignes : array_reverse($lignes) as $id) {
            expect(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, $id, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
        }
    };
    $ordre === 'traitée puis vidées' && nptTraiter($demande, $role);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    $ordre === 'vidées puis traitée' && nptTraiter($demande, $role);
    expect(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->exists())->toBeTrue();
})->with(['Marie puis Paul' => true, 'Paul puis Marie' => false])->with(['vidées puis traitée', 'traitée puis vidées'])->with(['propriétaire', 'applicatif']);

/** @return list<int> ce que le journal compte à vérifier pendant ce geste, au vidage (le bilan, lui, ne porte pas l'espace) */
function nptComptes(Closure $geste): array
{
    $n = [];
    $ecoute = true;
    Log::listen(function (MessageLogged $e) use (&$n, &$ecoute): void {
        $ecoute && $e->message === 'rgpd.transmissions_a_verifier' && isset($e->context['workspace_id']) && $n[] = $e->context['transmissions'];
    });
    $geste();
    $ecoute = false;

    return $n;
}

test('Marie disparue, puis Paul refusé à l’arrivée à la même adresse : le numéro de Paul reste ouvert et compte au journal', function (string $geste, string $quand, string $role) {
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $quand === 'avant' && nptTraiter($demande, $role);
    nptEffacerSaTrace($geste, NPT_MARIE, $role);
    $quand === 'entre' && nptTraiter($demande, $role);
    expect(nptComptes(fn () => nptEffacerSaTrace('refusée à l’arrivée', NPT_PAUL, $role, 'Paul Voisin')))->toBe([1]);
    $quand === 'après' && nptTraiter($demande, $role);
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse()->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->exists())->toBeTrue();
})->with(['vidée', 'refusée à l’arrivée'])->with(['avant', 'entre', 'après'])->with(['propriétaire', 'applicatif']);

test('ligne de Paul en file, Marie disparaît, puis la ligne de Paul est vidée : son numéro reste ouvert et compte au journal', function (string $geste, string $quand, string $role) {
    $ws = $this->espaces['courant'];
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $quand === 'avant' && nptTraiter($demande, $role);
    $ligne = B::file($ws, [], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => NPT_ADRESSE, 'telephone' => NPT_PAUL, 'fonction' => null]);
    // Refusée : Marie elle-même, et le numéro de Paul. Vidée : les deux lignes, on ne sait pas laquelle est à la personne qui s'oppose.
    expect(nptComptes(fn () => nptEffacerSaTrace($geste, NPT_MARIE, $role)))->toBe([2])->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
    $bilan = $quand === 'entre' ? nptTraiter($demande, $role) : null;
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    expect(nptComptes(fn () => $role === 'applicatif' ? B::sousRls($vider) : $vider()))->toBe([1]);
    $quand === 'après' && nptTraiter($demande, $role);
    expect(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()->and($bilan['transmissions_a_verifier'] ?? 1)->toBe(1);
})->with(['vidée', 'refusée à l’arrivée'])->with(['avant', 'entre', 'après'])->with(['propriétaire', 'applicatif']);

test('une seconde transmission de la même personne : son nouveau numéro est compté, pas opposé', function (string $role) {
    nptPoser('demande seule', 'courant', false, false, '');
    nptEffacerSaTrace('refusée à l’arrivée', NPT_MARIE, $role);
    expect(nptComptes(fn () => nptEffacerSaTrace('refusée à l’arrivée', NPT_PAUL, $role)))->toBe([1])
        ->and(DB::table('opt_out')->whereNotNull('phone')->distinct()->pluck('phone')->all())->toBe([NPT_MARIE]);
})->with(['propriétaire', 'applicatif']);

test('Marie disparue, un autre nom connu : le numéro d’une fiche à l’adresse, dans un autre espace ou au vivier, reste opposé', function (string $lieu, string $geste, bool $transmis, string $role) {
    $autre = $this->espaces['autre'];
    $lieu === 'contact' ? B::contact($autre, B::fiche($autre), ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => NPT_ADRESSE, 'phone' => NPT_PAUL, 'person_key' => CleDePersonne::pour(NPT_ADRESSE)]) : nptPersonneVivier('Paul Voisin', NPT_PAUL);
    $transmis && B::file($autre, [], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => NPT_ADRESSE, 'telephone' => '06 00 00 00 20', 'fonction' => null]);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    nptEffacerSaTrace($geste, null, $role);
    nptTraiter($demande, $role);
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->distinct()->count('scope'))->toBe(2);
})->with(['contact', 'personnes au vivier'])->with(['vidée', 'refusée à l’arrivée'])->with(['fiche seule' => false, 'transmise aussi' => true])->with(['propriétaire', 'applicatif']);

test('deux transmissions de Marie, seul nom connu, l’une vidée avant le traitement : le numéro de l’autre est opposé, rien à vérifier', function (string $role) {
    $ws = $this->espaces['courant'];
    $marie = ['prenom' => 'Marie', 'nom' => 'Exemple', 'email' => NPT_ADRESSE, 'fonction' => null];
    B::file($ws, [], $marie + ['telephone' => NPT_MARIE]);
    $ligne = B::file($ws, [], $marie + ['telephone' => null]);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(0)->and(DB::table('opt_out')->where('phone', NPT_MARIE)->distinct()->count('scope'))->toBe(2);
})->with(['propriétaire', 'applicatif']);

/** Une ligne vidée comme le faisait un refus à la validation : depuis le 28/12, l'opposition l'a déjà mise de côté sans la vider, mais des lignes vides restent en base. */
function nptVider(string $ws, int $id): void
{
    $carnet = json_decode(B::lire($ws, 'reseau_enrichissements', ['id' => $id])->charge, true)['carnet_ref'] ?? null;
    B::dans($ws, fn (): bool => app(AppliquerEnrichissement::class)->ecarter($ws, $id, $carnet));
}

/** Une opposition connue à l'adresse partagée, sans demande à ce nom dans l'espace courant : rien n'y retient qu'une transmission a disparu. */
function nptOpposerSansDemande(string $cas, string $role): void
{
    [$ws, $autre] = [test()->espaces['courant'], test()->espaces['autre']];
    $deposer = fn (string $espace, string $email): int => (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => $espace, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $email, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    if ($cas === 'adresse liée') { // la même personne, transmise à deux adresses : elle s'oppose à l'autre, et ses deux lignes sont vidées
        $lignes = array_map(fn (string $email): int => B::file($ws, [], ['email' => $email, 'telephone' => '+33600000030'] + NPT_ZOE), ['premiere@example.test', NPT_ADRESSE]);
        nptTraiter($deposer($ws, 'premiere@example.test'), $role);
        $vider = fn () => array_map(fn (int $id) => nptVider($ws, $id), $lignes);
        $role === 'applicatif' ? B::sousRls($vider) : $vider();
    } elseif ($cas === 'demande dans un autre espace') {
        $demande = $deposer($autre, NPT_ADRESSE);
        nptAller('autre');
        nptTraiter($demande, $role);
        nptAller('courant');
    } else {
        nptMettreALEcart('courant');
    }
}

/** L'opérateur change d'espace. */
function nptAller(string $ou): void
{
    test()->par->forceFill(['current_workspace_id' => test()->espaces[$ou]])->save();
    setPermissionsTeamId(test()->espaces[$ou]);
    test()->par->unsetRelation('roles')->assignRole('owner');
}

/** Une personne sans nom, à l'adresse partagée, mise à l'écart dans cet espace ; `false` : connue, mais elle n'a rien refusé. */
function nptMettreALEcart(string $ou, bool $opposee = true): void
{
    $ws = test()->espaces[$ou];
    B::dans($ws, fn () => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => CleDePersonne::pour(NPT_ADRESSE), 'email' => NPT_ADRESSE, 'email_hash' => ListeSuppression::empreinte(NPT_ADRESSE), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent'] + ($opposee ? ['opposition_at' => now(), 'opposition_motif' => 'gdpr_art21'] : [])));
}

test('adresse opposée sans demande où le noter : Marie puis Paul refusés à l’arrivée, aucun des deux numéros n’est opposé, chacun compte au journal', function (string $cas, string $role) {
    nptOpposerSansDemande($cas, $role);
    foreach (['Marie Exemple' => NPT_MARIE, 'Paul Voisin' => NPT_PAUL] as $qui => $tel) {
        expect(nptComptes(fn () => nptEffacerSaTrace('refusée à l’arrivée', $tel, $role, $qui)))->toBe([1])->and(DB::table('opt_out')->whereIn('phone', [NPT_MARIE, NPT_PAUL])->exists())->toBeFalse();
    }
})->with(['adresse liée', 'demande dans un autre espace', '`personnes` sans nom, mise à l’écart'])->with(['propriétaire', 'applicatif']);

test('Marie disparue, un autre nom connu : numéro de la transmission restante, écrit au format national, compté ; sur une fiche reliée, opposé', function (string $cas, string $role) {
    $ws = $this->espaces['courant'];
    $cas === 'fiche reliée'
        ? nptPoser('fiche reliée', 'courant', false, false, NPT_PAUL)
        : B::file($ws, [], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => NPT_ADRESSE, 'telephone' => '06 00 00 00 20', 'fonction' => null]);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    nptEffacerSaTrace('refusée à l’arrivée', null, $role);
    $bilan = nptTraiter($demande, $role);
    expect(DB::table('opt_out')->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN ('0600000020', '33600000020')")->exists())->toBe($cas === 'fiche reliée')->and($bilan['transmissions_a_verifier'])->toBe($cas === 'fiche reliée' ? 0 : 1);
})->with(['format national', 'fiche reliée'])->with(['propriétaire', 'applicatif']);

test('demande déposée après que Marie a disparu d’une adresse déjà opposée : la fiche de Paul est un doute, compté', function (string $cas, string $lieu, string $role) {
    nptOpposerSansDemande($cas, $role);
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    nptEffacerSaTrace('refusée à l’arrivée', null, $role);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
})->with(['adresse liée', 'demande dans un autre espace', '`personnes` sans nom, mise à l’écart'])->with(['presse', 'candidature'])->with(['propriétaire', 'applicatif']);

test('demande déposée après la disparition de Marie, puis Paul arrive ou sa ligne est vidée : son numéro reste ouvert et compte au journal', function (string $cas, string $suite, bool $traitee, string $role) {
    $ws = $this->espaces['courant'];
    nptOpposerSansDemande($cas, $role);
    $ligne = $suite === 'vidée' ? B::file($ws, [], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => NPT_ADRESSE, 'telephone' => null, 'fonction' => null]) : null;
    nptEffacerSaTrace('refusée à l’arrivée', NPT_MARIE, $role);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    if ($ligne !== null) { // le numéro de Paul n'est connu qu'ensuite : la ligne reste en file, seule
        B::dans($ws, fn () => DB::update("UPDATE reseau_enrichissements SET charge = jsonb_set(charge, '{personne,telephone}', to_jsonb(?::text)) WHERE id = ?", [NPT_PAUL, $ligne]));
    }
    $traitee && nptTraiter($demande, $role);
    $vider = fn () => rescue(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, (int) $ligne, (string) $this->par->id), fn () => null, report: false);
    $comptes = nptComptes(fn () => $ligne === null ? nptEffacerSaTrace('refusée à l’arrivée', NPT_PAUL, $role, 'Paul Voisin') : ($role === 'applicatif' ? B::sousRls($vider) : $vider()));
    expect($comptes)->toBe([1])->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
})->with(['adresse liée', 'demande dans un autre espace', '`personnes` sans nom, mise à l’écart'])->with([['arrivée', false], ['arrivée', true], ['vidée', false]])->with(['propriétaire', 'applicatif']);

test('adresse déjà fermée pour une autre raison : Marie y disparaît, une demande est déposée, puis Paul arrive ; son numéro reste ouvert et compte au journal', function (string $cas, bool $traitee, string $role) {
    $empreinte = ListeSuppression::empreinte(NPT_ADRESSE);
    $fermer = fn (string $source, string $raison, array $portees) => array_map(fn (string $portee) => DB::table('opt_out')->insert(['scope' => $portee, 'email_hash' => $empreinte, 'source' => $source, 'reason' => $raison, 'created_at' => now()->subDay()]), $portees);
    match ($cas) {
        'désinscription' => $fermer('desinscription_lien', 'unsubscribe', ['business']),
        'STOP dans cet espace' => DB::table('envoi_oppositions')->insert(['workspace_id' => $this->espaces['courant'], 'canal' => 'page', 'empreinte_adresse' => $empreinte,
            'lien_id' => DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $this->espaces['courant'], 'empreinte_adresse' => $empreinte])]),
        'plainte' => DB::table('email_suppressions')->insert(['email_hash' => $empreinte, 'reason' => 'complaint', 'source' => 'test']),
        'deux portées, demande traitée dans un autre espace' => $fermer('desinscription_lien', 'unsubscribe', ['business', 'vivier']),
        'effacement' => $fermer('gdpr_erasure', 'gdpr_art17', ['business', 'vivier']), // seule la date de l'inscription le dit : {@see StatutOpposition} l'écarte ici
    };
    str_contains($cas, 'autre espace') && nptOpposerSansDemande('demande dans un autre espace', $role);
    nptEffacerSaTrace('refusée à l’arrivée', NPT_MARIE, $role);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    $this->travel(1)->minutes(); // traitée dans la seconde de son dépôt, la demande passerait pour postérieure à sa propre inscription au registre
    $traitee && nptTraiter($demande, $role);
    expect(nptComptes(fn () => nptEffacerSaTrace('refusée à l’arrivée', NPT_PAUL, $role, 'Paul Voisin')))->toBe([1])
        ->and(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse();
})->with(['désinscription', 'STOP dans cet espace', 'plainte', 'deux portées, demande traitée dans un autre espace', 'effacement'])->with(['traitée' => true, 'en attente' => false])->with(['propriétaire', 'applicatif']);

test('Marie disparue dans un AUTRE espace, demande traitée ici : la fiche de Paul est un doute, compté, sous les deux rôles', function (string $cas, string $lieu, bool $apres, string $role) {
    $this->travelTo(now()->subHour());
    $apres || nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    $cas === 'mise à l’écart là-bas' ? nptMettreALEcart('autre') : DB::table('rgpd_requests')->insert(['workspace_id' => $this->espaces['autre'], 'type' => 'opposition', 'status' => 'pending', 'subject_email' => NPT_ADRESSE, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    nptEffacerSaTrace('refusée à l’arrivée', null, $role, ou: 'autre');
    $this->travel(10)->minutes();
    $apres && nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
})->with(['mise à l’écart là-bas', 'demande en attente là-bas'])->with(['presse', 'candidature'])->with(['fiche antérieure' => false, 'fiche créée après' => true])->with(['propriétaire', 'applicatif']);

test('Zoe, seul nom connu, déjà mise à l’écart : le numéro de sa fiche, que sa transmission donne aussi, reste opposé', function (string $lieu, string $ou, string $role) {
    nptFicheDe('Zoe Exemple', $lieu, NPT_PAUL);
    nptPorteur('média', NPT_PAUL, $this->espaces['autre']);
    B::file($this->espaces['courant'], [], ['telephone' => '06 00 00 00 20'] + NPT_ZOE);
    nptMettreALEcart($ou);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(0)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->distinct()->count('scope'))->toBe(2);
})->with(['presse', 'candidature'])->with(['courant', 'autre'])->with(['propriétaire', 'applicatif']);

test('adresse seulement désinscrite, ou connue sans refus : la fiche presse de la personne reste opposée', function (string $cas, string $role) {
    nptFicheDe('Zoe Exemple', 'presse', NPT_PAUL);
    $cas === 'désinscrite' ? DB::table('opt_out')->insert(['scope' => 'lettre', 'email_hash' => ListeSuppression::empreinte(NPT_ADRESSE), 'source' => 'test', 'reason' => 'desinscription', 'created_at' => now()->subDay()]) : nptMettreALEcart('courant', opposee: false);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(0)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->distinct()->count('scope'))->toBe(2);
})->with(['désinscrite', 'connue sans refus'])->with(['propriétaire', 'applicatif']);

/** Zoe, transmise à une adresse à elle et à l'adresse partagée, s'oppose à la première : ses deux lignes sont vidées, l'adresse partagée n'est pas fermée. */
function nptZoeDisparaitDeLAdressePartagee(string $role): void
{
    $ws = test()->espaces['courant'];
    $lignes = array_map(fn (string $email): int => B::file($ws, [], ['email' => $email, 'telephone' => '+33600000030'] + NPT_ZOE), ['premiere@example.test', NPT_ADRESSE]);
    nptTraiter((int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'premiere@example.test', 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]), $role);
    $vider = fn () => array_map(fn (int $id) => nptVider($ws, $id), $lignes);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
}

test('Zoe s’oppose à une adresse, ses lignes sont vidées, puis elle s’oppose à l’adresse partagée : la fiche de Paul est un doute, compté', function (string $lieu, string $role) {
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    nptZoeDisparaitDeLAdressePartagee($role);
    expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->exists())->toBeFalse();
    $gardees = json_encode(DB::table('reseau_enrichissements')->pluck('charge'));
    expect($gardees)->not->toContain('Zoe')->not->toContain('Paul')->not->toContain('@')->not->toContain('0000'); // un numéro interne de fiche, rien d'autre
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
})->with(['presse', 'presse d’un autre espace', 'candidature'])->with(['propriétaire', 'applicatif']);

test('la même chose, le vidage à 3 mois passé entre les deux : la fiche de Paul reste un doute, son numéro n’est pas opposé', function (string $lieu, string $role) {
    $ws = $this->espaces['courant'];
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    nptZoeDisparaitDeLAdressePartagee($role);
    $lire = fn (): array => DB::table('reseau_enrichissements')->where('workspace_id', $ws)->where('statut', 'opposee')->orderBy('id')->get()->all();
    $avant = $lire();
    $temoin = B::file($ws, ['statut' => 'refusee', 'decidee_par' => $this->par->id, 'decidee_le' => now()], null); // échue elle aussi : le vidage a bien travaillé
    config(['crm.purges_enabled' => true]);
    $this->travel(4)->months();
    $passer = fn (): array => app(DureesTransmissions::class)->passer($ws, true);
    $n = $role === 'applicatif' ? B::sousRls($passer) : $passer();
    $apres = $lire();
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse()
        ->and($n)->toBe(['validees' => 0, 'refusees' => 1, 'opposees' => 0, 'journal' => 0, 'gardees' => 0])->and($apres)->toEqual($avant)
        ->and(json_encode(array_column($avant, 'charge')))->toContain('fiches_d_un_autre_nom')->and(B::lire($ws, 'reseau_enrichissements', ['id' => $temoin])->charge)->toBe('{}');
})->with(['presse', 'presse d’un autre espace', 'candidature'])->with(['propriétaire', 'applicatif']);

test('ligne de Zoe refusée ou validée, vidée à l’échéance, puis elle s’oppose : la fiche de Paul, à la même adresse, est un doute, son numéro n’est pas opposé', function (string $statut, string $lieu, bool $videe, string $role) {
    $ws = $this->espaces['courant'];
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    $id = B::file($ws, ['statut' => $statut, 'decidee_par' => $this->par->id, 'decidee_le' => now()], ['telephone' => '+33600000030'] + NPT_ZOE);
    if ($videe) {
        config(['crm.purges_enabled' => true]);
        $this->travel(13)->months();
        $passer = fn (): array => app(DureesTransmissions::class)->passer($ws, true);
        $n = $role === 'applicatif' ? B::sousRls($passer) : $passer();
        $charge = B::lire($ws, 'reseau_enrichissements', ['id' => $id])->charge;
        expect($n['validees'] + $n['refusees'])->toBe(1)->and($n['gardees'])->toBe(0)->and($charge)->not->toMatch('/Zoe|Exemple|Paul|@|0000/');
    }
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    // Pas vidée, la transmission de Zoe peut elle aussi compter ; dans tous les cas la fiche de Paul compte.
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual($videe ? 1 : 2)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
    if ($videe) {
        $photo = B::photo($ws);
        expect(app(DureesTransmissions::class)->passer($ws, true)['refusees'])->toBe(0)->and(B::photo($ws))->toBe($photo); // rejouable
    }
})->with(['refusee', 'validee'])->with(['presse', 'presse d’un autre espace', 'candidature'])->with(['vidée' => true, 'témoin, pas vidée' => false])->with(['propriétaire', 'applicatif']);

/** @return array{siens: bool, autre: bool, compte: int} le numéro de la fiche est-il opposé, celui de l'autre fiche aussi, et combien reste à vérifier */
function nptLigneCorrigee(array $recue, array $corrigee, string $lieu, bool $videe, string $role, ?string $autre = null, string $fiche = 'Zoe Exemple'): array
{
    $ws = test()->espaces['courant'];
    nptFicheDe($fiche, $lieu, NPT_PAUL);
    $autre === null || nptFicheDe($autre, 'presse d’un autre espace', NPT_MARIE);
    $id = B::file($ws, ['statut' => 'refusee', 'decidee_par' => (string) test()->par->id, 'decidee_le' => '2025-01-01 12:00:00', 'updated_at' => '2025-01-01 12:00:00'], $recue + NPT_ZOE + ['telephone' => null]);
    B::dans($ws, fn () => DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE id = ?', [json_encode(['personne_corrigee' => $corrigee + NPT_ZOE + ['telephone' => null]]), $id]));
    if ($videe) {
        config(['crm.purges_enabled' => true]);
        $vider = fn () => app(DureesTransmissions::class)->passer($ws, true);
        expect(($role === 'applicatif' ? B::sousRls($vider) : $vider())['refusees'])->toBe(1);
        expect(B::lire($ws, 'reseau_enrichissements', ['id' => $id])->charge)->not->toMatch('/Zoe|example\.test/');
    }
    $compte = nptTraiter(nptPoser('demande seule', 'courant', false, false, '')['demande'], $role)['transmissions_a_verifier'];
    $oppose = fn (string $tel): bool => DB::table('opt_out')->where('phone', $tel)->exists();

    return ['siens' => $oppose(NPT_PAUL), 'autre' => $oppose(NPT_MARIE), 'compte' => $compte];
}

test('nom corrigé puis ligne vidée : le numéro de la personne est opposé, comme si la ligne n’était pas vidée', function (string $lieu, bool $videe, string $role) {
    expect(nptLigneCorrigee(['nom' => 'Exmeple'], [], $lieu, $videe, $role))->toBe(['siens' => true, 'autre' => false, 'compte' => 0]);
})->with(['presse', 'presse d’un autre espace', 'candidature'])->with(['vidée' => true, 'témoin, pas vidée' => false])->with(['propriétaire', 'applicatif']);

test('nom corrigé, et une fiche d’un nom que la ligne ne porte pas : elle reste un doute, rien n’est opposé', function (string $role) {
    expect(nptLigneCorrigee(['nom' => 'Exmeple'], [], 'presse', true, $role, 'Paul Voisin'))->toBe(['siens' => false, 'autre' => false, 'compte' => 2]);
})->with(['propriétaire', 'applicatif']);

test('ligne reçue au nom de Paul puis corrigée en Zoe : la seule fiche de Paul reste un doute, vidée ou non', function (string $lieu, bool $videe, string $role) {
    expect(nptLigneCorrigee(['prenom' => 'Paul', 'nom' => 'Voisin'], [], $lieu, $videe, $role, fiche: 'Paul Voisin'))->toBe(['siens' => false, 'autre' => false, 'compte' => $videe || $lieu === 'candidature' ? 1 : 2]); // avec une fiche presse, la ligne encore là compte aussi
})->with(['presse', 'presse d’un autre espace', 'candidature'])->with(['vidée' => true, 'témoin, pas vidée' => false])->with(['propriétaire', 'applicatif']);

test('la même ligne, et la seule fiche de Zoe : son numéro est opposé, vidée ou non', function (bool $videe) {
    expect(nptLigneCorrigee(['prenom' => 'Paul', 'nom' => 'Voisin'], [], 'presse', $videe, 'applicatif'))->toBe(['siens' => true, 'autre' => false, 'compte' => 0]);
})->with(['vidée' => true, 'témoin, pas vidée' => false]);

test('fiche restée à l’orthographe reçue, avant correction : même réponse, vidée ou non', function (bool $videe) {
    expect(nptLigneCorrigee(['nom' => 'Exmeple'], [], 'presse', $videe, 'applicatif', fiche: 'Zoe Exmeple'))->toBe(['siens' => false, 'autre' => false, 'compte' => $videe ? 1 : 2]);
})->with(['vidée' => true, 'témoin, pas vidée' => false]);

test('nom ET adresse corrigés : à l’ancienne adresse, le nom exact reste un doute, vidée ou non', function (bool $videe) {
    expect(nptLigneCorrigee(['nom' => 'Exmeple'], ['email' => 'corrigee@example.test'], 'presse', $videe, 'applicatif')['siens'])->toBeFalse();
})->with(['vidée' => true, 'témoin, pas vidée' => false]);

test('un carnet passé de Paul à Zoe, à la même adresse : la ligne de Zoe vidée note encore la fiche de Paul', function (string $role) {
    $ws = $this->espaces['courant'];
    nptFicheDe('Paul Voisin', 'presse', NPT_PAUL);
    $paul = B::file($ws, ['statut' => 'annulee'], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => NPT_ADRESSE, 'telephone' => null]);
    $zoe = B::file($ws, [], ['telephone' => '+33600000030'] + NPT_ZOE);
    B::dans($ws, fn () => DB::update("UPDATE reseau_enrichissements SET charge = charge || jsonb_build_object('carnet_ref', (SELECT charge ->> 'carnet_ref' FROM reseau_enrichissements WHERE id = ?)) WHERE id = ?", [$paul, $zoe]));
    DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33600000030', 'source' => 'test', 'reason' => 'test', 'created_at' => now()]);
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, $zoe, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    expect(json_decode(B::lire($ws, 'reseau_enrichissements', ['id' => $zoe])->charge, true))->toBe(['fiches_d_un_autre_nom' => ['presse:' . DB::table('journalists')->value('id')]]);
})->with(['propriétaire', 'applicatif']);

test('la même chose, et Paul reçoit ensuite une seconde fiche : toutes ses fiches sont un doute', function (string $lieu, string $role) {
    nptFicheDe('Paul Voisin', 'presse', NPT_MARIE);
    nptZoeDisparaitDeLAdressePartagee($role);
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(2)->and(DB::table('opt_out')->whereIn('phone', [NPT_PAUL, NPT_MARIE])->exists())->toBeFalse();
})->with(['presse d’un autre espace', 'candidature'])->with(['propriétaire', 'applicatif']);

test('Zoe refusée à l’arrivée pour son seul numéro, puis elle s’oppose à l’adresse : la fiche de Paul, déjà là, est un doute, compté', function (string $lieu, string $role) {
    nptFicheDe('Paul Voisin', $lieu, NPT_PAUL);
    DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33600000030', 'source' => 'test', 'reason' => 'test', 'created_at' => now()]);
    nptEffacerSaTrace('refusée à l’arrivée', '+33600000030', $role, 'Zoe Exemple');
    $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
    expect(nptTraiter($demande, $role)['transmissions_a_verifier'])->toBe(1)->and(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeFalse();
})->with(['presse', 'candidature'])->with(['propriétaire', 'applicatif']);

// TROU DÉCLARÉ : ce test fige une limite connue, PAS une règle. S'il rougit parce que le numéro de Paul n'est plus opposé, tant mieux : l'inverser.
// Zoe a disparu d'une adresse encore ouverte ; Paul n'y arrive qu'ensuite. La ligne vidée ne retient que les fiches qui existaient déjà : retenir l'adresse
// elle-même garderait une donnée de la personne. `main` n'oppose pas ce numéro.
test('TROU DÉCLARÉ : Zoe disparue d’une adresse encore ouverte, Paul y arrive ensuite et passe pour le seul connu', function (string $cas, string $role) {
    $ws = $this->espaces['courant'];
    if (str_starts_with($cas, 'fiche de Paul')) {
        nptFicheDe('Paul Voisin', 'presse', NPT_MARIE);
        nptZoeDisparaitDeLAdressePartagee($role);
        $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
        nptEffacerSaTrace('refusée à l’arrivée', NPT_PAUL, $role, 'Paul Voisin');
    } else { // la ligne de Zoe n'est reliée à rien : son numéro est refusé, l'adresse reste ouverte
        $ligne = B::file($ws, [], ['email' => NPT_ADRESSE, 'telephone' => '+33600000030'] + NPT_ZOE);
        DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33600000030', 'source' => 'test', 'reason' => 'test', 'created_at' => now()]);
        $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($ws, $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
        $role === 'applicatif' ? B::sousRls($vider) : $vider();
        str_contains($cas, 'fiche') && nptFicheDe('Paul Voisin', 'presse', NPT_PAUL);
        $demande = nptPoser('demande seule', 'courant', false, false, '')['demande'];
        str_contains($cas, 'fiche') || nptEffacerSaTrace('refusée à l’arrivée', NPT_PAUL, $role, 'Paul Voisin');
    }
    nptTraiter($demande, $role);
    expect(DB::table('opt_out')->where('phone', NPT_PAUL)->exists())->toBeTrue();
})->with(['fiche de Paul, puis il arrive', 'sans rien, puis fiche', 'sans rien, puis il arrive'])->with(['propriétaire', 'applicatif']);
