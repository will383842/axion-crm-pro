<?php

use App\Crm\Emails\VerificationEmail;
use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\FicheJoignable;
use Tests\TestCase;

/*
 * `crm:entreprises:origine-adresse` : noter « site de l'entreprise » là où la preuve a été gardée à la lecture. À blanc par défaut,
 * sans réseau, des nombres seulement, aucune personne touchée. Données fictives (`*.example.test`).
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 07:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Orig', 'slug' => 'orig-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    config(['crm.ingest.business_workspace' => 'orig-' . substr($this->ws, 0, 8)]);
});

afterEach(fn () => Carbon::setTestNow());

/** @return array<string, mixed> le marqueur d'un site prouvé par SIREN, puis modifié par `$plus` */
function origMarqueur(string $domaine, array $plus = []): array
{
    return ['metadata' => json_encode(['site_entreprise' => $plus + ['statut' => 'verifie', 'url' => "https://{$domaine}", 'preuve' => 'siren-mentions', 'le' => '2026-11-01']])];
}

/** Une fiche qui remplit TOUTES les conditions, puis les écarts demandés (`$contact` null : aucun contact). */
function origFiche(string $ws, string $domaine, array $fiche = [], ?array $contact = [], ?string $email = null): int
{
    $email ??= "contact@{$domaine}";
    $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, $fiche + origMarqueur($domaine) + FicheJoignable::attributs($email, 'email_valide') + [
        'workspace_id' => $ws, 'denomination' => 'Société Secrète', 'discovery_source' => 'insee', 'field_origins' => '{}',
        'website' => "https://{$domaine}", 'website_method' => 'guess', 'updated_at' => '2026-09-01 00:00:00']));
    if ($contact !== null) {
        DB::table('contacts')->insert($contact + ['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Accueil', 'email' => $email,
            'email_status' => 'valid', 'discovery_source' => 'mentions-legales', 'created_at' => '2026-09-10 22:30:00+00']);
    }

    return $e;
}

/** @return array<string, int> les lignes « | libellé | nombre | » de la commande */
function origLancer(array $options = [], int $code = 0): array
{
    expect(Artisan::call('crm:entreprises:origine-adresse', $options))->toBe($code);
    preg_match_all('/^\| ([^|]+) \| ([0-9]+) \|$/mu', Artisan::output(), $m);

    return array_map(intval(...), array_combine($m[1], $m[2]) ?: []);
}

function origOrigine(int $fiche): ?string
{
    return DB::table('companies')->where('id', $fiche)->selectRaw("field_origins ->> 'email_generic' AS o")->value('o');
}

/** @return array<mixed> tout ce que la base garde des fiches et des personnes */
function origEtat(): array
{
    return [DB::table('companies')->orderBy('id')->get()->all(), DB::table('contacts')->orderBy('id')->get()->all()];
}

const ORIG_REEL = ['--ecrire' => true, '--confirmation' => 'OUI'];

test('origine 1 : à blanc par défaut, elle compte ce qu’elle poserait et n’écrit rien', function () {
    origFiche($this->ws, 'a.example.test');
    origFiche($this->ws, 'b.example.test', ['field_origins' => json_encode(['email_generic' => 'collected'])]);
    $avant = origEtat();
    $ecritures = [];
    DB::listen(function (QueryExecuted $q) use (&$ecritures) {
        if (preg_match('/^\s*(insert|update|delete|truncate|create|alter|drop|copy|grant)\b|\b(nextval|setval)\s*\(/i', $q->sql) === 1) {
            $ecritures[] = $q->sql;
        }
    });

    foreach ([[], ['--confirmation' => 'OUI']] as $options) { // la confirmation seule n'écrit pas
        $lignes = origLancer($options);
        expect($lignes['origine à poser'])->toBe(2)->and($lignes['origines posées'])->toBe(0);
    }
    expect($ecritures)->toBe([])->and(origEtat())->toEqual($avant);
});

