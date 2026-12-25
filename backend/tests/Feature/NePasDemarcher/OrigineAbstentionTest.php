<?php

/**
 * « À ne pas démarcher » : la dernière ligne fait foi PAR ORIGINE (`stop`, `site`). Une levée du site ne lève jamais un STOP reçu par
 * le CRM. Données fictives (SIREN d'exemple), aucun envoi.
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Reponses\EffetsClassement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const OA_SIREN = '123456782';
const OA_LEVEE = '2020-01-01';
const OA_MIGRATION = 'migrations/2026_12_22_000870_ne_pas_demarcher_origine.php';

beforeEach(function () {
    $this->ws = F::espace('zz-origine');
    $this->autre = F::espace('zz-origine-autre');
});

/** Exécute sous le rôle de production (`axion_app`, RLS forcée), dans l'espace donné. */
function oaSousRole(string $ws, Closure $geste): mixed
{
    return WorkspaceContext::run($ws, function () use ($geste): mixed {
        DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        try {
            return $geste();
        } finally {
            DB::statement('RESET ROLE');
        }
    });
}

function oaSite(string $ws, ?string $fin = null, ?string $siret = null): int
{
    return oaSousRole($ws, fn (): int => NePasDemarcher::recevoir($ws, [['siren' => OA_SIREN, 'siret' => $siret, 'fin_le' => $fin]])['ajoutees']);
}

function oaStop(string $ws): void
{
    oaSousRole($ws, fn () => DB::transaction(fn () => NePasDemarcher::exclureSansFin($ws, OA_SIREN)));
}

function oaExclue(string $ws): bool
{
    return oaSousRole($ws, fn (): bool => NePasDemarcher::exclues($ws, [OA_SIREN]) === [OA_SIREN => true]);
}

/** @return list<string> « origine:fin » de toutes les lignes, tous espaces, dans l'ordre d'écriture */
function oaLignes(): array
{
    return array_map(static fn (stdClass $l): string => $l->origine . ':' . ($l->fin_le ?? 'sans fin'), DB::select('SELECT origine, fin_le FROM entreprises_ne_pas_demarcher ORDER BY recu_le, id'));
}

/** Remet la table comme avant la migration, y écrit des lignes [espace, fin], puis joue la migration. */
function oaAvantMigration(array $lignes): void
{
    DB::statement('ALTER TABLE entreprises_ne_pas_demarcher DROP COLUMN IF EXISTS origine');
    foreach ($lignes as [$ws, $fin]) {
        DB::insert('INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, fin_le, empreinte) VALUES (?, ?, ?, ?)', [$ws, OA_SIREN, $fin, NePasDemarcher::empreinte(OA_SIREN, null, $fin)]);
    }
    (require database_path(OA_MIGRATION))->up();
}

test('STOP puis levée du site : toujours exclue', function () {
    oaStop($this->ws);
    expect(oaSite($this->ws, OA_LEVEE))->toBe(1)->and(oaExclue($this->ws))->toBeTrue()
        ->and(oaLignes())->toBe(['stop:sans fin', 'site:' . OA_LEVEE]);
});

test('site puis levée du site : plus exclue ; ré-exclue ensuite : exclue', function () {
    oaSite($this->ws);
    expect(oaExclue($this->ws))->toBeTrue();
    oaSite($this->ws, OA_LEVEE);
    expect(oaExclue($this->ws))->toBeFalse();
    oaSite($this->ws);
    expect(oaExclue($this->ws))->toBeTrue()->and(oaLignes())->toBe(['site:sans fin', 'site:' . OA_LEVEE, 'site:sans fin']);
});

test('les deux origines, dans un ordre ou dans l’autre, puis levée du site : exclue', function (array $gestes) {
    foreach ($gestes as $geste) {
        $geste === 'stop' ? oaStop($this->ws) : oaSite($this->ws);
    }
    expect(oaLignes())->toBe(array_map(static fn (string $g): string => $g . ':sans fin', $gestes));
    oaSite($this->ws, OA_LEVEE);
    expect(oaExclue($this->ws))->toBeTrue();
})->with([[['site', 'stop']], [['stop', 'site']]]);

