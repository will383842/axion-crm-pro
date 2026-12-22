<?php

use App\Envoi\Campagnes\CompteursCampagne;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * Lot 3 F6 — `reponses_interessees` réel : réponses dont le classement COURANT est « interesse » (règle `annulation` de ServiceReponses::BASE),
 * comptées par inscription de la campagne. Lecture seule. Rejoué sous le rôle applicatif (RLS) ET sous le propriétaire. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

function cintEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Cint', 'slug' => 'cint-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** Campagne reliée à une séquence ; rend [campagne, séquence]. */
function cintCampagne(string $ws): array
{
    $c = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $c, 'workspace_id' => $ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'l']),
        'boites' => '{' . (string) Str::uuid() . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => $s, 'version' => ++$v]);
    }
    $r = LienCampagneSequence::poser(DB::connection(), $ws, $c, $v, 2);

    return [$c, $r['sequence']];
}

function cintN(): int
{
    static $n = 0;

    return ++$n;
}

/** Une inscription envoyée + une réponse rattachée (par id_injection) classée `$classement` ; rend l'id de la réponse. */
function cintReponse(string $ws, string $sequence, string $classement = 'interesse'): int
{
    $n = cintN();
    $ins = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $ins, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $n, 'entreprise_id' => $n,
        'empreinte_adresse' => str_pad(dechex($n), 64, 'd', STR_PAD_LEFT), 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    $inj = (string) Str::uuid();
    DB::table('envoi_injections_locales')->insert(['workspace_id' => $ws, 'id_injection' => $inj, 'cle_idempotence' => 'x-' . $inj, 'adaptateur' => 'faux']);
    DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => 'm-' . $inj . '@example.test', 'id_injection' => $inj]);
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => $n, 'empreinte_message' => str_pad(dechex($n), 64, 'e', STR_PAD_LEFT),
        'classe' => 'reponse_humaine', 'statut' => 'rattache', 'id_injection' => $inj, 'empreinte_expediteur' => ListeSuppression::empreinte("p{$n}@example.test"), 'recu_le' => now()]);
    $rep = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('o'), 'extrait_chiffre' => Crypt::encryptString('e'),
        'expediteur_chiffre' => Crypt::encryptString('x'), 'empreinte_expediteur' => str_repeat('f', 64), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    cintGeste($ws, $rep, 'classement', $classement, 'classificateur');

    return $rep;
}

function cintGeste(string $ws, int $reponse, string $geste, string $classement, string $auteur): void
{
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws, 'reponse_id' => $reponse, 'geste' => $geste, 'classement' => $classement, 'auteur' => $auteur, 'confiance' => 90]);
}

function cintSous(string $mode, string $ws, Closure $f): mixed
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

function cintCompte(string $mode, string $ws, string $campagne): int
{
    return cintSous($mode, $ws, fn () => (new CompteursCampagne)->pourListe($ws, [$campagne], true)[$campagne]['reponses_interessees']);
}

test('F6 une réponse classée interesse compte, une réponse « question » non', function () {
    foreach (['app', 'proprio'] as $mode) {
        $ws = cintEspace();
        [$c, $s] = cintCampagne($ws);
        cintReponse($ws, $s, 'interesse');
        cintReponse($ws, $s, 'question');
        expect(cintCompte($mode, $ws, $c))->toBe(1, $mode);
    }
});

test('F6 interesse puis reclassée refus : ne compte plus', function () {
    foreach (['app', 'proprio'] as $mode) {
        $ws = cintEspace();
        [$c, $s] = cintCampagne($ws);
        $r = cintReponse($ws, $s, 'interesse');
        cintGeste($ws, $r, 'classement', 'refus', 'humain');
        expect(cintCompte($mode, $ws, $c))->toBe(0, $mode);
    }
});

test('F6 interesse (humain) puis annulation : retour au classement précédent du classificateur', function () {
    foreach (['app', 'proprio'] as $mode) {
        $ws = cintEspace();
        [$c, $s] = cintCampagne($ws);
        $r = cintReponse($ws, $s, 'question');       // suggestion du classificateur : question
        cintGeste($ws, $r, 'classement', 'interesse', 'humain');
        expect(cintCompte($mode, $ws, $c))->toBe(1, $mode);
        cintGeste($ws, $r, 'annulation', 'interesse', 'humain');
        expect(cintCompte($mode, $ws, $c))->toBe(0, $mode);   // revient à « question »
        $r2 = cintReponse($ws, $s, 'interesse');     // suggestion : interesse
        cintGeste($ws, $r2, 'classement', 'refus', 'humain');
        cintGeste($ws, $r2, 'annulation', 'refus', 'humain');
        expect(cintCompte($mode, $ws, $c))->toBe(1, $mode);   // revient à « interesse »
    }
});

test('F6 zéro sans séquence, zéro pour un identifiant invalide ou d’un autre espace', function () {
    foreach (['app', 'proprio'] as $mode) {
        $ws = cintEspace();
        $autre = cintEspace();
        [$cb, $sb] = cintCampagne($autre);
        cintReponse($autre, $sb);
        $sans = (string) Str::uuid();
        DB::table('envoi_campagnes')->insert(['id' => $sans, 'workspace_id' => $ws, 'nom' => 'Sans séquence', 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'l']),
            'boites' => '{' . (string) Str::uuid() . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
        $r = cintSous($mode, $ws, fn () => (new CompteursCampagne)->pourListe($ws, [$sans, $cb, 'pas-un-uuid'], true));
        expect(array_map(fn (array $l): int => $l['reponses_interessees'], $r))->toBe([$sans => 0, $cb => 0, 'pas-un-uuid' => 0], $mode);
        expect(array_keys((new CompteursCampagne)->pour($ws, $sans)))->not->toContain('reponses_interessees'); // forme de pour() inchangée
    }
});

test('F6 une seule requête sur les réponses pour toute la page, une valeur par campagne', function () {
    $ws = cintEspace();
    [$c1, $s1] = cintCampagne($ws);
    [$c2, $s2] = cintCampagne($ws);
    [$c3] = cintCampagne($ws);
    cintReponse($ws, $s1);
    cintReponse($ws, $s1);
    cintReponse($ws, $s2);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $r = array_map(fn (array $l): int => $l['reponses_interessees'], (new CompteursCampagne)->pourListe($ws, [$c1, $c2, $c3], true));
    $requetes = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => str_contains($q, 'envoi_reponses'));
    DB::disableQueryLog();
    expect($r)->toBe([$c1 => 2, $c2 => 1, $c3 => 0])->and($requetes)->toHaveCount(1);
});

test('F6 la liste et la fiche des campagnes exposent la valeur réelle', function () {
    foreach (['app', 'proprio'] as $mode) {
        $ws = cintEspace();
        [$c, $s] = cintCampagne($ws);
        cintReponse($ws, $s);
        cintReponse($ws, $s, 'refus');
        $liste = cintSous($mode, $ws, fn () => (new LectureCampagnes)->liste($ws, null, null, 1, 50)['data']);
        $fiche = cintSous($mode, $ws, fn () => (new LectureCampagnes)->fiche($ws, $c)['campagne']);
        expect(array_column($liste, 'reponses_interessees', 'id'))->toBe([$c => 1], $mode)->and($fiche['reponses_interessees'])->toBe(1, $mode);
    }
});
