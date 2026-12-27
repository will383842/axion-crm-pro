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
