<?php

declare(strict_types=1);

use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Sites\CandidatsSite;
use App\Crm\Sites\TraceLectureAdresse;
use App\Models\Company;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Support\ListeSuppression;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\ClaudeFixtures as C;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * UNE SEULE RÈGLE pour « cette adresse vient du site prouvé de l'entreprise » : le collecteur des mentions légales, le relevé sur les sites
 * (adresse déjà en place, ou champ vide qu'il remplit), l'extraction par Claude (champ vide) et la commande de rattrapage répondent la
 * MÊME chose sur les mêmes fiches, et laissent la même trace. Aucun réseau, données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const OMR_HOTE = 'zz-regle.example';

beforeEach(function () {
    $this->ws = F::espace('zz-regle');
    config(['crm.ingest.business_workspace' => F::slug($this->ws), 'crm.scrape_funnel.validate_mx' => false,
        'crm.enrichissement' => ['payant_actif' => true, 'claude_arbitrage_actif' => true], 'crm.claude' => ['plafond_jour_usd' => null, 'plafond_execution_usd' => null, 'plafonds_postes_usd' => []],
        'services.anthropic.plafond_total_usd' => null, 'services.anthropic.cles' => ['compte_a' => 'sk-test-AAAA'], 'services.anthropic.cles_enrichissement' => ['compte_a']]);
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
    Sleep::fake();
});

afterEach(fn () => Carbon::setTestNow());

/** @return array<string, mixed> le marqueur d'un site prouvé, puis modifié */
function omrMarqueur(string $hote, array $plus = []): array
{
    return ['site_entreprise' => $plus + ['statut' => 'verifie', 'url' => "https://{$hote}/", 'preuve' => 'siren-mentions', 'le' => '2026-10-05']];
}

/** Une fiche qui remplit tout : site prouvé, adresse en place jugée invalide (le relevé la visite), contact lu dans les mentions légales. */
function omrFiche(string $ws, array $plus = [], string $hote = OMR_HOTE, ?string $email = null): int
{
    $email ??= "contact@{$hote}";
    $id = F::fiche($ws, 'ZZ REGLE', $plus + ['legal_form' => '5710', 'website' => "https://{$hote}/", 'website_method' => 'guess', 'metadata' => json_encode(omrMarqueur($hote)),
        'email_generic' => $email, 'field_origins' => json_encode(['email_generic' => 'collected']),
        'signals' => json_encode(['email_generic_verification' => ['statut' => 'invalide']])]);
    DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $id, 'last_name' => 'Accueil', 'email' => $email, 'discovery_source' => 'mentions-legales', 'created_at' => '2026-10-02 09:00:00+00']);

    return $id;
}

