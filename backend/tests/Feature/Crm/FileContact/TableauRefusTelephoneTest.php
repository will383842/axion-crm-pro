<?php

use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\NumeroOppose;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Contacts\GestesContact;
use App\Crm\Fiche\CanauxContact;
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
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V4-15 — LE TABLEAU : chaque voie de refus × chaque situation. A refuse ; B et C sont ses collègues. Données fictives.
 *
 * Règle : le refus n'est jamais perdu, il ferme TOUTES les fiches de A et ses numéros ; il ne marque JAMAIS B ni C ; au doute, on oppose le
 * numéro, pas ses porteurs.
 */
const TRT_FIXE = '01 99 00 00 70';
const TRT_AUTRE = '06 99 00 00 71';
const TRT_COLLEGUE = '06 99 00 00 72';

/**
 * Pour chaque voie : où entre le fixe [seul à le porter, partagé, A connue d'une autre table et B seul contact au numéro].
 * `opt_out` : partout ; `registre` : cet espace ; `—` : nulle part, les fiches de A sont alors marquées (ou sa fiche collectée opposée).
 */
const TRT_NUMERO = [
    'bouton de la fiche' => ['registre', 'registre', 'registre'],
    'écran des oppositions' => ['registre', 'registre', 'registre'], // le numéro seul : on ne sait pas qui refuse
    'opt_out' => ['opt_out', 'opt_out', 'opt_out'],
    'journaliste relié' => ['opt_out', 'opt_out', 'opt_out'],
    'journaliste non relié' => ['opt_out', 'opt_out', 'opt_out'],
    'RGPD console, effacement' => ['opt_out', '—', 'registre'],
    'RGPD console, opposition' => ['opt_out', '—', 'registre'],
    'RGPD, site' => ['opt_out', '—', 'registre'],
    'prospect apporteur' => ['—', '—', '—'],
    'correction du numéro' => ['registre', 'registre', 'registre'],
];

const TRT_SITUATIONS = ['fiche unique', 'doublon, même nom et numéro', 'doublon, même adresse, autre numéro', 'standard partagé', 'autre table, collègue seul contact',
    'fiche arrivée après, numéro à elle', 'fiche arrivée après, standard partagé', 'fiche arrivée après, autre table'];

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.ingest.business_workspace' => 'axion-ia', 'crm.person_key.secret' => 'secret-de-test']);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    Queue::fake();
    $this->ws = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'Trt'])->id);
});

/** Une fiche dans sa propre entreprise. `$nue` : ni adresse ni clé. */
function trtFiche(string $lettre, ?string $telephone, bool $nue = false, array $champs = []): int
{
    $cie = DB::table('companies')->insertGetId(['workspace_id' => test()->ws, 'denomination' => 'Fictive', 'siren' => (string) random_int(100000000, 999999999)]);

    return DB::table('contacts')->insertGetId($champs + ['workspace_id' => test()->ws, 'company_id' => $cie, 'first_name' => $lettre, 'last_name' => 'Fictif', 'phone' => $telephone,
        'email' => $nue ? null : strtolower($lettre) . '@fictive.example.invalid', 'person_key' => $nue ? null : 'p-' . $lettre, 'legal_basis' => 'legitimate_interest_b2b']);
}

function trtJournaliste(array $champs = []): int
{
    $media = DB::table('media')->insertGetId(['workspace_id' => test()->ws, 'name' => 'Media fictif', 'media_type' => 'presse_quotidien', 'media_family' => 'editorial', 'source' => 'cppap', 'enrich_status' => 'pending']);

    return DB::table('journalists')->insertGetId($champs + ['workspace_id' => test()->ws, 'first_name' => 'A', 'last_name' => 'Fictif', 'phone' => TRT_FIXE, 'media_id' => $media, 'source' => 'wikidata']);
}

function trtProspect(array $champs = []): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => test()->ws, 'domaine' => substr($id, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes')->insert($champs + ['id' => $id, 'workspace_id' => test()->ws, 'site_id' => $id, 'url' => "https://annuaire.exemple.test/{$id}", 'moteur' => 'http', 'telephone' => '+33199000070',
        'nom' => 'FICTIF A', 'email_empreinte' => ListeSuppression::empreinte('a@fictive.example.invalid')]);

    return $id;
}

