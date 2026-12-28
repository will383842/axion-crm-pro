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
use App\Crm\Doublons\VerrousContacts;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\SiteSyncEvent;
use App\Crm\Ingest\SiteSyncIngestService;
use App\Crm\Rgpd\SiteGdprService;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EspaceValide;
use Tests\TestCase;

uses(TestCase::class);

const DVC_ADRESSE = 'zoe@zz-verrou.example';

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->ws = F::espace('zz-doublons-verrous');
    // Le premier espace créé : c'est là qu'une commande sans `--workspace` range son passage. Il repart ainsi avec l'espace du test.
    DB::table('workspaces')->where('id', $this->ws)->update(['created_at' => '2000-01-01']);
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
    EspaceValide::retirer($this->ws);
    DB::table('opt_out')->where('email_hash', hash('sha256', DVC_ADRESSE))->delete();
    DB::table('crm_outbound_events')->where('email_hash', hash('sha256', DVC_ADRESSE))->delete();
    DB::table('email_domaines')->where('domaine', 'zz-verrou.example')->delete();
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
            'effacer', 'console-effacement' => $marques('deleted_at IS NOT NULL'),
            'verifier-emails' => $marques("email_status = 'invalid'"),
            default => $marques("metadata ->> 'telephone_ecarte_le' IS NOT NULL"),
        })->toBe($geste === 'verifier-emails' ? [$ids[2]] : match ($geste) {
            'console-effacement' => [$ids[2]], // l'adresse seule : la console ne connaît pas la clé du site
            'console-opposition', 'site-opposition' => [$ids[0]], // un autre nom à la même adresse : une autre personne, jamais marquée
            default => [$ids[0], $ids[2]],
        })
        ->and(DB::table('personnes')->where('contact_id', $ids[0])->whereNotNull('opposition_at')->exists())->toBe(in_array($geste, ['effacer', 'console-effacement'], true));
})->with([
    'correction à la main' => 'corriger', 'ajout qui complète une fiche' => 'completer',
    'demande d’effacement reçue du site' => 'effacer', 'opposition générale reçue du site' => 'site-opposition', 'effacement depuis la console' => 'console-effacement', 'opposition depuis la console' => 'console-opposition', 'vérification des adresses' => 'verifier-emails',
]);

test('opposition générale reçue du site : la fermeture des numéros, annulée par un interblocage, est rejouée entière, ni perdue ni doublée', function () {
    config(['crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $this->ws)->value('slug'), 'crm.person_key.secret' => 'secret-fictif-de-test']);
    $numero = '+33700000011';
    $fiche = F::contact($this->ws, F::sansSiren($this->ws, 'ZZ Verrou A'), 'Zoe', 'ZZVERROU', ['email' => DVC_ADRESSE, 'phone' => $numero]);
    $pannes = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$pannes): void {
        if ($pannes === 0 && str_contains($sql, 'insert into "opt_out"') && DB::table('opt_out')->where('email_hash', hash('sha256', DVC_ADRESSE))->exists()) {
            $pannes++;
            $e = new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected');
            (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '40P01');
            throw new QueryException('pgsql', $sql, [], $e);
        }
    });
    try {
        app(SiteSyncIngestService::class)->ingest(SiteSyncEvent::fromArray(['schema_version' => 1, 'event_id' => 'zz-verrou-rejeu', 'event_type' => 'newsletter_optout', 'occurred_at' => now()->toAtomString(),
            'subject_ref' => 'site:email_opposition:zz', 'person' => ['person_key' => CleDePersonne::pour(DVC_ADRESSE), 'email' => DVC_ADRESSE]]));
        expect($pannes)->toBe(1)
            ->and(DB::table('opt_out')->where('email_hash', hash('sha256', DVC_ADRESSE))->count())->toBe(1)
            ->and(DB::table('opt_out')->where('phone', $numero)->orderBy('scope')->pluck('scope')->all())->toBe(['business', 'vivier'])
            ->and(DB::table('activities')->where('workspace_id', $this->ws)->count())->toBe(1)
            ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->toContain('telephone_ecarte_le');
    } finally {
        DB::table('opt_out')->where('phone', $numero)->delete();
    }
});

