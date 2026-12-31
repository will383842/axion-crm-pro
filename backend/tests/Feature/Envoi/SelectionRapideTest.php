<?php

use App\Crm\Campagnes\GardeConsoleClient;
use App\Crm\Doublons\FusionFiches;
use App\Crm\FichesProtegees;
use App\Crm\Opposition\FormesAdresse;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Gardes\RessembleAUnRefus;
use App\Http\Controllers\Api\TagsController;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * Audit de vitesse du 27/12, C1 et C2 : la sélection ne relit plus toute la table des contacts, et son résultat ne change pas. Rôle applicatif sous la
 * sécurité par espace. Mesure : les LIGNES LUES, jamais une durée. Le jeu varié est vert AUSSI sur l'ancien code. Données inventées.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const SRA_VOLUME = 3000;

beforeEach(function () {
    $this->ws = F::espace('zz-sra');
    $this->autre = F::espace('zz-sra-autre');
});

afterEach(fn () => WorkspaceContext::clear());

function sraApp(?string $ws, Closure $f): mixed
{
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        return $ws === null ? $f() : WorkspaceContext::run($ws, $f);
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Une erreur SQL attendue, sans perdre la transaction de l'essai. */
function sraErreur(Closure $f): string
{
    try {
        DB::transaction($f);
    } catch (QueryException $e) {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) { // la première erreur : rétablir le rôle échoue à son tour dans la transaction en panne
            $code = (string) $x->getCode();
        }

        return $code;
    }

    return 'aucune';
}

/** @param  array<string, mixed>  $contact */
function sraPersonne(string $ws, ?string $email, array $contact = [], array $fiche = [], ?string $etiquette = null): int
{
    $e = F::fiche($ws, 'ZZ Entreprise', O::fiche($ws, $fiche));
    $etiquette === null || F::lier($ws, $e, F::tag($ws, $etiquette));

    return F::contact($ws, $e, 'Zed', 'ZZ' . Str::random(8), $contact + ['email' => $email, 'created_at' => now()->subDays(40), 'first_info_at' => now()->subDays(30)]);
}

/** @param  array{type: string, reference: string}  $cible */
function sraCampagne(string $ws, array $cible): string
{
    return app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', $cible + ['libelle' => 'Cible fictive'], [], 1, [], 'test');
}

/** @param  array<array-key, int>  $contacts */
function sraListe(string $ws, array $contacts): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($contacts as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
    }

    return sraCampagne($ws, ['type' => 'liste', 'reference' => (string) $liste]);
}