function trtPersonne(array $champs = []): int
{
    return DB::table('personnes')->insertGetId($champs + ['workspace_id' => test()->ws, 'person_key' => 'p-A', 'email' => 'a@fictive.example.invalid', 'first_name' => 'A', 'last_name' => 'Fictif', 'phone' => TRT_FIXE,
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']);
}

/** A refuse. `$contact` : sa fiche contact, nulle si elle n'est connue que d'une autre table. */
function trtRefuser(string $voie, ?int $contact): void
{
    match ($voie) {
        'bouton de la fiche' => app(CanauxContact::class)->ecarter(test()->ws, 'p-A', 'telephone', 'test'),
        'écran des oppositions' => (new OppositionParCanal)->inscrireTelephone(test()->ws, TRT_FIXE, 'test', 'test'),
        'opt_out' => app(DeduplicationService::class)->addOptOut('a@fictive.example.invalid', TRT_FIXE, 'test'),
        'journaliste relié' => LienJournalisteContact::opposer(trtJournaliste($contact === null ? [] : ['contact_id' => $contact, 'last_name' => 'Autre graphie'])),
        'journaliste non relié' => LienJournalisteContact::opposer(trtJournaliste()),
        'RGPD console, effacement' => app(GdprErasureService::class)->erase('a@fictive.example.invalid'),
        'RGPD console, opposition' => (new ReflectionMethod(RgpdRequestsController::class, 'executerOpposition'))->invoke(app(RgpdRequestsController::class), 'a@fictive.example.invalid', true),
        'RGPD, site' => app(SiteGdprService::class)->erase('p-A', 'a@fictive.example.invalid'),
        'prospect apporteur' => EcritureProspect::opposer(test()->ws, trtProspect(), 'appel'),
        'correction du numéro' => trtCorriger($contact),
    };
}

/** A avait déjà refusé ; son numéro devient le fixe. Sans fiche contact : c'est un prospect apporteur qu'on corrige. */
function trtCorriger(?int $contact): void
{
    if ($contact !== null) {
        DB::table('contacts')->where('id', $contact)->update(['phone' => null]);
        EcartTelephone::marquerFiche(test()->ws, $contact);
        expect(WorkspaceContext::run(test()->ws, fn (): array => (new GestesContact)->modifier(test()->ws, $contact, ['phone' => TRT_FIXE]))['etat'])->toBe('ok');

        return;
    }
    EcritureProspect::opposer(test()->ws, $id = trtProspect(['telephone' => '+33199000079']), 'appel');
    DB::transaction(fn () => EcritureProspect::corriger(test()->ws, DB::table('commerciaux_collectes')->where('id', $id)->lockForUpdate()->first(), ['telephone' => '+33199000070']));
}

function trtMarquee(int $id): bool
{
    return DB::table('contacts')->where('id', $id)->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->exists();
}

function trtEtat(int $id): string
{
    return (new StatutTelephone)->pourContacts(test()->ws, [$id])[$id];
}

/** La liste où ce numéro est inscrit. */
function trtInscrit(string $numero): string
{
    return match (true) {
        DB::table('opt_out')->whereIn(DB::raw("regexp_replace(phone, '[^0-9]', '', 'g')"), [$c = (string) preg_replace('/\D/', '', $numero), '33' . substr($c, 1)])->exists() => 'opt_out',
        NumeroOppose::parmi(test()->ws, [$numero]) => 'registre',
        default => '—',
    };
}

test('tableau des refus', function (string $voie, string $situation) {
    [$aElle, $partage, $ailleurs] = TRT_NUMERO[$voie];
    $table = str_ends_with($situation, 'autre table') || str_starts_with($situation, 'autre table');
    $collegues = $table || str_ends_with($situation, 'standard partagé');
    $a = $table ? null : trtFiche('A', TRT_FIXE);
    $siennes = array_filter([$a, ...match ($situation) {
        'doublon, même nom et numéro' => [trtFiche('A', '+33 1 99 00 00 70', nue: true)],
        'doublon, même adresse, autre numéro' => [trtFiche('A', TRT_AUTRE, champs: ['person_key' => null, 'first_name' => 'Annie'])],
        default => [],
    }]);
    $bFixe = $collegues ? trtFiche('B', TRT_FIXE) : null;
    $autres = $collegues ? [$bFixe, $bPortable = trtFiche('B', TRT_COLLEGUE), ...($table ? [] : [trtFiche('C', '01 99 00 00 69 / 70')])] : [];
    if ($table && preg_match('/journaliste|prospect|correction/', $voie) !== 1) {
        trtPersonne();
    }

    trtRefuser($voie, $a);
    if (str_starts_with($situation, 'fiche arrivée après')) {
        $apres = trtFiche('A', '0199000070', nue: true);
    }

    // 1. Qui est marqué : toutes les fiches de A, jamais B ni C. Avec le seul numéro d'un standard, personne.
    $sansNom = $voie === 'écran des oppositions' && $collegues;
    foreach ($siennes as $id) {
        expect(trtMarquee($id))->toBe(! $sansNom, 'fiche de A marquée');
    }
    foreach ($autres as $id) {
        expect(trtMarquee($id))->toBeFalse('une collègue ne doit jamais être marquée');
    }
    // 2. Quel numéro est opposé.
    expect(trtInscrit(TRT_FIXE))->toBe($table ? $ailleurs : ($collegues ? $partage : $aElle));
    if ($situation === 'doublon, même adresse, autre numéro') {
        expect(trtInscrit(TRT_AUTRE))->not->toBe('—');
    }
    // 3. Aucun lien d'appel vers A, même sur une fiche arrivée après ; celui du portable de B reste ouvert.
    foreach ([...$siennes, ...(isset($apres) ? [$apres] : [])] as $id) {
        expect(trtEtat($id))->toBe('oppose');
    }
    if ($collegues) {
        expect(trtEtat($bPortable))->toBe('ouvert')->and(trtEtat($bFixe))->toBe(trtInscrit(TRT_FIXE) === '—' ? 'ouvert' : 'oppose');
    }
})->with(array_keys(TRT_NUMERO))->with(TRT_SITUATIONS);

/**
 * Adresse de rédaction ou de cabinet : A et B y sont toutes deux. Pour chaque voie : [A est marquée, le portable de B reste ouvert], quand le fixe
 * n'est qu'à A, puis quand B le porte aussi. Une adresse ne dit pas qui écrit : sans nom ni clé, personne n'est marqué et tous les numéros
 * connus à cette adresse sont fermés.
 */
const TRT_ADRESSE_PARTAGEE = [
    'bouton de la fiche' => [[true, true], [true, true]],
    'écran des oppositions' => [[true, true], [false, true]],
    'opt_out' => [[true, true], [false, false]], // le fixe n'est qu'à A : c'est elle
    'journaliste relié' => [[true, true], [true, true]],
    'journaliste non relié' => [[true, true], [true, true]],
    'RGPD console, effacement' => [[false, false], [false, false]],
    'RGPD console, opposition' => [[false, false], [false, false]],
    'RGPD, site' => [[true, false], [true, false]], // tous les numéros de l'adresse sont opposés, règle d'avant
    'prospect apporteur' => [[true, true], [true, true]],
    'correction du numéro' => [[true, true], [true, true]],
];

test('adresse partagée : la collègue à la même adresse n’est jamais marquée, et A reste fermée', function (string $voie, bool $fixePartage) {
    [$aMarquee, $portableOuvert] = TRT_ADRESSE_PARTAGEE[$voie][(int) $fixePartage];
    $a = trtFiche('A', TRT_FIXE);
    $portable = trtFiche('B', TRT_COLLEGUE, champs: ['email' => 'a@fictive.example.invalid']);
    $fixe = $fixePartage ? trtFiche('B', TRT_FIXE, champs: ['email' => 'a@fictive.example.invalid']) : null;
    trtRefuser($voie, $a);

    expect(trtMarquee($a))->toBe($aMarquee)->and(trtEtat($a))->toBe('oppose')
        ->and(array_map(trtMarquee(...), array_filter([$portable, $fixe])))->not->toContain(true)
        ->and(trtEtat($portable))->toBe($portableOuvert ? 'ouvert' : 'oppose');
})->with(array_keys(TRT_ADRESSE_PARTAGEE))->with(['fixe à A seule' => [false], 'fixe partagé' => [true]]);

// ── Les cas que le tableau ne dit pas ───────────────────────────────────────

test('RGPD : A n’est connue que de la presse, de la santé ou de la collecte ; son numéro est fermé, B n’est pas marquée', function (string $table, string $voie) {
    match ($table) {
        'presse' => trtJournaliste(['email' => 'a@fictive.example.invalid']),
        'santé' => DB::table('health_practitioners')->insert(['workspace_id' => $this->ws, 'prenom' => 'A', 'nom' => 'Fictif', 'email' => 'a@fictive.example.invalid', 'phone' => TRT_FIXE, 'source' => 'annuaire_sante']),
        'collecte' => trtProspect(),
    };
    [$fixe, $portable] = [trtFiche('B', TRT_FIXE), trtFiche('B', TRT_COLLEGUE)];
    trtRefuser($voie, null);
    $apres = trtFiche('A', TRT_FIXE, nue: true);

    expect([trtMarquee($fixe), trtMarquee($portable)])->toBe([false, false])->and(trtInscrit(TRT_FIXE))->toBe('registre')->and(trtEtat($portable))->toBe('ouvert')->and(trtEtat($apres))->toBe('oppose');
})->with(['presse', 'santé', 'collecte'])->with(['RGPD console, effacement', 'RGPD console, opposition', 'RGPD, site']);

test('le même nom écrit autrement au même numéro : la même personne ; un autre nom : une autre', function (array $graphie, bool $meme) {
    $a = trtFiche('A', TRT_FIXE, champs: ['first_name' => 'Jean-Pierre', 'last_name' => 'Fictif']);
    $autre = trtFiche('X', TRT_FIXE, nue: true, champs: ['first_name' => $graphie[0], 'last_name' => $graphie[1]]);
    trtRefuser('RGPD console, opposition', $a);

    expect(trtMarquee($a))->toBeTrue()->and(trtMarquee($autre))->toBe($meme);
})->with([
    'inversé' => [['Fictif', 'Jean-Pierre'], true], 'sans trait d’union' => [['Jean Pierre', 'FICTIF'], true], 'inversé, sans trait d’union' => [['Fictif', 'Jean Pierre'], true],
    'sans prénom à part' => [[null, 'Jean Pierre Fictif'], true], 'accent' => [['Jéan-Pierre', 'Fictif'], true],
    'prénom plus court' => [['Jean', 'Fictif'], false], 'nom seul' => [[null, 'Fictif'], false], 'mots dans un autre ordre' => [['Pierre-Jean', 'Fictif'], false],
]);

test('bouton de la fiche : une personne inconnue partout reste refusée en clair', function () {
    expect(fn () => app(CanauxContact::class)->ecarter($this->ws, 'p-inconnue', 'telephone', 'test'))->toThrow(InvalidArgumentException::class);
});

test('fiche arrivée après le refus, sans clé, puis numéro corrigé : le refus la suit', function () {
    trtFiche('B', TRT_FIXE);
    trtRefuser('RGPD, site', trtFiche('A', TRT_FIXE));
    $apres = trtFiche('A', TRT_FIXE, nue: true);
    WorkspaceContext::run($this->ws, fn (): array => (new GestesContact)->modifier($this->ws, $apres, ['phone' => TRT_AUTRE]));

    expect(trtMarquee($apres))->toBeTrue()->and(trtInscrit(TRT_AUTRE))->toBe('registre');
});

test('la raison : la personne a refusé, ou seul ce numéro est opposé', function () {
    [$a, $b] = [trtFiche('A', TRT_FIXE), trtFiche('B', TRT_FIXE)];
    trtRefuser('opt_out', $a);
    $lire = fn (int $id): array => (new StatutTelephone)->pourContact($this->ws, $id);

    expect($lire($a))->toBe(['etat' => 'oppose', 'motif' => 'personne'])->and($lire($b))->toBe(['etat' => 'oppose', 'motif' => 'numero'])
        ->and($lire(trtFiche('B', TRT_COLLEGUE)))->toBe(['etat' => 'ouvert', 'motif' => null]);
});

test('clé d’empreinte absente : une seule erreur au journal par requête, et la marque est posée', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $erreurs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$erreurs): void {
        if ($m->level === 'error') {
            $erreurs[] = $m->message . json_encode($m->context);
        }
    });
    $a = trtFiche('A', TRT_FIXE);
    trtFiche('A', TRT_AUTRE);
    trtRefuser('prospect apporteur', $a);
    foreach ([$a, trtFiche('B', TRT_COLLEGUE), trtFiche('C', '01 99 00 00 75')] as $id) {
        trtEtat($id);
    }
    expect($erreurs)->toHaveCount(1)->and($erreurs[0])->not->toContain('99000070')->and(trtMarquee($a))->toBeTrue();

    app()->forgetScopedInstances(); // requête suivante
    trtEtat(trtFiche('D', '01 99 00 00 76'));
    expect($erreurs)->toHaveCount(2);
});