test('origine 2 : le passage réel exige la confirmation écrite', function (array $options) {
    origFiche($this->ws, 'a.example.test');
    $avant = origEtat();

    origLancer($options, 1);

    expect(origEtat())->toEqual($avant);
})->with([[['--ecrire' => true]], [['--ecrire' => true, '--confirmation' => 'oui']]]);

test('origine 3 : une condition qui manque, et rien n’est posé', function (Closure $poser) {
    $fiche = $poser($this->ws);
    $avant = origEtat();

    expect(origLancer()['origine à poser'])->toBe(0)
        ->and(origLancer(ORIG_REEL)['origines posées'])->toBe(0)
        ->and(origEtat())->toEqual($avant);
})->with([
    'mot non admis' => [fn (string $ws) => origFiche($ws, 'a.example.test', email: 'devis@a.example.test')],
    'origine saisie à la main' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['field_origins' => json_encode(['email_generic' => 'manual'])])],
    'origine OpenStreetMap' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['field_origins' => json_encode(['email_generic' => 'osm'])])],
    'adresse marquée OpenStreetMap' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['metadata' => json_encode(['email_source' => 'osm',
        'site_entreprise' => ['statut' => 'verifie', 'url' => 'https://a.example.test', 'preuve' => 'siren-accueil']])])],
    'site non vérifié' => [fn (string $ws) => origFiche($ws, 'a.example.test', origMarqueur('a.example.test', ['statut' => 'non-conforme']))],
    'preuve qui n’est pas le SIREN' => [fn (string $ws) => origFiche($ws, 'a.example.test', origMarqueur('a.example.test', ['preuve' => 'annuaire-service-public']))],
    'ancien site remplacé' => [fn (string $ws) => origFiche($ws, 'a.example.test', origMarqueur('a.example.test', ['statut' => 'trouve-verifie', 'origine' => 'candidat',
        'ancien' => ['url' => 'https://ancien.example.test']]))],
    'preuve d’un autre site' => [fn (string $ws) => origFiche($ws, 'a.example.test', origMarqueur('autre.example.test'))],
    'adresse hors du domaine du site' => [fn (string $ws) => origFiche($ws, 'a.example.test', email: 'contact@ailleurs.example.test')],
    'messagerie grand public' => [fn (string $ws) => origFiche($ws, 'gmail.com')],
    'aucun contact' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: null)],
    'contact à la corbeille' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['deleted_at' => now()])],
    'contact à une autre adresse' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['email' => 'info@a.example.test'])],
    'contact d’une autre source' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['discovery_source' => 'site'])],
    'contact retouché à la main' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['field_origins' => json_encode(['role' => 'declared'])])],
    'fiche supprimée' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['deleted_at' => now()])],
    'fiche protégée' => [function (string $ws) {
        $fiche = origFiche($ws, 'a.example.test');
        $tag = (int) DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => FichesProtegees::TAG_FEDERATIONS, 'name' => 'Fédération']);
        DB::table('company_tag')->insert(['company_id' => $fiche, 'tag_id' => $tag, 'workspace_id' => $ws]);

        return $fiche;
    }],
    'adresse opposée' => [function (string $ws) {
        $fiche = origFiche($ws, 'a.example.test');
        $h = ListeSuppression::empreinte('contact@a.example.test');
        $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => $h, 'portee' => 'business']);
        DB::table('envoi_oppositions')->insert(['workspace_id' => $ws, 'lien_id' => $lien, 'empreinte_adresse' => $h, 'canal' => 'one_click']);

        return $fiche;
    }],
]);

