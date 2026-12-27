<?php

use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Resultats\DepotResultats;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/* Recette V3/V4, D9 : l'écran Résultats et la fiche de campagne disent les mêmes chiffres. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-11-11 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

const RPB_LE = '2026-11-10 09:00:00+00';

/** @return array{ws: string, a: string, b: string, campagne: string} */
function rpbJeu(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Rpb', 'slug' => 'rpb-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $boites = [];
    foreach (['a', 'b'] as $x) {
        $boites[$x] = (string) Str::uuid();
        DB::table('envoi_boites')->insert(['id' => $boites[$x], 'workspace_id' => $ws, 'adresse' => "{$x}@envoi.example.test", 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    }
    $c = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $c, 'workspace_id' => $ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'liste', 'reference' => 'x', 'libelle' => 'Liste fictive']),
        'boites' => '{' . implode(',', $boites) . '}', 'nb_etapes' => 2, 'cree_par' => 'responsable',
        'saisie' => json_encode(['contenu' => ['sequence' => [['etape' => 1, 'message_id' => (string) Str::uuid(), 'delai_jours' => 0], ['etape' => 2, 'message_id' => (string) Str::uuid(), 'delai_jours' => 3]]]])]);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => $s, 'version' => ++$v]);
    }
    $seq = LienCampagneSequence::poser(DB::connection(), $ws, $c, $v, 2)['sequence'];

    $n = 0;
    $inscrire = function (string $boite, array $statuts) use ($ws, $seq, &$n): array {
        $n++;
        $id = (string) Str::uuid();
        $empreinte = str_pad(dechex($n), 64, 'a', STR_PAD_LEFT);
        DB::table('envoi_inscriptions')->insert(['id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $n, 'entreprise_id' => $n, 'boite_id' => $boite,
            'empreinte_adresse' => $empreinte, 'statut' => 'active', 'prochaine_echeance' => now(), 'version_figee' => '{}']);
        $inj = [];
        foreach ($statuts as $i => $statut) {
            $inj[] = $u = (string) Str::uuid();
            DB::table('envoi_injections_locales')->insert(['workspace_id' => $ws, 'id_injection' => $u, 'cle_idempotence' => 'x-' . $u, 'adaptateur' => 'faux']);
            DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'etape' => $i + 1, 'statut' => $statut, 'message_id' => 'm-' . $u . '@example.test', 'id_injection' => $u, 'maj_le' => RPB_LE]);
        }

        return ['id' => $id, 'n' => $n, 'empreinte' => $empreinte, 'inj' => $inj];
    };
    $evenement = function (string $classe, string $injection) use ($ws, &$n): void {
        $n++;
        DB::table('envoi_evenements')->insert(['workspace_id' => $ws, 'boite' => 'boite-fictive', 'uid_validity' => 1, 'uid' => $n, 'empreinte_message' => str_pad(dechex($n), 64, 'b', STR_PAD_LEFT),
            'classe' => $classe, 'statut' => 'rattache', 'id_injection' => $injection, 'empreinte_expediteur' => str_repeat('c', 64), 'recu_le' => RPB_LE]);
    };

    $repondu = $inscrire($boites['a'], ['envoye', 'envoye']);
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => $repondu['id'], 'entreprise_id' => $repondu['n'],
        'empreinte_adresse' => $repondu['empreinte'], 'evenement' => 'reponse', 'recu_le' => RPB_LE]);
    $evenement('rebond_dur', $inscrire($boites['a'], ['envoye'])['inj'][0]);
    $evenement('hostile', $inscrire($boites['b'], ['envoye'])['inj'][0]);
    $inscrire($boites['b'], ['refuse']);

    // Les compteurs des freins : les envois par boîte, les retours sous la pseudo-boîte « (retours) ».
    foreach ([[$boites['a'], 3, 0, 0, 0], [$boites['b'], 1, 0, 0, 0], ['(retours)', 0, 1, 1, 1]] as [$boite, $env, $durs, $plaintes, $rep]) {
        DB::table('envoi_chauffe_jours')->insert(['workspace_id' => $ws, 'boite' => $boite, 'jour' => '2026-11-10', 'fournisseur' => 'gmail',
            'envoyes' => $env, 'rebonds_durs' => $durs, 'plaintes' => $plaintes, 'reponses' => $rep]);
    }

    return ['ws' => $ws, 'a' => $boites['a'], 'b' => $boites['b'], 'campagne' => $c];
}

