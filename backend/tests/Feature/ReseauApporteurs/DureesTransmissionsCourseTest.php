<?php

/**
 * MC-18 — un refus écrit PENDANT un lot du vidage n'est jamais perdu, bien que les numéros opposés ne soient lus qu'une fois par lot.
 *
 * Les courses sont JOUÉES : de vrais processus, sous le rôle applicatif (RLS armée), et une connexion tierce qui les retient au bon moment. Sans
 * `RefreshDatabase` : les sessions doivent voir des données validées. Espace propre au test, retiré à la fin. Données fictives.
 */

use App\Crm\Rgpd\DureesTransmissions;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\EspaceValide;
use Tests\Support\StatistiquesPlanStables;
use Tests\TestCase;

uses(TestCase::class);

const DTC_NUMEROS = ['+33600000041', '+33600000042', '+33600000043'];

beforeEach(function (): void {
    B::ouvrir();
    // Un nettoyage automatique de PostgreSQL sur une table de refus fait garder le lot, par prudence. De vrais processus écrivent ici : aucun verrou ne peut l'écarter, il est coupé puis remis.
    $tables = explode(', ', (new ReflectionClassConstant(DureesTransmissions::class, 'A_FERMER'))->getValue());
    $this->beforeApplicationDestroyed(static fn () => StatistiquesPlanStables::autovacuum(DB::connection(), $tables, true));
    StatistiquesPlanStables::autovacuum(DB::connection(), $tables, false);
    $this->ws = B::espace();
    $this->ouvriers = new ArrayObject;
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $entreprise = B::fiche($this->ws);
    $this->lignes = array_map(fn (string $numero, int $i): int => B::file($this->ws, ['statut' => 'refusee', 'decidee_par' => '00000000-0000-4000-8000-0000000000b1', 'decidee_le' => now()->subYear(),
        'candidats' => B::candidats($entreprise)], ['nom' => 'Exemple' . $i, 'email' => "course{$i}@example.test", 'telephone' => $numero]), DTC_NUMEROS, array_keys(DTC_NUMEROS));
});

afterEach(function (): void {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    array_map(dtcFinir(...), $this->ouvriers->getArrayCopy());
    DB::table('opt_out')->whereIn('phone', DTC_NUMEROS)->orWhere('email_hash', ListeSuppression::empreinte('course0@example.test'))->delete();
    DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte('course0@example.test'))->delete();
    EspaceValide::retirer($this->ws);
});

/** @return array{0: resource, 1: array<int, resource>} */
function dtcLancer(string ...$arguments): array
{
    $c = config('database.connections.pgsql');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/durees-transmissions-concurrentes.php'), test()->ws, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => (string) $c['database'],
        'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'CRM_DB_APP_ROLE_ENABLED' => 'true',
        'DB_APP_USERNAME' => (string) config('database.connections.pgsql_app.username'), 'DB_APP_PASSWORD' => (string) config('database.connections.pgsql_app.password'),
        'CRM_OPT_OUT_PHONE_HMAC_KEY' => str_repeat('k', 32), 'CRM_PERSON_KEY_SECRET' => str_repeat('p', 32), 'LOG_CHANNEL' => 'null',
    ]));
    expect($p)->not->toBeFalse();

    test()->ouvriers->append([$p, $tubes]);

    return [$p, $tubes];
}

/** Rend ce que l'ouvrier a écrit, une fois terminé. */
function dtcFinir(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    if (! is_resource($p)) {
        return '';
    }
    $sortie = trim(stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]));
    proc_close($p);

    return $sortie;
}