/** Le verdict de chacun : « retenu », ou le seul motif compté quand il est jugé seul. */
function sraVerdict(string $ws, int $contact): string
{
    $campagne = sraListe($ws, [$contact]);
    $lot = sraApp($ws, fn (): LotDestinataires => (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises'));

    return $lot->destinataires !== [] ? 'retenu' : implode(',', array_keys(array_filter(array_intersect_key($lot->compteurs, array_flip(SelectionDestinataires::MOTIFS)))));
}

function sraVolume(string $ws): void
{
    DB::insert("INSERT INTO companies (workspace_id, siren, denomination, discovery_source, created_at, updated_at) SELECT ?::uuid, (930000000 + g)::text, 'ZZ Volume ' || g, 'insee', now(), now() FROM generate_series(1, ?::int) g", [$ws, SRA_VOLUME]);
    DB::insert("INSERT INTO contacts (workspace_id, company_id, first_name, last_name, email, phone, created_at, updated_at)
        SELECT workspace_id, id, 'Zz', 'ZZVOLUME' || id, 'accueil@volume.example.test', '06 99 00 00 00', now(), now() FROM companies WHERE workspace_id = ? AND siren LIKE '93%'", [$ws]);
    DB::statement('ANALYZE companies');
    DB::statement('ANALYZE contacts');
}

test('le jeu varié : chacun garde le verdict qu\'il avait', function () {
    $a = fn (string $nom): string => "{$nom}@" . Str::slug($nom) . '.example.test';
    $marque = ['phone' => '+33 6 39 98 00 01'];
    $cas = [
        'retenu' => ['retenu', sraPersonne($this->ws, $a('libre'))],
        'retenu, casse mêlée' => ['retenu', sraPersonne($this->ws, 'Zoé.Libre@Casse.example.test')],
        'fiche cliente' => ['client', sraPersonne($this->ws, $a('client'), [], ['lifecycle_stage' => 'client'])],
        'adresse d\'un client, autre fiche' => ['client', sraPersonne($this->ws, 'CLIENT+bis@client.example.test')],
        'client de la console' => ['client_console', sraPersonne($this->ws, $a('console'), ['discovery_source' => 'console'])],
        'adresse d\'un client de la console, autre casse' => ['client_console', sraPersonne($this->ws, 'CONSOLE@Console.example.test')],
        'collègue d\'une fiche de la console' => ['client_console', sraPersonne($this->ws, $a('collegue'), [], [], FichesProtegees::TAG_CONSOLE_CLIENT)],
        'adresse portée ailleurs par une fiche de la console' => ['client_console', sraPersonne($this->ws, $a('collegue'))],
        'opposé' => ['opposition', sraPersonne($this->ws, $a('oppose'))],
        'désinscrit' => ['opposition', sraPersonne($this->ws, $a('desinscrit'))],
        'rebond' => ['opposition', sraPersonne($this->ws, $a('rebond'))],
        'demande en cours' => ['rgpd_en_cours', sraPersonne($this->ws, $a('acces'))],
        'corbeille' => ['fiche_supprimee', sraPersonne($this->ws, $a('corbeille'), ['deleted_at' => now()])],
        'transmis par un tiers' => ['retenu', sraPersonne($this->ws, $a('tiers'))],
        'même personne qu\'un refus, même numéro' => ['ressemble_a_un_refus', sraPersonne($this->ws, $a('double'), ['last_name' => 'Fictif'] + $marque)],
        'même personne, numéro parmi deux' => ['ressemble_a_un_refus', sraPersonne($this->ws, $a('double-deux'), ['last_name' => 'Fictif', 'phone' => '01 99 00 00 70 / 06 39 98 00 01'])],
        'même profil' => ['ressemble_a_un_refus', sraPersonne($this->ws, $a('profil'), ['linkedin_url' => 'http://fr.linkedin.com/in/Zed-Fictif-1a?trk=x'])],
        'même profil, écriture codée' => ['ressemble_a_un_refus', sraPersonne($this->ws, $a('profil-code'), ['linkedin_url' => 'https://www.linkedin.com/in/zed%2Dfictif-1a'])],
        'même numéro, autre nom' => ['retenu', sraPersonne($this->ws, $a('voisin'), $marque)],
        'adresse d\'un client d\'un autre espace' => ['retenu', sraPersonne($this->ws, $a('ailleurs'))],
        'double d\'une personne opposée d\'un autre espace' => ['retenu', sraPersonne($this->ws, $a('double-ailleurs'), ['last_name' => 'Lointain', 'phone' => '+33 6 39 98 00 02'])],
    ];
    // Celle qui a refusé, à la corbeille ; et, dans l'autre espace, un client de la console et une personne marquée.
    sraPersonne($this->ws, 'ancienne@refus.example.test', ['last_name' => 'Fictif', 'linkedin_url' => 'https://www.linkedin.com/in/zed-fictif-1a/', 'deleted_at' => now(), 'metadata' => json_encode([FusionFiches::CLE_REFUS_ADRESSE => '2026-12-01'])] + $marque);
    sraPersonne($this->autre, $a('ailleurs'), ['discovery_source' => 'console']);
    sraPersonne($this->autre, 'loin@refus.example.test', ['last_name' => 'Lointain', 'phone' => '+33 6 39 98 00 02', 'metadata' => '{"mis_a_l_ecart_le":"2026-12-01"}']);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($a('desinscrit')), 'source' => 'test', 'created_at' => now()]);
    ListeSuppression::inscrire($a('rebond'), ListeSuppression::REBOND_DUR, 'test');
    DB::table('rgpd_requests')->insert([['workspace_id' => $this->ws, 'type' => 'opposition', 'status' => 'done', 'subject_email' => $a('oppose')], ['workspace_id' => $this->ws, 'type' => 'access', 'status' => 'pending', 'subject_email' => $a('acces')]]);

    $attendus = array_map(static fn (array $c): string => $c[0], $cas);
    expect(array_map(fn (array $c): string => sraVerdict($this->ws, $c[1]), $cas))->toBe($attendus);

    // Tous dans un même lot : mêmes totaux, plus un doublon (la même adresse, deux fois dans le lot).
    $campagne = sraListe($this->ws, [...array_column($cas, 1), sraPersonne($this->ws, 'LIBRE@libre.example.test')]);
    $lot = sraApp($this->ws, fn (): LotDestinataires => (new SelectionDestinataires)->lot($this->ws, $campagne, 'entreprises'));
    $n = array_count_values($attendus);
    $retenus = $n['retenu'];
    unset($n['retenu']);
    expect($lot->compteurs['retenus'])->toBe($retenus)->and(array_filter(array_intersect_key($lot->compteurs, array_flip(SelectionDestinataires::MOTIFS))))->toEqualCanonicalizing($n + ['doublon' => 1]);
});

test('les adresses : la fonction rend exactement ce que rendait `email IN (…)`, corbeille comprise', function () {
    $ecritures = ['a@zz.example.test', 'A@ZZ.example.test', 'É@zz.example.test', 'é@zz.example.test', 'a+x@zz.example.test', ' a@zz.example.test', 'a@zz.example.test.', 'q"u\\o,{te}@zz.example.test', null];
    foreach ($ecritures as $i => $e) {
        sraPersonne($this->ws, $e, $i % 2 === 0 ? ['deleted_at' => now()] : []);
        sraPersonne($this->autre, $e);
    }
    foreach ([...array_map(static fn (string $e): array => [$e], array_filter($ecritures)), FormesAdresse::toutesCasses(array_filter($ecritures)), ['absente@zz.example.test'], []] as $cherchees) {
        $avant = $cherchees === [] ? [] : array_column(DB::select('SELECT id FROM contacts WHERE workspace_id = ? AND email IN (' . implode(',', array_fill(0, count($cherchees), '?')) . ') ORDER BY id', [$this->ws, ...$cherchees]), 'id');
        $liste = '{' . implode(',', array_map(static fn (string $a): string => '"' . addcslashes($a, '"\\') . '"', $cherchees)) . '}';
        expect(sraApp($this->ws, fn (): array => array_column(DB::select('SELECT f.id FROM public.contacts_portant_adresse(?::uuid, ?::public.citext[]) AS f (id) ORDER BY 1', [$this->ws, $liste]), 'id')))->toBe($avant);
    }
});

test('les numéros et les profils : la fonction rend exactement ce que rendait la lecture de toute la table', function () {
    $tels = ['+33 6 39 98 00 01', '0639980001', '06.39.98.00.01', '01 99 00 00 70 / 06 39 98 00 01', '6 39 98 00 01', '+262 0692 00 00 01', '+33 6 39 98 00 01 poste 12', '+32 470 00 00 70', '+508 41 00 00', '', 'néant', null];
    $liens = ['https://www.linkedin.com/in/zed-1/', 'http://fr.linkedin.com/in/ZED-1?x=1', 'zed-1', 'https://www.linkedin.com/in/z%C3%A9d', 'https://www.linkedin.com/in/zéd', 'https://www.linkedin.com/company/zz', '', null];
    foreach ([$this->ws, $this->autre] as $ws) {
        foreach ($tels as $i => $t) {
            sraPersonne($ws, null, ['phone' => $t, 'linkedin_url' => $liens[$i % count($liens)], 'deleted_at' => $i % 3 === 0 ? now() : null]);
        }
        foreach ($liens as $l) {
            sraPersonne($ws, null, ['linkedin_url' => $l]);
        }
    }
    $sql = ['SELECT id FROM contacts WHERE workspace_id = ? AND ((cardinality(?::text[]) > 0 AND phone IS NOT NULL AND (regexp_replace(phone, \'[^0-9]\', \'\', \'g\') = ANY(?::text[]) OR (' . RessembleAUnRefus::numeroIrregulierSql() . ')))
        OR (cardinality(?::text[]) > 0 AND linkedin_url IS NOT NULL AND (' . RessembleAUnRefus::PROFIL . ' = ANY(?::text[]) OR ' . RessembleAUnRefus::LIEN_IRREGULIER . '))) ORDER BY id',
        'SELECT DISTINCT f.id FROM public.contacts_portant_identite(?::uuid, ?::text[], ?::text[]) AS f (id) ORDER BY 1'];
    foreach ([['{}', '{}'], ['{33639980001,0639980001}', '{}'], ['{}', '{zed-1}'], ['{0639980001,32470000070,508410000}', '{zed-1,zz}'], ['{0000000000}', '{absent}']] as [$c, $p]) {
        $avant = array_column(DB::select($sql[0], [$this->ws, $c, $c, $p, $p]), 'id');
        expect(sraApp($this->ws, fn (): array => array_column(DB::select($sql[1], [$this->ws, $c, $p]), 'id')))->toBe($avant)->and($avant === [])->toBe($c === '{}' && $p === '{}');
    }
});

