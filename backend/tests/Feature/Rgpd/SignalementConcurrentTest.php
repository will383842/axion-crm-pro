<?php

/** Deux transactions en même temps signalent la même adresse : le verrou les met en file, et il ne naît qu'UNE demande. Données fictives. */

use App\Crm\Rgpd\SignalementFichesOpposees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('concurrence RÉELLE : deux signalements simultanés de la même adresse = une seule demande', function () {
    // Connexion propriétaire : ses écritures sont validées, les sous-processus les voient.
    $proprio = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $adresse = 'conc@zz-signalement.example.invalid';
    $numero = '+33700000077';
    $verrou = ['rgpd_requests.opposition.site|' . $ws . '|' . $adresse];
    $proprio->table('workspaces')->insert(['id' => $ws, 'slug' => 'zz-sig-' . substr($ws, 0, 6), 'name' => 'Concurrence', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $proprio->table('companies')->insert(['workspace_id' => $ws, 'siren' => '999999999', 'denomination' => 'Fictive SAS', 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'phone' => $numero, 'created_at' => now(), 'updated_at' => now()]);
    $procs = [];
    $tubes = [];
    try {
        // Le verrou est tenu ici : les deux sous-processus doivent venir l'attendre, puis passer l'un après l'autre.
        $proprio->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', $verrou);
        foreach ([1, 2] as $i) {
            $procs[$i] = proc_open([PHP_BINARY, base_path('tests/Support/signalement-concurrent.php'), $ws, $adresse, $numero], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes[$i]);
        }
        $attendent = 0;
        for ($limite = microtime(true) + 60; $attendent < 2 && microtime(true) < $limite; usleep(50_000)) {
            $attendent = (int) $proprio->selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND NOT granted")->n;
        }
        $proprio->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', $verrou);
        foreach ($procs as $i => $p) {
            $sortie = stream_get_contents($tubes[$i][1]) . stream_get_contents($tubes[$i][2]);
            expect(proc_close($p))->toBe(0, $sortie);
        }
        expect($attendent)->toBe(2)
            ->and($proprio->table('rgpd_requests')->where('workspace_id', $ws)->where('type', 'opposition')->whereRaw("metadata ->> 'origin' = ?", [SignalementFichesOpposees::ORIGINE])->count())->toBe(1);
    } finally {
        $proprio->select('SELECT pg_advisory_unlock_all()');
        // Nettoyage par le propriétaire, déclencheurs d'ajout seul suspendus le temps d'effacer CES lignes d'essai.
        $proprio->statement("SET session_replication_role = 'replica'");
        foreach (['rgpd_requests', 'companies'] as $table) {
            $proprio->table($table)->where('workspace_id', $ws)->delete();
        }
        $proprio->table('workspaces')->where('id', $ws)->delete();
        $proprio->statement("SET session_replication_role = 'origin'");
        $proprio->disconnect();
    }
});
