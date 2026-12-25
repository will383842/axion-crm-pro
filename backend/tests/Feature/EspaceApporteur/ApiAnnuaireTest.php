<?php

/*
 * V4-03 — annuaire de l'espace apporteur, par le canal signé. Données entièrement fictives ; secret de fixture calculé.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\EspaceApporteur\NomsDePersonnes;
use App\Crm\Ingest\RapprochementApporteur;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Http\Middleware\EspaceApporteurEteint;
use App\Support\EspaceApporteur\VoisinsDepartements;
use App\Support\SentryFiltre;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Sentry\Event as EvenementSentry;
use Sentry\ExceptionDataBag;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const V403_RECHERCHE = '/api/internal/espace-apporteur/v1/entreprises/recherche';
const V403_FICHE = '/api/internal/espace-apporteur/v1/entreprises/fiche';

afterEach(fn () => Carbon::setTestNow());

beforeEach(function () {
    Sleep::fake();
    $this->ws = v403Espace();
    config([
        'crm.espace_apporteur.mode' => 'actif',
        'crm.espace_apporteur.entrant_secrets' => 'k1:' . hash('sha256', 'v403'),
        'crm.ingest.business_workspace' => 'v403-' . substr($this->ws, 0, 8),
        'crm.ingest.replay_store' => 'array',
        'crm.provenance_tiers.cle_empreinte_telephone' => hash('sha256', 'v403-telephone'),
    ]);
});

function v403Espace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'V403', 'slug' => 'v403-' . substr($ws, 0, 8)]);

    return $ws;
}

/** Complète 13 chiffres par la clé de Luhn. */
function v403Siret(string $treize): string
{
    foreach (range(0, 9) as $cle) {
        if (RapprochementApporteur::chiffresLuhn($treize . $cle, 14) !== null) {
            return $treize . $cle;
        }
    }
    throw new LogicException('clé de Luhn introuvable');
}

/** @param array<string, mixed> $valeurs */
function v403Fiche(array $valeurs = []): int
{
    static $n = 100000000;
    $siren = (string) ++$n;

    return (int) DB::table('companies')->insertGetId($valeurs + [
        'workspace_id' => test()->ws, 'siren' => $siren, 'siret' => v403Siret($siren . '0001'), 'denomination' => 'FICTIVE ' . $siren,
        'naf' => '62.01Z', 'legal_form' => '5710', 'department_code' => '38', 'postcode' => '38000', 'city' => 'Ville Fictive',
        'insee' => '38185', 'sector_main' => 'numerique_telecoms', 'effectif_range' => '11',
    ]);
}

/** @param array<mixed>|string $corps */
function v403Appeler(string $route, array|string $corps, ?string $nonce = null, ?string $secret = null): TestResponse
{
    $corps = is_string($corps) ? $corps : (string) json_encode($corps === [] ? new stdClass : $corps);
    $ts = (string) time();
    $nonce ??= (string) Str::uuid();
    $signature = hash_hmac('sha256', $ts . '.POST ' . $route . '.' . $nonce . '.' . $corps, $secret ?? hash('sha256', 'v403'));

    return test()->call('POST', $route, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_ESPACE_KID' => 'k1', 'HTTP_X_ESPACE_TIMESTAMP' => $ts,
        'HTTP_X_ESPACE_NONCE' => $nonce, 'HTTP_X_ESPACE_SIGNATURE' => $signature,
    ], $corps);
}

/** @return list<string> */
function v403Sirens(TestResponse $r): array
{
    return array_column($r->assertOk()->json('entreprises'), 'siren');
}

/** @param array<string, mixed> $filtres
 * @param array<string, mixed> $reste */
function v403Chercher(array $filtres, array $reste = []): TestResponse
{
    return v403Appeler(V403_RECHERCHE, ['filtres' => $filtres] + $reste);
}

function v403Valeur(int $id, string $colonne = 'siren'): string
{
    return trim((string) DB::table('companies')->where('id', $id)->value($colonne));
}

test('V4-03 — signature fausse, rejeu et mode off : le canal protège les deux routes', function (string $route) {
    $corps = $route === V403_FICHE ? ['siret' => v403Valeur(v403Fiche(), 'siret')] : ['filtres' => ['naf' => ['62.01Z']]];
    v403Appeler($route, $corps, secret: 'faux')->assertStatus(404)->assertContent('');
    $nonce = (string) Str::uuid();
    v403Appeler($route, $corps, $nonce)->assertOk();
    v403Appeler($route, $corps, $nonce)->assertStatus(409);
    config(['crm.espace_apporteur.mode' => 'off']);
    v403Appeler($route, $corps)->assertStatus(404)->assertContent('');
    expect(DB::table('espace_apporteur_journal')->count())->toBe(1);
})->with([V403_RECHERCHE, V403_FICHE]);

test('V4-03 — les anciennes routes /annuaire n’existent plus', function () {
    v403Appeler('/api/internal/espace-apporteur/v1/annuaire/recherche', ['naf' => '62.01Z'])->assertStatus(404)->assertContent('');
});