/** L'accueil et les mentions légales affichent l'adresse de la fiche ; `$vers` : elles renvoient vers un autre domaine. */
function omrReseau(string $email, ?string $vers = null): void
{
    $page = '<!doctype html><html><head><meta charset="utf-8"></head><body>' . str_repeat('Texte de présentation fictif. ', 40) . "<p>{$email}</p></body></html>";
    Http::fake(function (Request $q) use ($page, $vers, $email) {
        if ($q->url() === C::API) {
            [$statut, $corps] = C::rend(['email' => $email, 'telephone' => '']);

            return Http::response($corps, $statut);
        }
        $hote = (string) parse_url($q->url(), PHP_URL_HOST);
        $mentions = str_ends_with($q->url(), '/mentions-legales'); // le collecteur ajoute le chemin après la requête d'un site qui en a une
        if (! $mentions && in_array(parse_url($q->url(), PHP_URL_PATH), [null, '', '/'], true)) {
            return Http::response('<html><body><a href="/mentions-legales">Mentions légales</a>' . ($vers === null ? "<p>{$email}</p>" : '') . '</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        if (! $mentions) {
            return Http::response('', 404);
        }

        return $vers !== null && $hote !== $vers ? Http::response('', 301, ['Location' => "https://{$vers}/mentions-legales"])
            : Http::response($page, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    });
}

function omrOrigine(int $id): ?string
{
    return json_decode((string) DB::table('companies')->where('id', $id)->value('field_origins'), true)['email_generic'] ?? null;
}

/** @return array<string, string>|null */
function omrTrace(int $id): ?array
{
    return json_decode((string) DB::table('companies')->where('id', $id)->value('signals'), true)['adresse_lue'] ?? null;
}

/** @return array<string, Closure(int): void> les voies qui peuvent noter l'origine */
function omrVoies(): array
{
    $vider = static fn (int $id): int => DB::table('companies')->where('id', $id)->update(['email_generic' => null]); // la marque d'origine reste
    $collecteur = static fn (int $id): bool => (new MentionsLegalesScraperService)->scrape(Company::withoutGlobalScopes()->findOrFail($id));
    $commande = static fn (string $nom, array $options = []) => expect(Artisan::call($nom, $options))->toBe(0);

    return [
        'collecteur' => $collecteur,
        'collecteur, champ vide' => static function (int $id) use ($vider, $collecteur): void {
            $vider($id);
            $collecteur($id);
        },
        'relevé' => static fn (int $id) => $commande('crm:entreprises:email-site-verifie'),
        'relevé, champ vide' => static function (int $id) use ($vider, $commande): void {
            $vider($id);
            $commande('crm:entreprises:email-site-verifie');
        },
        'extraction Claude, champ vide' => static function (int $id) use ($vider, $commande): void {
            $vider($id);
            $commande('crm:entreprises:arbitrer-site-claude', ['--etape' => 'extraction']);
        },
        'rattrapage' => static fn (int $id) => $commande('crm:entreprises:origine-adresse', ['--ecrire' => true, '--confirmation' => 'OUI']),
    ];
}

/** L'origine que chaque voie laisse, chacune sur la même fiche de départ. @return array<string, ?string> */
function omrReponses(int $id): array
{
    $reponses = [];
    foreach (omrVoies() as $nom => $voie) {
        DB::beginTransaction();
        $voie($id);
        $reponses[$nom] = omrOrigine($id);
        DB::rollBack();
    }

    return $reponses;
}

it('la même fiche reçoit la même origine par toutes les voies', function (Closure $preparer) {
    [$id, $email] = $preparer($this->ws) + [1 => 'contact@' . OMR_HOTE];
    omrReseau($email);

    expect(array_unique(omrReponses($id)))->toBe(['collecteur' => 'site-verifie']);
})->with([
    'site prouvé' => [fn (string $ws): array => [omrFiche($ws)]],
    'site prouvé sur son accueil' => [fn (string $ws): array => [omrFiche($ws, ['metadata' => json_encode(omrMarqueur(OMR_HOTE, ['preuve' => 'siren-accueil']))])]],
    'www. et http' => [fn (string $ws): array => [omrFiche($ws, ['website' => 'http://www.' . OMR_HOTE])]],
    'adresse d’un sous-domaine de messagerie' => [fn (string $ws): array => [omrFiche($ws, email: 'contact@mail.' . OMR_HOTE), 'contact@mail.' . OMR_HOTE]],
]);

it('la même fiche piégée ne reçoit l’origine « site » par AUCUNE voie', function (Closure $preparer) {
    [$id, $email, $vers] = $preparer($this->ws) + [1 => 'contact@' . OMR_HOTE, 2 => null];
    omrReseau($email, $vers);

    expect(array_filter(omrReponses($id), static fn (?string $o): bool => $o === 'site-verifie'))->toBe([]);
})->with(function () {
    $cas = static fn (array $plus): array => [static fn (string $ws): array => [omrFiche($ws, $plus)]];
    $marque = static fn (array $plus): array => $cas(['metadata' => json_encode(omrMarqueur(OMR_HOTE, $plus))]);
    $hote = static fn (string $h): array => [static fn (string $ws): array => [omrFiche($ws, [], $h), "contact@{$h}"]];
    $email = static fn (string $e, string $h = OMR_HOTE): array => [static fn (string $ws): array => [omrFiche($ws, [], $h, $e), $e]];

    return [
        ...array_combine(CandidatsSite::ANNUAIRES, array_map($hote, CandidatsSite::ANNUAIRES)),
        'sous-domaine d’un annuaire' => $hote('www2.pappers.fr'),
        'plateforme' => $hote('zz.wixsite.com'),
        'messagerie grand public' => $hote('gmail.com'),
        'sans SIREN' => $cas(['siren' => null]),
        'site jamais prouvé' => $cas(['metadata' => '{}']),
        'site de source déclarée, jamais prouvé' => $cas(['metadata' => '{}', 'website_method' => null]),
        'site à revérifier' => $marque(['statut' => 'a-verifier']),
        'preuve qui n’est pas le SIREN' => $marque(['preuve' => 'annuaire-service-public']),
        'ancien site remplacé' => $marque(['ancien' => ['url' => 'https://zz-ancien.example/']]),
        'preuve d’un autre site' => $marque(['url' => 'https://zz-autre.example/']),
        'site changé depuis la preuve' => $cas(['website' => 'https://zz-autre.example/']),
        'adresse OpenStreetMap' => $cas(['metadata' => json_encode(omrMarqueur(OMR_HOTE) + ['email_source' => 'osm'])]),
        'mot qui peut désigner une personne' => $email('jean.durand@' . OMR_HOTE),
        'boîte de service non admise' => $email('devis@' . OMR_HOTE),
        'adresse d’une agence' => $email('contact@zz-agence.example'),
        'adresse du domaine parent' => $email('contact@zz-groupe.example', 'filiale.zz-groupe.example'),
        'page qui renvoie vers un autre domaine' => [static fn (string $ws): array => [omrFiche($ws, ['signals' => json_encode([
            'email_generic_verification' => ['statut' => 'invalide'],
            'adresse_lue' => ['page' => 'https://zz-repreneur.example/mentions-legales', 'le' => '2026-10-02', 'empreinte' => ListeSuppression::empreinte('contact@' . OMR_HOTE)],
        ])]), 'contact@' . OMR_HOTE, 'zz-repreneur.example']],
        'à ne pas démarcher' => [static function (string $ws): array {
            DB::insert(
                'INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, fin_le, empreinte) VALUES (?, ?, ?, ?)',
                [$ws, '900000704', '2027-12-31', NePasDemarcher::empreinte('900000704', null, '2027-12-31')],
            );

            return [omrFiche($ws, ['siren' => '900000704'])];
        }],
        'organisation opposée' => [static function (string $ws): array {
            F::opposerOrganisation($ws, '130005481');

            return [omrFiche($ws, ['siren' => '130005481'])];
        }],
        'domaine opposé' => [static function (string $ws): array {
            F::opposerDomaine($ws, OMR_HOTE);

            return [omrFiche($ws)];
        }],
        'fiche protégée' => [static function (string $ws): array {
            $id = omrFiche($ws);
            $tag = (int) DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => FichesProtegees::TAGS[0], 'name' => 'zz', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('company_tag')->insert(['workspace_id' => $ws, 'company_id' => $id, 'tag_id' => $tag]);

            return [$id];
        }],
        'saisie à la main' => $cas(['field_origins' => json_encode(['email_generic' => 'manual'])]),
    ];
});

it('toutes les voies laissent la même trace, sans adresse en clair', function () {
    $id = omrFiche($this->ws, ['website' => 'https://' . OMR_HOTE . '/?de=contact@' . OMR_HOTE]);
    omrReseau('contact@' . OMR_HOTE);
    $cles = ['empreinte', 'le', 'page', 'preuve_site', 'preuve_site_le', 'site', 'source'];

    foreach (omrVoies() as $nom => $voie) {
        DB::beginTransaction();
        $voie($id);
        $trace = omrTrace($id) ?? [];
        $signals = (string) DB::table('companies')->where('id', $id)->value('signals');
        DB::rollBack();
        ksort($trace);

        expect(array_keys(array_diff_key($trace, ['mode' => 1, 'avant' => 1])))->toBe($cles, $nom)
            ->and($trace['empreinte'])->toBe(ListeSuppression::empreinte('contact@' . OMR_HOTE), $nom)
            ->and($trace['site'])->toBe('https://' . OMR_HOTE . '/', $nom)
            ->and($trace['preuve_site'])->toBe('siren-mentions', $nom)
            ->and($trace['preuve_site_le'])->toBe('2026-10-05', $nom);
        if (! str_starts_with($nom, 'collecteur')) { // ses `contact_channels`, antérieurs, gardent les adresses lues
            expect(rawurldecode(rawurldecode($signals)))->not->toContain('contact@', $nom);
        }
    }
});

/** @return array<string, mixed> */
function omrLue(array $plus = []): array
{
    return ['signals' => json_encode(['adresse_lue' => $plus + ['site' => 'https://' . OMR_HOTE . '/', 'page' => 'https://' . OMR_HOTE . '/contact', 'le' => '2026-09-20',
        'source' => 'ingestion', 'empreinte' => ListeSuppression::empreinte('contact@' . OMR_HOTE)]])];
}

it('un site prouvé APRÈS la lecture : le rattrapage note l’origine avec la page gardée', function () {
    $id = omrFiche($this->ws, omrLue());
    DB::table('contacts')->delete();

    omrVoies()['rattrapage']($id);

    expect(omrOrigine($id))->toBe('site-verifie')
        ->and(omrTrace($id))->toMatchArray(['page' => 'https://' . OMR_HOTE . '/contact', 'le' => '2026-09-20', 'source' => 'ingestion', 'preuve_site' => 'siren-mentions', 'mode' => 'releve-anterieur']);
});

it('une trace qui ne prouve rien ne fait pas noter l’origine', function (array $trace) {
    $id = omrFiche($this->ws, omrLue($trace));
    DB::table('contacts')->delete();

    omrVoies()['rattrapage']($id);

    expect(omrOrigine($id))->toBe('collected')->and(TraceLectureAdresse::poserOrigine($this->ws, $id))->toBeFalse();
})->with([
    'datée du futur' => [['le' => '2026-10-07']],
    'sans date' => [['le' => null]],
    'date illisible' => [['le' => '2026-13-45']],
    'autre adresse' => [['empreinte' => 'x']],
    'page d’un autre domaine' => [['page' => 'https://zz-repreneur.example/contact']],
]);

it('le rattrapage ne remplace pas une lecture plus récente par une plus ancienne', function (string $contact, string $attendue, string $page) {
    $id = omrFiche($this->ws, omrLue());
    DB::table('contacts')->update(['created_at' => $contact]);

    omrVoies()['rattrapage']($id);

    expect(omrOrigine($id))->toBe('site-verifie')->and(omrTrace($id)['le'])->toBe($attendue)->and(omrTrace($id)['page'])->toBe($page);
})->with([
    'contact plus ancien' => ['2026-09-01 09:00:00+00', '2026-09-20', 'https://' . OMR_HOTE . '/contact'],
    'contact plus récent' => ['2026-10-01 09:00:00+00', '2026-10-01', 'non notée'],
]);

it('après le rattrapage, une lecture hors du site ne prend pas la place de sa trace ; une lecture sur le site, si', function (string $page, bool $remplacee) {
    $id = omrFiche($this->ws);
    omrVoies()['rattrapage']($id);

    TraceLectureAdresse::noter($this->ws, $id, ['contact@' . OMR_HOTE => $page], 'mentions-legales', now());

    expect(omrOrigine($id))->toBe('site-verifie')->and(omrTrace($id)['page'])->toBe($remplacee ? $page : 'non notée');
})->with([['https://zz-annuaire.example/fiche', false], ['https://' . OMR_HOTE . '/contact', true]]);

it('la fiche change entre la lecture et l’écriture : aucune voie ne pose l’origine', function (array $change) {
    $id = omrFiche($this->ws);
    omrReseau('contact@' . OMR_HOTE);
    $retirer = false;
    DB::listen(function (QueryExecuted $q) use (&$retirer, $id, $change) {
        if ($retirer && str_contains($q->sql, 'ne_pas_demarcher_exclues(')) { // la dernière lecture de la règle
            $retirer = false;
            DB::table('companies')->where('id', $id)->update($change);
        }
    });

    foreach (omrVoies() as $nom => $voie) {
        DB::beginTransaction();
        $retirer = true;
        $voie($id);
        expect($retirer)->toBeFalse($nom);
        $reponses[$nom] = omrOrigine($id);
        DB::rollBack();
    }
    expect(array_filter($reponses, static fn (?string $o): bool => $o === 'site-verifie'))->toBe([]);
})->with([
    'preuve du site retirée' => [['metadata' => json_encode(omrMarqueur(OMR_HOTE, ['statut' => 'a-verifier']))]],
    'site changé' => [['website' => 'https://zz-autre.example/']],
    'adresse changée' => [['email_generic' => 'info@zz-autre.example']],
]);

it('`--defaire` retire l’origine posée par le rattrapage même si un collecteur a relu l’adresse depuis, et garde sa lecture', function (array $depuis) {
    $id = omrFiche($this->ws);
    omrVoies()['rattrapage']($id);
    DB::table('companies')->where('id', $id)->update($depuis);
    foreach (['/contact', '/mentions-legales'] as $page) {
        TraceLectureAdresse::noter($this->ws, $id, ['contact@' . OMR_HOTE => 'https://' . OMR_HOTE . $page], 'mentions-legales', now());
    }
    expect(omrOrigine($id))->toBe('site-verifie');

    expect(Artisan::call('crm:entreprises:origine-adresse', ['--defaire' => true, '--ecrire' => true, '--confirmation' => 'OUI']))->toBe(0);

    expect(omrOrigine($id))->toBe('collected')
        ->and(omrTrace($id))->toMatchArray(['page' => 'https://' . OMR_HOTE . '/mentions-legales', 'le' => '2026-10-06', 'source' => 'mentions-legales'])
        ->and(omrTrace($id))->not->toHaveKeys(['mode'])->not->toHaveKeys(['avant']);
})->with([
    'site toujours prouvé' => [['metadata' => json_encode(omrMarqueur(OMR_HOTE))]],
    'site plus prouvé : la règle refuserait cette origine' => [['metadata' => '{}']],
]);

it('`--defaire` laisse l’origine que le collecteur a posée lui-même, après une adresse retirée puis relue', function () {
    $id = omrFiche($this->ws);
    omrReseau('contact@' . OMR_HOTE);
    omrVoies()['rattrapage']($id);
    omrVoies()['collecteur, champ vide']($id);
    expect(omrOrigine($id))->toBe('site-verifie');

    expect(Artisan::call('crm:entreprises:origine-adresse', ['--defaire' => true, '--ecrire' => true, '--confirmation' => 'OUI']))->toBe(0);

    expect(omrOrigine($id))->toBe('site-verifie')->and(omrTrace($id))->not->toHaveKeys(['mode'])->not->toHaveKeys(['avant']);
});

it('l’extraction par Claude remplit bien la fiche, avec ou sans l’origine « site »', function (?string $methode, string $attendue) {
    $id = omrFiche($this->ws, ['metadata' => json_encode(omrMarqueur(OMR_HOTE, $methode === null ? [] : ['preuve' => $methode]))]);
    omrReseau('contact@' . OMR_HOTE);
    $voie = omrVoies()['extraction Claude, champ vide'];

    $voie($id);

    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBe('contact@' . OMR_HOTE)->and(omrOrigine($id))->toBe($attendue);
})->with(['site prouvé par le SIREN' => [null, 'site-verifie'], 'preuve qui n’est pas le SIREN' => ['annuaire-service-public', 'collected']]);