test('étanchéité : jamais une fiche d\'un autre espace ; un autre espace que celui de la connexion, ou aucun, est une ERREUR', function () {
    $contact = ['phone' => '0639980001', 'linkedin_url' => 'https://www.linkedin.com/in/zed-1/'];
    $ids = [];
    foreach ([$this->ws, $this->autre] as $ws) {
        $ids[$ws] = sraPersonne($ws, 'meme@zz.example.test', $contact);
    }
    $lectures = [
        fn (string $ws): array => array_column(DB::select("SELECT public.contacts_portant_adresse(?::uuid, '{meme@zz.example.test}'::public.citext[]) AS id", [$ws]), 'id'),
        fn (string $ws): array => array_column(DB::select("SELECT public.contacts_portant_identite(?::uuid, '{0639980001}'::text[], '{zed-1}'::text[]) AS id", [$ws]), 'id'),
    ];
    foreach ($lectures as $lire) {
        foreach ($ids as $ws => $id) {
            expect(array_values(array_unique(sraApp($ws, fn (): array => $lire($ws)))))->toBe([$id]);
        }
        expect(sraErreur(fn () => sraApp($this->ws, fn (): array => $lire($this->autre))))->toBe('42501');
        WorkspaceContext::clear();
        expect(sraErreur(fn () => sraApp(null, fn (): array => $lire($this->ws))))->toBe('42501');
    }
    // La garde elle-même, appelée hors contexte ou depuis un autre espace : elle répond pour l'espace demandé, jamais « aucun client ».
    sraPersonne($this->ws, 'client@zz.example.test', ['discovery_source' => 'console']);
    foreach ([null, $this->autre] as $contexte) {
        WorkspaceContext::clear();
        expect(sraApp($contexte, fn (): array => GardeConsoleClient::exclues($this->ws, ['meme@zz.example.test', 'client@zz.example.test'])))->toBe(['client@zz.example.test' => true])
            ->and(sraApp($contexte, fn (): array => GardeConsoleClient::exclues($this->autre, ['client@zz.example.test'])))->toBe([]);
    }

    foreach (['contacts_portant_adresse', 'contacts_portant_identite'] as $nom) {
        $f = DB::selectOne('SELECT prosecdef, provolatile, to_json(proconfig) AS config, proacl::text AS droits FROM pg_proc WHERE proname = ?', [$nom]);
        expect($f->prosecdef)->toBeTrue()->and($f->provolatile)->toBe('s')
            ->and(json_decode((string) $f->config, true))->toBe(['search_path=pg_catalog, public, pg_temp', 'plan_cache_mode=force_custom_plan', 'enable_seqscan=off'])
            ->and($f->droits)->toContain(config('database.connections.pgsql_app.username') . '=X/')->not->toMatch('/[{,]=X/');
    }
});

