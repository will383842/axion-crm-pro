<?php

/**
 * FUSIONS ET ANNULATIONS EN MÊME TEMPS : un seul ordre de verrous (fiches, puis contacts, identifiants croissants).
 *
 * Les courses sont JOUÉES : deux processus PHP réels, chacun sa connexion, et une troisième connexion qui les retient au bon moment pour
 * que le croisement ait lieu à chaque passage. Sans `RefreshDatabase` : les sessions doivent voir des données validées. Espace propre au
 * test, nettoyé à la fin ; chaîne d'audit simulée. Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Doublons\RefusFusion;
use App\Crm\Identite\CleDePersonne;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class);

const DVC_ADRESSE = 'zoe@zz-verrou.example';

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->ws = F::espace('zz-doublons-verrous');
    $this->ouvriers = [];
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
});

afterEach(function () {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    array_map(dvcFinir(...), $this->ouvriers);
    DB::statement('RESET lock_timeout');
    $ws = $this->ws;
    DB::transaction(function () use ($ws): void {
        DB::statement("SET LOCAL app.autoriser_suppression_absorbee = 'on'");
        DB::statement("SET LOCAL app.autoriser_suppression_protegee = 'on'");
        foreach (['fusions_empreintes', 'fusions_fiches', 'personnes', 'rgpd_requests', 'envoi_oppositions_registre', 'contacts', 'companies', 'contacts_retires'] as $table) {
            DB::table($table)->where('workspace_id', $ws)->delete();
        }
        // Journal en ajout seul : le garde n'est levé que pour les lignes de cet espace de test, dans cette transaction.
        DB::statement('ALTER TABLE business_events DISABLE TRIGGER USER');
        DB::table('business_events')->where('workspace_id', $ws)->delete();
        DB::statement('ALTER TABLE business_events ENABLE TRIGGER USER');
        DB::table('opt_out')->where('email_hash', hash('sha256', DVC_ADRESSE))->delete();
        DB::table('email_domaines')->where('domaine', 'zz-verrou.example')->delete();
        DB::table('workspaces')->where('id', $ws)->delete();
    });
});

/** @return array{0: resource, 1: array<int, resource>} */
function dvcLancer(string ...$arguments): array
{
    $c = config('database.connections.pgsql');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/fusion-concurrente.php'), ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'],
        'CRM_OPT_OUT_PHONE_HMAC_KEY' => str_repeat('cle-fictive-', 4), 'CRM_PERSON_KEY_SECRET' => 'secret-fictif-de-test', 'LOG_CHANNEL' => 'null',
    ]));
    expect($p)->not->toBeFalse();

    return [$p, $tubes];
}

/** Rend ce que l'ouvrier a écrit, une fois terminé. */
function dvcFinir(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    if (! is_resource($p)) {
        return '';
    }
    $sortie = trim(stream_get_contents($tubes[1]) . "\n" . stream_get_contents($tubes[2]));
    proc_close($p);

    return $sortie;
}