/** L'opposition est arrivée et enregistrée : X est au registre (d'un univers pour le site seul ici, des deux pour la console), avec une demande. */
function dvcOppositionEnregistree(string $ws): array
{
    return [DB::table('opt_out')->where('email_hash', hash('sha256', DVC_ADRESSE))->count(), DB::table('rgpd_requests')->where('workspace_id', $ws)->count()];
}

/** @return list<int> les contacts de l'espace mis à l'écart */
function dvcEcartes(string $ws): array
{
    return DB::table('contacts')->where('workspace_id', $ws)->whereRaw("deleted_at IS NOT NULL AND metadata ->> 'mis_a_l_ecart_le' IS NOT NULL")->orderBy('id')->pluck('id')->all();
}

/** @return list<int> les contacts que cette opposition a atteints : mis à l'écart, ou fermés au téléphone pour l'opposition de la console, qui ne masque rien */
function dvcAtteintes(string $ws, string $voie): array
{
    return $voie !== 'console-opposition' ? dvcEcartes($ws)
        : DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->orderBy('id')->pluck('id')->all();
}

/** Comme `dvcAttendreBloques`, mais rend aussi la main si l'ouvrier est allé au bout sans attendre personne : c'est au résultat de le dire. */
function dvcAttendreBloquesOuFini(int $n, array $ouvrier): void
{
    for ($i = 0; $i < 600 && proc_get_status($ouvrier[0])['running']; $i++) {
        if ((int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n >= $n) {
            return;
        }
        usleep(25000);
    }
}

dataset('dvc_voies', ['site' => 'effacer', 'effacement console' => 'console-effacement', 'opposition console' => 'console-opposition']);

/**
 * L'autre écriture tient les contacts et n'a pas fini quand l'opposition arrive : au réveil, ce qui portait l'adresse ne la porte plus, ou
 * l'inverse. Toutes les fiches de la personne sont mises à l'écart, et aucune autre.
 */
test('une opposition reçue PENDANT une autre écriture n’oublie aucune fiche de la personne', function (string $cas, string $voie) {
    [$a, $b] = [F::sansSiren($this->ws, 'ZZ Verrou A'), F::sansSiren($this->ws, 'ZZ Verrou B')];
    // La fiche de B a le PLUS PETIT identifiant : elle n'apparaît qu'à la relecture, et se verrouille pourtant avant l'autre.
    $surB = F::contact($this->ws, $b, 'Zoe', 'ZZVERROU');
    $surA = F::contact($this->ws, $a, 'Zoe', 'ZZVERROU', ['email' => DVC_ADRESSE]);
    $collegue = F::contact($this->ws, $a, 'Zia', 'ZZCOLLEGUE', ['email' => 'zia@zz-verrou.example']);
    if ($cas === 'correction') {
        $this->tiers->beginTransaction();
        $this->tiers->exec("UPDATE contacts SET email = 'autre@zz-verrou.example' WHERE id = {$surA}");
    } else {
        $fusion = $cas === 'annulation' ? dvcFusionner($this->ws, $b, $a) : null;
        // Une activité retenue arrête la fusion ou l'annulation APRÈS ses contacts.
        $activite = DB::table('activities')->insertGetId(['workspace_id' => $this->ws, 'type' => 'task', 'kind' => 'task', 'subject_type' => 'company',
            'subject_id' => $fusion === null ? $a : $b, 'contact_id' => $surA, 'created_at' => now()]);
        $this->tiers->beginTransaction();
        $this->tiers->exec("SELECT id FROM activities WHERE id = {$activite} FOR UPDATE");
        $this->ouvriers[] = $autre = $fusion === null ? dvcLancer($this->ws, 'fusionner', (string) $b, (string) $a) : dvcLancer($this->ws, 'annuler', (string) $fusion);
        dvcAttendreBloques(1);
    }
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloques($cas === 'correction' ? 1 : 2);
    $this->tiers->commit();

    expect(isset($autre) ? dvcFinir($autre) : 'FAIT')->toBe('FAIT')->and(dvcFinir($opposition))->toBe('FAIT')
        ->and(dvcAtteintes($this->ws, $voie))->toBe($cas === 'correction' ? [$surA] : [$surB, $surA])
        ->and(DB::table('contacts')->where('id', $collegue)->whereNull('deleted_at')->whereRaw("metadata ->> 'telephone_ecarte_le' IS NULL")->exists())->toBeTrue()
        ->and(dvcOppositionEnregistree($this->ws))->toBe($voie === 'effacer' ? [1, 1] : [2, 1]);
})->with(['correction', 'annulation', 'fusion'])->with('dvc_voies');

test('adresse partagée : celle qui la quitte PENDANT une opposition ne fait pas marquer sa collègue', function () {
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $zoe = F::contact($this->ws, $a, 'Zoe', 'ZZVERROU', ['email' => DVC_ADRESSE]);
    F::contact($this->ws, $a, 'Zia', 'ZZCOLLEGUE', ['email' => DVC_ADRESSE]);
    $this->tiers->beginTransaction();
    $this->tiers->exec("UPDATE contacts SET email = 'autre@zz-verrou.example' WHERE id = {$zoe}");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, 'console-opposition', '0', DVC_ADRESSE);
    dvcAttendreBloquesOuFini(1, $opposition);
    $this->tiers->commit();

    // On ne sait pas laquelle refuse : l'adresse est fermée, personne n'est marqué.
    expect(dvcFinir($opposition))->toBe('FAIT')->and(dvcAtteintes($this->ws, 'console-opposition'))->toBe([])
        ->and(dvcOppositionEnregistree($this->ws))->toBe([2, 1]);
});

