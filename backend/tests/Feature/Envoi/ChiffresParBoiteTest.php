<?php

use App\Envoi\Campagnes\LectureCampagnes;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/* Onglet « Par boîte » d'une campagne (réserve m4 bis) : les vrais nombres de chaque boîte. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

function pbxEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Pbx', 'slug' => 'pbx-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function pbxBoite(string $ws, string $adresse): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => $adresse, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);

    return $id;
}

/** @param list<string> $boites @return array{0: string, 1: string} [campagne, séquence] */
function pbxCampagne(string $ws, array $boites): array
{
    $c = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $c, 'workspace_id' => $ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'liste', 'reference' => 'x', 'libelle' => 'Liste fictive']),
        'boites' => '{' . implode(',', $boites) . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => $s, 'version' => ++$v]);
    }

    return [$c, LienCampagneSequence::poser(DB::connection(), $ws, $c, $v, 2)['sequence']];
}

/** Une inscription partie de `$boite`, avec ses messages (statuts par étape) et, au besoin, une réponse. */
function pbxInscription(string $ws, string $seq, ?string $boite, array $messages, bool $reponse = false): void
{
    static $n = 0;
    $n++;
    $id = (string) Str::uuid();
    $empreinte = str_pad(dechex($n), 64, 'a', STR_PAD_LEFT);
    DB::table('envoi_inscriptions')->insert(['id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $n, 'entreprise_id' => $n, 'boite_id' => $boite,
        'empreinte_adresse' => $empreinte, 'statut' => 'active', 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    foreach ($messages as $i => $statut) {
        DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'etape' => $i + 1, 'statut' => $statut, 'message_id' => 'm-' . Str::uuid() . '@example.test']);
    }
    if ($reponse) {
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'entreprise_id' => $n, 'empreinte_adresse' => $empreinte, 'evenement' => 'reponse']);
    }
}

function pbxParBoite(string $mode, string $ws, string $campagne): array
{
    if ($mode === 'app') {
        WorkspaceContext::set($ws);
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        $par = [];
        foreach ((new LectureCampagnes)->fiche($ws, $campagne)['par_boite'] as $b) {
            $par[$b['adresse']] = [$b['envoyes'], $b['reponses'], $b['refus']];
        }
        ksort($par);

        return $par;
    } finally {
        if ($mode === 'app') {
            DB::statement('RESET ROLE');
        }
    }
}

test('chaque boîte porte ses envois, ses réponses et ses refus', function (string $mode) {
    $ws = pbxEspace();
    $a = pbxBoite($ws, 'a@envoi.example.test');
    $b = pbxBoite($ws, 'b@envoi.example.test');
    [$c, $seq] = pbxCampagne($ws, [$a, $b]);
    pbxInscription($ws, $seq, $a, ['envoye', 'envoye'], reponse: true);
    pbxInscription($ws, $seq, $a, ['envoye']);
    pbxInscription($ws, $seq, $b, ['refuse']);
    pbxInscription($ws, $seq, null, []); // pas encore de boîte : comptée nulle part

    expect(pbxParBoite($mode, $ws, $c))->toBe(['a@envoi.example.test' => [3, 1, 0], 'b@envoi.example.test' => [0, 0, 1]]);
})->with(['app', 'proprio']);

test('aucune boîte choisie : celles qui ont servi sont montrées ; une boîte choisie sans envoi reste à zéro', function () {
    $ws = pbxEspace();
    $a = pbxBoite($ws, 'a@envoi.example.test');
    $b = pbxBoite($ws, 'b@envoi.example.test');
    [$sans, $seq] = pbxCampagne($ws, []);
    pbxInscription($ws, $seq, $a, ['envoye']);
    [$choisie] = pbxCampagne($ws, [$b]);

    expect(pbxParBoite('proprio', $ws, $sans))->toBe(['a@envoi.example.test' => [1, 0, 0]])
        ->and(pbxParBoite('proprio', $ws, $choisie))->toBe(['b@envoi.example.test' => [0, 0, 0]]);
});
