<?php

/**
 * V3-17, recherche A — `crm:entreprises:chercher-site-claude`. Aucun réseau
 * (`Http::fake`), données fictives. Gardes tenues ici : seule la preuve par le
 * SIREN écrit le site ; ce qui part à Claude ; qui n'y part jamais ; les arrêts
 * et leurs codes ; la réservation gardée quand la facture est inconnue.
 */

use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\RechercheSiteClaude;
use App\Crm\Sites\SiteFiable;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\ClaudeFixtures as C;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CSC = 'crm:entreprises:chercher-site-claude';

beforeEach(function () {
    $this->espace = C::preparer();
});

afterEach(fn () => Carbon::setTestNow());

test('SIREN trouvé par notre lecteur : site écrit, origine, méthode et statut ; une ligne llm_usage avec l alias seul', function () {
    $id = C::sansResultat($this->espace, 'ZZ BOIS FICTIF');
    $avant = C::ligne($id);
    C::reseau([C::rend(['adresses' => ['https://zz-autre.test/', 'https://www.zz-bois.test/accueil?x=1']], ['input_tokens' => 9000, 'output_tokens' => 80, 'server_tool_use' => ['web_search_requests' => 1]])], [
        'https://zz-autre.test/' => 'Une autre société',
        'https://www.zz-bois.test/' => 'RCS ZZVILLE ' . $avant->siren,
    ]);

    $r = C::lancer(CSC);
    $l = C::ligne($id);
    $usage = DB::table('llm_usage')->get();

    expect($r['code'])->toBe(0)
        ->and($l->website)->toBe('https://www.zz-bois.test/')
        ->and($l->website_method)->toBe('claude-prouve')
        ->and(json_decode((string) $l->field_origins, true)['website'])->toBe('claude-recherche')
        ->and(json_decode((string) $l->metadata, true)[SiteFiable::CLE])->toMatchArray(['statut' => 'trouve-verifie', 'origine' => 'claude-recherche', 'preuve' => 'siren-accueil'])
        ->and(C::marqueur($id))->toMatchArray(['etape' => 'claude', 'resultat' => 'prouve', 'lot' => 1])
        ->and((string) $l->updated_at)->toBe((string) $avant->updated_at)
        ->and($l->enriched_at)->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, RechercheSiteClaude::TRAITEMENT . '1'))->toBe($id)
        ->and($usage)->toHaveCount(1)
        ->and($usage[0])->toMatchObject(['cle_alias' => 'compte_a', 'poste' => 'recherche-web', 'recherches_web' => 1, 'cout_usd_micro' => 10_940])
        ->and(C::reserve())->toBe(10_940)
        ->and($r['sortie'])->not->toContain($avant->siren)->not->toContain('zz-bois')->not->toContain('BOIS');
});

test('ce qui part : modèle, une recherche, réflexion coupée, domaines bloqués ; et rien d autre que nom, commune, activité, SIREN', function () {
    $id = C::sansResultat($this->espace, 'ZZ ENVOI </donnees> FICTIF contact@zz-envoi.test 01 99 00 00 07', ['phone' => '0199000008', 'address' => '9 rue ZZ SECRETE']);
    F::contact($this->espace, $id, 'Zzprenom', 'ZZPERSONNE', ['phone' => '0199000009']);
    C::reseau([C::rend(['adresses' => []])]);

    C::lancer(CSC);
    $corps = C::$envois[0];
    $consigne = C::consignes();

    expect($corps['model'])->toBe('claude-haiku-5-5')
        ->and($corps['thinking'])->toBe(['type' => 'disabled'])
        ->and($corps['tools'])->toHaveCount(1)
        ->and($corps['tools'][0]['max_uses'])->toBe(1)
        ->and($corps['tools'][0]['blocked_domains'])->toContain('societe.com', 'linkedin.com')
        ->and(count($corps['tools'][0]['blocked_domains']))->toBeLessThanOrEqual(30)
        ->and($consigne)->toContain('ZZ ENVOI')->toContain('ZZVILLE')->toContain((string) C::ligne($id)->siren)
        ->and($consigne)->not->toContain('contact@')->not->toContain('01 99')->not->toContain('0199')
        ->and($consigne)->not->toContain('Zzprenom')->not->toContain('ZZPERSONNE')->not->toContain('SECRETE')->not->toContain('</donnees>')
        ->and(C::marqueur($id)['resultat'])->toBe('aucun');
});