test('même adresse : un nom écrit avec l’initiale est la même personne ; un nom plus court laisse un doute, son numéro est fermé sans marque', function (array $graphie, bool $marquee, string $etat) {
    $a = trtFiche('A', TRT_FIXE, champs: ['first_name' => 'Jeanne', 'last_name' => 'Fictif']);
    $autre = trtFiche('X', TRT_AUTRE, champs: ['email' => 'a@fictive.example.invalid', 'person_key' => null, 'first_name' => $graphie[0], 'last_name' => $graphie[1]]);
    trtRefuser('bouton de la fiche', $a);

    expect(trtMarquee($a))->toBeTrue()->and(trtMarquee($autre))->toBe($marquee)->and(trtEtat($autre))->toBe($etat);
})->with([
    'initiale' => [['J.', 'Fictif'], true, 'oppose'], 'initiale, inversé' => [['FICTIF', 'J'], true, 'oppose'],
    'nom seul' => [[null, 'Fictif'], false, 'oppose'], 'prénom composé' => [['Jeanne Marie', 'Fictif'], false, 'oppose'],
    'même famille' => [['Paul', 'Fictif'], false, 'ouvert'], 'autre initiale' => [['P.', 'Fictif'], false, 'ouvert'],
]);

test('même adresse, une initiale et deux prénoms possibles : personne n’est choisi au hasard', function () {
    $a = trtFiche('A', TRT_FIXE); // « A Fictif »
    $autres = array_map(fn (string $prenom, string $tel): int => trtFiche('X', $tel, champs: ['email' => 'a@fictive.example.invalid', 'person_key' => null, 'first_name' => $prenom]), ['Annie', 'Alain'], [TRT_AUTRE, TRT_COLLEGUE]);
    trtRefuser('bouton de la fiche', $a);

    expect(trtMarquee($a))->toBeTrue()->and(array_map(trtMarquee(...), $autres))->toBe([false, false])->and(array_map(trtEtat(...), $autres))->toBe(['oppose', 'oppose']);
});