test('V4-03 — demande refusée : 400 avec son code, journalisée sans les filtres', function (string $route, array|string $corps, string $erreur) {
    v403Fiche();
    v403Appeler($route, $corps)->assertStatus(400)->assertExactJson(['erreur' => $erreur]);
    $j = DB::table('espace_apporteur_journal')->sole();
    expect([(int) $j->statut, $j->empreinte_filtres, $j->nb_resultats])->toBe([400, null, null]);
})->with([
    'rien' => [V403_RECHERCHE, [], 'filtre_requis'],
    'filtres vides' => [V403_RECHERCHE, ['filtres' => ['naf' => [], 'texte' => ' ']], 'filtre_requis'],
    'tranche et site seuls' => [V403_RECHERCHE, ['filtres' => ['tranches_effectif' => ['11'], 'avec_site_web' => true]], 'filtre_requis'],
    'champ inconnu' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'ref_apporteur' => 'x'], 'requete_invalide'],
    'filtre inconnu' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z'], 'code_postal' => '38000']], 'requete_invalide'],
    'naf mal formé' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62']]], 'requete_invalide'],
    'naf hors liste' => [V403_RECHERCHE, ['filtres' => ['naf' => '62.01Z']], 'requete_invalide'],
    'liste à clés' => [V403_RECHERCHE, '{"filtres":{"naf":{"a":"62.01Z"}}}', 'requete_invalide'],
    'trop de NAF' => [V403_RECHERCHE, ['filtres' => ['naf' => array_fill(0, 21, '62.01Z')]], 'requete_invalide'],
    'trop de communes' => [V403_RECHERCHE, ['filtres' => ['communes_insee' => array_fill(0, 51, '38185')]], 'requete_invalide'],
    'département inconnu' => [V403_RECHERCHE, ['filtres' => ['departements' => ['99']]], 'requete_invalide'],
    'commune mal formée' => [V403_RECHERCHE, ['filtres' => ['communes_insee' => ['3818']]], 'requete_invalide'],
    'secteur inconnu' => [V403_RECHERCHE, ['filtres' => ['secteurs' => ['inconnu']]], 'requete_invalide'],
    'tranche inconnue' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z'], 'tranches_effectif' => ['99']]], 'requete_invalide'],
    'site en texte' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z'], 'avec_site_web' => 'oui']], 'requete_invalide'],
    'texte court' => [V403_RECHERCHE, ['filtres' => ['texte' => 'ab']], 'requete_invalide'],
    'texte fait de mots vides' => [V403_RECHERCHE, ['filtres' => ['texte' => 'de la le a']], 'requete_invalide'],
    'texte long' => [V403_RECHERCHE, ['filtres' => ['texte' => str_repeat('a', 81)]], 'requete_invalide'],
    'référence inconnue' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'departement_reference' => '99'], 'requete_invalide'],
    'tri inconnu' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'tri' => 'id'], 'requete_invalide'],
    'page 0' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'page' => 0], 'requete_invalide'],
    'page 26' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'page' => 26], 'requete_invalide'],
    'page nulle' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'page' => null], 'requete_invalide'],
    'page en texte' => [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']], 'page' => '2'], 'requete_invalide'],
    'pas du JSON' => [V403_RECHERCHE, 'naf=62.01Z', 'requete_invalide'],
    'fiche vide' => [V403_FICHE, [], 'requete_invalide'],
    'fiche par SIREN' => [V403_FICHE, ['siren' => '100000001'], 'requete_invalide'],
    'SIRET à clé fausse' => [V403_FICHE, ['siret' => '10000000100011'], 'requete_invalide'],
    'SIRET et autre champ' => [V403_FICHE, ['siret' => '10000000000008', 'page' => 1], 'requete_invalide'],
]);

test('V4-03 — coordonnées lisibles et sans opposition : la fiche reste visible', function (array $valeurs) {
    $siren = v403Valeur(v403Fiche($valeurs));
    expect(v403Sirens(v403Chercher(['naf' => ['62.01Z']])))->toBe([$siren]);
})->with([
    'deux numéros' => [['phone' => '01 99 00 00 08 / 01 99 00 00 09']],
    'numéro à barres' => [['phone' => '01/99/00/00/08']],
    'numéro étranger' => [['phone' => '+32 2 000 00 00']],
    'deux adresses' => [['email_generic' => 'a@libre.example, b@libre.example']],
    'site sans protocole' => [['website' => 'www.libre.example']],
    'association' => [['legal_form' => '9220']],
    'canaux sans opposition' => [['signals' => '{"contact_channels":{"phones":["01 99 00 00 08",""],"emails":["a@libre.example"],"details":{"a@libre.example":{}},"scraped_at":"2026-01-01"}}']],
    'canaux : site et pages LinkedIn sans opposition' => [['signals' => '{"contact_channels":{"sites":["https://www.libre.example/a","libre.example",""],"linkedin":["https://www.linkedin.com/company/fictive","https://www.linkedin.com/school/fictive/","https://www.linkedin.com/in/camille-fictivon-1"]}}']],
    'canaux absents' => [['signals' => '{"contact_channels":null}']],
    'canaux vides' => [['signals' => '{"contact_channels":{"phones":[],"emails":[],"details":[]}}']],
]);

test('V4-03 — chaque filtre retient sa fiche et écarte l’autre', function (array $filtres, array $valeurs) {
    $bonne = v403Valeur(v403Fiche($valeurs));
    v403Fiche(['naf' => '01.11Z', 'sector_main' => 'agriculture', 'department_code' => '29', 'insee' => '29019', 'effectif_range' => '53', 'denomination' => 'AUTRE 100 AF']);

    expect(v403Sirens(v403Chercher($filtres)))->toBe([$bonne]);
})->with([
    'naf avec point' => [['naf' => ['62.01Z']], []],
    'naf sans point' => [['naf' => ['6201Z']], []],
    'secteur' => [['secteurs' => ['numerique_telecoms']], []],
    'département' => [['departements' => ['38', '2A']], []],
    'commune' => [['communes_insee' => ['38185']], []],
    'commune classée' => [['communes_insee' => ['38421']], ['commune_code' => '38421']],
    'Paris entier' => [['communes_insee' => ['75056']], ['insee' => '75111', 'department_code' => '75']],
    'texte, accents et article' => [['texte' => 'la crème'], ['denomination' => 'BOULANGERIE CREME FICTIVE']],
    'joker neutralisé' => [['texte' => '100%_f'], ['denomination' => 'CENT 100%_FICTIF']],
    'tranche' => [['departements' => ['38', '29'], 'tranches_effectif' => ['11', '12']], []],
    'avec site' => [['departements' => ['38', '29'], 'avec_site_web' => true], ['website' => 'https://www.societe.example']],
    'filtres cumulés' => [['naf' => ['62.01Z', '01.11Z'], 'departements' => ['38']], []],
]);

test('V4-03 — avec_site_web : un site deviné et jamais vérifié ne compte pas et ne sort pas', function () {
    $sans = v403Valeur(v403Fiche());
    $devine = v403Valeur(v403Fiche(['website' => 'https://devine.example', 'website_method' => 'guess']));
    $verifie = v403Valeur(v403Fiche(['website' => 'https://verifie.example', 'website_method' => 'guess', 'metadata' => '{"site_entreprise":{"statut":"verifie"}}']));

    expect(v403Sirens(v403Chercher(['naf' => ['62.01Z'], 'avec_site_web' => true])))->toBe([$verifie])
        ->and(v403Sirens(v403Chercher(['naf' => ['62.01Z'], 'avec_site_web' => false])))->toBe([$sans, $devine])
        ->and(array_column(v403Chercher(['naf' => ['62.01Z']])->json('entreprises'), 'site_web'))->toBe([null, null, 'https://verifie.example']);
});

test('V4-03 — tri : référence, puis limitrophes, puis le reste ; ou par nom', function () {
    $fiche = fn (string $nom, ?string $d): string => v403Valeur(v403Fiche(['denomination' => $nom, 'department_code' => $d]));
    $inconnu = $fiche('A SANS DEPARTEMENT', null);
    $loin = $fiche('B LOIN', '29');
    $voisin = $fiche('C VOISIN', '01');
    $ici = $fiche('D ICI', '38');
    $naf = ['naf' => ['62.01Z']];

    expect(v403Sirens(v403Chercher($naf, ['departement_reference' => '38', 'tri' => 'proximite'])))->toBe([$ici, $voisin, $inconnu, $loin])
        ->and(v403Sirens(v403Chercher($naf, ['departement_reference' => '38'])))->toBe([$ici, $voisin, $inconnu, $loin])
        ->and(v403Sirens(v403Chercher($naf, ['departement_reference' => '38', 'tri' => 'nom'])))->toBe([$inconnu, $loin, $voisin, $ici])
        ->and(v403Sirens(v403Chercher($naf)))->toBe([$inconnu, $loin, $voisin, $ici])
        ->and(v403Sirens(v403Chercher($naf + ['departements' => ['29', '01']], ['departement_reference' => '38'])))->toBe([$voisin, $loin]);
});