/**
 * L'adresse arrive sur une fiche qui ne désignait pas encore la personne : aucune ligne commune à attendre. Un tiers retient l'entreprise
 * de cette fiche : l'écriture est commencée, pas validée, quand l'opposition arrive.
 */
test('l’adresse s’écrit sur une nouvelle fiche PENDANT que l’opposition arrive : cette fiche n’est pas oubliée', function (string $geste, string $voie) {
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $sansAdresse = F::contact($this->ws, $a, 'Zoe', 'ZZVERROU');
    $collegue = F::contact($this->ws, $a, 'Zia', 'ZZCOLLEGUE', ['email' => 'zia@zz-verrou.example']);
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM companies WHERE id = {$a} FOR UPDATE");
    $this->ouvriers[] = $ecriture = dvcLancer($this->ws, $geste, (string) $sansAdresse, DVC_ADRESSE);
    dvcAttendreBloques(1);
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloquesOuFini(2, $opposition);
    $this->tiers->rollBack();

    // La demande d'opposition de la console compte dès son dépôt, avant d'être traitée : la correction le dit déjà.
    expect([dvcFinir($ecriture), dvcFinir($opposition)])->toBe([$geste === 'corriger' && $voie === 'console-opposition' ? 'ok, opposée' : 'FAIT', 'FAIT']);
    $porteuse = DB::table('contacts')->where('workspace_id', $this->ws)->where('email', DVC_ADRESSE)->pluck('id')->all();
    expect($porteuse)->toHaveCount(1)->and($porteuse)->not->toContain($collegue)
        ->and($geste === 'ajouter' || $porteuse === [$sansAdresse])->toBeTrue()
        ->and(dvcAtteintes($this->ws, $voie))->toBe($porteuse)
        ->and(dvcOppositionEnregistree($this->ws))->toBe($voie === 'effacer' ? [1, 1] : [2, 1]);
})->with(['corriger', 'completer', 'ajouter'])->with('dvc_voies');

test('deux imports des mêmes adresses, en ordre inverse : aucun interblocage, chaque personne créée une fois', function () {
    $a = F::sansSiren($this->ws, 'ZZ Verrou Import');
    $repere = (string) F::contact($this->ws, $a, 'Zia', 'ZZREPERE');
    $adresses = ['un@zz-verrou.example', 'deux@zz-verrou.example'];
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM companies WHERE id = {$a} FOR UPDATE"); // chacun est arrêté à sa première ligne
    foreach ([$adresses, array_reverse($adresses)] as $i => $ordre) {
        $this->ouvriers[] = dvcLancer($this->ws, 'importer', $repere, implode(',', $ordre));
        dvcAttendreBloques($i + 1);
    }
    $this->tiers->rollBack();

    $rendus = array_map(dvcFinir(...), $this->ouvriers);
    sort($rendus);
    expect($rendus)->toBe(['0 créés', '2 créés'])->and(DB::table('contacts')->where('workspace_id', $this->ws)->whereIn('email', $adresses)->count())->toBe(2);
});