test('A a refusé dans une autre table, sans que son numéro soit inscrit : sa fiche sans adresse ni clé est fermée, pas celle de B', function (string $table) {
    // `opt_out` seul ne dit pas si c'est l'appel ou l'e-mail qui est refusé : seul un effacement (corbeille) le dit.
    $table === 'personnes' ? trtPersonne(['opposition_at' => now()]) : DB::table('journalists')->where('id', trtJournaliste())->update(['opt_out' => true, 'deleted_at' => now()]);
    [$apres, $b, $portable] = [trtFiche('A', '0199000070', nue: true), trtFiche('B', TRT_FIXE), trtFiche('B', TRT_COLLEGUE)];

    expect(trtInscrit(TRT_FIXE))->toBe('—')->and((new StatutTelephone)->pourContact($this->ws, $apres))->toBe(['etat' => 'oppose', 'motif' => 'personne'])
        ->and([trtEtat($b), trtEtat($portable)])->toBe(['ouvert', 'ouvert'])->and(trtMarquee($b))->toBeFalse();
})->with(['personnes', 'journalists']);

test('A n’a pas refusé dans l’autre table : rien n’est fermé', function () {
    trtPersonne();
    trtJournaliste();
    expect(trtEtat(trtFiche('A', TRT_FIXE, nue: true)))->toBe('ouvert');
});