/** Attend que `$n` sessions soient arrêtées par le verrou d'une autre. */
function dvcAttendreBloques(int $n): void
{
    for ($i = 0; $i < 600; $i++) {
        $bloques = (int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n;
        if ($bloques >= $n) {
            return;
        }
        usleep(25000);
    }
    expect($bloques)->toBe($n, 'les ouvriers ne se sont pas arrêtés sur un verrou');
}

/**
 * A dans D, puis D dans E : trois homonymes (sur A et D), ceux de D passés sur E. Réécrits à l'envers : leur rang physique contredit leur identifiant.
 *
 * @param  array<string, string>  $premier  coordonnées du premier homonyme de A
 * @return array{fusion: int, e: int, f: int, contacts: list<int>}
 */
function dvcChaine(string $ws, array $premier = []): array
{
    [$a, $d, $e, $f] = array_map(fn (string $n): int => F::sansSiren($ws, "ZZ Verrou {$n}"), ['A', 'D', 'E', 'F']);
    $ids = array_map(static fn (int $i): int => F::contact($ws, $d, 'Zoe', "ZZVERROU{$i}"), [0, 1, 2]);
    foreach ([0, 1, 2] as $i) {
        F::contact($ws, $a, 'Zoe', "ZZVERROU{$i}", $i === 0 ? $premier : []);
    }
    $fusion = dvcFusionner($ws, $d, $a);
    dvcFusionner($ws, $e, $d);
    foreach (array_reverse($ids) as $id) {
        DB::table('contacts')->where('id', $id)->update(['email_confidence' => 'C']); // colonne indexée : nouvelle place, dans la table et dans l'index
    }

    return ['fusion' => $fusion, 'e' => $e, 'f' => $f, 'contacts' => $ids];
}

function dvcFusionner(string $ws, int $garde, int $absorbee): int
{
    return WorkspaceContext::run($ws, fn (): int => app(FusionFiches::class)->fusionner($ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
}

test('annuler une fusion PENDANT qu’une autre s’écrit au-dessus : les deux passent, sans interblocage', function (array $premier) {
    ['fusion' => $fusion, 'e' => $e, 'f' => $f, 'contacts' => $ids] = dvcChaine($this->ws, $premier);
    // Le contact du milieu est retenu : l'annulation s'arrête en tenant le premier, la fusion arrive alors.
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$ids[1]} FOR NO KEY UPDATE");
    $this->ouvriers[] = $annulation = dvcLancer($this->ws, 'annuler', (string) $fusion);
    dvcAttendreBloques(1);
    $this->ouvriers[] = $ecriture = dvcLancer($this->ws, 'fusionner', (string) $f, (string) $e);
    dvcAttendreBloques(2);
    $this->tiers->rollBack();

    expect([dvcFinir($annulation), dvcFinir($ecriture)])->toBe(['FAIT', 'FAIT'])
        ->and(DB::table('fusions_fiches')->where('id', $fusion)->value('annulee_at'))->not->toBeNull()
        ->and(DB::table('contacts')->whereIn('id', $ids)->pluck('company_id')->unique()->all())->toBe([$f]);
})->with([
    'contacts pris dans deux ordres' => [[]],
    // Rendre une adresse recalcule le score de la fiche où l'homonyme se trouve maintenant : cette fiche doit être prise avant les contacts.
    'une adresse recopiée à reprendre' => [['email' => 'zoe@zz-verrou.example.invalid', 'email_status' => 'valid']],
]);

test('annuler PENDANT qu’un import inscrit un lien au journal : l’import passe, puis l’annulation', function () {
    [$a, $d] = [F::sansSiren($this->ws, 'ZZ Verrou A'), F::sansSiren($this->ws, 'ZZ Verrou D')];
    $fusion = dvcFusionner($this->ws, $d, $a);
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM companies WHERE id = {$d} FOR KEY SHARE"); // la clé étrangère du lien posé
    $this->ouvriers[] = $annulation = dvcLancer($this->ws, 'annuler', (string) $fusion);
    dvcAttendreBloques(1);
    $this->tiers->exec("UPDATE fusions_fiches SET journal = journal WHERE id = {$fusion}"); // `noterRattachement`
    $this->tiers->commit();

    expect(dvcFinir($annulation))->toBe('FAIT');
});

test('verrou refusé par la base : rien n’est écrit, le message dit de recommencer, et recommencer suffit', function () {
    [$a, $d] = [F::sansSiren($this->ws, 'ZZ Verrou A'), F::sansSiren($this->ws, 'ZZ Verrou D')];
    F::contact($this->ws, $a, 'Zoe', 'ZZVERROU');
    $etat = fn (): array => [
        DB::table('companies')->where('workspace_id', $this->ws)->orderBy('id')->get(['id', 'deleted_at', 'metadata'])->toJson(),
        DB::table('contacts')->where('workspace_id', $this->ws)->orderBy('id')->get(['id', 'company_id', 'metadata'])->toJson(),
        DB::table('fusions_fiches')->where('workspace_id', $this->ws)->get()->toJson(),
    ];
    $bloque = function (Closure $geste) use ($etat): void {
        $avant = $etat();
        $this->tiers->beginTransaction();
        $this->tiers->exec("SELECT id FROM contacts WHERE company_id IS NOT NULL AND workspace_id = '{$this->ws}' FOR UPDATE");
        DB::statement("SET lock_timeout = '200ms'");
        $refus = null;
        try {
            $geste();
        } catch (RefusFusion $r) {
            $refus = $r;
        }
        $this->tiers->rollBack();
        expect($refus?->raison)->toBe('concurrence')
            ->and($refus->getMessage())->toContain('rien n\'a été fait')->toContain('recommencer')
            ->and($etat())->toBe($avant);
    };
    $bloque(fn () => dvcFusionner($this->ws, $d, $a));
    $fusion = dvcFusionner($this->ws, $d, $a);
    $annuler = fn () => WorkspaceContext::run($this->ws, fn () => app(FusionFiches::class)->annuler($this->ws, $fusion));
    $bloque($annuler);
    expect($annuler()['remis'])->toBe(1);
});

test('code rendu par la base : concurrence ou vraie erreur', function (string $code, string $raison) {
    [$a, $d] = [F::sansSiren($this->ws, 'ZZ Verrou A'), F::sansSiren($this->ws, 'ZZ Verrou D')];
    $panne = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$panne, $code): void {
        if ($panne && str_contains($sql, 'FROM companies') && str_contains($sql, 'FOR UPDATE')) {
            $e = new PDOException('erreur simulée');
            (new ReflectionProperty(Exception::class, 'code'))->setValue($e, $code);
            throw new QueryException('pgsql', $sql, [], $e);
        }
    });
    try {
        dvcFusionner($this->ws, $d, $a);
        $this->fail('la fusion devait être refusée');
    } catch (RefusFusion $r) {
        expect($r->raison)->toBe($raison)->and($r->getMessage())->toContain($code);
    }
    $panne = false;
    expect(dvcFusionner($this->ws, $d, $a))->toBeGreaterThan(0);
})->with([['40P01', 'concurrence'], ['40001', 'concurrence'], ['55P03', 'concurrence'], ['57014', 'delai_depasse'], ['23514', 'erreur_base']]);

