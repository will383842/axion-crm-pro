<?php

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * V2-39 — une entreprise « à ne pas démarcher » est exclue à la sélection des destinataires de l'Envoi.
 * Rien n'est envoyé. Données fictives (*.example.test).
 */
uses(TestCase::class, RefreshDatabase::class);

function npdSel(string $ws, array $sirens): array
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste npd']);
    $contacts = [];
    foreach ($sirens as $i => $siren) {
        $co = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'siren' => $siren, 'denomination' => 'Société fictive ' . $i]));
        $contacts[$siren] = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $i, 'email' => "personne{$i}@npd{$i}.example.test"]);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $co, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible'], [], 1, [], 'le fondateur');
    $lot = (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises');

    return [$lot, $contacts];
}

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Npd', 'slug' => 'npd-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
});

test('V2-39 une entreprise sans fin, une avec fin future : exclues ; fin passée ou autre SIREN : retenues', function () {
    NePasDemarcher::recevoir($this->ws, [
        ['siren' => '111111118', 'siret' => null, 'fin_le' => null],
        ['siren' => '222222226', 'siret' => null, 'fin_le' => gmdate('Y-m-d', time() + 86400 * 30)],
        ['siren' => '333333334', 'siret' => null, 'fin_le' => gmdate('Y-m-d', time() - 86400 * 30)],
    ]);
    [$lot, $c] = npdSel($this->ws, ['111111118', '222222226', '333333334', '444444442']);

    $retenus = array_map(static fn ($d) => $d->contactId, $lot->destinataires);
    sort($retenus);
    $attendu = [$c['333333334'], $c['444444442']];
    sort($attendu);
    expect($retenus)->toBe($attendu)->and($lot->compteurs['ne_pas_demarcher'])->toBe(2)->and($lot->compteurs['membres'])->toBe(4);
});

test('V2-39 une déclaration plus récente (nouvelle date de fin passée) lève l\'exclusion, sans rien effacer', function () {
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);
    expect(NePasDemarcher::exclues($this->ws, ['111111118']))->toBe(['111111118' => true]);
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => gmdate('Y-m-d', time() - 86400)]]);
    expect(NePasDemarcher::exclues($this->ws, ['111111118']))->toBe([])
        ->and((int) WorkspaceContext::run($this->ws, fn () => DB::table('entreprises_ne_pas_demarcher')->count()))->toBe(2);
});

test('V2-39 la date de fin est incluse : exclue le jour même, libre le lendemain', function () {
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => '2027-03-15']]);
    expect(NePasDemarcher::exclues($this->ws, ['111111118'], '2027-03-15'))->toBe(['111111118' => true])
        ->and(NePasDemarcher::exclues($this->ws, ['111111118'], '2027-03-16'))->toBe([]);
});

test('V2-39 exclure, lever, re-exclure : la dernière déclaration fait foi, l\'entreprise est de nouveau exclue', function () {
    $passe = gmdate('Y-m-d', time() - 86400);
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => $passe]]);
    expect(NePasDemarcher::exclues($this->ws, ['111111118']))->toBe([]);

    $r = NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);

    expect($r['ajoutees'])->toBe(1)
        ->and(NePasDemarcher::exclues($this->ws, ['111111118']))->toBe(['111111118' => true])
        ->and((int) WorkspaceContext::run($this->ws, fn () => DB::table('entreprises_ne_pas_demarcher')->count()))->toBe(3);
});

test('V2-39 une ligne n\'est ignorée que si la dernière connue du même (SIREN, SIRET) a la même fin_le', function () {
    $r1 = NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null], ['siren' => '111111118', 'siret' => '11111111800011', 'fin_le' => null]]);
    $r2 = NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null], ['siren' => '111111118', 'siret' => '11111111800011', 'fin_le' => '2030-01-01']]);

    expect($r1['ajoutees'])->toBe(2)
        ->and($r2['ajoutees'])->toBe(1) // le SIREN seul est inchangé ; le SIRET change de fin_le
        ->and((int) WorkspaceContext::run($this->ws, fn () => DB::table('entreprises_ne_pas_demarcher')->count()))->toBe(3);
});

test('V2-39 la liste exclut pour TOUS les espaces : un second espace ne démarche pas non plus', function () {
    $second = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $second, 'name' => 'Second', 'slug' => 'second-' . substr($second, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    NePasDemarcher::recevoir($this->ws, [['siren' => '111111118', 'siret' => null, 'fin_le' => null]]);

    [$lot, $c] = npdSel($second, ['111111118', '444444442']);

    $retenus = array_map(static fn ($d) => $d->contactId, $lot->destinataires);
    expect($retenus)->toBe([$c['444444442']])->and($lot->compteurs['ne_pas_demarcher'])->toBe(1);
});