function rpbSous(string $mode, string $ws, Closure $f): mixed
{
    if ($mode === 'proprio') {
        return $f();
    }
    WorkspaceContext::set($ws);
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

test('écran Résultats : réponses, rebonds et plaintes sont rattachés à la boîte, sans ligne « non rattachés »', function (string $mode) {
    $j = rpbJeu();
    [$lignes, $totaux] = rpbSous($mode, $j['ws'], fn () => [
        (new DepotResultats)->parChauffe($j['ws'], 'boite', '2026-10-13', '2026-11-11'),
        (new DepotResultats)->totaux($j['ws'], '2026-10-13', '2026-11-11'),
    ]);
    $par = [];
    foreach ($lignes as $l) {
        $par[$l['libelle']] = [$l['envoyes'], $l['reponses'], $l['rebonds_durs'], $l['plaintes']];
    }
    ksort($par);

    expect($par)->toBe(['a@envoi.example.test' => [3, 1, 1, 0], 'b@envoi.example.test' => [1, 0, 0, 1]])
        ->and([$totaux['envoyes'], $totaux['reponses'], $totaux['rebonds_durs'], $totaux['plaintes']])->toBe([4, 1, 1, 1]);
})->with(['app', 'proprio']);

test('fiche de campagne : « Par boîte » dit les mêmes chiffres, « Par message » et « Envoyés par jour » sont remplis', function (string $mode) {
    $j = rpbJeu();
    $fiche = rpbSous($mode, $j['ws'], fn () => (new LectureCampagnes)->fiche($j['ws'], $j['campagne']));
    $par = [];
    foreach ($fiche['par_boite'] as $b) {
        $par[$b['adresse']] = [$b['envoyes'], $b['reponses'], $b['rebonds'], $b['plaintes'], $b['refus']];
    }
    ksort($par);

    expect($par)->toBe(['a@envoi.example.test' => [3, 1, 1, 0, 0], 'b@envoi.example.test' => [1, 0, 0, 1, 1]])
        ->and(array_map(fn (array $s): array => [$s['etape'], $s['delai_jours'], $s['envoyes'], $s['reponses'], $s['rebonds'], $s['refus']], $fiche['sequence']))
        ->toBe([[1, 0, 3, 0, 1, 1], [2, 3, 1, 1, 0, 0]])
        ->and($fiche['par_jour'])->toHaveCount(7)
        ->and($fiche['par_jour'][5])->toBe(['jour' => '2026-11-10', 'envoyes' => 4])
        ->and($fiche['par_jour'][6])->toBe(['jour' => '2026-11-11', 'envoyes' => 0]);
})->with(['app', 'proprio']);

/** @return array<string, list<int>> libellé => [envoyés, remis, réponses, durs, temporaires] */
function rpbLignes(string $ws, string $du = '2026-10-13', string $au = '2026-11-11'): array
{
    $par = [];
    foreach ((new DepotResultats)->parChauffe($ws, 'boite', $du, $au) as $l) {
        $par[$l['libelle']] = [$l['envoyes'], $l['remis'], $l['reponses'], $l['rebonds_durs'], $l['rebonds_mous']];
    }
    ksort($par);

    return $par;
}

test('rebond temporaire : compté à part du rebond dur, rattaché à sa boîte', function () {
    $j = rpbJeu();
    $injection = DB::table('envoi_messages')->join('envoi_inscriptions as i', 'i.id', '=', 'envoi_messages.inscription_id')
        ->where('i.boite_id', $j['b'])->where('envoi_messages.statut', 'envoye')->value('envoi_messages.id_injection');
    DB::table('envoi_evenements')->insert(['workspace_id' => $j['ws'], 'boite' => 'boite-fictive', 'uid_validity' => 1, 'uid' => 900, 'empreinte_message' => str_repeat('d', 64),
        'classe' => 'rebond_mou', 'statut' => 'rattache', 'id_injection' => $injection, 'empreinte_expediteur' => str_repeat('c', 64), 'recu_le' => RPB_LE]);

    expect(rpbLignes($j['ws'])['b@envoi.example.test'])->toBe([1, 0, 0, 0, 1]);
});

test('une personne qui répond deux fois compte pour une : le reste est dit « Autres retours »', function () {
    $j = rpbJeu();
    DB::table('envoi_chauffe_jours')->where('workspace_id', $j['ws'])->where('boite', '(retours)')->update(['reponses' => 2]);

    $lignes = rpbLignes($j['ws']);

    expect($lignes['a@envoi.example.test'][2])->toBe(1)
        ->and($lignes['Autres retours (sans boîte connue, ou répétés)'])->toBe([0, 0, 1, 0, 0]);
});

test('bord de période : le jour de début et de fin comptent, la veille et le lendemain non', function () {
    $j = rpbJeu();

    expect(rpbLignes($j['ws'], '2026-11-10', '2026-11-10')['a@envoi.example.test'])->toBe([3, 2, 1, 1, 0])
        ->and(rpbLignes($j['ws'], '2026-11-11', '2026-11-11'))->toBe([])
        ->and(rpbLignes($j['ws'], '2026-11-09', '2026-11-09'))->toBe([]);
});

test('second espace : ses envois et ses retours n’entrent jamais dans les chiffres du premier', function (string $mode) {
    $j = rpbJeu();
    $autre = rpbJeu();
    [$lignes, $fiche] = rpbSous($mode, $j['ws'], fn () => [rpbLignes($j['ws']), (new LectureCampagnes)->fiche($j['ws'], $j['campagne'])]);

    expect($lignes)->toBe(['a@envoi.example.test' => [3, 2, 1, 1, 0], 'b@envoi.example.test' => [1, 1, 0, 0, 0]])
        ->and(array_column($fiche['par_boite'], 'boite_id'))->not->toContain($autre['a'], $autre['b'])
        ->and(array_sum(array_column($fiche['par_boite'], 'envoyes')))->toBe(4);
})->with(['app', 'proprio']);

/** 30 000 envois fictifs de plus sur la boîte A, posés en une fois. */
function rpbVolume(array $j, int $n = 30000): void
{
    $seq = DB::table('envoi_sequences')->where('workspace_id', $j['ws'])->value('id');
    DB::statement("CREATE TEMP TABLE rpb_volume ON COMMIT DROP AS SELECT g AS n, gen_random_uuid() AS iid, gen_random_uuid() AS inj FROM generate_series(1000, 999 + {$n}) g");
    DB::insert("INSERT INTO envoi_inscriptions (id, workspace_id, sequence_id, contact_id, entreprise_id, boite_id, empreinte_adresse, statut, prochaine_echeance, version_figee)
        SELECT iid, ?, ?, n, n, ?, lpad(to_hex(n), 64, 'e'), 'active', now(), '{}' FROM rpb_volume", [$j['ws'], $seq, $j['a']]);
    DB::insert("INSERT INTO envoi_injections_locales (workspace_id, id_injection, cle_idempotence, adaptateur) SELECT ?, inj, 'v-' || inj, 'faux' FROM rpb_volume", [$j['ws']]);
    DB::insert("INSERT INTO envoi_messages (workspace_id, inscription_id, etape, statut, message_id, id_injection, maj_le)
        SELECT ?, iid, 1, 'envoye', 'm-' || inj || '@example.test', inj, ? FROM rpb_volume", [$j['ws'], RPB_LE]);
    // Statistiques à jour : sans elles, le plan dépend des essais joués avant (de 2 s à plusieurs minutes).
    foreach (['envoi_inscriptions', 'envoi_injections_locales', 'envoi_messages', 'envoi_evenements', 'envoi_inscriptions_evenements'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
}

test('30 000 envois sous le rôle applicatif : les tableaux de la fiche sont lus dans leur délai', function () {
    $j = rpbJeu();
    rpbVolume($j);
    $depart = microtime(true);
    $fiche = rpbSous('app', $j['ws'], fn () => (new LectureCampagnes)->fiche($j['ws'], $j['campagne']));
    fwrite(STDERR, sprintf("\n[mesure] fiche à 30 000 envois sous le rôle applicatif : %.2f s\n", microtime(true) - $depart));

    expect($fiche['tableaux_lus'])->toBeTrue()
        ->and(array_sum(array_column($fiche['par_boite'], 'envoyes')))->toBe(30004);
});

test('calcul par boîte hors délai : la fiche reste lue, les tableaux sont « non lus », jamais zéro', function (string $mode) {
    $j = rpbJeu();
    rpbVolume($j);
    DB::statement("SET LOCAL statement_timeout = '30s'");
    $fiche = rpbSous($mode, $j['ws'], fn () => (new LectureCampagnes(delaiTableauxMs: 1))->fiche($j['ws'], $j['campagne']));

    expect($fiche['tableaux_lus'])->toBeFalse()
        ->and([$fiche['par_boite'], $fiche['sequence'], $fiche['par_jour']])->toBe([[], [], []])
        ->and($fiche['campagne']['id'])->toBe($j['campagne'])
        ->and($fiche['compteurs']['envoyes'])->toBe(30004)
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('30s');
})->with(['app', 'proprio']);