test('V4-03 — la table des voisins est symétrique et couvre les 101 départements', function () {
    expect(VoisinsDepartements::codes())->toHaveCount(101);
    foreach (VoisinsDepartements::codes() as $d) {
        foreach (VoisinsDepartements::de($d) as $v) {
            expect(VoisinsDepartements::de($v))->toContain($d);
        }
    }
});

test('V4-03 — écartées de la recherche ET de la fiche, même réponse vide pour toutes les causes', function (array $valeurs, ?Closure $opposer) {
    $id = v403Fiche($valeurs);
    $opposer?->call($this, v403Valeur($id));

    expect(v403Sirens(v403Chercher(['naf' => ['62.01Z']])))->toBe([]);
    $r = v403Appeler(V403_FICHE, ['siret' => v403Valeur($id, 'siret')])->assertStatus(404)->assertContent('');
    $absente = v403Appeler(V403_FICHE, ['siret' => v403Siret('9999999990001')])->assertStatus(404)->assertContent('');
    expect(array_keys($r->headers->all()))->toBe(array_keys($absente->headers->all()));
})->with([
    'entreprise individuelle' => [['legal_form' => '1000'], null],
    'forme juridique inconnue' => [['legal_form' => null], null],
    'personne physique' => [['metadata' => '{"personne_physique":true}'], null],
    'non diffusible' => [['insee_non_diffusible_le' => '2026-01-01'], null],
    'fermée' => [['insee_ferme_le' => '2026-01-01'], null],
    'supprimée' => [['deleted_at' => '2026-01-01'], null],
    'radiée' => [['archive_reason' => 'entreprise_radiee'], null],
    'à ne pas démarcher' => [[], fn (string $siren) => DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $this->ws, 'siren' => $siren, 'empreinte' => hash('sha256', $siren)])],
    'SIREN au registre' => [[], fn (string $siren) => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'organisation', 'empreinte' => hash('sha256', $siren), 'valeur' => $siren, 'motif' => 'fictif', 'auteur' => 'test'])],
    'domaine du site au registre' => [['website' => 'https://www.oppose.example/contact'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'adresse opposée' => [['email_generic' => 'contact@societe.example'], fn () => DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'contact@societe.example'), 'scope' => 'business', 'source' => 'test'])],
    'téléphone opposé en clair' => [['phone' => '01 99 00 00 04'], fn () => DB::table('opt_out')->insert(['phone' => '+33199000004', 'scope' => 'business', 'source' => 'test'])],
    'téléphone au registre' => [['phone' => '01 99 00 00 05'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'telephone', 'empreinte' => OppositionParCanal::empreinteTelephone('+33199000005'), 'valeur_chiffree' => 'fictif', 'motif' => 'fictif', 'auteur' => 'test'])],
    'forme 2110' => [['legal_form' => '2110'], null],
    'forme 2210' => [['legal_form' => '2210'], null],
    'forme 2310' => [['legal_form' => '2310'], null],
    'forme 3999' => [['legal_form' => '3999'], null],
    'forme 8888' => [['legal_form' => '8888'], null],
    'forme 9999' => [['legal_form' => '9999'], null],
    'forme 571' => [['legal_form' => '571'], null],
    'nom masqué [ND]' => [['denomination' => '[ND] [ND]'], null],
    'archive non_diffusible' => [['archive_reason' => 'non_diffusible'], null],
    'archive duplicate' => [['archive_reason' => 'duplicate'], null],
    'archive manual' => [['archive_reason' => 'manual'], null],
    'hors de France' => [['country_code' => 'BE'], null],
    'ancienne empreinte du téléphone au registre' => [['phone' => '01 99 00 00 05'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'telephone', 'empreinte' => hash('sha256', '+33199000005'), 'valeur_chiffree' => 'fictif', 'motif' => 'fictif', 'auteur' => 'test'])],
    'second des deux numéros opposé' => [['phone' => '01 99 00 00 09 / 01 99 00 00 01'], fn () => DB::table('opt_out')->insert(['phone_hash' => NormaliseurTelephone::empreinte('0199000001'), 'scope' => 'business', 'source' => 'test'])],
    'téléphone illisible' => [['phone' => 'voir accueil'], null],
    'téléphone opposé chez les commerciaux' => [['phone' => '01 99 00 00 05'], fn () => DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $this->ws, 'nature' => 'telephone', 'empreinte' => hash('sha256', '+33199000005')])],
    'site avec espace en tête' => [['website' => ' https://oppose.example'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'site sans protocole' => [['website' => '//oppose.example/x'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'site illisible' => [['website' => 'pas un site'], null],
    'seconde adresse sur un domaine opposé' => [['email_generic' => 'a@libre.example; b@oppose.example'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'adresse illisible' => [['email_generic' => 'contact chez societe'], null],
    'adresse opposée chez les commerciaux' => [['email_generic' => 'contact@societe.example'], fn () => DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $this->ws, 'nature' => 'email', 'empreinte' => hash('sha256', 'contact@societe.example')])],
    'canaux : téléphone opposé' => [['signals' => '{"contact_channels":{"phones":["01 99 00 00 08","01 99 00 00 01"]}}'], fn () => DB::table('opt_out')->insert(['phone_hash' => NormaliseurTelephone::empreinte('0199000001'), 'scope' => 'business', 'source' => 'test'])],
    'canaux : adresse opposée' => [['signals' => '{"contact_channels":{"emails":["Contact@societe.example"]}}'], fn () => DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'contact@societe.example'), 'scope' => 'business', 'source' => 'test'])],
    'canaux : adresse opposée, en clé de détail' => [['signals' => '{"contact_channels":{"details":{"contact@societe.example":{"source":"x"}}}}'], fn () => DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'contact@societe.example'), 'scope' => 'business', 'source' => 'test'])],
    'canaux : domaine opposé' => [['signals' => '{"contact_channels":{"emails":["a@oppose.example"]}}'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'canaux : site opposé' => [['signals' => '{"contact_channels":{"sites":["https://libre.example","https://www.oppose.example/a"]}}'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'canaux : site illisible' => [['signals' => '{"contact_channels":{"sites":["pas un site"]}}'], null],
    'canaux : site qui n’est pas un texte' => [['signals' => '{"contact_channels":{"sites":[["https://libre.example"]]}}'], null],
    'canaux : profil LinkedIn opposé' => [['signals' => '{"contact_channels":{"linkedin":["https://www.linkedin.com/company/fictive","https://fr.linkedin.com/in/Camille-Fictivon-1/"]}}'], fn () => DB::table('envoi_oppositions_linkedin')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'empreinte' => RegistreOppositionLinkedin::empreinte('camille-fictivon-1'), 'valeur_chiffree' => 'fictif', 'source' => 'manuel', 'motif' => 'fictif', 'auteur' => 'test'])],
    'canaux : LinkedIn illisible' => [['signals' => '{"contact_channels":{"linkedin":["https://libre.example/in/camille"]}}'], null],
    'canaux : LinkedIn sans profil' => [['signals' => '{"contact_channels":{"linkedin":["https://www.linkedin.com/feed"]}}'], null],
    'canaux : un texte au lieu d’un objet' => [['signals' => '{"contact_channels":"https://libre.example"}'], null],
    'canaux : une liste au lieu d’un objet' => [['signals' => '{"contact_channels":["a@libre.example"]}'], null],
    'canaux : sites, forme inattendue' => [['signals' => '{"contact_channels":{"sites":"https://libre.example"}}'], null],
    'canaux : téléphone illisible' => [['signals' => '{"contact_channels":{"phones":["voir accueil"]}}'], null],
    'canaux : forme inattendue' => [['signals' => '{"contact_channels":{"emails":"a@libre.example"}}'], null],
    'téléphone opposé' => [['phone' => '01 99 00 00 01'], fn () => DB::table('opt_out')->insert(['phone_hash' => NormaliseurTelephone::empreinte('0199000001'), 'scope' => 'business', 'source' => 'test'])],
]);

