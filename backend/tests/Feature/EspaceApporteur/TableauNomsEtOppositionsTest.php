<?php

/*
 * V4-03 — deux TABLEAUX, pour ne plus découvrir les cas un par un. Données entièrement fictives.
 *  1. toutes les façons dont le CRM fabrique un nom de personne × dénomination, enseigne et site ;
 *  2. toutes les colonnes et tous les canaux qui portent une coordonnée × tous les registres d'opposition.
 * Une source de nom, un canal ou un registre ajouté au CRM s'ajoute ICI, en une ligne.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Contacts\AjoutContact;
use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\EspaceApporteur\NomsDePersonnes;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\Company;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const V403T_SIRET = '10000000900017';
const V403T_EMAIL = 'accueil@oppose.example';
const V403T_TELEPHONE = '01 99 00 00 01';
const V403T_SITE = 'https://www.oppose.example/a';
const V403T_LINKEDIN = 'https://fr.linkedin.com/in/Camille-Fictivon-1/';

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'V403T', 'slug' => 'v403t-' . substr($this->ws, 0, 8)]);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => hash('sha256', 'v403-telephone')]);
});

/** @param array<string, mixed> $valeurs */
function v403tFiche(array $valeurs = []): int
{
    return (int) DB::table('companies')->insertGetId($valeurs + ['workspace_id' => test()->ws, 'siren' => '100000009', 'siret' => V403T_SIRET,
        'denomination' => 'TOLERIE EXEMPLE', 'naf' => '62.01Z', 'legal_form' => '5710']);
}

/** @return array<string, ?string>|null */
function v403tLire(): ?array
{
    $ws = test()->ws;

    return WorkspaceContext::run($ws, fn (): ?array => app(Annuaire::class)->fiche($ws, V403T_SIRET));
}

/** @param array<string, mixed> $v */
function v403tContact(int $id, array $v): int
{
    return (int) DB::table('contacts')->insertGetId($v + ['workspace_id' => test()->ws, 'company_id' => $id, 'last_name' => 'Zzsansrapport']);
}

/** Le VRAI chemin des mentions légales : classement de l'adresse, puis écriture du contact. */
function v403tMentions(int $id, string $local, array $dirigeants = []): void
{
    $service = app(MentionsLegalesScraperService::class);
    $classe = (new ReflectionMethod($service, 'classifyEmail'))->invoke($service, $local . '@libre.example', $dirigeants);
    (new ReflectionMethod($service, 'persistContact'))->invoke($service, Company::query()->findOrFail($id), $local . '@libre.example', 'unknown', null, $classe);
}

