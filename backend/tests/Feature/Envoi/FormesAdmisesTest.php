<?php

use App\Crm\Campagnes\EntrepriseOrdinaire;
use App\Crm\Campagnes\FormesAdmises;
use App\Crm\Campagnes\Segments;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Socle\Espace\FonctionsEspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires;
use Tests\TestCase;

/*
 * Formes juridiques admises dans le segment « entreprises » : liste blanche, santé reportée, et un même verdict à la
 * sélection et au départ. Données fictives en `example.test`.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    $this->ws = AuteurRegistre::espace('zz-formes');
    WorkspaceContext::set($this->ws);
    FonctionsEspace::regler($this->ws, Segments::ENTREPRISES, true);
});

afterEach(fn () => WorkspaceContext::clear());

/** @return array{int, int} entreprise, contact */
function formesFiche(string $ws, array $entreprise): array
{
    $e = F::fiche($ws, 'ZZ Forme', $entreprise + ['siren' => EntreprisesOrdinaires::siren(), 'country_code' => 'FR', 'relation_type' => 'prospect',
        'entity_nature' => 'entreprise', 'lifecycle_stage' => 'nouveau', 'legal_form' => '5710', 'naf' => '70.22Z']);

    return [$e, (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Fictif-' . Str::random(6),
        'email' => 'p-' . Str::lower(Str::random(8)) . '@prospect.example.test', 'email_status' => 'valid', 'created_at' => now()])];
}

/** Verdict à la sélection (`EntrepriseOrdinaire`), contrôlé identique au départ (segment lu par `LecteurFicheDb`). */
function formesVerdict(string $ws, array $entreprise): bool
{
    [, $c] = formesFiche($ws, $entreprise);
    $selection = isset(EntrepriseOrdinaire::parmi($ws, [$c])[$c]);
    $depart = (new LecteurFicheDb)->lire($ws, $c)?->segment === Segments::ENTREPRISES;
    expect($depart)->toBe($selection);

    return $selection;
}

test('forme admise', function (string $forme) {
    expect(formesVerdict($this->ws, ['legal_form' => $forme, 'effectif_range' => '01']))->toBeTrue();
})->with(['5202', '5499', '5710', '5720', '5599', '5485', '5785', '5385', '5585', '5685',
    '6561', '6562', '6563', '6565', '6566', '6567', '6568', '6569', '6576', '6577', '6578', '6585', '6589', '6599']);

test('forme exclue ou non recoupée', function (?string $forme) {
    expect(formesVerdict($this->ws, ['legal_form' => $forme, 'effectif_range' => '11']))->toBeFalse();
})->with([
    'vide' => [null], 'blanc' => ['  '], 'illisible' => ['65'],
    'entrepreneur individuel' => ['1000'], 'indivision' => ['2110'], 'société en participation' => ['2385'], 'droit étranger' => ['3220'], 'droit public marchand' => ['4110'],
    'santé interprofessionnelle' => ['6511'], 'SCP médecins' => ['6571'], 'SCP dentistes' => ['6572'], 'SCP infirmiers' => ['6573'], 'SCP kinés' => ['6574'], 'SCP laboratoire' => ['6575'],
    'SCI' => ['6540'], 'construction-vente' => ['6541'], 'SCI attribution' => ['6542'], 'SCI accession' => ['6544'],
    'GAEC' => ['6533'], 'SCEA' => ['6597'], 'EARL' => ['6598'], 'GIE' => ['6220'], 'coopérative agricole' => ['6317'], 'SCPI' => ['6521'],
    'SCP non recoupée' => ['6564'], 'code 65 inconnu' => ['6570'], 'coopérative de médecins' => ['6558'],
    'commune' => ['7210'], 'mutuelle' => ['8210'], 'syndicat' => ['8410'], 'association' => ['9220'], 'fondation' => ['9300'],
]);

test('santé reportée sous toute forme', function (array $entreprise) {
    expect(formesVerdict($this->ws, $entreprise + ['effectif_range' => '01']))->toBeFalse();
})->with([
    'SELARL' => [['legal_form' => '5485', 'naf' => '86.21Z']],
    'SELAS sans point' => [['legal_form' => '5785', 'naf' => '8690D']],
    'SAS' => [['legal_form' => '5710', 'naf' => '86.10Z']],
    'SCM' => [['legal_form' => '6589', 'naf' => '86.23Z']],
    'ancienne nomenclature' => [['legal_form' => '5499', 'naf' => '85.1A']],
    'code révisé seul' => [['legal_form' => '5499', 'naf' => null, 'naf_rev2' => '86.21Z']],
]);

test('l\'enseignement et les vétérinaires ne sont pas de la santé', function (string $forme, string $naf) {
    expect(formesVerdict($this->ws, ['legal_form' => $forme, 'naf' => $naf]))->toBeTrue();
})->with([['5710', '85.59A'], ['6576', '75.00Z']]);

test('activité inconnue : une société commerciale reste admise, une société civile non', function (?string $naf) {
    expect(formesVerdict($this->ws, ['legal_form' => '5710', 'naf' => $naf]))->toBeTrue()
        ->and(formesVerdict($this->ws, ['legal_form' => '6589', 'naf' => $naf]))->toBeFalse();
})->with([[null], ['00.00Z']]);

test('autre société civile : seulement avec des salariés connus', function (?string $tranche, bool $admise) {
    expect(formesVerdict($this->ws, ['legal_form' => '6599', 'effectif_range' => $tranche]))->toBe($admise);
})->with([[null, false], ['NN', false], ['00', false], ['01', true], ['12', true]]);

test('nature cabinet : admise avec une forme admise, jamais sans', function () {
    expect(formesVerdict($this->ws, ['entity_nature' => 'cabinet', 'legal_form' => '6561']))->toBeTrue()
        ->and(formesVerdict($this->ws, ['entity_nature' => 'cabinet', 'legal_form' => null]))->toBeFalse()
        ->and(formesVerdict($this->ws, ['entity_nature' => 'association', 'legal_form' => '5710']))->toBeFalse();
});


test('chaque ligne de la liste porte sa raison et un libellé connu du référentiel', function () {
    $referentiel = (string) file_get_contents(base_path('../frontend/src/lib/categories-juridiques.ts'));
    foreach (FormesAdmises::CIVILES as $code => $raison) {
        expect($raison)->not->toBe('')->and($referentiel)->toContain("'{$code}': '");
    }
});