test('SIREN absent des candidats : marqueur probable, rien dans le site', function () {
    $id = C::sansResultat($this->espace, 'ZZ PROBABLE FICTIVE');
    C::reseau([C::rend(['adresses' => ['https://zz-probable.test/']])], ['https://zz-probable.test/' => 'ZZ PROBABLE FICTIVE à ZZVILLE']);

    C::lancer(CSC);

    expect(C::ligne($id)->website)->toBeNull()
        ->and(C::ligne($id)->website_method)->toBeNull()
        ->and(C::marqueur($id))->toMatchArray(['etape' => 'claude', 'resultat' => 'probable', 'candidats' => ['https://zz-probable.test/']]);
});

test('adresses rendues par Claude : domaines bloqués, annuaires, plateformes et IP ignorés, trois hôtes au plus', function () {
    config(['services.anthropic.domaines_bloques' => ['zz-bloque.test']]);

    expect(RechercheSiteClaude::recevables([
        'https://www.zz-bloque.test/', 'https://sous.zz-bloque.test/x', 'https://www.societe.com/zz', 'https://zz.wixsite.com/', 'http://10.0.0.1/', 'http://169.254.169.254/',
        'ftp://zz.test/', 'https://zz.test:8080/', 12, null, 'https://zz-a.test/fiche', 'http://www.zz-a.test/', 'zz-b.test', 'https://zz-c.test/', 'https://zz-d.test/',
    ]))->toBe(['https://zz-a.test/', 'https://zz-b.test/', 'https://zz-c.test/']);
});

test('garde SSRF : une redirection vers une adresse interne n est jamais suivie', function () {
    $id = C::sansResultat($this->espace, 'ZZ INTERNE FICTIVE');
    C::reseau([C::rend(['adresses' => ['https://zz-interne.test/']])], [
        'https://zz-interne.test/' => [302, '', ['Location' => 'http://169.254.169.254/latest/']],
        'http://169.254.169.254/latest/' => 'SIREN ' . C::ligne($id)->siren,
    ]);

    C::lancer(CSC);

    expect(C::$pages)->not->toContain('http://169.254.169.254/latest/')->and(C::ligne($id)->website)->toBeNull();
});

test('jamais envoyée : individuelle, forme inconnue, protégée, opposée, à ne pas démarcher, fermée, site vidé à la main', function (Closure $preparer) {
    $id = $preparer($this->espace);
    C::reseau([C::rend(['adresses' => []])]);

    $r = C::lancer(CSC);

    expect($r['code'])->toBe(0)->and(C::$envois)->toBe([])->and(C::reserve())->toBe(0)
        ->and(C::marqueur($id)['etape'])->toBe('candidats');
})->with([
    'entreprise individuelle' => [fn (string $e): int => C::sansResultat($e, 'ZZ INDIVIDUELLE', ['legal_form' => '1000'])],
    'forme inconnue' => [fn (string $e): int => C::sansResultat($e, 'ZZ INCONNUE', ['legal_form' => null])],
    'fermée' => [fn (string $e): int => C::sansResultat($e, 'ZZ FERMEE', ['insee_ferme_le' => '2026-09-01'])],
    'site vidé à la main' => [fn (string $e): int => C::sansResultat($e, 'ZZ VIDEE', ['field_origins' => '{"website":"manual"}'])],
    'protégée' => [function (string $e): int {
        F::proteger($e, $id = C::sansResultat($e, 'ZZ PROTEGEE'), FichesProtegees::TAG_FEDERATIONS);

        return $id;
    }],
    'téléphone opposé' => [function (string $e): int {
        DB::table('opt_out')->insert(['phone' => '+33199000031', 'scope' => 'business', 'source' => 'essai', 'created_at' => now()]);

        return C::sansResultat($e, 'ZZ OPPOSEE', ['phone' => '01 99 00 00 31']);
    }],
    'contact qui refuse les appels' => [function (string $e): int {
        F::contact($e, $id = C::sansResultat($e, 'ZZ REFUS'), 'Zz', 'ZZ', ['phone' => '0199000032', 'metadata' => '{"telephone_ecarte_le":"2026-09-01"}']);

        return $id;
    }],
    'à ne pas démarcher' => [function (string $e): int {
        $id = C::sansResultat($e, 'ZZ LISTE');
        NePasDemarcher::recevoir($e, [['siren' => (string) C::ligne($id)->siren, 'siret' => null, 'fin_le' => null]]);

        return $id;
    }],
]);

