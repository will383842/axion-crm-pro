<?php

/**
 * Deux recherches rendues rapides SOUS LE RÔLE CLOISONNÉ (suite 2 de #1181, #1159) : qui d'autre porte cette adresse, sous toute écriture que le
 * registre ferme avec elle ; et l'état du téléphone d'un contact, qui relisait toute la table pour chaque écriture du numéro.
 *
 * Mesure : les LIGNES LUES par le vrai geste (`pg_stat_xact_user_tables`), jamais une durée. Tout est semé puis analysé dans la transaction du test : l'analyse
 * automatique ne voit pas ces lignes et ne peut pas changer le plan. Aucun `enable_seqscan = off` : relire la table reste un choix possible. Données FICTIVES.
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutTelephone;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const IAN_MIGRATION = 'migrations/2026_12_22_000873_index_adresses_numeros.php';

const IAN_INDEX = ['idx_companies_adresse_sans_alias', 'idx_contacts_adresse_sans_alias', 'idx_contacts_refus_telephone'];

const IAN_FONCTION = 'fiches_a_l_adresse';

const IAN_VOLUME = 3000;

/** @return list<string> ceux des trois index qui existent et sont VALIDES */
function ianIndex(): array
{
    return DB::table('pg_index as i')->join('pg_class as c', 'c.oid', '=', 'i.indexrelid')->where('i.indisvalid', true)->whereIn('c.relname', IAN_INDEX)->orderBy('c.relname')->pluck('c.relname')->all();
}

function ianSousRole(string $ws, Closure $geste): mixed
{
    DB::statement('SET LOCAL ROLE ' . config('database.connections.pgsql_app.username'));
    expect(DB::selectOne('SELECT rolsuper OR rolbypassrls AS libre FROM pg_roles WHERE rolname = current_user')->libre)->toBeFalse();
    $rendu = WorkspaceContext::run($ws, $geste);
    DB::statement('RESET ROLE');

    return $rendu;
}

/** @return array{0: mixed, 1: int} ce que rend le geste, et les lignes de `contacts` et `companies` qu'il a lues */
function ianLues(Closure $geste): array
{
    $lues = static fn (): int => (int) DB::selectOne("SELECT sum(seq_tup_read + coalesce(idx_tup_fetch, 0)) AS n FROM pg_stat_xact_user_tables WHERE relname IN ('contacts', 'companies')")->n;
    $avant = $lues();

    return [$geste(), $lues() - $avant];
}

/**
 * Des fiches et des contacts ordinaires ; un contact sur 200 a refusé d'être appelé. Tous à la MÊME adresse et au MÊME numéro : semées puis annulées, des milliers de
 * valeurs différentes laisseraient les index existants gonflés de pages mortes, et le plan d'un autre test (`DoublonsServisParDesIndexTest`) en changerait.
 */
function ianVolume(string $ws): void
{
    DB::insert("INSERT INTO companies (workspace_id, siren, denomination, email_generic, discovery_source, created_at, updated_at)
        SELECT ?::uuid, (930000000 + g)::text, 'ZZ Volume ' || g, 'accueil@volume.example.invalid', 'insee', now(), now() FROM generate_series(1, ?::int) g", [$ws, IAN_VOLUME]);
    DB::insert("INSERT INTO contacts (workspace_id, company_id, first_name, last_name, email, phone, metadata, created_at, updated_at)
        SELECT c.workspace_id, c.id, 'Zz', 'ZZVOLUME' || c.id, CASE WHEN n % 3 = 0 THEN 'accueil@volume.example.invalid' END, '06 99 00 00 00',
            CASE WHEN n % 200 = 0 THEN '{\"telephone_ecarte_le\": \"2026-12-01\"}'::jsonb ELSE '{}'::jsonb END, now(), now()
        FROM companies c, LATERAL (SELECT right(c.siren, 6)::int AS n) x WHERE c.workspace_id = ? AND c.siren LIKE '93%'", [$ws]);
    DB::statement('ANALYZE companies');
    DB::statement('ANALYZE contacts');
}

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->ws = F::espace('zz-index-adresses');
});