test('V4-03 — sans la clé des empreintes de téléphone, les oppositions sont invérifiables : 503, rien n’est rendu, l’appel est journalisé', function () {
    v403Fiche(['phone' => '0199000003']);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    v403Chercher(['naf' => ['62.01Z']])->assertStatus(503)->assertExactJson(['erreur' => 'indisponible']);
    expect((int) DB::table('espace_apporteur_journal')->sole()->statut)->toBe(503);
});

test('V4-03 — journal impossible : 503, rien n’est rendu', function () {
    v403Fiche();
    DB::statement('ALTER TABLE espace_apporteur_journal RENAME COLUMN duree_ms TO duree_partie');

    v403Chercher(['naf' => ['62.01Z']])->assertStatus(503)->assertExactJson(['erreur' => 'indisponible']);
});

test('V4-03 — une page n’est jamais trouée par les fiches opposées', function () {
    $sirens = array_map(fn (): string => v403Valeur(v403Fiche()), range(1, 45));
    foreach (array_slice($sirens, 0, 20) as $siren) {
        DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $this->ws, 'siren' => $siren, 'empreinte' => hash('sha256', $siren)]);
    }
    $un = v403Chercher(['naf' => ['62.01Z']]);
    $deux = v403Chercher(['naf' => ['62.01Z']], ['page' => 2]);
    $trois = v403Chercher(['naf' => ['62.01Z']], ['page' => 3]);

    expect([...v403Sirens($un), ...v403Sirens($deux)])->toBe(array_slice($sirens, 20))
        ->and(v403Sirens($un))->toHaveCount(20)
        ->and(v403Sirens($trois))->toBe([])
        ->and([$un->json('version'), $un->json('page'), $un->json('par_page'), $un->json('total_borne'), $un->json('avertissement')])->toBe(['v1', 1, 20, 25, null]);
});

test('V4-03 — au-delà de 500 : les 500 premiers et « trop_large »', function (int $nombre, ?string $avertissement) {
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, naf, legal_form)
        SELECT ?, (400000000 + g)::text, 'FICTIVE ' || lpad(g::text, 4, '0'), '62.01Z', '5710' FROM generate_series(1, ?) g", [$this->ws, $nombre]);
    $r = v403Chercher(['naf' => ['62.01Z']], ['page' => 25]);

    expect([$r->json('total_borne'), $r->json('avertissement')])->toBe([500, $avertissement])
        ->and(array_column($r->json('entreprises'), 'denomination')[19])->toBe('FICTIVE 0500');
})->with([[500, null], [501, 'trop_large'], [1200, 'trop_large']]);

test('V4-03 — beaucoup d’opposées en tête : le résultat incomplet est annoncé « trop_large »', function () {
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, naf, legal_form)
        SELECT ?, (500000000 + g)::text, 'FICTIVE ' || lpad(g::text, 4, '0'), '62.01Z', '5710' FROM generate_series(1, 1100) g", [$this->ws]);
    DB::statement("INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, empreinte)
        SELECT ?, (500000000 + g)::text, encode(sha256(g::text::bytea), 'hex') FROM generate_series(1, 600) g", [$this->ws]);
    $r = v403Chercher(['naf' => ['62.01Z']]);

    expect([$r->json('total_borne'), $r->json('avertissement'), $r->json('entreprises.0.denomination')])->toBe([400, 'trop_large', 'FICTIVE 0601']);
});

test('V4-03 — fiche : le SIRET d’un autre établissement de la même entreprise est introuvable', function () {
    $siren = v403Valeur(v403Fiche());

    v403Appeler(V403_FICHE, ['siret' => v403Siret($siren . '0002')])->assertStatus(404)->assertContent('');
});

test('V4-03 — liste blanche, valeurs absentes à null, aucune donnée de personne', function () {
    Schema::table('companies', fn ($t) => $t->string('dirigeant_fictif')->nullable());
    $id = v403Fiche(['dirigeant_fictif' => 'Personne Fictive', 'email_generic' => 'x@societe.example', 'phone' => '0199000002',
        'address' => 'chez Personne Fictive', 'lat' => 45.1, 'lon' => 5.7, 'city' => 'chez Personne Fictive', 'website' => 'https://personne@societe.example']);
    DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $id, 'last_name' => 'Personne Fictive']);
    $vide = v403Fiche(['siret' => null, 'naf' => '62.02A', 'department_code' => null, 'insee' => null, 'city' => null, 'sector_main' => null, 'effectif_range' => null]);

    $recherche = v403Chercher(['naf' => ['62.01Z']])->assertOk();
    $fiche = v403Appeler(V403_FICHE, ['siret' => v403Valeur($id, 'siret')])->assertOk();
    $cles = ['siren', 'siret', 'denomination', 'enseigne', 'secteur', 'secteur_libelle', 'naf', 'naf_libelle', 'commune', 'departement', 'tranche_effectif', 'site_web'];

    expect(array_keys($recherche->json()))->toBe(['version', 'page', 'par_page', 'total_borne', 'avertissement', 'entreprises'])
        ->and(array_keys($recherche->json('entreprises.0')))->toBe($cles)
        ->and(array_keys($fiche->json()))->toBe([...$cles, 'adresse_commune', 'date_creation'])
        ->and(v403Chercher(['naf' => ['62.02A']])->json('entreprises.0'))->toBe(['siren' => v403Valeur($vide), 'siret' => null,
            'denomination' => v403Valeur($vide, 'denomination'), 'enseigne' => null, 'secteur' => null, 'secteur_libelle' => null, 'naf' => '62.02A',
            'naf_libelle' => null, 'commune' => null, 'departement' => null, 'tranche_effectif' => null, 'site_web' => null]);
    foreach (['Personne', 'personne', 'chez', 'x@societe.example', '0199000002', '45.1'] as $interdit) {
        expect($recherche->getContent() . $fiche->getContent())->not->toContain($interdit);
    }
});