/** @return array<string, Closure(int, string, string): mixed> façon de fabriquer un nom => geste(fiche, prénom, nom) */
function v403tFabriques(): array
{
    $champs = fn (Closure $v): Closure => fn (int $id, string $p, string $n) => v403tContact($id, $v($p, $n));
    $local = fn (string $motif): Closure => fn (int $id, string $p, string $n) => v403tMentions($id, strtolower(str_replace(['P', 'N'], [$p, $n], $motif)));

    return [
        'annuaire : contact' => $champs(fn ($p, $n) => ['first_name' => strtoupper("{$p} Jeanne"), 'last_name' => strtoupper($n), 'discovery_source' => 'annuaire-entreprises']),
        'annuaire : nom d’usage entre parenthèses' => $champs(fn ($p, $n) => ['first_name' => $p, 'last_name' => strtoupper("Zzautre ({$n})"), 'discovery_source' => 'annuaire-entreprises']),
        'annuaire : signals.legal' => fn (int $id, string $p, string $n) => DB::table('companies')->where('id', $id)->update(['signals' => json_encode(['legal' => ['dirigeants' => [['first_name' => $p, 'last_name' => $n]]]])]),
        'mentions : prénom.nom' => $local('P.N'),
        'mentions : nom.prénom' => $local('N.P'),
        'mentions : nom-prénom' => $local('N-P'),
        'mentions : initiale.nom' => $local('j.N'),
        'mentions : nom.initiale' => $local('N.j'),
        'mentions : prénom composé' => $local('P-jeanne.N'),
        'mentions : prénom.nom et chiffres' => $local('P.N38'),
        'mentions : mot-clé de service dans le prénom' => $local('jobert.N'),
        'mentions : mot-clé de service collé au prénom' => $local('mailys_N'),
        'mentions : service et nom' => $local('contact.N'),
        'mentions : un bloc prénom et nom' => $local('PN'),
        'mentions : un bloc nom et prénom' => $local('NP'),
        'mentions : un bloc initiale et nom' => $local('jN'),
        'mentions : un bloc nom et initiale' => $local('Nj'),
        'mentions : un bloc et chiffres' => $local('PN38'),
        'mentions : un bloc, nom entre deux mots' => $local('sciNpro'),
        'mentions : un bloc avec mot-clé' => $local('contactN'),
        'mentions : dirigeant reconnu à son seul prénom' => fn (int $id, string $p, string $n) => v403tMentions($id, strtolower("{$p}.{$n}"), [['first_name' => $p, 'last_name' => 'Zzautre']]),
        'mentions : nom.prénom, adresse retirée depuis' => function (int $id, string $p, string $n) {
            v403tMentions($id, strtolower("{$n}.{$p}"));
            DB::table('contacts')->where('company_id', $id)->update(['email' => null]);
        },
        'saisie à la main' => fn (int $id, string $p, string $n) => expect((new AjoutContact)->ajouter(test()->ws, ['first_name' => $p, 'last_name' => $n, 'email' => null, 'company_id' => $id, 'fonction' => null, 'provenance' => 'Salon fictif'], (string) Str::uuid())['etat'])->toBe('cree'),
        'saisie : tout dans le nom' => $champs(fn ($p, $n) => ['last_name' => "{$n} {$p}", 'discovery_source' => 'console']),
        'saisie : tout dans le prénom' => $champs(fn ($p, $n) => ['first_name' => "{$p} {$n}", 'last_name' => '-', 'discovery_source' => 'console']),
        'saisie : tout dans le prénom, initiale au nom' => $champs(fn ($p, $n) => ['first_name' => "{$p} {$n}", 'last_name' => $n[0] . '.', 'discovery_source' => 'console']),
        'import : champs inversés, nom en capitales' => $champs(fn ($p, $n) => ['first_name' => strtoupper($n), 'last_name' => $p, 'discovery_source' => 'console']),
        'collecte' => $champs(fn ($p, $n) => ['first_name' => null, 'last_name' => "Mme {$p} {$n}", 'discovery_source' => 'federations']),
        'collecte : à la corbeille' => $champs(fn ($p, $n) => ['first_name' => $p, 'last_name' => $n, 'deleted_at' => now()]),
        'personne rattachée' => fn (int $id, string $p, string $n) => DB::table('personnes')->insert(v403tPersonne($id) + ['first_name' => $p, 'last_name' => $n]),
        'professionnel de santé' => fn (int $id, string $p, string $n) => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'nom' => $n, 'prenom' => $p]),
        'professionnel de santé, par le SIREN' => fn (int $id, string $p, string $n) => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'siren' => '100000009', 'nom' => $n, 'prenom' => $p]),
        'journaliste' => fn (int $id, string $p, string $n) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'first_name' => $p, 'last_name' => $n]),
        'journaliste, par son média' => fn (int $id, string $p, string $n) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'media_id' => v403tMedia($id), 'first_name' => $p, 'last_name' => $n]),
    ];
}