test('l’opposition est en cours quand l’adresse s’écrit : l’écriture l’attend, puis la lit au registre', function (string $geste, string $voie) {
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $connue = F::contact($this->ws, $a, 'Zoe', 'ZZVERROU0', ['email' => DVC_ADRESSE]);
    $sansAdresse = F::contact($this->ws, $a, 'Zoe', 'ZZVERROU1');
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$connue} FOR NO KEY UPDATE");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloques(1);
    $this->ouvriers[] = $ecriture = dvcLancer($this->ws, $geste, (string) $sansAdresse, DVC_ADRESSE);
    dvcAttendreBloquesOuFini(2, $ecriture);
    $this->tiers->rollBack();

    // Ajouter ou compléter : refusé. Corriger à la main : écrit comme aujourd'hui après une opposition, et dit opposé.
    expect([dvcFinir($opposition), dvcFinir($ecriture)])->toBe(['FAIT', $geste === 'corriger' ? 'ok, opposée' : 'opposition'])
        ->and(DB::table('contacts')->where('workspace_id', $this->ws)->where('email', DVC_ADRESSE)->count())->toBe($geste === 'corriger' ? 2 : 1)
        ->and(dvcAtteintes($this->ws, $voie))->toContain($connue);
})->with(['corriger', 'completer', 'ajouter'])->with('dvc_voies');

test('une opposition PENDANT la correction d’une autre fiche de la personne : les deux passent, sans interblocage', function (string $geste) {
    config(['crm.person_key.secret' => 'secret-fictif-de-test']);
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $cle = CleDePersonne::pour(DVC_ADRESSE);
    // La première et la deuxième portent sa clé (la deuxième refuse les appels), la troisième n'a que l'adresse.
    $ids = [
        F::contact($this->ws, $a, 'Zoe', 'ZZVERROU0', ['person_key' => $cle]),
        F::contact($this->ws, $a, 'Zoe', 'ZZVERROU1', ['person_key' => $cle, 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]),
        F::contact($this->ws, $a, 'Zoe', 'ZZVERROU2', ['email' => DVC_ADRESSE]),
    ];
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$ids[1]} FOR NO KEY UPDATE");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, 'effacer', '0', DVC_ADRESSE);
    dvcAttendreBloques(1);
    $this->ouvriers[] = $correction = dvcLancer($this->ws, $geste, (string) $ids[2], DVC_ADRESSE);
    dvcAttendreBloques(2);
    $this->tiers->rollBack();

    // La correction arrive après : la fiche est à la corbeille, elle ne la trouve plus. L'ajout, lui, lit d'abord le registre.
    expect([dvcFinir($opposition), dvcFinir($correction)])->toBe(['FAIT', $geste === 'completer' ? 'opposition' : 'introuvable'])
        ->and(dvcEcartes($this->ws))->toBe($ids)
        ->and(dvcOppositionEnregistree($this->ws))->toBe([1, 1]);
})->with(['corriger', 'completer']);

test('une opposition annulée par un interblocage est rejouée ici même, jamais perdue', function (string $voie) {
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $contact = F::contact($this->ws, $a, 'Zoe', 'ZZVERROU', ['email' => DVC_ADRESSE]);
    $personne = DB::table('personnes')->insertGetId(['workspace_id' => $this->ws, 'person_key' => 'zz-cle', 'email' => DVC_ADRESSE, 'premiere_source' => 'test',
        'premiere_source_at' => now(), 'legal_basis' => 'consent']);
    // Une écriture qui prend la personne puis son contact : l'ordre inverse. La base lui laisse la main et annule l'opposition. Celle de la
    // console n'écrit pas la personne : elle est arrêtée au registre, déjà en tenant le contact.
    $this->tiers->exec("SET deadlock_timeout = '30s'");
    $this->tiers->beginTransaction();
    $this->tiers->exec($voie === 'console-opposition' ? 'LOCK TABLE crm_outbound_events IN SHARE MODE' : "SELECT id FROM personnes WHERE id = {$personne} FOR UPDATE");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloques(1);
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$contact} FOR UPDATE");
    $this->tiers->commit();

    expect(dvcFinir($opposition))->toBe('FAIT')
        ->and(dvcAtteintes($this->ws, $voie))->toBe([$contact])
        ->and(DB::table('personnes')->where('id', $personne)->whereNotNull('opposition_at')->exists())->toBe($voie !== 'console-opposition')
        // Un seul avis au site par univers, une seule demande, traitée.
        ->and(DB::table('crm_outbound_events')->where('email_hash', hash('sha256', DVC_ADRESSE))->count())->toBe($voie === 'effacer' ? 0 : 2)
        ->and(DB::table('rgpd_requests')->where('workspace_id', $this->ws)->value('status'))->toBe($voie === 'effacer' ? 'pending' : 'done')
        ->and(dvcOppositionEnregistree($this->ws))->toBe($voie === 'effacer' ? [1, 1] : [2, 1]);
})->with('dvc_voies');