test('les trois index sont posés ; la migration se rejoue, reprend un index resté invalide, et son retour ne retire que ce qu’elle a posé', function () {
    $m = require database_path(IAN_MIGRATION);
    $autres = static fn (): int => DB::table('pg_indexes')->where('schemaname', 'public')->whereNotIn('indexname', IAN_INDEX)->count();
    $fonctions = static fn (): int => DB::table('pg_proc')->where('proname', IAN_FONCTION)->count();
    $avant = $autres();
    expect($m->withinTransaction)->toBeFalse()->and(ianIndex())->toBe(IAN_INDEX)->and($fonctions())->toBe(1);

    $ancien = (int) DB::selectOne("SELECT 'idx_contacts_adresse_sans_alias'::regclass::oid::bigint AS o")->o;
    DB::statement('UPDATE pg_index SET indisvalid = false WHERE indexrelid = ?::oid', [$ancien]); // création coupée
    expect(ianIndex())->toHaveCount(2);
    $m->up();
    expect(ianIndex())->toBe(IAN_INDEX)->and((int) DB::selectOne("SELECT 'idx_contacts_adresse_sans_alias'::regclass::oid::bigint AS o")->o)->not->toBe($ancien);
    $m->up();

    $m->down();
    expect(ianIndex())->toBe([])->and($fonctions())->toBe(0)->and($autres())->toBe($avant);
    $m->up();
    expect(ianIndex())->toBe(IAN_INDEX)->and($fonctions())->toBe(1);
});

test('adresse partagée : le compte lit quelques lignes, pas la table, sous les deux rôles ; toutes les écritures y sont', function () {
    ianVolume($this->ws);
    $fiche = F::fiche($this->ws, 'ZZ Organisation', ['email_generic' => 'Zed@zz-partage.example.invalid.']);
    $elle = F::contact($this->ws, $fiche, 'Zed', 'ZZELLE', ['email' => 'zed@zz-partage.example.invalid']);
    F::contact($this->ws, $fiche, 'Zac', 'ZZCOLLEGUE', ['email' => 'ZED+presse@zz-partage.example.invalid']);
    F::contact($this->ws, $fiche, 'Zoé', 'ZZRETIREE', ['email' => 'zed@zz-partage.example.invalid', 'deleted_at' => now()]);
    F::fiche($this->ws, 'ZZ Retiree', ['email_generic' => 'zed@zz-partage.example.invalid', 'deleted_at' => now()]);
    foreach ([['ZZ Journaliste', null], ['ZZ Journaliste retire', now()]] as [$nom, $retire]) {
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => $nom, 'email' => 'zed+actu@zz-partage.example.invalid', 'deleted_at' => $retire, 'created_at' => now(), 'updated_at' => now()]);
    }
    $compter = fn (): int => (new ReflectionMethod(FusionFiches::class, 'autresPorteurs'))->invoke(null, $this->ws, ['zed@zz-partage.example.invalid'], [$elle]);

    foreach ([ianLues($compter), ianLues(fn () => ianSousRole($this->ws, $compter))] as [$nombre, $lues]) {
        expect($nombre)->toBe(3)->and($lues)->toBeGreaterThan(0)->toBeLessThan(100);
    }
});

test('état du téléphone, rôle cloisonné : seules les fiches qui ont refusé sont relues, pas toute la table', function () {
    ianVolume($this->ws);
    $fiche = F::fiche($this->ws, 'ZZ Telephones');
    $refus = ['phone' => '+33 6 00 00 00 21', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])];
    F::contact($this->ws, $fiche, 'Zed', 'ZZREFUS', $refus);
    $meme = F::contact($this->ws, F::fiche($this->ws, 'ZZ Ailleurs'), 'Zed', 'ZZREFUS', ['phone' => '06.00.00.00.21']); // même nom, même numéro, autre écriture
    $libre = F::contact($this->ws, $fiche, 'Zoé', 'ZZLIBRE', ['phone' => '06 00 00 00 22']);
    $lire = fn (): array => ianLues(fn () => ianSousRole($this->ws, fn (): array => (new StatutTelephone)->pourContacts($this->ws, [$meme, $libre])));
    $attendu = [$meme => StatutTelephone::OPPOSE, $libre => StatutTelephone::OUVERT];

    [$etats, $lues] = $lire();
    expect($etats)->toBe($attendu)->and($lues)->toBeLessThan(IAN_VOLUME / 4);

    // Témoin : sans l'index, le même geste relit la table au moins une fois par numéro.
    DB::statement('DROP INDEX idx_contacts_refus_telephone');
    [$etats, $lues] = $lire();
    expect($etats)->toBe($attendu)->and($lues)->toBeGreaterThan(2 * IAN_VOLUME);
});