function dtcAttendreBloque(): void
{
    for ($i = 0; $i < 600; $i++) {
        if ((int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n > 0) {
            return;
        }
        usleep(25000);
    }
    throw new RuntimeException('le vidage ne s’est pas arrêté sur le verrou');
}

/** @return list<bool> par ligne : encore entière ? */
function dtcEntieres(): array
{
    return array_map(fn (int $id): bool => B::lire(test()->ws, 'reseau_enrichissements', ['id' => $id])->charge !== '{}', test()->lignes);
}

test('refus validé pendant le lot, après la lecture des numéros : la ligne est gardée', function (string $refus) {
    // `companies` se lit en dernier dans le jugement d'une ligne : le vidage s'arrête donc APRÈS avoir lu les refus et jugé le numéro de la première.
    B::dans($this->ws, fn () => DB::table('personnes')->insert(['workspace_id' => $this->ws, 'email_hash' => ListeSuppression::empreinte('course0@example.test'), 'person_key' => 'course0',
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']));
    B::contact($this->ws, (int) B::lire($this->ws, 'companies', ['workspace_id' => $this->ws])->id, ['first_name' => 'Jeanne', 'last_name' => 'Exemple0']);
    $prospect = B::dans($this->ws, function (): string { // un prospect collecté, dont une page a montré le numéro de la première ligne, jamais retenu
        [$site, $id] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'domaine' => 'zz.example.test']);
        DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $this->ws, 'site_id' => $site, 'url' => "https://zz.example.test/{$id}", 'moteur' => 'http', 'telephone' => '+33199000071']);
        DB::table('commerciaux_collectes_valeurs')->insert(['workspace_id' => $this->ws, 'commercial_id' => $id, 'champ' => 'telephone', 'valeur' => DTC_NUMEROS[0], 'origine' => 'manuelle']);

        return $id;
    });
    $this->tiers->beginTransaction();
    $this->tiers->exec('LOCK TABLE companies IN ACCESS EXCLUSIVE MODE');
    $vidage = dtcLancer('vider');
    dtcAttendreBloque();
    $empreinte = ListeSuppression::empreinte('course0@example.test');
    $espace = fn (string $table, array $v): bool => B::dans($this->ws, fn (): bool => DB::table($table)->insert($v + ['workspace_id' => $this->ws]));
    match ($refus) {
        'numéro' => expect(dtcFinir(dtcLancer('opposer', DTC_NUMEROS[0])))->toBe('FAIT'),
        'adresse' => DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => $empreinte]),
        'plainte' => DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => $empreinte, 'reason' => ListeSuppression::PLAINTE, 'source' => 'test']),
        'STOP' => [DB::statement('SET session_replication_role = replica'), $espace('envoi_oppositions', ['empreinte_adresse' => $empreinte, 'canal' => 'page', 'lien_id' => 1]), DB::statement('RESET session_replication_role')], // sans son lien
        'demande RGPD' => $espace('rgpd_requests', ['type' => 'opposition', 'status' => 'pending', 'subject_email' => 'course0@example.test', 'metadata' => '{}']),
        'registre' => $espace('envoi_oppositions_registre', ['portee' => 'adresse', 'empreinte' => $empreinte, 'valeur_chiffree' => 'fictive', 'motif' => 'test', 'auteur' => 'test']),
        'collecte' => $espace('commerciaux_collectes_oppositions', ['nature' => 'telephone', 'empreinte' => hash('sha256', DTC_NUMEROS[0])]),
        'canal d’un prospect' => $espace('commerciaux_collectes_oppositions_canaux', ['commercial_id' => $prospect, 'canal' => 'appel', 'source' => 'fiche']),
        'retrait' => B::dans($this->ws, fn () => DB::statement('INSERT INTO contacts_retires (workspace_id, siren, cle_nom) VALUES (?, ?, contacts_retires_empreinte(?, ?))', [$this->ws, '552100554', 'Zoe', 'Autre'])),
        'personne mise à l’écart' => B::dans($this->ws, fn () => DB::table('personnes')->where('workspace_id', $this->ws)->update(['opposition_at' => now()])),
        'fiche marquée' => B::dans($this->ws, fn () => DB::table('contacts')->where('workspace_id', $this->ws)->update(['metadata' => '{"telephone_ecarte_le": "2026-12-25"}'])),
        'aucun' => null,
    };
    $this->tiers->commit();
    $texte = dtcFinir($vidage);
    $sortie = json_decode($texte, true);
    if ($refus === 'aucun') { // témoin : retenu de la même façon, le lot est vidé
        expect($sortie)->toMatchArray(['refusees' => 3, 'gardees' => 0])->and(dtcEntieres())->toBe([false, false, false]);

        return;
    }
    expect(dtcEntieres())->toBe([true, true, true]);
    // Une demande RGPD arrête en plus les lots suivants.
    $refus === 'demande RGPD' ? expect($texte)->toContain('demande RGPD attend') : expect($sortie)->toMatchArray(['refusees' => 0, 'gardees' => 3]);
})->with(['numéro', 'adresse', 'plainte', 'STOP', 'demande RGPD', 'registre', 'collecte', 'canal d’un prospect', 'retrait', 'personne mise à l’écart', 'fiche marquée', 'aucun']);

test('refus en cours d’écriture, pas encore validé quand le lot se termine : au doute, tout le lot est gardé, sans attendre ; le passage suivant vide le reste', function () {
    $this->tiers->beginTransaction();
    $this->tiers->exec("INSERT INTO opt_out (scope, phone, source) VALUES ('business', '" . DTC_NUMEROS[0] . "', 'test')");
    expect(json_decode(dtcFinir(dtcLancer('vider')), true))->toMatchArray(['refusees' => 0, 'gardees' => 3])->and(dtcEntieres())->toBe([true, true, true]);
    $this->tiers->commit();
    expect(json_decode(dtcFinir(dtcLancer('vider')), true))->toMatchArray(['refusees' => 2, 'gardees' => 1])->and(dtcEntieres())->toBe([true, false, false]);
});