test('opposition rejouée : une fiche vue au premier essai reste retenue, même si l’adresse vient d’en partir', function (string $voie) {
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $ids = array_map(fn (int $i): int => F::contact($this->ws, $a, $i === 0 ? 'Zoe' : 'Z', 'ZZVERROU', ['email' => DVC_ADRESSE]), [0, 1]);
    // L'autre écriture change l'adresse de la seconde, puis demande la première : la base annule l'opposition, qui repart.
    $this->tiers->exec("SET deadlock_timeout = '30s'");
    $this->tiers->beginTransaction();
    $this->tiers->exec("UPDATE contacts SET email = 'autre@zz-verrou.example' WHERE id = {$ids[1]}");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloques(1);
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$ids[0]} FOR UPDATE");
    $this->tiers->commit();

    expect(dvcFinir($opposition))->toBe('FAIT')->and(dvcAtteintes($this->ws, $voie))->toBe($ids)
        ->and(dvcOppositionEnregistree($this->ws))->toBe($voie === 'effacer' ? [1, 1] : [2, 1]);
})->with('dvc_voies');

/** Une transmission validée, dont la fiche est celle-ci. */
function dvcTransmise(string $ws, int $fiche, string $adresse): int
{
    return B::file(
        $ws,
        ['statut' => 'validee', 'cible_contact_id' => $fiche, 'cible_entreprise_id' => (int) DB::table('contacts')->where('id', $fiche)->value('company_id'), 'decidee_le' => now(), 'decidee_par' => (string) Str::uuid(), 'lot_id' => (string) Str::uuid()],
        ['prenom' => 'Zoe', 'nom' => 'ZZVERROU', 'email' => $adresse, 'telephone' => null],
    );
}

test('la fiche que seule une transmission relie à l’adresse est attendue AVANT d’écrire quoi que ce soit : l’ordre d’une fusion', function (string $voie) {
    $fiche = F::contact($this->ws, F::sansSiren($this->ws, 'ZZ Verrou A'), 'Zoe', 'ZZVERROU', ['email' => 'corrigee@zz-verrou.example']);
    dvcTransmise($this->ws, $fiche, DVC_ADRESSE);
    $personne = DB::table('personnes')->insertGetId(['workspace_id' => $this->ws, 'person_key' => 'zz-cle', 'email' => DVC_ADRESSE, 'premiere_source' => 'test',
        'premiere_source_at' => now(), 'legal_basis' => 'consent']);
    $this->tiers->beginTransaction();
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$fiche} FOR NO KEY UPDATE");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloques(1);
    $libre = $this->tiers->query("SELECT id FROM personnes WHERE id = {$personne} FOR UPDATE SKIP LOCKED")->fetchAll();
    $this->tiers->rollBack();

    expect($libre)->toHaveCount(1)->and(dvcFinir($opposition))->toBe('FAIT')->and(dvcAtteintes($this->ws, $voie))->toBe([$fiche]);
})->with(['effacer', 'console-effacement']);

