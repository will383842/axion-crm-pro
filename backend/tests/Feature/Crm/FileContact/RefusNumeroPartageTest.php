<?php

use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Rgpd\SiteGdprService;
use App\Http\Controllers\Api\RgpdRequestsController;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15 — un refus marque la personne qui refuse, jamais ses collègues au même standard. Données fictives. */
const RNP_STANDARD = '01 99 00 00 70';

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.ingest.business_workspace' => 'axion-ia']);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    Queue::fake();
    $this->ws = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'Rnp'])->id);
});

function rnpSociete(array $champs = []): int
{
    return DB::table('companies')->insertGetId($champs + ['workspace_id' => test()->ws, 'denomination' => 'Fictive', 'siren' => (string) random_int(100000000, 999999999)]);
}

/** Une fiche dans sa propre entreprise : `lettre` donne le nom, l'adresse et la clé de la personne. */
function rnpFiche(string $lettre, ?string $telephone, array $champs = []): int
{
    $ws = $champs['workspace_id'] ?? test()->ws;

    return DB::table('contacts')->insertGetId($champs + ['workspace_id' => $ws, 'company_id' => rnpSociete(['workspace_id' => $ws]), 'first_name' => $lettre, 'last_name' => 'Fictif', 'phone' => $telephone,
        'email' => strtolower($lettre) . '@fictive.example.invalid', 'person_key' => 'p-' . $lettre, 'legal_basis' => 'legitimate_interest_b2b']);
}

/** @param  list<int>  $fiches */
function rnpMarquees(array $fiches): array
{
    return array_map(static fn (int $id): bool => DB::table('contacts')->where('id', $id)->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->exists(), $fiches);
}

function rnpEtat(int $fiche): string
{
    return (new StatutTelephone)->pourContacts(test()->ws, [$fiche])[$fiche];
}

function rnpJournaliste(array $champs): int
{
    $media = DB::table('media')->insertGetId(['workspace_id' => test()->ws, 'name' => 'Media fictif', 'media_type' => 'presse_quotidien', 'media_family' => 'editorial', 'source' => 'cppap', 'enrich_status' => 'pending']);

    return DB::table('journalists')->insertGetId($champs + ['workspace_id' => test()->ws, 'first_name' => 'A', 'last_name' => 'Fictif', 'media_id' => $media, 'source' => 'wikidata']);
}

function rnpProspect(array $champs): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => test()->ws, 'domaine' => substr($id, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes')->insert($champs + ['id' => $id, 'workspace_id' => test()->ws, 'site_id' => $id, 'url' => "https://annuaire.exemple.test/{$id}", 'moteur' => 'http', 'telephone' => '+33199000070']);

    return $id;
}

/** La personne A refuse, par la voie donnée. */
function rnpRefuser(string $voie, int $contact): void
{
    match ($voie) {
        'journaliste relié' => LienJournalisteContact::opposer(rnpJournaliste(['contact_id' => $contact, 'last_name' => 'Autre graphie', 'phone' => RNP_STANDARD])),
        'journaliste non relié' => LienJournalisteContact::opposer(rnpJournaliste(['phone' => RNP_STANDARD])),
        'demande RGPD, console' => app(GdprErasureService::class)->erase('a@fictive.example.invalid', RNP_STANDARD),
        'demande RGPD, console, sans numéro' => app(GdprErasureService::class)->erase('a@fictive.example.invalid'),
        'demande RGPD, site' => app(SiteGdprService::class)->erase('p-A', 'a@fictive.example.invalid'),
        'opt_out' => app(DeduplicationService::class)->addOptOut('a@fictive.example.invalid', RNP_STANDARD, 'test'),
        'opt_out par empreinte' => app(DeduplicationService::class)->addOptOutParEmpreinte(ListeSuppression::empreinte('a@fictive.example.invalid'), RNP_STANDARD, 'test'),
        'prospect apporteur, par son nom' => EcritureProspect::opposer(test()->ws, rnpProspect(['nom' => 'FICTIF A']), 'appel'),
        'prospect apporteur, par son adresse' => EcritureProspect::opposer(test()->ws, rnpProspect(['email_empreinte' => ListeSuppression::empreinte('a@fictive.example.invalid')]), 'sms'),
    };
}

// ── 1. Numéro partagé ───────────────────────────────────────────────────────