test('origine 4 : le passage réel note l’origine et la preuve sans l’adresse, ne touche aucune personne, et se rejoue sans effet', function () {
    $fiche = origFiche($this->ws, 'a.example.test', ['signals' => json_encode(['autre' => 1] + json_decode(FicheJoignable::attributs('contact@a.example.test', 'email_valide')['signals'], true))]);
    $sans = origFiche($this->ws, 'b.example.test', contact: null);
    $personnes = origEtat()[1];
    $juger = fn (): ?string => WorkspaceContext::run($this->ws, fn () => AdresseGeneraleFiche::juger($this->ws, [$fiche])[$fiche]['adresse']);
    expect($juger())->toBeNull();
    // Une date ancienne : dans la transaction de l'essai, `now()` ne bouge pas et ne prouverait rien.
    DB::statement('ALTER TABLE companies DISABLE TRIGGER companies_updated_at');
    DB::table('companies')->where('id', $fiche)->update(['updated_at' => '2026-09-01 00:00:00+00']);
    DB::statement('ALTER TABLE companies ENABLE TRIGGER companies_updated_at');
    $date = DB::table('companies')->where('id', $fiche)->value('updated_at');

    $lignes = origLancer(ORIG_REEL);

    $f = DB::table('companies')->where('id', $fiche)->first();
    $signals = json_decode($f->signals, true);
    expect($lignes['origines posées'])->toBe(1)
        ->and(origOrigine($fiche))->toBe('site-verifie')->and(origOrigine($sans))->toBeNull()
        ->and($signals['autre'])->toBe(1)
        ->and($signals['email_site_verifie'])->toEqual(['url' => 'non notée', 'site' => 'https://a.example.test', 'le' => '2026-09-11', 'type' => 'generique',
            'preuve_site' => 'siren-mentions', 'preuve_le' => '2026-11-01', 'mode' => 'releve-anterieur', 'v' => 1,
            'empreinte' => VerificationEmail::empreinte('contact@a.example.test')])
        ->and(json_encode($signals['email_site_verifie']))->not->toContain('contact@')
        ->and($f->email_generic)->toBe('contact@a.example.test')
        ->and($f->updated_at)->toBe($date)
        ->and(origEtat()[1])->toEqual($personnes)
        ->and($juger())->toBe('contact@a.example.test');

    $apres = origEtat();
    $rejoue = origLancer(ORIG_REEL);
    expect($rejoue['origine à poser'])->toBe(0)->and($rejoue['origines posées'])->toBe(0)->and(origEtat())->toEqual($apres);
});

test('origine 5 : par paquets d’une fiche, mêmes nombres ; rien que des libellés fixes et des nombres', function () {
    origFiche($this->ws, 'a.example.test');
    origFiche($this->ws, 'b.example.test', contact: null);
    origFiche($this->ws, 'c.example.test', origMarqueur('c.example.test', ['statut' => 'non-conforme']));
    origFiche($this->ws, 'd.example.test', ['field_origins' => json_encode(['email_generic' => 'annuaire-service-public'])]); // origine déjà connue

    $lignes = origLancer(['--paquet' => '1']);
    Artisan::call('crm:entreprises:origine-adresse', ['--paquet' => '1']);
    $sortie = Artisan::output();

    expect($lignes)->toBe(['adresses générales sans origine connue' => 3, 'avec preuve gardée' => 2, 'avec preuve gardée et site prouvé' => 1,
        'origine à poser' => 1, 'origines posées' => 0])
        ->and($sortie)->not->toContain('@')->not->toContain('Secrète')->not->toContain('example');
    foreach (array_filter(explode("\n", trim($sortie))) as $ligne) {
        expect($ligne)->toMatch('/^\| [^|@\/]+ \| [0-9]+ \|$/u');
    }
});

test('origine 6 : le rapport d’enrichissement ne compte pas ces origines comme des adresses gagnées', function () {
    origFiche($this->ws, 'a.example.test');
    origFiche($this->ws, 'b.example.test', ['field_origins' => json_encode(['email_generic' => 'site-verifie']),
        'signals' => json_encode(['email_site_verifie' => ['url' => 'https://b.example.test/contact', 'v' => 1]])]);
    origLancer(ORIG_REEL);

    expect(Artisan::call('crm:enrichissement:rapport'))->toBe(0)
        ->and(Artisan::output())->toMatch('/adresses génériques relevées sur un site prouvé\s*\|\s*1\s/u');
});