test('effacement rejoué : une transmission vue au premier essai reste mise à l’écart, même si sa fiche vient de quitter l’adresse', function (string $voie) {
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $ids = array_map(fn (string $prenom): int => F::contact($this->ws, $a, $prenom, 'ZZVERROU', ['email' => DVC_ADRESSE]), ['Z', 'Zoe']);
    $transmise = dvcTransmise($this->ws, $ids[1], 'ancienne@zz-verrou.example'); // seule sa fiche la relie à l'adresse donnée
    $this->tiers->exec("SET deadlock_timeout = '30s'");
    $this->tiers->beginTransaction();
    $this->tiers->exec("UPDATE contacts SET email = 'autre@zz-verrou.example' WHERE id = {$ids[1]}");
    $this->ouvriers[] = $opposition = dvcLancer($this->ws, $voie, '0', DVC_ADRESSE);
    dvcAttendreBloques(1);
    $this->tiers->exec("SELECT id FROM contacts WHERE id = {$ids[0]} FOR UPDATE");
    $this->tiers->commit();

    expect(dvcFinir($opposition))->toBe('FAIT')->and(dvcAtteintes($this->ws, $voie))->toBe($ids)
        ->and(json_decode((string) DB::table('reseau_enrichissements')->where('id', $transmise)->value('charge'), true))->toHaveKey('mise_a_l_ecart');
})->with(['effacer', 'console-effacement']);

test('borne des fiches d’une personne : une fiche trouvée par sa clé et par son adresse compte une fois', function (int $fiches, int $prises) {
    config(['crm.person_key.secret' => 'secret-fictif-de-test']);
    $a = F::sansSiren($this->ws, 'ZZ Verrou A');
    $ids = array_map(fn (int $i): int => F::contact($this->ws, $a, 'Zoe', "ZZVERROU{$i}", ['email' => DVC_ADRESSE, 'person_key' => CleDePersonne::pour(DVC_ADRESSE)]), range(1, $fiches));
    DB::beginTransaction();
    VerrousContacts::dePersonne($this->ws, $ids[0], null);
    $this->tiers->beginTransaction();
    $libres = $this->tiers->query("SELECT id FROM contacts WHERE workspace_id = '{$this->ws}' FOR UPDATE SKIP LOCKED")->fetchAll();
    $this->tiers->rollBack();
    DB::rollBack();

    expect($fiches - count($libres))->toBe($prises);
})->with(['60, sous la borne' => [60, 60], '100, à la borne' => [100, 100], '101, au-delà' => [101, 1]]);

test('opposition : un interblocage pendant la marque des téléphones, dernière étape, est rejoué aussi', function () {
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $contact = F::contact($this->ws, F::sansSiren($this->ws, 'ZZ Verrou A'), 'Zoe', 'ZZVERROU', ['email' => DVC_ADRESSE]);
    $pannes = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$pannes): void {
        if ($pannes < 2 && str_contains($sql, "telephone_ecarte_le' IS NULL ORDER BY id FOR NO KEY UPDATE")) {
            $pannes++;
            $e = new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected');
            (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '40P01');
            throw new QueryException('pgsql', $sql, [], $e);
        }
    });

    app(SiteGdprService::class)->erase('0', DVC_ADRESSE, 'business');

    expect($pannes)->toBe(2)->and(dvcEcartes($this->ws))->toBe([$contact])->and(dvcOppositionEnregistree($this->ws))->toBe([1, 1])
        ->and(DB::table('contacts')->where('id', $contact)->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->exists())->toBeTrue();
});

test('effacement par le site : un interblocage pendant la fermeture des numéros connus des seules transmissions est rejoué aussi', function () {
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    // Sa fiche porte un numéro et une autre adresse ; seule la transmission relie ce numéro à l'adresse donnée.
    $contact = F::contact($this->ws, F::sansSiren($this->ws, 'ZZ Verrou A'), 'Zoe', 'ZZVERROU', ['phone' => '+33199000088']);
    B::file($this->ws, [], ['prenom' => 'Zoe', 'nom' => 'ZZVERROU', 'email' => DVC_ADRESSE, 'telephone' => '+33199000088']);
    $pannes = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$pannes): void {
        // La marque ordinaire, juste avant, passe ; seul le geste des transmissions tombe, deux fois.
        if ($pannes < 2 && str_contains($sql, "telephone_ecarte_le' IS NULL ORDER BY id FOR NO KEY UPDATE")
            && in_array('fermerSesNumeros', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
            $pannes++;
            $e = new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected');
            (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '40P01');
            throw new QueryException('pgsql', $sql, [], $e);
        }
    });

    app(SiteGdprService::class)->erase('0', DVC_ADRESSE, 'business');

    expect($pannes)->toBe(2)->and(DB::table('contacts')->where('id', $contact)->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->exists())->toBeTrue();
});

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