test('rejeu : chaque origine se compare à elle-même, rien n’est doublé, même entrelacé', function () {
    foreach ([1, 2] as $_) {
        oaStop($this->ws);
        oaSite($this->ws, '2099-12-31');
    }
    expect(oaLignes())->toBe(['stop:sans fin', 'site:2099-12-31']);
});

test('espaces différents : le STOP de l’un vaut pour l’autre, la levée du site dans l’autre ne l’annule pas, chacun écrit sa ligne', function () {
    oaStop($this->ws);
    oaSite($this->autre, OA_LEVEE);
    expect(oaExclue($this->ws))->toBeTrue()->and(oaExclue($this->autre))->toBeTrue();
    foreach ([1, 2] as $_) {
        oaStop($this->autre);
    }
    expect(oaLignes())->toBe(['stop:sans fin', 'site:' . OA_LEVEE, 'stop:sans fin']);
});

test('une exclusion du site par établissement et sa levée ne touchent pas au STOP', function () {
    oaStop($this->ws);
    oaSite($this->ws, null, OA_SIREN . '00011');
    oaSite($this->ws, OA_LEVEE, OA_SIREN . '00011');
    expect(oaExclue($this->ws))->toBeTrue();
});

test('colonne fermée : une autre valeur ou une valeur vide est refusée', function (?string $origine, string $etat) {
    try {
        DB::transaction(fn () => DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $this->ws, 'siren' => OA_SIREN, 'empreinte' => str_repeat('a', 64), 'origine' => $origine]));
        $recu = 'admise';
    } catch (QueryException $e) {
        $recu = (string) $e->getCode();
    }
    expect($recu)->toBe($etat);
})->with([['autre', '23514'], ['STOP', '23514'], ['', '23514'], [null, '23502']]);

test('lignes d’avant la migration : origine « stop », état inchangé, et une levée du site ne les annule plus', function () {
    oaAvantMigration([[$this->ws, null]]);
    expect(oaLignes())->toBe(['stop:sans fin'])->and(oaExclue($this->ws))->toBeTrue();
    oaSite($this->ws, OA_LEVEE);
    expect(oaExclue($this->ws))->toBeTrue();
});

test('entreprise déjà levée avant la migration : elle reste levée, puis un STOP l’exclut pour de bon', function () {
    oaAvantMigration([[$this->ws, null], [$this->ws, OA_LEVEE]]);
    expect(oaExclue($this->ws))->toBeFalse();
    oaStop($this->ws);
    oaSite($this->ws, OA_LEVEE);
    expect(oaExclue($this->ws))->toBeTrue()->and(oaLignes())->toBe(['stop:sans fin', 'stop:' . OA_LEVEE, 'stop:sans fin', 'site:' . OA_LEVEE]);
});

test('ancienne levée d’un AUTRE espace : le STOP rejoué écrit sa ligne, même si le site exclut déjà l’entreprise', function () {
    oaAvantMigration([[$this->ws, null], [$this->autre, OA_LEVEE]]);
    oaSite($this->ws);
    foreach ([1, 2] as $_) {
        oaStop($this->ws);
    }
    oaSite($this->ws, OA_LEVEE);
    expect(oaExclue($this->ws))->toBeTrue()->and(oaLignes())->toBe(['stop:sans fin', 'stop:' . OA_LEVEE, 'site:sans fin', 'stop:sans fin', 'site:' . OA_LEVEE]);
});

test('migration jouée, défaite, rejouée : aucune ligne ni origine perdue, table non réécrite, STOP jamais rouvert', function () {
    oaStop($this->ws);
    oaSite($this->ws, OA_LEVEE);
    $photo = fn (): array => DB::select('SELECT * FROM entreprises_ne_pas_demarcher ORDER BY recu_le, id');
    $fichier = fn (): string => (string) DB::selectOne("SELECT pg_relation_filenode('entreprises_ne_pas_demarcher') AS f")->f;
    [$avant, $noeud] = [$photo(), $fichier()];
    $migration = require database_path(OA_MIGRATION);
    foreach (['down', 'up', 'up', 'down'] as $sens) {
        $migration->{$sens}();
        expect($photo())->toEqual($avant)->and($fichier())->toBe($noeud)->and(oaExclue($this->ws))->toBeTrue();
    }
    oaAvantMigration([]);
    expect($fichier())->toBe($noeud)
        ->and(DB::selectOne("SELECT convalidated AS v FROM pg_constraint WHERE conname = 'entreprises_ne_pas_demarcher_origine_check'")->v)->toBeTrue();
});

