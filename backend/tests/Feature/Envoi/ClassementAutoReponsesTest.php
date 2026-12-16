<?php

/**
 * ENV-REPONSES — le classement par règles passe AVANT le frein humain. Données fictives (example.test).
 * STOP et refus mettent à l'écart sans rien supprimer ; le doute reste à traiter par une personne.
 */

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Reponses\ClasseurReponses;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Reponses\StockerReponse;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function envRep(string $ws, string $cle, string $texte, string $classe = 'reponse_humaine', bool $rattache = true): int
{
    $adresse = "{$cle}@zz-env.example.test";
    $emp = hash('sha256', $cle);
    $injection = null;
    if ($rattache) {
        $injection = (string) Str::uuid();
        WorkspaceContext::run($ws, fn () => DB::table('envoi_injections_locales')->insert(['workspace_id' => $ws, 'id_injection' => $injection, 'cle_idempotence' => 'zz-env-' . $injection, 'adaptateur' => 'faux']));
    }
    $evenement = WorkspaceContext::run($ws, fn () => DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $ws, 'boite' => 'b@zz-env.example.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
        'empreinte_message' => $emp, 'classe' => $classe, 'statut' => $rattache ? 'rattache' : 'a_rattacher', 'id_injection' => $injection,
        'empreinte_expediteur' => ListeSuppression::empreinte($adresse), 'recu_le' => now(),
    ]));
    app(StockerReponse::class)->enregistrer($ws, $emp, 'Re: offre', $texte, $adresse, $classe);

    return (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_reponses')->where('evenement_id', $evenement)->value('id'));
}

function envCourant(string $ws, int $id): object
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_reponses_classements')->where('reponse_id', $id)->orderByDesc('id')->first());
}

beforeEach(function () {
    $this->ws = F::espace('zz-env-a');
    $this->autre = F::espace('zz-env-b');
});

test('absence, refus et STOP strict sont classés par règles et sortent du frein humain', function () {
    $a = envRep($this->ws, 'abs', 'Je suis absent du bureau jusqu’au 5 janvier.');
    $r = envRep($this->ws, 'ref', 'Nous ne sommes pas intéressés, merci.');
    $s = envRep($this->ws, 'stp', 'STOP');
    foreach ([[$a, 'absence'], [$r, 'refus'], [$s, 'stop']] as [$id, $classe]) {
        expect(envCourant($this->ws, $id)->classement)->toBe($classe)
            ->and((int) envCourant($this->ws, $id)->confiance)->toBe(ClasseurReponses::CONFIANCE_REGLES)
            ->and(envCourant($this->ws, $id)->auteur)->toBe('classificateur');
    }
    expect(ServiceReponses::nonTraitees($this->ws))->toBe(0)
        ->and(app(DepotChauffe::class)->reponsesEnAttente($this->ws))->toBe(0);
});

test('STOP strict met l’adresse à l’écart sans rien supprimer ; le refus n’oppose pas', function () {
    $s = envRep($this->ws, 'stp2', 'Unsubscribe');
    envRep($this->ws, 'ref2', 'Pas intéressé.');
    $opp = fn (string $cle) => WorkspaceContext::run($this->ws, fn () => DB::table('envoi_oppositions')
        ->where('empreinte_adresse', ListeSuppression::empreinte("{$cle}@zz-env.example.test"))->count());
    expect($opp('stp2'))->toBe(1)->and($opp('ref2'))->toBe(0);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_reponses')->count()))->toBe(2)
        ->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_reponses_classements')->where('reponse_id', $s)->count()))->toBeGreaterThanOrEqual(1);
});

test('le doute et l’intérêt restent à traiter par une personne et comptent dans le frein', function () {
    $i = envRep($this->ws, 'int', 'Oui, intéressé, appelez-moi cette semaine.');
    $d = envRep($this->ws, 'dou', 'Absent du bureau mais intéressé, rappelez-moi.');
    $p = envRep($this->ws, 'phr', 'Merci de ne plus me contacter, STOP.');
    expect(envCourant($this->ws, $i)->classement)->toBe('interesse')
        ->and((int) envCourant($this->ws, $i)->confiance)->toBeLessThan(ClasseurReponses::CONFIANCE_REGLES)
        ->and(envCourant($this->ws, $d)->classement)->toBe('a_rattacher')
        ->and((int) envCourant($this->ws, $p)->confiance)->toBeLessThan(ClasseurReponses::CONFIANCE_REGLES)
        ->and(ServiceReponses::nonTraitees($this->ws))->toBe(3);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_oppositions')->count()))->toBe(0);
});