/** @return array<string, mixed> */
function v403tPersonne(int $id): array
{
    return ['workspace_id' => test()->ws, 'company_id' => $id, 'person_key' => (string) Str::uuid(), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'];
}

/** @param array<string, mixed> $v */
function v403tMedia(int $id, array $v = []): int
{
    return (int) DB::table('media')->insertGetId($v + ['workspace_id' => test()->ws, 'company_id' => $id, 'name' => 'Media fictif', 'media_type' => 'presse_hebdo']);
}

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

/** @return array<string, array{string, Closure(int, string): mixed}> canal => [nature, geste(fiche, valeur)] */
function v403tCanaux(): array
{
    $colonne = fn (string $c): Closure => fn (int $id, string $v) => DB::table('companies')->where('id', $id)->update([$c => $v]);
    $json = fn (string $c, Closure $forme): Closure => fn (int $id, string $v) => DB::table('companies')->where('id', $id)->update([$c => json_encode($forme($v))]);
    $contact = fn (string $c): Closure => fn (int $id, string $v) => v403tContact($id, [$c => $v]);
    $affaire = fn (string $c): Closure => function (int $id, string $v) use ($c) {
        $autre = v403tFiche(['siren' => '200000008', 'siret' => null]);
        DB::table('deals')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'primary_contact_id' => v403tContact($autre, [$c => $v])]);
    };
    $table = fn (string $t, string $c, array $plus = []): Closure => fn (int $id, string $v) => DB::table($t)->insert(['workspace_id' => test()->ws, 'company_id' => $id, $c => $v] + $plus);
    $media = fn (string $c): Closure => fn (int $id, string $v) => v403tMedia($id, [$c => $v]);
    $canaux = [
        'email' => [
            'email_generic' => $colonne('email_generic'),
            'contact_channels.emails' => $json('signals', fn ($v) => ['contact_channels' => ['emails' => [$v]]]),
            'contact_channels.details' => $json('signals', fn ($v) => ['contact_channels' => ['details' => [$v => ['type' => 'generique']]]]),
            'signals, ailleurs' => $json('signals', fn ($v) => ['autre' => ['note' => "écrire à {$v}, le matin"]]),
            'metadata, ailleurs' => $json('metadata', fn ($v) => ['ancien' => [['email' => $v]]]),
            'contact' => $contact('email'),
            'contact d’une affaire' => $affaire('email'),
            'personne' => fn (int $id, string $v) => DB::table('personnes')->insert(v403tPersonne($id) + ['email' => $v]),
            'professionnel de santé' => $table('health_practitioners', 'email'),
            'journaliste' => $table('journalists', 'email'),
            'média' => $media('email'),
        ],
        'telephone' => [
            'phone' => $colonne('phone'),
            'contact_channels.phones' => $json('signals', fn ($v) => ['contact_channels' => ['phones' => [$v]]]),
            'signals, ailleurs' => $json('signals', fn ($v) => ['autre' => "standard : {$v}."]),
            'signals, deux numéros' => $json('signals', fn ($v) => ['autre' => "01 99 00 00 08 / {$v} / +32 2 000 00 00"]),
            'signals, avec indicatif' => $json('signals', fn ($v) => ['autre' => 'tél. +33 (0)' . substr($v, 1)]),
            'metadata, ailleurs' => $json('metadata', fn ($v) => ['telephone_source' => $v]),
            'contact' => $contact('phone'),
            'contact d’une affaire' => $affaire('phone'),
            'personne' => fn (int $id, string $v) => DB::table('personnes')->insert(v403tPersonne($id) + ['phone' => $v]),
            'professionnel de santé' => $table('health_practitioners', 'phone'),
            'journaliste' => $table('journalists', 'phone'),
            'média' => $media('phone'),
        ],
        'site' => [
            'website' => $colonne('website'),
            'contact_channels.sites' => $json('signals', fn ($v) => ['contact_channels' => ['sites' => [$v]]]),
            'legal.siteweb' => $json('signals', fn ($v) => ['legal' => ['siteweb' => $v]]),
            'contact_form_url' => $json('signals', fn ($v) => ['contact_form_url' => $v]),
            'metadata, site de l’entreprise' => $json('metadata', fn ($v) => ['site_entreprise' => ['url' => $v]]),
            'signals, dans une phrase' => $json('signals', fn ($v) => ['autre' => "(voir {$v})."]),
            'média' => $media('website'),
        ],
        'linkedin' => [
            'linkedin_url' => $colonne('linkedin_url'),
            'contact_channels.linkedin' => $json('signals', fn ($v) => ['contact_channels' => ['linkedin' => [$v]]]),
            'contact_channels.sites' => $json('signals', fn ($v) => ['contact_channels' => ['sites' => [$v]]]),
            'website' => $colonne('website'),
            'metadata, ailleurs' => $json('metadata', fn ($v) => ['profil' => $v]),
            'signals, dans une phrase' => $json('signals', fn ($v) => ['autre' => "(voir {$v})."]),
            'contact' => $contact('linkedin_url'),
            'contact d’une affaire' => $affaire('linkedin_url'),
            'journaliste' => fn (int $id, string $v) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'linkedin_slug' => 'camille-fictivon-1']),
        ],
    ];
    $plat = [];
    foreach ($canaux as $nature => $gestes) {
        foreach ($gestes as $nom => $geste) {
            $plat["{$nature} : {$nom}"] = [$nature, $geste];
        }
    }

    return $plat;
}