test('interblocage pendant l’écriture d’audit (transaction imbriquée) : même refus, rien n’est écrit, à la fusion comme à l’annulation', function () {
    [$a, $d] = [F::sansSiren($this->ws, 'ZZ Verrou A'), F::sansSiren($this->ws, 'ZZ Verrou D')];
    F::contact($this->ws, $a, 'Zoe', 'ZZVERROU');
    $etat = fn (): array => array_map(fn (string $t): string => DB::table($t)->where('workspace_id', $this->ws)->orderBy('id')->get()->toJson(), ['companies', 'contacts', 'fusions_fiches']);
    // La VRAIE chaîne d'audit : elle ouvre sa transaction, où Laravel change l'erreur en `DeadlockException`. Rien n'y est validé ici.
    $avecAudit = new FusionFiches(new AuditHashChain);
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'pg_advisory_xact_lock')) {
            $e = new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected');
            (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '40P01');
            throw new QueryException('pgsql', $sql, [], $e);
        }
    });
    $refuse = function (Closure $geste) use ($etat): void {
        $avant = $etat();
        $recu = null;
        try {
            WorkspaceContext::run($this->ws, $geste);
        } catch (Throwable $e) {
            $recu = $e;
        }
        expect($recu)->toBeInstanceOf(RefusFusion::class)
            ->and($recu->raison)->toBe('concurrence')
            ->and($recu->getMessage())->toContain('40P01')
            ->and(DB::transactionLevel())->toBe(0)
            ->and($etat())->toBe($avant);
    };

    $refuse(fn () => $avecAudit->fusionner($this->ws, $d, $a, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
    $fusion = dvcFusionner($this->ws, $d, $a);
    $refuse(fn () => $avecAudit->annuler($this->ws, $fusion));
});

/**
 * Une fusion est arrêtée à mi-chemin de ses contacts : elle tient les fiches et le premier, attend le deuxième, prendra le troisième. L'autre
 * écriture arrive alors. Avant : elle prenait le troisième (ou la personne) d'abord, puis attendait la fusion, qui l'attendait à son tour.
 */