test('une ligne opposée sans nom, sur un standard : le numéro est fermé, pas le portable des collègues', function (string $source) {
    match ($source) {
        'prospect' => EcritureProspect::opposer($this->ws, trtProspect(['nom' => null, 'email_empreinte' => null]), 'appel'),
        'prospect, adresse seule' => EcritureProspect::opposer($this->ws, trtProspect(['nom' => null]), 'appel'),
        'personnes' => trtPersonne(['first_name' => null, 'last_name' => null, 'opposition_at' => now()]),
    };
    [$fixe, $c, $portable] = [trtFiche('B', TRT_FIXE), trtFiche('C', TRT_FIXE), trtFiche('B', TRT_COLLEGUE)];

    expect((new StatutTelephone)->pourContact($this->ws, $fixe))->toBe(['etat' => 'oppose', 'motif' => 'numero'])->and(trtEtat($c))->toBe('oppose')
        ->and(trtEtat($portable))->toBe('ouvert')->and(array_map(trtMarquee(...), [$fixe, $c, $portable]))->toBe([false, false, false]);
})->with(['prospect', 'prospect, adresse seule', 'personnes']);

test('presse : B n’est « opposée » en base que par l’adresse de la rédaction, jamais par son standard ; son portable reste ouvert', function (string $partage) {
    $media = ['email' => 'redaction@fictive.example.invalid'];
    trtJournaliste($media);
    trtJournaliste($media + ['first_name' => 'B']);
    [$fixe, $c, $portable] = [trtFiche('B', TRT_FIXE), trtFiche('C', TRT_FIXE), trtFiche('B', TRT_COLLEGUE)];
    app(DeduplicationService::class)->addOptOut($partage === 'adresse' ? $media['email'] : null, $partage === 'standard' ? TRT_FIXE : null, 'test');

    expect(DB::table('journalists')->where('opt_out', true)->count())->toBe($partage === 'adresse' ? 2 : 0)
        ->and(trtEtat($fixe))->toBe($partage === 'adresse' ? 'ouvert' : 'oppose')->and(trtEtat($portable))->toBe('ouvert')->and(array_map(trtMarquee(...), [$fixe, $c, $portable]))->toBe([false, false, false]);
})->with(['standard', 'adresse']);