test('15 réponses d’absence ne mettent plus l’envoi en pause ; 15 réponses douteuses, si', function () {
    foreach (range(1, 15) as $i) {
        envRep($this->ws, "bruit{$i}", 'Out of office until Monday.');
        envRep($this->autre, "doute{$i}", 'Bonjour, merci pour votre message.');
    }
    $depot = app(DepotChauffe::class);
    expect($depot->reponsesEnAttente($this->ws))->toBe(0)
        ->and($depot->reponsesEnAttente($this->autre))->toBe(15);
});

test('l’écran filtre par classe : décompte par classe et filtre « classement »', function () {
    envRep($this->ws, 'f1', 'Pas intéressé.');
    envRep($this->ws, 'f2', 'Out of office until Monday.');
    envRep($this->ws, 'f3', 'Out of office until Tuesday.');
    $l = app(ServiceReponses::class)->lister($this->ws, 'a_traiter', null, null, 1, 25);
    expect($l['par_classement'])->toMatchArray(['refus' => 1, 'absence' => 2]);
    $f = app(ServiceReponses::class)->lister($this->ws, 'a_traiter', 'absence', null, 1, 25);
    expect($f['data'])->toHaveCount(2)->and($f['par_classement']['absence'])->toBe(2);
});

test('rejeu : la même réponse relue ne crée ni second classement ni seconde opposition', function () {
    $id = envRep($this->ws, 'rej', 'STOP');
    $n = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_reponses_classements')->where('reponse_id', $id)->count());
    $emp = hash('sha256', 'rej');
    expect(app(StockerReponse::class)->enregistrer($this->ws, $emp, 'x', 'STOP', 'rej@zz-env.example.test', 'reponse_humaine'))->toBeFalse();
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_reponses_classements')->where('reponse_id', $id)->count()))->toBe($n)
        ->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_oppositions')->count()))->toBe(1);
});

test('message NON rattaché : jamais d’opposition ni d’écart automatique, seulement une suggestion à lire', function () {
    foreach (['STOP', 'Pas intéressé.', 'Out of office until Monday.'] as $i => $texte) {
        $id = envRep($this->ws, "nr{$i}", $texte, 'reponse_humaine', false);
        expect((int) envCourant($this->ws, $id)->confiance)->toBeLessThan(ClasseurReponses::CONFIANCE_REGLES);
    }
    expect(ServiceReponses::nonTraitees($this->ws))->toBe(3)
        ->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_oppositions')->count()))->toBe(0);
});

test('une désinscription ou une réponse hostile n’est jamais écrasée par une règle refus/absence ni sortie de la revue', function () {
    $d = envRep($this->ws, 'des', 'Pas intéressé.', 'desinscription');
    $h = envRep($this->ws, 'hos', 'Out of office until Monday.', 'hostile');
    expect(envCourant($this->ws, $d)->classement)->toBe('stop')
        ->and((int) envCourant($this->ws, $d)->confiance)->toBeLessThan(ClasseurReponses::CONFIANCE_REGLES)
        ->and(envCourant($this->ws, $h)->classement)->toBe('refus')
        ->and((int) envCourant($this->ws, $h)->confiance)->toBeLessThan(ClasseurReponses::CONFIANCE_REGLES)
        ->and(ServiceReponses::nonTraitees($this->ws))->toBe(2);
});

test('« sans suite, voyez avec X » reste à lire : pas de refus à 99', function () {
    $id = envRep($this->ws, 'voy', 'Sans suite de ma part, voyez avec Mme Exemple.');
    expect((int) envCourant($this->ws, $id)->confiance)->toBeLessThan(ClasseurReponses::CONFIANCE_REGLES)
        ->and(ServiceReponses::nonTraitees($this->ws))->toBe(1);
});