test('V4-03 — fiche : libellés, ville et date de création, null si la date est absente ou factice', function (?string $metadata, ?string $date) {
    $id = v403Fiche(['city_name' => 'Grenoble', 'enseigne' => 'Enseigne Fictive'] + ($metadata === null ? [] : ['metadata' => $metadata]));
    $f = v403Appeler(V403_FICHE, ['siret' => v403Valeur($id, 'siret')])->assertOk();

    expect([$f->json('secteur_libelle'), $f->json('enseigne'), $f->json('commune'), $f->json('adresse_commune'), $f->json('date_creation')])
        ->toBe(['Numérique et télécoms', 'Enseigne Fictive', 'Grenoble', 'Grenoble', $date]);
})->with([
    [null, null], ['{"date_creation":"2015-03-02"}', '2015-03-02'], ['{"date_creation":"1900-01-01"}', null], ['{"date_creation":"2015-02-31"}', null],
]);

test('V4-03 — cloisonnement : les fiches d’un autre espace n’existent pas', function () {
    $autre = v403Fiche(['workspace_id' => v403Espace()]);

    expect(v403Sirens(v403Chercher(['naf' => ['62.01Z']])))->toBe([]);
    v403Appeler(V403_FICHE, ['siret' => v403Valeur($autre, 'siret')])->assertStatus(404);
    expect(DB::table('espace_apporteur_journal')->pluck('workspace_id')->unique()->all())->toBe([$this->ws]);
});

test('V4-03 — journal : une ligne par appel, filtres en empreinte à clé seulement', function () {
    $siret = v403Valeur(v403Fiche(), 'siret');
    $r = v403Chercher(['naf' => ['6201Z', '01.11Z'], 'departements' => ['38']], ['page' => 1]);
    v403Chercher(['departements' => ['38'], 'naf' => ['01.11Z', '62.01Z', '62.01Z']], ['page' => 2]);
    v403Chercher(['departements' => ['38']]);
    v403Appeler(V403_FICHE, ['siret' => $siret]);
    [$un, $deux, $trois, $fiche] = DB::table('espace_apporteur_journal')->orderBy('cree_le')->get()->all();

    expect([$un->geste, (int) $un->statut, (int) $un->nb_resultats, (int) $un->page])->toBe(['recherche', 200, 1, 1])
        ->and($un->requete_id)->toBe($r->headers->get('X-Request-Id'))
        ->and($deux->empreinte_filtres)->toBe($un->empreinte_filtres)
        ->and($trois->empreinte_filtres)->not->toBe($un->empreinte_filtres)
        ->and([$fiche->geste, (int) $fiche->nb_resultats, $fiche->page, $fiche->empreinte_filtres])->toBe(['fiche', 1, null, null]);
    foreach (['62.01Z', '6201Z', substr($siret, 0, 9)] as $clair) {
        expect(json_encode([$un, $deux, $trois, $fiche]))->not->toContain($clair);
    }
    config(['app.key' => 'base64:' . base64_encode(str_repeat('z', 32))]);
    v403Chercher(['departements' => ['38']]);
    expect(DB::table('espace_apporteur_journal')->where('empreinte_filtres', $trois->empreinte_filtres)->count())->toBe(1);
});

test('V4-03 — débit global : rafale de 20, puis 5 par seconde, 429 avec Retry-After', function () {
    Carbon::setTestNow(Carbon::now());
    $corps = ['filtres' => ['naf' => ['62.01Z']]];
    foreach (range(1, 20) as $i) {
        v403Appeler(V403_RECHERCHE, $corps)->assertOk();
    }
    v403Appeler(V403_FICHE, ['siret' => v403Siret('9999999990001')])->assertStatus(429)->assertExactJson(['erreur' => 'debit_depasse'])->assertHeader('Retry-After', '1');
    expect(DB::table('espace_apporteur_journal')->where('statut', 429)->count())->toBe(1);

    Carbon::setTestNow(Carbon::now()->addSecond());
    foreach (range(1, 5) as $i) {
        v403Appeler(V403_RECHERCHE, $corps)->assertOk();
    }
    v403Appeler(V403_RECHERCHE, $corps)->assertStatus(429);
});

test('V4-03 — chaque requête SQL est coupée à 3 secondes', function () {
    v403Fiche();
    $delais = [];
    DB::listen(function ($q) use (&$delais) {
        if (str_contains($q->sql, 'from "companies"')) {
            $delais[] = DB::getPdo()->query('SHOW statement_timeout')->fetchColumn();
        }
    });
    v403Chercher(['naf' => ['62.01Z']])->assertOk();

    expect($delais)->not->toBeEmpty()->and(array_unique($delais))->toBe(['3s']);
});

test('V4-03 — les conditions sont, mot pour mot, celles des index de V4-01', function (string $constante) {
    $migration = require database_path('migrations/2026_12_22_000810_annuaire_index_et_journal.php');
    expect((new ReflectionClassConstant(Annuaire::class, $constante))->getValue())->toBe((new ReflectionClassConstant($migration, $constante))->getValue());
})->with(['FORMES', 'PRESENTABLE', 'SITE_FIABLE', 'COMMUNE']);

test('V4-03 — le SIRET n’entre ni dans l’URL ni dans un journal applicatif', function () {
    $siret = v403Valeur(v403Fiche(), 'siret');
    $messages = [];
    Event::listen(MessageLogged::class, function ($e) use (&$messages) {
        $messages[] = $e->message . json_encode($e->context);
    });

    test()->get(V403_FICHE . '/' . $siret)->assertStatus(404);
    test()->get(V403_FICHE . '?siret=' . $siret)->assertStatus(404);
    v403Appeler(V403_FICHE, ['siret' => $siret])->assertOk();
    v403Appeler(V403_FICHE, ['siret' => $siret], secret: 'faux')->assertStatus(404);
    // Panne SQL pendant la lecture : 503, et le message (qui porterait les valeurs liées) n'est pas journalisé.
    DB::statement('ALTER TABLE companies RENAME COLUMN effectif_range TO effectif_parti');
    v403Appeler(V403_FICHE, ['siret' => $siret])->assertStatus(503);

    expect($messages)->not->toBeEmpty()->and(implode(' ', $messages))->not->toContain(substr($siret, 0, 9));
});