test('un tableau NULL est une ERREUR, jamais une liste vide ; un tableau vide reste une liste vide', function () {
    foreach (['contacts_portant_adresse(?::uuid, %s::public.citext[])', "contacts_portant_identite(?::uuid, %s::text[], '{}')", "contacts_portant_identite(?::uuid, '{}', %s::text[])"] as $appel) {
        $lire = fn (string $tableau): array => DB::select('SELECT public.' . sprintf($appel, $tableau) . ' AS id', [$this->ws]);
        expect(sraErreur(fn () => sraApp($this->ws, fn (): array => $lire('NULL'))))->toBe('22004')->and(sraApp($this->ws, fn (): array => $lire("'{}'")))->toBe([]);
    }
});

test('un lien très long s\'écrit et se retrouve, sans se confondre avec un autre au même début', function () {
    $long = strtolower(Str::random(6000)); // aléatoire : la compression de PostgreSQL ne le raccourcit pas
    $autre = substr($long, 0, -1) . '-';
    $ids = array_map(fn (string $profil): int => sraPersonne($this->ws, null, ['linkedin_url' => "https://www.linkedin.com/in/{$profil}/"]), [$long, $autre]);
    foreach ([[$long, [$ids[0]]], [$autre, [$ids[1]]], [substr($long, 0, 300), []]] as [$cherche, $attendu]) {
        expect(sraApp($this->ws, fn (): array => array_column(DB::select("SELECT public.contacts_portant_identite(?::uuid, '{}', ?::text[]) AS id", [$this->ws, '{' . $cherche . '}']), 'id')))->toBe($attendu);
    }
});