test('standard porté par A, B et C : le refus de A marque toutes ses fiches, jamais B ni C, et le portable de B reste ouvert', function (string $voie) {
    $a = rnpFiche('A', RNP_STANDARD);
    $siennes = [$a, rnpFiche('A', '06 99 00 00 71', ['email' => null, 'deleted_at' => now()])];
    $autres = [rnpFiche('B', '+33 1 99 00 00 70'), $portable = rnpFiche('B', '06 99 00 00 72', ['email' => null]), rnpFiche('C', '01 99 00 00 69 / 70')];
    rnpRefuser($voie, $a);

    expect(rnpMarquees($siennes))->toBe([true, true])->and(rnpMarquees($autres))->toBe([false, false, false])->and(rnpEtat($portable))->toBe('ouvert')->and(rnpEtat($siennes[1]))->toBe('oppose');
    if (preg_match('/site|sans numéro|prospect/', $voie) !== 1) { // le numéro donné reste inscrit et fermé ; celui d'un prospect reste sur sa fiche collectée
        expect(rnpEtat($autres[0]))->toBe('oppose');
    }
})->with(['journaliste relié', 'journaliste non relié', 'demande RGPD, console', 'demande RGPD, console, sans numéro', 'demande RGPD, site', 'opt_out', 'opt_out par empreinte', 'prospect apporteur, par son nom', 'prospect apporteur, par son adresse']);

test('numéro donné seul : partagé, il ferme sans marquer personne ; porté par une seule personne, elle est marquée', function (string $voie, string $cas) {
    $fiches = match ($cas) {
        'deux personnes' => [rnpFiche('A', RNP_STANDARD), rnpFiche('B', RNP_STANDARD)],
        'téléphone d’une entreprise' => [rnpFiche('A', RNP_STANDARD, ['company_id' => rnpSociete(['phone' => '0199000070'])])],
        'canal d’une entreprise' => [rnpFiche('A', RNP_STANDARD, ['company_id' => rnpSociete(['signals' => '{"contact_channels":{"phones":["+33 1 99 00 00 70"]}}'])])],
        'deux fiches, même clé' => [rnpFiche('A', RNP_STANDARD), rnpFiche('Zoe', RNP_STANDARD, ['email' => null, 'person_key' => 'p-A'])],
        'deux fiches, même adresse, sans clé' => [rnpFiche('A', RNP_STANDARD, ['person_key' => null]), rnpFiche('Zoe', RNP_STANDARD, ['email' => 'A@fictive.example.invalid', 'person_key' => null])],
        'deux fiches, même nom, sans clé' => [rnpFiche('A', RNP_STANDARD, ['person_key' => null]), rnpFiche('A', RNP_STANDARD, ['email' => null, 'person_key' => null])],
        'personne sans clé ni adresse' => [rnpFiche('A', RNP_STANDARD, ['person_key' => null, 'email' => null])],
    };
    $voie === 'registre' ? (new OppositionParCanal)->inscrireTelephone($this->ws, RNP_STANDARD, 'test', 'test') : app(DeduplicationService::class)->addOptOut(null, RNP_STANDARD, 'test');
    $partage = in_array($cas, ['deux personnes', 'téléphone d’une entreprise', 'canal d’une entreprise', 'deux fiches, même adresse, sans clé'], true); // deux noms : un doute

    expect(rnpMarquees($fiches))->each->toBe(! $partage)->and(array_map(rnpEtat(...), $fiches))->each->toBe('oppose');
})->with(['registre', 'opt_out'])->with(['deux personnes', 'téléphone d’une entreprise', 'canal d’une entreprise', 'deux fiches, même clé', 'deux fiches, même adresse, sans clé', 'deux fiches, même nom, sans clé', 'personne sans clé ni adresse']);

test('la personne connue est marquée même sans numéro, même à la corbeille ; `opt_out` la suit dans chaque espace', function () {
    $relie = rnpFiche('A', null, ['email' => null, 'person_key' => null, 'deleted_at' => now()]);
    LienJournalisteContact::opposer(rnpJournaliste(['contact_id' => $relie]));
    $ailleurs = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rnp-autre', 'name' => 'Autre'])->id;
    $dLa = rnpFiche('D', '01 99 00 00 75', ['workspace_id' => $ailleurs]);
    $voisin = rnpFiche('E', RNP_STANDARD, ['workspace_id' => $ailleurs]);
    $ici = rnpFiche('D', RNP_STANDARD);
    app(DeduplicationService::class)->addOptOut('d@fictive.example.invalid', RNP_STANDARD, 'test');

    expect(rnpMarquees([$relie, $dLa, $ici, $voisin]))->toBe([true, true, true, false]);
});

test('`opt_out` sans identité : un numéro partagé entre deux espaces ne marque personne', function () {
    $ailleurs = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rnp-autre', 'name' => 'Autre'])->id;
    $fiches = [rnpFiche('A', RNP_STANDARD), rnpFiche('B', RNP_STANDARD, ['workspace_id' => $ailleurs])];
    app(DeduplicationService::class)->addOptOut(null, RNP_STANDARD, 'test');

    expect(rnpMarquees($fiches))->toBe([false, false]);
});