test('désinscription d’e-mail d’un journaliste non relié : son téléphone reste ouvert ; un refus à la console presse le ferme', function () {
    $journaliste = trtJournaliste(['email' => 'a@fictive.example.invalid']);
    $fiche = trtFiche('A', TRT_FIXE, nue: true);
    app(DeduplicationService::class)->addOptOutParEmpreinte(ListeSuppression::empreinte('a@fictive.example.invalid'), null, 'desinscription_lien', 'unsubscribe', ['business']);
    expect(DB::table('journalists')->value('opt_out'))->toBeTrue()->and(trtEtat($fiche))->toBe('ouvert')->and(trtInscrit(TRT_FIXE))->toBe('—');

    LienJournalisteContact::opposer($journaliste);
    expect(trtEtat($fiche))->toBe('oppose')->and(trtInscrit(TRT_FIXE))->toBe('opt_out');
});

test('presse : B, reliée à son contact, n’est pas « opposée » en base par le standard de sa fiche ; son portable, connu de la presse, reste ouvert', function () {
    [$fixe, $portable] = [trtFiche('B', TRT_FIXE), trtFiche('B', TRT_COLLEGUE)];
    trtFiche('C', TRT_FIXE);
    trtJournaliste(['first_name' => 'B', 'phone' => TRT_COLLEGUE, 'contact_id' => $fixe]);
    app(DeduplicationService::class)->addOptOut(null, TRT_FIXE, 'test');

    expect(DB::table('journalists')->value('opt_out'))->toBeFalse()->and(trtEtat($fixe))->toBe('oppose')->and(trtEtat($portable))->toBe('ouvert');
});