test('la sélection ne lit que quelques contacts, pas toute la table', function () {
    sraVolume($this->ws);
    $c = sraPersonne($this->ws, 'zed@zz.example.test', ['phone' => '0639980001', 'linkedin_url' => 'https://www.linkedin.com/in/zed-1/']);
    $campagne = sraListe($this->ws, [$c]);
    $lues = static fn (): int => (int) DB::selectOne("SELECT seq_tup_read + coalesce(idx_tup_fetch, 0) AS n FROM pg_stat_xact_user_tables WHERE relname = 'contacts'")->n;
    $avant = $lues();
    $lot = sraApp($this->ws, fn (): LotDestinataires => (new SelectionDestinataires)->lot($this->ws, $campagne, 'entreprises'));

    expect($lot->compteurs['retenus'])->toBe(1)->and($lues() - $avant)->toBeGreaterThan(0)->toBeLessThan(200);
});

test('adresse générale partagée : même réponse que la lecture de toute la table, sans la relire', function () {
    sraVolume($this->ws);
    $fiche = fn (string $ws, ?string $generale): int => F::fiche($ws, 'ZZ Entreprise', O::fiche($ws, ['email_generic' => $generale]));
    foreach (['seule', 'casse', 'espaces', 'contact', 'corbeille', 'alias', 'ailleurs'] as $nom) {
        $fiche($this->ws, "contact@{$nom}.example.test");
    }
    $fiche($this->ws, 'CONTACT@Casse.example.test');
    $fiche($this->ws, ' contact@espaces.example.test ');
    sraPersonne($this->ws, "\tContact@contact.example.test ");
    sraPersonne($this->ws, 'contact@corbeille.example.test', ['deleted_at' => now()]);
    sraPersonne($this->ws, 'contact+bis@alias.example.test');
    $fiche($this->autre, 'contact@ailleurs.example.test');
    $adresses = array_map(static fn (string $nom): string => "contact@{$nom}.example.test", ['seule', 'casse', 'espaces', 'contact', 'corbeille', 'alias', 'ailleurs']);
    $lues = static fn (): int => (int) DB::selectOne("SELECT sum(seq_tup_read + coalesce(idx_tup_fetch, 0)) AS n FROM pg_stat_xact_user_tables WHERE relname IN ('contacts', 'companies')")->n;
    $attendu = ['contact@casse.example.test' => true, 'contact@contact.example.test' => true, 'contact@espaces.example.test' => true];

    $avant = $lues();
    $partagees = sraApp($this->ws, fn (): array => AdresseGeneraleFiche::partagees($this->ws, $adresses));
    $cout = $lues() - $avant;
    ksort($partagees);

    expect($partagees)->toBe($attendu)->and($cout)->toBeGreaterThan(0)->toBeLessThan(300);

    // Hors du contexte de l'espace : une erreur, jamais « aucune adresse partagée ».
    WorkspaceContext::clear();
    expect(sraErreur(fn () => sraApp(null, fn (): array => AdresseGeneraleFiche::partagees($this->ws, $adresses))))->not->toBe('aucune');
});

test('une panne ou un délai dépassé retient l\'envoi : aucun lot n\'est rendu', function (string $fonction, string $corps, string $motif) {
    $campagne = sraListe($this->ws, [sraPersonne($this->ws, 'zed@zz.example.test', ['phone' => '0639980001'])]);
    $signature = (string) DB::selectOne('SELECT pg_get_function_arguments(oid) AS a FROM pg_proc WHERE proname = ?', [$fonction])->a;
    DB::unprepared("CREATE OR REPLACE FUNCTION public.{$fonction}({$signature}) RETURNS SETOF BIGINT LANGUAGE plpgsql AS \$f\$ BEGIN {$corps} END \$f\$");
    try {
        DB::transaction(fn () => sraApp($this->ws, fn () => (new SelectionDestinataires(null, 200))->lot($this->ws, $campagne, 'entreprises')));
        $recu = 'aucun';
    } catch (SelectionRefusee $e) {
        $recu = $e->motif;
    }
    expect($recu)->toBe($motif);
})->with(['contacts_portant_adresse', 'contacts_portant_identite'])->with([
    'panne' => ["RAISE EXCEPTION 'panne';", 'lecture_opposition_impossible'],
    'délai' => ['PERFORM pg_sleep(2);', 'lecture_trop_longue'],
]);