/** Une fiche et une personne connue à ce nom. @param array<string, mixed> $valeurs */
function v403AvecContact(string $denomination, string $nom, array $valeurs = [], array $contact = []): int
{
    $id = v403Fiche(['denomination' => $denomination] + $valeurs);
    DB::table('contacts')->insert($contact + ['workspace_id' => test()->ws, 'company_id' => $id, 'last_name' => $nom]);

    return $id;
}

test('V4-03 — le nom d’une société qui contient celui d’une personne connue de la fiche est masqué, en recherche et en fiche', function (string $denomination, string $nom, bool $masque) {
    $id = v403AvecContact($denomination, $nom, ['legal_form' => '6540']);
    $r = v403Chercher(['naf' => ['62.01Z']])->assertOk();
    $f = v403Appeler(V403_FICHE, ['siret' => v403Valeur($id, 'siret')])->assertOk();
    $attendu = $masque ? NomsDePersonnes::LIBELLE : $denomination;

    expect([$r->json('entreprises.0.denomination'), $f->json('denomination')])->toBe([$attendu, $attendu])
        ->and([$r->json('entreprises.0.siren'), $f->json('siret')])->toBe([v403Valeur($id), v403Valeur($id, 'siret')]);
})->with([
    'nom entier' => ['SCI FICTIVON', 'Fictivon', true],
    'accents et casse' => ['Société Éfictivé', 'EFICTIVE', true],
    'nom composé, une partie' => ['FICTIVON CONSEIL', 'Exemplard-Fictivon', true],
    'prénom et nom dans le même champ' => ['EURL FICTIVON', 'Camille Fictivon', true],
    'nom collé' => ['SCIFICTIVON', 'Fictivon', true],
    'apostrophe' => ['ONFICTIF ET FILS', 'O’Nfictif', true],
    'particule' => ['SARL DE LA FICTIVE', 'de La Fictive', true],
    'nom de deux lettres' => ['GARAGE XU', 'Xu', true],
    'deux lettres dans un mot' => ['GARAGE XUPER', 'Xu', false],
    'particule seule en commun' => ['LES AMIS DES ARTS', 'des Fictivons', false],
    'aucun rapport' => ['TOLERIE EXEMPLE', 'Fictivon', false],
    'prénom et nom, collé' => ['SCIFICTIVON', 'Camille Fictivon', true],
    'prénom et nom de deux lettres' => ['GARAGE XU', 'Camille Xu', true],
    'nom composé, une partie collée' => ['EXEMPLARDBAT', 'Exemplard-Fictivon', true],
    'partie de trois lettres, mot entier' => ['GARAGE ROZ', 'Camille Roz', true],
    'partie de trois lettres collée' => ['ROZBAT', 'Camille Roz', false],
    'partie de quatre lettres collée' => ['ROZEBAT', 'Camille Roze', true],
    'particule de deux lettres' => ['LE GARAGE DE LA GARE', 'Camille de La Fictive', false],
    'initiale' => ['GARAGE X', 'Camille X.', false],
]);

