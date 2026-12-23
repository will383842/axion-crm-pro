<?php

/*
 * V4-03 — deux TABLEAUX, pour ne plus découvrir les cas un par un. Données entièrement fictives.
 *  1. toutes les façons dont le CRM fabrique un nom de personne × dénomination, enseigne et site ;
 *  2. toutes les colonnes et tous les canaux qui portent une coordonnée × tous les registres d'opposition ;
 *  3. toutes les MARQUES d'opposition posées sur une ligne reliée à la fiche.
 * `InventaireOppositionsTest` rougit si une colonne de ce genre apparaît sans être classée.
 * Les cas sont dans `tests/Support/TableauxEspaceApporteur.php`.
 */

use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\EspaceApporteur\DemandeRecherche;
use App\Crm\EspaceApporteur\NomsDePersonnes;
use App\Crm\EspaceApporteur\OppositionsEntreprise;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__ . '/../../Support/TableauxEspaceApporteur.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'V403T', 'slug' => 'v403t-' . substr($this->ws, 0, 8)]);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => hash('sha256', 'v403-telephone')]);
});

test('V4-03 — tableau des noms : aucune façon de fabriquer un nom ne le laisse sortir', function (string $fabrique, string $nom, string $denomination, string $enseigne, string $site) {
    $id = v403tFiche(['denomination' => $denomination, 'enseigne' => $enseigne, 'website' => $site]);
    v403tFabriques()[$fabrique]($id, 'Camille', $nom);
    $f = v403tLire();
    expect([$f['denomination'], $f['enseigne'], $f['site_web']])->toBe([NomsDePersonnes::LIBELLE, null, null]);
})->with(array_keys(v403tFabriques()))->with([
    'mots séparés' => ['Fictivon', 'SCI FICTIVON', 'Chez Fictivon', 'https://www.fictivon.example'],
    'nom collé' => ['Fictivon', 'SCIFICTIVON', 'Fictivonbat', 'https://www.garagefictivon.example/accueil'],
    'nom de deux lettres' => ['Xu', 'GARAGE XU', 'Chez Xu', 'https://www.garage-xu.example'],
]);

test('V4-03 — tableau des noms, témoin : une société sans rapport garde nom, enseigne et site', function (string $fabrique) {
    $id = v403tFiche(['enseigne' => 'Tôlerie du Quai', 'website' => 'https://www.tolerie.example']);
    v403tFabriques()[$fabrique]($id, 'Camille', 'Fictivon');
    $f = v403tLire();
    expect([$f['denomination'], $f['enseigne'], $f['site_web']])->toBe(['TOLERIE EXEMPLE', 'Tôlerie du Quai', 'https://www.tolerie.example']);
})->with(array_keys(v403tFabriques()));

test('V4-03 — boîte de service : seul un mot-clé ENTIER l’écarte des noms', function (string $local, string $denomination, bool $masque) {
    v403tMentions(v403tFiche(['denomination' => $denomination]), $local);
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
    // Le nom du contact suffit : même jugement une fois l'adresse retirée.
    DB::table('contacts')->update(['email' => null]);
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
})->with([
    'contact' => ['contact', 'CONTACT EXEMPLE', false],
    'service-client' => ['service-client', 'SERVICE CLIENT EXEMPLE', false],
    'rh' => ['rh', 'RH EXEMPLE', false],
    'jean.maillard' => ['jean.maillard', 'SCI MAILLARD', true],
    'maillard' => ['maillard', 'SCI MAILLARD', true],
    'jean.job : un nom qui est aussi un mot-clé' => ['jean.job', 'SCI JOB', true],
    'camilleroze : quatre lettres au bout du bloc, collées dans la société' => ['camilleroze', 'ROZEBAT', true],
    'rozecamille : quatre lettres en tête du bloc' => ['rozecamille', 'ROZEBAT', true],
    'forme juridique dans un bloc' => ['camillesci', 'SCI EXEMPLE', false],
    'mot-clé de service en tête d’un bloc' => ['contact.fictivon', 'CONTINENTAL EXEMPLE', false],
]);