test('désinscription d’un e-mail seul : aucun refus d’appel', function () {
    $a = rnpFiche('A', RNP_STANDARD);
    app(DeduplicationService::class)->addOptOut('a@fictive.example.invalid', null, 'campagne', 'unsubscribe', ['business']);

    expect(rnpMarquees([$a]))->toBe([false])->and(rnpEtat($a))->toBe('ouvert');
});

test('prospect apporteur : sa fiche contact est marquée, même sans clé d’empreinte', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $a = rnpFiche('A', RNP_STANDARD);
    EcritureProspect::opposer($this->ws, rnpProspect([]), 'appel');

    expect(rnpMarquees([$a]))->toBe([true]);
});

test('art. 21 depuis la console : la personne est marquée, pas son collègue au même standard', function () {
    $fiches = [rnpFiche('A', RNP_STANDARD), rnpFiche('B', RNP_STANDARD)];
    (new ReflectionMethod(RgpdRequestsController::class, 'executerOpposition'))->invoke(app(RgpdRequestsController::class), 'a@fictive.example.invalid', true);

    expect(rnpMarquees($fiches))->toBe([true, false]);
});

// ── 2. et 3. Journal, concurrence, ordre des verrous ────────────────────────

test('état illisible : l’erreur est journalisée, sans aucun numéro', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $a = rnpFiche('A', RNP_STANDARD);
    $journal = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journal): void {
        $journal .= $m->level . $m->message . json_encode($m->context);
    });
    expect(rnpEtat($a))->toBe('inconnu')->and($journal)->toContain('error')->toContain('état du téléphone illisible')->toContain('RuntimeException')->not->toContain('99 00 00 70')->not->toContain('99000070');

    $journal = '';
    DB::statement('ALTER TABLE contacts RENAME COLUMN person_key TO illisible');
    expect(rnpEtat($a))->toBe('inconnu')->and($journal)->toContain('42703')->not->toContain('99000070');
});

test('interblocage pendant la marque : l’erreur remonte sans aucune coordonnée, l’opposition n’est jamais perdue en silence', function () {
    rnpFiche('A', RNP_STANDARD);
    DB::unprepared("CREATE FUNCTION pg_temp.rnp_blocage() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END \$\$;
        CREATE TRIGGER rnp_blocage BEFORE UPDATE ON contacts FOR EACH ROW EXECUTE FUNCTION pg_temp.rnp_blocage()");

    $erreur = rescue(fn () => DB::transaction(fn () => app(DeduplicationService::class)->addOptOut('a@fictive.example.invalid', RNP_STANDARD, 'test')), fn (Throwable $e): Throwable => $e, report: false);
    expect($erreur)->toBeInstanceOf(PDOException::class)->and($erreur->getMessage())->toContain('deadlock detected');
    for ($e = $erreur; $e !== null; $e = $e->getPrevious()) { // l'appelant la journalise : ni numéro ni adresse
        expect($e->getMessage())->not->toContain('99 00 00 70')->not->toContain('99000070')->not->toContain('fictive.example');
    }
});

test('les fiches sont verrouillées par identifiant croissant avant d’être marquées', function () {
    foreach (['A', 'A', 'A'] as $n => $lettre) {
        rnpFiche($lettre, $n === 1 ? null : RNP_STANDARD);
    }
    $sql = [];
    DB::listen(function (QueryExecuted $q) use (&$sql): void {
        $sql[] = $q->sql;
    });
    EcartTelephone::marquerPersonne($this->ws, 'p-A');
    $verrou = array_key_first(array_filter($sql, static fn (string $s): bool => preg_match('/ORDER BY id FOR (NO KEY )?UPDATE$/', $s) === 1));
    $ecriture = array_key_first(array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'UPDATE contacts')));

    expect($verrou)->not->toBeNull()->and($ecriture)->toBeGreaterThan($verrou);
});

// ── 4. Demande du site ──────────────────────────────────────────────────────

test('demande d’effacement du site : l’adresse est opposée dans chaque univers avant tout ce qui touche au téléphone', function () {
    rnpFiche('A', '06 99 00 00 71');
    $ordre = [];
    DB::listen(function (QueryExecuted $q) use (&$ordre): void {
        $geste = match (true) {
            str_starts_with($q->sql, 'insert into "opt_out"') => in_array(ListeSuppression::empreinte('a@fictive.example.invalid'), $q->bindings, true) ? 'adresse' : 'numéro',
            str_contains($q->sql, 'telephone_ecarte_le') && str_starts_with($q->sql, 'UPDATE') => 'marque',
            default => null,
        };
        $ordre = [...$ordre, ...array_filter([$geste])];
    });
    app(SiteGdprService::class)->erase('p-A', 'a@fictive.example.invalid');

    expect($ordre)->toBe(['adresse', 'adresse', 'numéro', 'marque']);
});