test('une autre écriture de contacts PENDANT une fusion : les deux passent, sans interblocage', function (string $geste) {
    config(['crm.person_key.secret' => 'secret-fictif-de-test']);
    $cle = CleDePersonne::pour(DVC_ADRESSE);
    [$a, $d, $f] = array_map(fn (string $n): int => F::sansSiren($this->ws, "ZZ Verrou {$n}"), ['A', 'D', 'F']);
    $corrige = in_array($geste, ['corriger', 'completer'], true);
    // La même personne sur deux fiches de A (la première, la troisième) ; pour une correction, elle a refusé d'être appelée sur une autre fiche.
    $ids = [
        F::contact($this->ws, $a, 'Zoe', 'ZZVERROU0', $geste === 'verifier-emails' ? [] : ['person_key' => $cle]),
        F::contact($this->ws, $a, 'Zoe', 'ZZVERROU1'),
        F::contact($this->ws, $a, 'Zoe', 'ZZVERROU2', $corrige ? [] : ['email' => DVC_ADRESSE]),
    ];
    if ($corrige) {
        F::contact($this->ws, $f, 'Zoe', 'ZZVERROU', ['person_key' => $cle, 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]);
    }
    DB::table('personnes')->insert(['workspace_id' => $this->ws, 'person_key' => $cle, 'email' => DVC_ADRESSE, 'premiere_source' => 'test',
        'premiere_source_at' => now(), 'legal_basis' => 'consent', 'contact_id' => $ids[0], 'company_id' => $a]);

    $marques = fn (string $sql): array => DB::table('contacts')->whereIn('id', $ids)->whereRaw($sql)->orderBy('id')->pluck('id')->all();

    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$ids[1]} FOR NO KEY UPDATE");
    $this->ouvriers[] = $fusion = dvcLancer($this->ws, 'fusionner', (string) $d, (string) $a);
    dvcAttendreBloques(1);
    $this->ouvriers[] = $autre = dvcLancer($this->ws, $geste, (string) $ids[2], DVC_ADRESSE);
    dvcAttendreBloques(2);
    $this->tiers->rollBack();

    expect([dvcFinir($fusion), dvcFinir($autre)])->toBe(['FAIT', 'FAIT'])
        ->and(DB::table('contacts')->whereIn('id', $ids)->pluck('company_id')->unique()->all())->toBe([$d])
        // Et l'autre écriture a bien fait son travail : le refus ou l'opposition atteint les deux fiches de la personne, elles seules.
        ->and(match ($geste) {
            'effacer' => $marques('deleted_at IS NOT NULL'),
            'verifier-emails' => $marques("email_status = 'invalid'"),
            default => $marques("metadata ->> 'telephone_ecarte_le' IS NOT NULL"),
        })->toBe($geste === 'verifier-emails' ? [$ids[2]] : [$ids[0], $ids[2]])
        ->and(DB::table('personnes')->where('contact_id', $ids[0])->whereNotNull('opposition_at')->exists())->toBe($geste === 'effacer');
})->with([
    'correction à la main' => 'corriger', 'ajout qui complète une fiche' => 'completer',
    'opposition reçue du site' => 'effacer', 'vérification des adresses' => 'verifier-emails',
]);

test('oppositions illisibles à cause d’un verrou ou d’un délai : le vrai motif, et jamais de fusion', function (string $table, string $limite, string $raison) {
    [$a, $d] = [F::sansSiren($this->ws, 'ZZ Verrou A', ['phone' => '0400000010']), F::sansSiren($this->ws, 'ZZ Verrou D')];
    F::contact($this->ws, $a, 'Zoe', 'ZZVERROU', ['linkedin_url' => 'https://www.linkedin.com/in/zz-fictif']);
    F::contact($this->ws, $d, 'Zoe', 'ZZVERROU');
    $etat = fn (): array => array_map(fn (string $t): string => DB::table($t)->where('workspace_id', $this->ws)->orderBy('id')->get()->toJson(), ['companies', 'contacts', 'fusions_fiches']);
    $avant = $etat();
    $this->tiers->beginTransaction();
    $this->tiers->exec("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
    DB::statement("SET {$limite} = '300ms'");
    try {
        dvcFusionner($this->ws, $d, $a);
        $this->fail('la fusion devait être refusée');
    } catch (RefusFusion $r) {
        expect($r->raison)->toBe($raison);
    } finally {
        $this->tiers->rollBack();
        DB::statement("RESET {$limite}");
    }
    expect($etat())->toBe($avant)->and(dvcFusionner($this->ws, $d, $a))->toBeGreaterThan(0);
})->with(['envoi_oppositions_registre', 'envoi_oppositions_linkedin'])->with([['lock_timeout', 'concurrence'], ['statement_timeout', 'delai_depasse']]);