test('V4-03 — boîte au nom de la société : ce n’est pas une personne ; au doute, masquer', function (string $adresse, string $denomination, string $forme, bool $masque, ?string $dirigeant = null) {
    [$local, $domaine] = explode('@', $adresse);
    $id = v403tFiche(['denomination' => $denomination, 'legal_form' => $forme]);
    v403tMentions($id, $local, [], $domaine);
    if ($dirigeant !== null) {
        v403tContact($id, ['first_name' => 'Camille', 'last_name' => $dirigeant]);
    }
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
})->with([
    'la société seule' => ['tolex@tolex.example', 'TOLEX SAS', '5710', false],
    'nom de société en deux mots' => ['tolexbat@tolex-bat.example', 'SARL TOLEX BAT', '5499', false],
    'domaine d’un autre' => ['tolex@libre.example', 'TOLEX SAS', '5710', true],
    'la société porte un mot de plus' => ['tolex@tolex.example', 'TOLEX CAMILLE SAS', '5710', true],
    'SCI : souvent un nom de famille' => ['fictivon@fictivon.example', 'SCI FICTIVON', '6540', true],
    'EURL sans le dire dans son nom' => ['fictivon@fictivon.example', 'FICTIVON', '5498', true],
    'un contact connu porte ce nom' => ['fictivon@fictivon.example', 'FICTIVON SAS', '5710', true, 'Fictivon'],
    'prénom.nom' => ['camille.fictivon@camillefictivon.example', 'CAMILLE FICTIVON SAS', '5710', true],
]);

test('V4-03 — tableau des oppositions : vue où que la coordonnée soit rangée ; sans opposition, la fiche reste visible', function (string $canal, string $registre) {
    [$nature, $ranger] = v403tCanaux()[$canal];
    $ranger(v403tFiche(), ['email' => V403T_EMAIL, 'telephone' => V403T_TELEPHONE, 'site' => V403T_SITE, 'linkedin' => V403T_LINKEDIN][$nature]);
    expect(v403tLire())->not->toBeNull();
    v403tRegistres()[$registre][1]();
    expect(v403tLire())->toBeNull();
})->with(v403tCroisements());

test('V4-03 — texte libre : un site ou un profil sans « https:// » est jugé, un texte quelconque n’écarte rien', function (string $texte, bool $visible) {
    v403tFiche(['signals' => json_encode(['autre' => $texte])]);
    v403tRegistres()['registre, domaine'][1]();
    v403tRegistres()['registre LinkedIn'][1]();
    expect(v403tLire() !== null)->toBe($visible);
})->with([
    ['site : www.oppose.example, ouvert', false],
    ['fr.linkedin.com/in/camille-fictivon-1', false],
    ['linkedin.com/in/camille-fictivon-1/', false],
    ['www.libre.example, 2026-01-01 10:00, voir accueil, a@b, 12 34, www.', true],
]);

test('V4-03 — coordonnée renseignée mais illisible : la fiche est écartée, dans chaque colonne', function (string $canal) {
    [$nature, $ranger] = v403tCanaux()[$canal];
    $ranger(v403tFiche(), $nature === 'linkedin' ? 'https://libre.example/in/camille' : 'voir accueil');
    expect(v403tLire())->toBeNull();
})->with(['email : contact', 'email : média', 'telephone : contact', 'telephone : personne', 'site : média', 'site : legal.siteweb', 'linkedin : linkedin_url', 'linkedin : contact']);

test('V4-03 — tableau des marques : une ligne reliée marquée opposée écarte la fiche, la même sans marque non', function (string $marque) {
    $id = v403tFiche();
    expect(v403tLire())->not->toBeNull();
    DB::beginTransaction();
    v403tMarques()[$marque]($id, false);
    expect(v403tLire())->not->toBeNull();
    DB::rollBack();
    v403tMarques()[$marque]($id, true);
    expect(v403tLire())->toBeNull();
})->with(array_keys(v403tMarques()));

