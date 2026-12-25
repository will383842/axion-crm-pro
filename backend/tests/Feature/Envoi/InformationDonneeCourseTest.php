<?php

/** Information donnée : livraisons et rebond du MÊME message constatés en même temps par de vrais processus. Données FICTIVES, aucun réseau. */

use App\Envoi\Conformite\InformationDonnee;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const COURSE_LE = '2026-11-16T10:00:00+01:00';

/** @return array{0: string, 1: list<string>} espace et identifiants d'injection de $n messages partis (validés en base : d'autres processus les lisent) */
function courseSemer(int $n): array
{
    $o = DB::connection('pgsql_owner');
    [$ws, $seq] = [(string) Str::uuid(), (string) Str::uuid()];
    $o->table('workspaces')->insert(['id' => $ws, 'slug' => 'zz-crs-' . substr($ws, 0, 6), 'name' => 'Course information', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $societe = $o->table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '999999999', 'denomination' => 'ZZ Course']);
    $o->table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Course']);
    $injections = [];
    for ($i = 0; $i < $n; $i++) {
        [$adresse, $ins, $mid] = ["course{$i}@client.example.test", (string) Str::uuid(), "<course-{$i}-{$ws}@zz.example.test>"];
        $contact = $o->table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $societe, 'last_name' => "Course{$i}", 'email' => $adresse]);
        $o->table('envoi_inscriptions')->insert(['id' => $ins, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $contact, 'entreprise_id' => $societe,
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'prochaine_echeance' => COURSE_LE, 'version_figee' => '{}']);
        $o->table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => $mid, 'cree_le' => COURSE_LE, 'maj_le' => COURSE_LE]);
        $o->table('envoi_injections_locales')->insert(['workspace_id' => $ws, 'cle_idempotence' => "seq-{$ins}-1", 'adaptateur' => 'kumo']);
        $o->table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => InformationDonnee::MENTION, 'auteur' => 'systeme', 'cle_idempotence' => "seq-{$ins}-1", 'jour' => '2026-11-16',
            'details' => json_encode(['le' => COURSE_LE, 'complete' => true, 'temoin' => false])]);
        $injections[] = (string) $o->table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', "seq-{$ins}-1")->value('id_injection');
    }

    return [$ws, $injections];
}

test('course réelle : quatre livraisons ne posent qu’une date ; un rebond simultané gagne toujours, quel que soit l’ordre', function () {
    $o = DB::connection('pgsql_owner');
    [$ws, $injections] = courseSemer(4);
    try {
        $instant = sprintf('%.4F', microtime(true) + 4);
        $procs = $tubes = [];
        foreach ($injections as $m => $injection) {
            foreach ($m === 0 ? ['livre', 'livre', 'livre', 'livre'] : ['livre', 'rebond', 'livre', 'rebond'] as $geste) {
                $i = count($procs);
                $procs[$i] = proc_open([PHP_BINARY, base_path('tests/Support/information-concurrente.php'), $ws, $injection, $geste, $instant], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes[$i]);
            }
        }
        foreach ($procs as $i => $p) {
            $sortie = stream_get_contents($tubes[$i][1]) . stream_get_contents($tubes[$i][2]);
            expect(proc_close($p))->toBe(0, $sortie); // ni interblocage, ni erreur SQL
        }
        $dates = $o->table('contacts')->where('workspace_id', $ws)->orderBy('id')->pluck('first_info_at')->all();
        $n = fn (string $commande): array => $o->table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', $commande)->pluck('cle_idempotence')->all();

        expect($dates[0])->not->toBeNull()->and(array_slice($dates, 1))->toBe([null, null, null])
            ->and($n(InformationDonnee::REBOND))->toHaveCount(3)
            ->and(count($n(InformationDonnee::DONNEE)))->toBe(count(array_unique($n(InformationDonnee::DONNEE))))
            ->and(count($n(InformationDonnee::RETIREE)))->toBe(count($n(InformationDonnee::DONNEE)) - 1);
    } finally {
        $o->unprepared("SET lock_timeout = '3s'; SET session_replication_role = replica");
        foreach (['envoi_journal_commandes', 'envoi_injections_locales', 'envoi_messages', 'envoi_inscriptions', 'envoi_sequences', 'contacts', 'companies'] as $t) {
            $o->table($t)->where('workspace_id', $ws)->delete(); // lignes fictives de CE test, dans la base jetable
        }
        $o->table('workspaces')->where('id', $ws)->delete();
        $o->unprepared('SET session_replication_role = DEFAULT');
    }
});