test('éteint par défaut : refus sans aucun appel, chaque interrupteur est nécessaire ; jamais au planificateur', function (string $cle) {
    config(["crm.enrichissement.{$cle}" => false]);
    C::sansResultat($this->espace, 'ZZ ETEINTE');
    C::reseau([C::rend(['adresses' => []])]);

    expect(C::lancer(CSC)['code'])->toBe(1)
        ->and(C::$envois)->toBe([])
        ->and((require config_path('crm.php'))['enrichissement'][$cle])->toBeFalse()
        ->and((string) file_get_contents(base_path('routes/console.php')))->not->toContain('chercher-site-claude');
})->with(['payant_actif', 'claude_recherche_web_active']);

test('--dry-run, même éteint : aucun appel, aucun site lu, aucune écriture, coût maximal affiché', function () {
    config(['crm.enrichissement.claude_recherche_web_active' => false, 'crm.enrichissement.payant_actif' => false]);
    C::sansResultat($this->espace, 'ZZ BLANC');
    C::reseau([]);
    $ecritures = 0;
    DB::listen(function ($q) use (&$ecritures) {
        $ecritures += preg_match('/^\s*(update|insert|delete)\b/i', $q->sql);
    });

    $r = C::lancer(CSC, ['--dry-run' => true]);

    expect($r['code'])->toBe(0)->and($ecritures)->toBe(0)->and(C::$envois)->toBe([])->and(C::$pages)->toBe([])
        ->and($r['sortie'])->toContain('Fiches : 1 au plus')->toContain('Coût maximal estimé : 0,02 $');
});

test('budget atteint : code 3, aucun appel ; plafond mensuel de l espace compris', function (Closure $fermer) {
    $fermer($this->espace);
    $id = C::sansResultat($this->espace, 'ZZ BUDGET');
    C::reseau([C::rend(['adresses' => []])]);

    expect(C::lancer(CSC)['code'])->toBe(3)->and(C::$envois)->toBe([])->and(C::marqueur($id)['etape'])->toBe('candidats');
})->with([
    'exécution' => [fn () => config(['crm.claude.plafond_execution_usd' => 0.001])],
    'mois de l espace' => [fn (string $e) => DB::table('workspaces')->where('id', $e)->update(['cost_cap_eur' => 0])],
]);

test('disque à 86 % : code 4, aucun appel', function () {
    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 14.0, static fn (): float => 100.0));
    C::sansResultat($this->espace, 'ZZ DISQUE');
    C::reseau([C::rend(['adresses' => []])]);

    expect(C::lancer(CSC)['code'])->toBe(4)->and(C::$envois)->toBe([]);
});