test('fonction absente (code servi avant la migration) : le choix des destinataires reste refusé', function (string $fonction) {
    $campagne = sraListe($this->ws, [sraPersonne($this->ws, 'zed@zz.example.test', ['phone' => '0639980001'])]);
    DB::statement("DROP FUNCTION public.{$fonction}");
    expect(fn () => DB::transaction(fn () => sraApp($this->ws, fn () => (new SelectionDestinataires)->lot($this->ws, $campagne, 'entreprises'))))->toThrow(SelectionRefusee::class);
})->with(['contacts_portant_adresse', 'contacts_portant_identite']);

test('étiquette : les membres sortent dans le même ordre, par lots, sans ceux d\'un autre espace', function () {
    $tag = F::tag($this->ws, 'zz-repandue');
    $siennes = array_map(fn (int $i): int => F::fiche($this->ws, "ZZ {$i}"), range(1, 7));
    foreach (array_reverse($siennes) as $id) {
        F::lier($this->ws, $id, $tag);
    }
    F::lier($this->ws, F::fiche($this->autre, 'ZZ autre'), $tag); // incohérence : la fiche est d'un autre espace
    $campagne = sraCampagne($this->ws, ['type' => 'etiquette', 'reference' => 'zz-repandue']);
    foreach ([[0, 3, 3, $siennes[2]], [$siennes[2], 3, 3, $siennes[5]], [$siennes[5], 3, 1, null]] as [$apres, $taille, $membres, $curseur]) {
        $lot = sraApp($this->ws, fn (): LotDestinataires => (new SelectionDestinataires)->lot($this->ws, $campagne, 'entreprises', $apres, $taille));
        expect([$lot->compteurs['membres'], $lot->curseurSuivant])->toBe([$membres, $curseur]);
    }
});

test('C2 : un nombre manquant est nul, jamais zéro, et les autres cibles sont rendues ; une vraie étiquette vide vaut zéro', function () {
    F::lier($this->ws, F::fiche($this->ws, 'ZZ'), F::tag($this->ws, 'zz-une'));
    F::tag($this->ws, 'zz-vide');
    DB::table('listes_manuelles')->insert(['workspace_id' => $this->ws, 'nom' => 'ZZ liste']);
    $totaux = fn (AssistantCreation $a): array => sraApp($this->ws, fn (): array => array_column($a->cibles($this->ws, null, null), 'total', 'libelle'));
    expect($totaux(app(AssistantCreation::class)))->toBe(['ZZ liste' => 0, 'zz-une' => 1, 'zz-vide' => 0]);

    // Le temps accordé est épuisé après le premier nombre : la liste l'a eu, les étiquettes (un seul comptage groupé) restent justes.
    $s = 0;
    $lent = new AssistantCreation(app(DepotCampagnes::class), function () use (&$s): int {
        return 5 * 1_000_000_000 * $s++;
    });
    DB::table('listes_manuelles')->insert(['workspace_id' => $this->ws, 'nom' => 'ZZ seconde']);
    expect($totaux($lent))->toBe(['ZZ liste' => 0, 'ZZ seconde' => null, 'zz-une' => 1, 'zz-vide' => 0]);

    // PostgreSQL coupe le comptage (57014) : inconnu, jamais zéro, et les listes sont rendues.
    TagsController::oublierComptes($this->ws);
    DB::unprepared("CREATE FUNCTION zz_coupe(t bigint) RETURNS boolean LANGUAGE plpgsql AS \$f\$ BEGIN IF t = (SELECT id FROM tags WHERE slug = 'zz-une') THEN RAISE EXCEPTION 'trop long' USING ERRCODE = 'query_canceled'; END IF; RETURN true; END \$f\$;
        CREATE POLICY zz_coupe ON company_tag AS RESTRICTIVE USING (zz_coupe(tag_id))");
    expect($totaux(app(AssistantCreation::class)))->toBe(['ZZ liste' => 0, 'ZZ seconde' => 0, 'zz-une' => null, 'zz-vide' => null]);
});