test('V4-03 — le nom est cherché partout où la fiche connaît une personne', function (Closure $connaitre) {
    $id = v403Fiche(['denomination' => 'SCI FICTIVON', 'legal_form' => '6540']);
    $connaitre->call($this, $id);
    expect(v403Chercher(['naf' => ['62.01Z']])->json('entreprises.0.denomination'))->toBe(NomsDePersonnes::LIBELLE);
})->with([
    'contact à la corbeille' => [fn (int $id) => DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $id, 'last_name' => 'Fictivon', 'deleted_at' => now()])],
    'personne rattachée' => [fn (int $id) => DB::table('personnes')->insert(['workspace_id' => $this->ws, 'company_id' => $id, 'person_key' => 'p', 'last_name' => 'Fictivon', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'])],
    'personne rattachée, nom entier dans first_name' => [fn (int $id) => DB::table('personnes')->insert(['workspace_id' => $this->ws, 'company_id' => $id, 'person_key' => 'p', 'first_name' => 'Camille Fictivon', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'])],
    'contact relié par une affaire seulement' => [fn (int $id) => DB::table('deals')->insert(['workspace_id' => $this->ws, 'company_id' => $id,
        'primary_contact_id' => DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => v403Fiche(['naf' => '01.11Z']), 'last_name' => 'Fictivon'])])],
    'dirigeant, nom entier dans first_name' => [fn (int $id) => DB::table('companies')->where('id', $id)->update(['signals' => '{"legal":{"dirigeants":[{"first_name":"Camille Fictivon","last_name":""}]}}'])],
    'dirigeant connu' => [fn (int $id) => DB::table('companies')->where('id', $id)->update(['signals' => '{"legal":{"dirigeants":[{"role":"gérant","first_name":"Camille","last_name":"FICTIVON"}]}}'])],
]);

test('V4-03 — le prénom seul ne masque pas ; un nom resté dans le champ prénom, si', function (string $denomination, array $contact, bool $masque) {
    $id = v403AvecContact($denomination, '', [], $contact);
    expect(v403Appeler(V403_FICHE, ['siret' => v403Valeur($id, 'siret')])->json('denomination'))->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
})->with([
    'prénom seul' => ['CAMILLE COIFFURE', ['first_name' => 'Camille', 'last_name' => 'Fictivon'], false],
    'prénom répété en tête du nom' => ['CAMILLE COIFFURE', ['first_name' => 'Camille', 'last_name' => 'Camille Fictivon'], false],
    'prénom répété, nom présent' => ['SCIFICTIVON', ['first_name' => 'Camille', 'last_name' => 'Camille Fictivon'], true],
    'prénom égal au nom' => ['SCI FICTIVON', ['first_name' => 'Fictivon', 'last_name' => 'Fictivon'], true],
    'partie d’un nom composé égale au prénom' => ['EXEMPLARDBAT', ['first_name' => 'Exemplard', 'last_name' => 'Exemplard-Fictivon'], true],
    'nom entier dans le champ prénom' => ['SCI FICTIVON', ['first_name' => 'Camille Fictivon', 'last_name' => ''], true],
    'nom fait d’espaces' => ['SCI FICTIVON', ['first_name' => 'Camille Fictivon', 'last_name' => ' - '], true],
]);

test('V4-03 — nom d’une personne d’une autre fiche ou d’un autre espace : rien n’est masqué', function () {
    v403Fiche(['denomination' => 'SCI FICTIVON']);
    v403AvecContact('AUTRE', 'Fictivon', ['naf' => '01.11Z']);
    // Contacts d'un autre espace, rattachés par erreur à cette fiche ou à l'une de ses affaires.
    $ailleurs = v403Espace();
    $ici = (int) DB::table('companies')->where('denomination', 'SCI FICTIVON')->value('id');
    $contact = DB::table('contacts')->insertGetId(['workspace_id' => $ailleurs, 'company_id' => $ici, 'last_name' => 'Fictivon']);
    DB::table('deals')->insert(['workspace_id' => $ailleurs, 'company_id' => $ici, 'primary_contact_id' => $contact]);
    DB::table('deals')->insert(['workspace_id' => $this->ws, 'company_id' => $ici, 'primary_contact_id' => $contact]);
    DB::table('deals')->insert(['workspace_id' => $ailleurs, 'company_id' => $ici, 'primary_contact_id' => DB::table('contacts')->where('workspace_id', $this->ws)->value('id')]);
    DB::table('personnes')->insert(['workspace_id' => $ailleurs, 'company_id' => $ici, 'person_key' => 'p', 'last_name' => 'Fictivon', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']);
    expect(v403Chercher(['naf' => ['62.01Z']])->json('entreprises.0.denomination'))->toBe('SCI FICTIVON');
});

test('V4-03 — enseigne et site qui portent le nom d’une personne connue : null', function () {
    v403AvecContact('TOLERIE EXEMPLE', 'Fictivon', ['enseigne' => 'Chez Fictivon', 'website' => 'https://www.fictivon-tolerie.example']);
    $e = v403Chercher(['naf' => ['62.01Z']])->json('entreprises.0');
    expect([$e['denomination'], $e['enseigne'], $e['site_web']])->toBe(['TOLERIE EXEMPLE', null, null]);
});

test('V4-03 — site : le nom y est cherché collé, et sous ses écritures codées', function (string $nom, string $site) {
    v403AvecContact('TOLERIE EXEMPLE', $nom, ['website' => $site]);
    expect(v403Chercher(['naf' => ['62.01Z']])->json('entreprises.0.site_web'))->toBeNull();
})->with([
    'collé' => ['Camille Fictivon', 'https://www.garagefictivon.example'],
    'codé dans le chemin' => ['Fictivon', 'https://www.libre.example/%46ictivon'],
    'codé deux fois' => ['Fictivon', 'https://www.libre.example/%2546ictivon'],
    'domaine accentué' => ['Éfictivé', 'https://www.xn--garagefictiv-gebg.example'],
]);

test('V4-03 — une boîte de service reconnue n’est pas une personne ; une boîte au nom inconnu reste un doute, donc masque', function (string $role, bool $masque) {
    v403AvecContact('CONTACT EXEMPLE', 'Contact', ['website' => 'https://www.libre.example/contact'], ['role' => $role, 'metadata' => '{"kind":"service"}']);
    $e = v403Chercher(['naf' => ['62.01Z']])->json('entreprises.0');
    expect([$e['denomination'], $e['site_web']])->toBe($masque ? [NomsDePersonnes::LIBELLE, null] : ['CONTACT EXEMPLE', 'https://www.libre.example/contact']);
})->with([['Contact général', false], ['Service', true]]);

test('V4-03 — un nom masqué ne se devine ni par le texte, ni par le total, ni par le rang', function () {
    $z = v403AvecContact('AAFICTIVON', 'Aafictivon', ['siren' => '900000002', 'siret' => null]);
    $y = v403AvecContact('ZZFICTIVON', 'Zzfictivon', ['siren' => '900000001', 'siret' => null]);
    $m = v403Fiche(['denomination' => 'MILIEU']);
    $n = v403Fiche(['denomination' => 'NORD', 'department_code' => '29']);

    $texte = v403Chercher(['texte' => 'fictivon']);
    expect([$texte->json('total_borne'), $texte->json('avertissement'), $texte->json('entreprises')])->toBe([0, null, []]);
    // Après les noms visibles, par SIREN : l'ordre ne dit rien du nom caché.
    expect(v403Sirens(v403Chercher(['naf' => ['62.01Z']])))->toBe([v403Valeur($m), v403Valeur($n), v403Valeur($y), v403Valeur($z)])
        ->and(v403Sirens(v403Chercher(['naf' => ['62.01Z']], ['departement_reference' => '38'])))->toBe([v403Valeur($m), v403Valeur($y), v403Valeur($z), v403Valeur($n)]);
});

test('V4-03 — liste coupée : aucune fiche au nom masqué, sa présence en dirait le rang', function () {
    v403AvecContact('AAFICTIVON', 'Aafictivon');
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, naf, legal_form)
        SELECT ?, (600000000 + g)::text, 'FICTIVE ' || lpad(g::text, 4, '0'), '62.01Z', '5710' FROM generate_series(1, 500) g", [$this->ws]);
    // Seule de son rang : elle serait en tête si elle n'était pas retirée.
    $r = v403Chercher(['naf' => ['62.01Z']], ['departement_reference' => '38']);
    $fin = v403Chercher(['naf' => ['62.01Z']], ['departement_reference' => '38', 'page' => 25]);

    expect([$r->json('total_borne'), $r->json('avertissement'), $r->json('entreprises.0.denomination'), $fin->json('entreprises.19.denomination')])
        ->toBe([500, 'trop_large', 'FICTIVE 0001', 'FICTIVE 0500']);
});

test('V4-03 — site : adresse web seulement, sans paramètre ni ancre', function (string $site, ?string $rendu) {
    v403Fiche(['website' => $site]);
    expect(v403Chercher(['naf' => ['62.01Z']])->json('entreprises.0.site_web'))->toBe($rendu);
})->with([
    ['https://www.libre.example/a?ref=1#b', 'https://www.libre.example/a'],
    ['www.libre.example', 'www.libre.example'],
    ['HTTP://libre.example:8080', 'HTTP://libre.example:8080'],
    ['javascript://libre.example/%0aalert(1)', null],
    ['ftp://libre.example', null],
]);

test('V4-03 — le journal d’audit général ne garde aucune empreinte du corps, appel accepté ou refusé', function () {
    $siret = v403Valeur(v403Fiche(), 'siret');
    $nonce = (string) Str::uuid();
    v403Appeler(V403_FICHE, ['siret' => $siret], $nonce)->assertOk();
    v403Appeler(V403_FICHE, ['siret' => $siret], $nonce)->assertStatus(409);
    v403Appeler(V403_FICHE, ['siret' => $siret], secret: 'faux')->assertStatus(404);
    v403Chercher(['texte' => 'fictive'])->assertOk();

    $empreintes = DB::table('audit_logs')->where('path', 'like', '%espace-apporteur%')->pluck('payload_hash');
    expect($empreintes)->toHaveCount(4)->and($empreintes->unique()->all())->toBe([hash('sha256', '[]')]);
});

test('V4-03 — fiche introuvable ou écartée : même délai plancher ; une fiche trouvée n’attend pas', function () {
    $opposee = v403Fiche(['phone' => 'voir accueil']);
    foreach ([v403Siret('9999999990001'), v403Valeur($opposee, 'siret')] as $siret) {
        Sleep::fake();
        v403Appeler(V403_FICHE, ['siret' => $siret])->assertStatus(404);
        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn ($duree): bool => $duree->totalMilliseconds > 0 && $duree->totalMilliseconds <= 250, 1);
    }
    Sleep::fake();
    v403Appeler(V403_FICHE, ['siret' => v403Valeur(v403Fiche(), 'siret')])->assertOk();
    Sleep::assertNeverSlept();
});

test('V4-03 — plafond par jour : au-delà, 429 jusqu’au lendemain', function () {
    config(['crm.espace_apporteur.plafond_jour' => 2]);
    Carbon::setTestNow(Carbon::parse('2026-12-22 23:00', 'UTC'));
    $corps = ['filtres' => ['naf' => ['62.01Z']]];
    v403Appeler(V403_RECHERCHE, $corps)->assertOk();
    v403Appeler(V403_RECHERCHE, $corps)->assertOk();
    v403Appeler(V403_RECHERCHE, $corps)->assertStatus(429)->assertExactJson(['erreur' => 'debit_depasse'])->assertHeader('Retry-After', '3600');

    Carbon::setTestNow(Carbon::parse('2026-12-23 00:00', 'UTC'));
    v403Appeler(V403_RECHERCHE, $corps)->assertOk();
});

test('V4-03 — plafond par jour mal réglé : tout est refusé', function (mixed $plafond) {
    config(['crm.espace_apporteur.plafond_jour' => $plafond]);
    v403Chercher(['naf' => ['62.01Z']])->assertStatus(429);
})->with([0, -1, 'beaucoup', null, '20000abc', '2e4', '20 000', 20000.5, true, '', '99999999999']);

test('V4-03 — aucune réponse n’est mise en cache, aucun en-tête de limite ne trahit un canal ouvert', function () {
    foreach ([v403Chercher(['naf' => ['62.01Z']]), v403Appeler(V403_FICHE, ['siret' => '1']), v403Appeler(V403_FICHE, ['siret' => v403Siret('9999999990001')])] as $r) {
        expect((string) $r->headers->get('Cache-Control'))->toContain('no-store');
        $r->assertHeaderMissing('X-RateLimit-Limit');
    }
    v403Appeler(V403_FICHE, ['siret' => '1'], secret: 'faux')->assertStatus(404)->assertHeaderMissing('X-RateLimit-Limit')->assertHeaderMissing('X-RateLimit-Remaining');
});

test('V4-03 — méthode, chemin et corps sont liés à la signature : une signature de recherche ne sert pas à la fiche', function () {
    $corps = (string) json_encode(['siret' => v403Valeur(v403Fiche(), 'siret')]);
    [$ts, $nonce] = [(string) time(), (string) Str::uuid()];
    $signature = hash_hmac('sha256', $ts . '.POST ' . V403_RECHERCHE . '.' . $nonce . '.' . $corps, hash('sha256', 'v403'));
    test()->call('POST', V403_FICHE, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ESPACE_KID' => 'k1', 'HTTP_X_ESPACE_TIMESTAMP' => $ts,
        'HTTP_X_ESPACE_NONCE' => $nonce, 'HTTP_X_ESPACE_SIGNATURE' => $signature], $corps)->assertStatus(404)->assertContent('');
});

test('V4-03 — plafond par jour : il survit à la perte de la mémoire de débit', function () {
    config(['crm.espace_apporteur.plafond_jour' => 2]);
    $corps = ['filtres' => ['naf' => ['62.01Z']]];
    v403Appeler(V403_RECHERCHE, $corps)->assertOk();
    v403Appeler(V403_RECHERCHE, ['filtres' => []])->assertStatus(400);
    Cache::store('array')->flush();
    v403Appeler(V403_RECHERCHE, $corps)->assertStatus(429);
    // Un appel refusé pour le débit n'a rien lu : il ne compte pas.
    config(['crm.espace_apporteur.plafond_jour' => 3]);
    Cache::store('array')->flush();
    v403Appeler(V403_RECHERCHE, $corps)->assertOk();
});

test('V4-03 — un appel trop long est coupé en entier : 503, journalisé, sans suite pour l’appel d’après', function (string $route, array $corps) {
    v403Fiche(['siren' => '900000003', 'siret' => v403Siret('9000000030001')]);
    config(['crm.espace_apporteur.duree_max_ms' => 0]);
    v403Appeler($route, $corps)->assertStatus(503)->assertExactJson(['erreur' => 'indisponible']);
    expect((int) DB::table('espace_apporteur_journal')->sole()->statut)->toBe(503)->and(WorkspaceContext::current())->toBeNull();

    config(['crm.espace_apporteur.duree_max_ms' => 10000]);
    v403Appeler($route, $corps)->assertOk();
})->with([
    [V403_RECHERCHE, ['filtres' => ['naf' => ['62.01Z']]]],
    [V403_FICHE, ['siret' => v403Siret('9000000030001')]],
]);

test('V4-03 — journal d’audit : une adresse inexacte du canal n’y laisse ni critère ni empreinte', function (string $fin) {
    $siret = v403Siret('9999999990001');
    v403Appeler('/api/internal/espace-apporteur/v1' . str_replace('SIRET', $siret, $fin), ['siret' => $siret])->assertStatus(404)->assertContent('');

    $ligne = DB::table('audit_logs')->sole();
    expect($ligne->payload_hash)->toBe(hash('sha256', '[]'))->and($ligne->path)->toBe(EspaceApporteurEteint::PREFIXE . '/{reste}');
})->with(['racine' => [''], 'SIRET dans le chemin' => ['/entreprises/fiche/SIRET'], 'chemin codé' => ['/entreprises%2FSIRET']]);

test('V4-03 — supervision : ni corps, ni chemin, ni message d’erreur du canal n’y partent', function (string $chemin) {
    $e = EvenementSentry::createEvent();
    $e->setRequest(['url' => 'https://api.exemple.test/' . $chemin . '?siret=zz-valeur', 'method' => 'POST', 'query_string' => 'siret=zz-valeur', 'data' => ['siret' => 'zz-valeur'], 'cookies' => ['a' => 'zz-valeur']]);
    $e->setExtra(['siret' => 'zz-valeur']);
    $e->setExceptions([new ExceptionDataBag(new RuntimeException('SQL: siret = zz-valeur'))]);
    $sorti = SentryFiltre::avantEnvoi($e);

    expect(json_encode([$sorti->getRequest(), $sorti->getExtra(), array_map(fn ($b) => $b->getValue(), $sorti->getExceptions())]))->not->toContain('zz-valeur')
        ->and($sorti->getRequest())->toBe(['url' => 'https://api.exemple.test/' . EspaceApporteurEteint::PREFIXE, 'method' => 'POST'])
        ->and($sorti->getExceptions()[0]->getType())->toBe(RuntimeException::class);
})->with(['api/internal/espace-apporteur/v1/entreprises/fiche', 'api/internal/espace-apporteur/v1/zz-valeur', 'api/internal/espace%2Dapporteur/v1/entreprises/fiche', 'api/internal/espace-apporteur/v1']);