test('lecture bornée par l’index des SIREN, et un SIREN trop long ne désigne personne', function () {
    oaStop($this->ws);
    $corps = (string) DB::selectOne("SELECT prosrc AS s FROM pg_proc WHERE oid = 'ne_pas_demarcher_exclues(text[], date)'::regprocedure")->s;
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = json_encode(DB::select('EXPLAIN ' . strtr($corps, ['ANY(sirens' => "ANY('{" . OA_SIREN . "}'::text[]", '>= jour' => '>= current_date'])));
    expect($plan)->toContain('entreprises_ne_pas_demarcher_par_siren')->and($plan)->toContain('Index Cond')
        ->and(DB::select('SELECT ne_pas_demarcher_exclues(?::text[], current_date) AS siren', ['{' . OA_SIREN . '0}']))->toBe([]);
});

test('les deux fonctions : droits, propriétaire et chemin de recherche fixes ; la table reste cloisonnée', function () {
    $role = (string) config('database.connections.pgsql_app.username');
    foreach (['ne_pas_demarcher_exclues(text[], date)', 'ne_pas_demarcher_stop_en_vigueur(text)'] as $f) {
        $p = DB::selectOne("SELECT prosecdef, provolatile, proconfig::text AS config, has_function_privilege(?, oid, 'EXECUTE') AS role,
            EXISTS (SELECT 1 FROM aclexplode(proacl) a WHERE a.grantee = 0) AS public FROM pg_proc WHERE oid = ?::regprocedure", [$role, $f]);
        expect($p->prosecdef)->toBeTrue()->and($p->provolatile)->toBe('s')->and($p->config)->toContain('search_path=')
            ->and($p->role)->toBeTrue()->and($p->public)->toBeFalse();
    }
    oaStop($this->ws);
    expect(oaSousRole($this->autre, fn (): int => DB::table('entreprises_ne_pas_demarcher')->count()))->toBe(0);
});

test('STOP étendu : une inscription sur une fiche fusionnée mène au SIREN de la fiche gardée', function (?string $sirenGarde, string $attendu) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $sirenAbsorbee = $sirenGarde === null ? OA_SIREN : null;
    $garde = F::fiche($this->ws, 'ZZ Fiche gardee', ['siren' => $sirenGarde]);
    $absorbee = F::fiche($this->ws, 'ZZ Fiche absorbee', ['siren' => $sirenAbsorbee]);
    $adresse = 'zoe@societe-a.example.test';
    $contact = DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $absorbee, 'first_name' => 'Zoe', 'last_name' => 'Test', 'email' => $adresse, 'email_status' => 'valid', 'created_at' => now()]);
    $sequence = (string) Str::uuid();
    $entreprises = WorkspaceContext::run($this->ws, function () use ($garde, $absorbee, $contact, $sequence, $adresse): array {
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $this->ws, 'nom' => 'ZZ', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $sequence, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps']);
        (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, $sequence, $contact, new DateTimeImmutable('now'));
        app(FusionFiches::class)->fusionner($this->ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL, null, null, 'test');

        return app(EffetsClassement::class)->entreprises($this->ws, (object) ['id' => 0, 'evenement_id' => 0, 'empreinte_expediteur' => ListeSuppression::empreinte($adresse)]);
    });
    expect($entreprises)->toBe([$garde => $attendu]);
})->with([
    'la gardée porte le SIREN' => ['222222226', '222222226'],
    'la gardée n’en a pas : celui de l’absorbée, jamais perdu' => [null, OA_SIREN],
]);