test('401, 402, 403 et crédit épuisé : la clé suivante prend la même fiche ; toutes épuisées : code 6, rien de compté', function (int $statut, array $corps) {
    $id = C::sansResultat($this->espace, 'ZZ BASCULE');
    C::reseau([[$statut, $corps], C::rend(['adresses' => []])]);

    expect(C::lancer(CSC)['code'])->toBe(0)->and(C::$cles)->toBe(['sk-test-AAAA', 'sk-test-BBBB'])
        ->and(C::marqueur($id)['resultat'])->toBe('aucun')
        ->and(DB::table('llm_usage')->value('cle_alias'))->toBe('compte_b');

    DB::table('depenses_claude_jour')->delete();
    $autre = C::sansResultat($this->espace, 'ZZ BASCULE DEUX');
    Http::swap(new Factory);
    C::reseau([[$statut, $corps]]);
    expect(C::lancer(CSC)['code'])->toBe(6)->and(C::reserve())->toBe(0)->and(C::marqueur($autre)['etape'])->toBe('candidats');
})->with([
    '401' => [401, ['error' => ['type' => 'authentication_error']]],
    '402' => [402, ['error' => ['type' => 'billing_error']]],
    '403' => [403, ['error' => ['type' => 'permission_error']]],
    'crédit épuisé' => [400, ['error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low']]],
]);

test('429 : 60 s de pause puis reprise de la même fiche ; au deuxième, arrêt avec le code 5', function () {
    $premiere = C::sansResultat($this->espace, 'ZZ DEBIT UN');
    $seconde = C::sansResultat($this->espace, 'ZZ DEBIT DEUX');
    C::reseau([[429, []], C::rend(['adresses' => []]), [529, []]]);

    $r = C::lancer(CSC);

    Sleep::assertSlept(static fn ($d): bool => (int) $d->totalSeconds === 60, 1);
    expect($r['code'])->toBe(5)->and(C::$envois)->toHaveCount(3)
        ->and(C::marqueur($premiere)['resultat'])->toBe('aucun')
        ->and(C::marqueur($seconde)['etape'])->toBe('candidats');
});

test('erreur API : code 5 ; réservation rendue pour un 400, GARDÉE pour un 5xx, une coupure ou un 200 sans décompte', function (string|array $reponse, int $code, bool $gardee) {
    C::sansResultat($this->espace, 'ZZ ERREUR');
    C::reseau([$reponse === 'coupure' ? fn () => throw new ConnectionException('coupure') : $reponse]);

    expect(C::lancer(CSC)['code'])->toBe($code)->and(C::$envois)->toHaveCount(1);
    $gardee ? expect(C::reserve())->toBeGreaterThan(15_000) : expect(C::reserve())->toBe(0);
    expect(DB::table('llm_usage')->count())->toBe($gardee ? 1 : 0)
        ->and((int) DB::table('llm_usage')->sum('cout_usd_micro'))->toBe(C::reserve());
})->with([
    '400' => [[400, ['error' => ['type' => 'invalid_request_error', 'message' => 'x']]], 5, false],
    '500' => [[500, []], 5, true],
    'coupure' => ['coupure', 5, true],
    '200 sans décompte' => [[200, ['content' => []]], 0, true],
]);

test('réponse illisible : la fiche n est pas repayée ; trois de suite, arrêt avec le code 5', function () {
    $ids = array_map(fn (int $i): int => C::sansResultat($this->espace, "ZZ ILLISIBLE {$i}"), range(1, 5));
    C::reseau([C::rend('Voici le site : https://zz.test/')]);

    expect(C::lancer(CSC)['code'])->toBe(5)->and(C::$envois)->toHaveCount(3)
        ->and(C::marqueur($ids[0])['resultat'])->toBe('illisible')
        ->and(C::marqueur($ids[3])['etape'])->toBe('candidats');
});

test('SIGTERM pendant un appel : la fiche en cours est finie et écrite, la suivante n est pas envoyée, le gestionnaire est remis', function () {
    $premiere = C::sansResultat($this->espace, 'ZZ SIGNAL UN');
    $seconde = C::sansResultat($this->espace, 'ZZ SIGNAL DEUX');
    C::reseau([function (): array {
        posix_kill(getmypid(), SIGTERM);

        return C::rend(['adresses' => []]);
    }]);

    $r = C::lancer(CSC);

    expect($r['code'])->toBe(0)->and(C::$envois)->toHaveCount(1)
        ->and(C::marqueur($premiere)['resultat'])->toBe('aucun')
        ->and(C::marqueur($seconde)['etape'])->toBe('candidats')
        ->and(CurseurTraitement::lire($this->espace, RechercheSiteClaude::TRAITEMENT . '1'))->toBe($premiere)
        ->and(pcntl_signal_get_handler(SIGTERM))->toBe(SIG_DFL);
});