/** @return array<string, array{list<string>, Closure(): mixed}> registre => [natures jugées, inscription] */
function v403tRegistres(): array
{
    $h = ListeSuppression::empreinte(...);
    $registre = fn (string $portee, string $empreinte, ?string $valeur): Closure => fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => test()->ws, 'portee' => $portee,
        'empreinte' => $empreinte, 'valeur' => $valeur, 'valeur_chiffree' => $valeur === null ? 'fictif' : null, 'motif' => 'fictif', 'auteur' => 'test']);
    $optOut = fn (Closure $v): Closure => fn () => DB::table('opt_out')->insert($v() + ['scope' => 'business', 'source' => 'test']);
    $commerciaux = fn (string $nature, string $valeur): Closure => fn () => DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => test()->ws, 'nature' => $nature, 'empreinte' => hash('sha256', $valeur)]);

    return [
        'opt_out business' => [['email'], $optOut(fn () => ['email_hash' => $h(V403T_EMAIL)])],
        'opt_out lettre' => [['email'], $optOut(fn () => ['email_hash' => $h(V403T_EMAIL), 'scope' => 'lettre'])],
        'opt_out réseau' => [['email'], $optOut(fn () => ['email_hash' => $h(V403T_EMAIL), 'scope' => 'reseau'])],
        'liste de suppression' => [['email'], fn () => DB::table('email_suppressions')->insert(['email_hash' => $h(V403T_EMAIL), 'reason' => 'complaint', 'source' => 'test'])],
        'demande RGPD' => [['email'], fn () => DB::table('rgpd_requests')->insert(['workspace_id' => test()->ws, 'type' => 'opposition', 'subject_email' => V403T_EMAIL])],
        'personne mise à l’écart' => [['email'], fn () => DB::table('personnes')->insert(['workspace_id' => test()->ws, 'person_key' => 'q', 'email_hash' => $h(V403T_EMAIL), 'opposition_at' => now(), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'])],
        'désinscription d’un envoi' => [['email'], function () use ($h) {
            $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => test()->ws, 'empreinte_adresse' => $h(V403T_EMAIL)]);
            DB::table('envoi_oppositions')->insert(['workspace_id' => test()->ws, 'lien_id' => $lien, 'empreinte_adresse' => $h(V403T_EMAIL), 'canal' => 'page']);
        }],
        'registre, adresse' => [['email'], $registre('adresse', hash('sha256', V403T_EMAIL), null)],
        'registre, domaine' => [['email', 'site'], $registre('domaine', hash('sha256', 'oppose.example'), 'oppose.example')],
        'commerciaux, adresse' => [['email'], $commerciaux('email', V403T_EMAIL)],
        'opt_out téléphone en clair' => [['telephone'], $optOut(fn () => ['phone' => '+33199000001'])],
        'opt_out téléphone en empreinte' => [['telephone'], $optOut(fn () => ['phone_hash' => NormaliseurTelephone::empreinte('0199000001')])],
        'registre, téléphone' => [['telephone'], fn () => $registre('telephone', OppositionParCanal::empreinteTelephone('+33199000001'), null)()],
        'registre, téléphone, ancien format' => [['telephone'], $registre('telephone', hash('sha256', '+33199000001'), null)],
        'commerciaux, téléphone' => [['telephone'], $commerciaux('telephone', '+33199000001')],
        'commerciaux, url d’un site' => [['site'], $commerciaux('url', V403T_SITE)],
        'commerciaux, url d’un profil' => [['linkedin'], $commerciaux('url', V403T_LINKEDIN)],
        'registre LinkedIn' => [['linkedin'], fn () => DB::table('envoi_oppositions_linkedin')->insert(['id' => (string) Str::uuid(), 'workspace_id' => test()->ws, 'empreinte' => RegistreOppositionLinkedin::empreinte('camille-fictivon-1'), 'valeur_chiffree' => 'fictif', 'source' => 'manuel', 'motif' => 'fictif', 'auteur' => 'test'])],
    ];
}

/** @return list<array{string, string}> */
function v403tCroisements(): array
{
    $cas = [];
    foreach (v403tCanaux() as $canal => [$nature]) {
        foreach (v403tRegistres() as $registre => [$natures]) {
            // Le journaliste ne garde que le profil normalisé, jamais l'adresse exacte de la page.
            if (in_array($nature, $natures, true) && [$canal, $registre] !== ['linkedin : journaliste', 'commerciaux, url d’un profil']) {
                $cas["{$canal} × {$registre}"] = [$canal, $registre];
            }
        }
    }

    return $cas;
}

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