test('V4-03 — page opposée : retrouvée sous une autre écriture, jamais une autre page', function (string $page, string $opposee, bool $ecartee) {
    v403tFiche(['linkedin_url' => $page]);
    DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $this->ws, 'nature' => 'url', 'empreinte' => hash('sha256', $opposee)]);
    expect(v403tLire() === null)->toBe($ecartee);
})->with([
    'autre langue' => ['https://be.linkedin.com/company/exemple', 'https://fr.linkedin.com/company/exemple', true],
    'sans www, barre finale' => ['https://www.linkedin.com/company/exemple', 'https://linkedin.com/company/exemple/', true],
    'paramètres' => ['linkedin.com/in/camille-1?trk=x', 'http://www.linkedin.com/in/camille-1', true],
    'autre page' => ['https://www.linkedin.com/company/exemple', 'https://www.linkedin.com/company/exemple-2', false],
]);

test('V4-03 — ancien numéro d’un commercial dont le numéro actuel est refusé dans une liste : la fiche est écartée', function () {
    v403tFiche(['phone' => V403T_TELEPHONE]);
    $commercial = v403tCommercial(['telephone' => '+33199000002'], null);
    DB::table('commerciaux_collectes_historique')->insert(['workspace_id' => $this->ws, 'commercial_id' => $commercial, 'champ' => 'telephone', 'valeur' => '+33199000001']);
    expect(v403tLire())->not->toBeNull();
    DB::table('opt_out')->insert(['phone' => '+33199000002', 'scope' => 'business', 'source' => 'test']);
    expect(v403tLire())->toBeNull();
});

test('V4-03 — trop de lignes ou de coordonnées reliées : la fiche est écartée, la recherche répond pour les autres', function (Closure $charger) {
    $id = v403tFiche();
    $autre = v403tFiche(['siren' => '200000008', 'siret' => null, 'denomination' => 'AUTRE EXEMPLE']);
    v403tContact($autre, []);
    $charger($id);
    $ws = $this->ws;
    $lue = WorkspaceContext::run($ws, fn (): array => app(Annuaire::class)->rechercher($ws, DemandeRecherche::lire('{"filtres":{"naf":["62.01Z"]}}')));
    expect(array_column($lue['entreprises'], 'siren'))->toBe(['200000008'])->and(v403tLire())->toBeNull();
})->with([
    'contacts' => [fn (int $id) => DB::insert("INSERT INTO contacts (workspace_id, company_id, last_name) SELECT ?, ?, 'Zz' || n FROM generate_series(1, 301) n", [test()->ws, $id])],
    'journalistes d’un média relié par le SIREN' => [fn (int $id) => DB::insert("INSERT INTO journalists (workspace_id, media_id, last_name) SELECT ?, ?, 'Zz' || n FROM generate_series(1, 301) n", [test()->ws, v403tMedia($id, ['company_id' => null, 'siren' => '100000009'])])],
    'numéros' => [fn (int $id) => DB::table('companies')->where('id', $id)->update(['signals' => json_encode(['contact_channels' => ['phones' => array_map(static fn (int $n): string => sprintf('+3319900%04d', $n), range(1, 1001))]])])],
]);

test('V4-03 — la règle reste appelable par la file de contact : sans personnes, avec `canaux` seul', function (array $canaux, bool $ecartee) {
    v403tRegistres()['opt_out business'][1]();
    $fiche = (object) ['id' => 7, 'siren' => null, 'email_generic' => null, 'phone' => null, 'website' => null, 'linkedin_url' => null, 'canaux' => json_encode($canaux)];
    $ws = $this->ws;
    expect(WorkspaceContext::run($ws, fn (): array => app(OppositionsEntreprise::class)->ecartees($ws, [$fiche])))->toBe($ecartee ? [7 => true] : []);
})->with([
    'adresse opposée' => [['emails' => [V403T_EMAIL]], true],
    'numéro illisible' => [['phones' => ['voir accueil']], true],
    'forme inattendue' => [[V403T_EMAIL], true],
    'rien d’opposé' => [['emails' => ['libre@libre.example'], 'phones' => [V403T_TELEPHONE], 'sites' => [V403T_SITE], 'linkedin' => [V403T_LINKEDIN]], false],
]);