test('l’expression du code est bien celle des index : si `sansAliasSql` change seule, ce test rougit', function (string $table, string $colonne, string $index) {
    // Copie vide qui ne porte QUE cet index, à sa définition réelle : sur la vraie table, presque vide, le planificateur
    // prend parfois un index voisin, selon les statistiques du moment.
    $definition = (string) DB::scalar('SELECT pg_get_indexdef(?::regclass)', ["public.{$index}"]);
    DB::statement("CREATE TEMP TABLE ian_copie (LIKE public.{$table}) ON COMMIT DROP");
    DB::statement(str_replace(" ON public.{$table} ", ' ON pg_temp.ian_copie ', $definition, $remplaces));
    expect($remplaces)->toBe(1);
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = static fn (string $expression): string => implode("\n", array_column(DB::select("EXPLAIN SELECT id FROM pg_temp.ian_copie WHERE strpos({$colonne}::text, '@') > 0 AND {$expression} = ?", ['zed@zz.example.invalid']), 'QUERY PLAN'));
    expect($plan(FormesAdresse::sansAliasSql($colonne)))->toContain($index)->toContain('Index Cond')
        ->and($plan("rtrim(lower({$colonne}::text), '.')"))->not->toContain('Index Cond'); // témoin
})->with([['contacts', 'email', 'idx_contacts_adresse_sans_alias'], ['companies', 'email_generic', 'idx_companies_adresse_sans_alias']]);

test('la fonction ne rend rien d’un autre espace, même demandé, ni sans contexte, et n’est pas ouverte à tous', function () {
    $autre = F::espace('zz-index-ailleurs');
    $attendues = [];
    foreach ([$this->ws, $autre] as $ws) { // la MÊME adresse des deux côtés, contact et organisation
        $fiche = F::fiche($ws, 'ZZ Organisation', ['email_generic' => 'zed@zz.example.invalid']);
        $attendues[$ws] = ["companies {$fiche}", 'contacts ' . F::contact($ws, $fiche, 'Zed', 'ZZPORTEUR', ['email' => 'zed@zz.example.invalid'])];
    }
    $lire = static fn (string $ws): array => array_column(DB::select("SELECT genre || ' ' || id AS f FROM public.fiches_a_l_adresse(?::uuid, ARRAY[?]::text[]) ORDER BY 1", [$ws, 'zed@zz.example.invalid']), 'f');
    expect(ianSousRole($autre, fn (): array => $lire($autre)))->toBe($attendues[$autre])->and(ianSousRole($this->ws, fn (): array => $lire($this->ws)))->toBe($attendues[$this->ws])
        ->and(ianSousRole($this->ws, fn (): array => $lire($autre)))->toBe([]); // un autre que celui du contexte
    WorkspaceContext::clear();
    expect($lire($autre))->toBe([]); // aucun contexte
    $f = DB::selectOne('SELECT prosecdef, provolatile, proconfig::text AS config, proacl::text AS droits FROM pg_proc WHERE proname = ?', [IAN_FONCTION]);
    expect($f->prosecdef)->toBeTrue()->and($f->provolatile)->toBe('s')->and($f->config)->toContain('search_path=pg_catalog, public')
        ->and($f->droits)->toContain(config('database.connections.pgsql_app.username') . '=X/')->not->toMatch('/[{,]=X/');
});