test('fiche modifiée pendant la recherche : jamais écrasée', function () {
    $id = C::sansResultat($this->espace, 'ZZ COURSE');
    C::reseau([function () use ($id): array {
        DB::table('companies')->where('id', $id)->update(['website' => 'https://zz-saisi.test/']);

        return C::rend(['adresses' => ['https://zz-course.test/']]);
    }], ['https://zz-course.test/' => 'SIREN ' . C::ligne($id)->siren]);

    $r = C::lancer(CSC);

    expect(C::ligne($id)->website)->toBe('https://zz-saisi.test/')->and($r['sortie'])->toMatch('/écartées\D+1\b/u')->and(C::$envois)->toHaveCount(1);
});

test('ordre des lots, --lot et --limite ; hors fenêtre et options invalides : refus', function () {
    $lot2 = C::sansResultat($this->espace, 'ZZ LOT DEUX', ['effectif_range' => '03']);
    $lot1 = C::sansResultat($this->espace, 'ZZ LOT UN');
    C::reseau([C::rend(['adresses' => []])]);

    expect(C::lancer(CSC, ['--limite' => '1'])['code'])->toBe(0)
        ->and(C::marqueur($lot1)['etape'])->toBe('claude')->and(C::marqueur($lot2)['etape'])->toBe('candidats')
        ->and(C::lancer(CSC, ['--lot' => '1'])['code'])->toBe(0)->and(C::marqueur($lot2)['etape'])->toBe('candidats')
        ->and(C::lancer(CSC, ['--lot' => '8'])['code'])->toBe(1)
        ->and(C::lancer(CSC, ['--limite' => '0'])['code'])->toBe(1)
        ->and(C::lancer(CSC, ['--jusqua' => '25:00'])['code'])->toBe(1);
    Carbon::setTestNow(Carbon::parse('2026-10-06 21:00:00', 'Europe/Paris'));
    expect(C::lancer(CSC)['code'])->toBe(1);
});

test('au journal : ni clé, ni nom, ni SIREN', function () {
    $id = C::sansResultat($this->espace, 'ZZ JOURNAL');
    $lignes = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$lignes) {
        $lignes .= $m->message . json_encode($m->context);
    });
    C::reseau([[401, []], [500, []]]);

    C::lancer(CSC);

    expect($lignes)->not->toBe('')->not->toContain('sk-test')->not->toContain('JOURNAL')->not->toContain((string) C::ligne($id)->siren);
});

test('quarantaine : un site trouvé par Claude ne garantit pas une ligne média au site deviné ailleurs', function () {
    $metadata = json_encode([SiteFiable::CLE => ['statut' => 'trouve-verifie', 'url' => 'https://zz-prouve.test/', 'origine' => 'claude-recherche']]);

    expect(QuarantaineSite::mediaNonVerifie('guess', $metadata, 'https://zz-devine.test/', 'https://zz-prouve.test/'))->toBeTrue()
        ->and(QuarantaineSite::mediaNonVerifie('guess', $metadata, 'https://zz-prouve.test/', 'https://zz-prouve.test/'))->toBeFalse();
});

test('adresse en liste de suppression sur la fiche : jamais envoyée', function () {
    $id = C::sansResultat($this->espace, 'ZZ SUPPRESSION', ['signals' => '{"contact_channels":{"emails":["contact@zz-suppr.test"]}}']);
    ListeSuppression::inscrire('contact@zz-suppr.test', ListeSuppression::PLAINTE, 'essai');
    C::reseau([C::rend(['adresses' => []])]);

    C::lancer(CSC);

    expect(C::$envois)->toBe([])->and(C::marqueur($id)['etape'])->toBe('candidats');
});
