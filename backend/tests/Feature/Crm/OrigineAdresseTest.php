<?php

use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Conformite\RegistreOppositionManuel;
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

const ORIG_ANNUAIRES = ['societe.com', 'pappers.fr', 'verif.com', 'manageo.fr', 'infogreffe.fr', 'pagesjaunes.fr', 'annuaire-entreprises.data.gouv.fr', 'www.pappers.fr',
    'societe.ninja', 'infonet.fr', 'score3.fr', 'rubypayeur.com', 'kompass.com', 'europages.fr', 'bodacc.fr'];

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
    // Un annuaire d'entreprises porte le SIREN de tout le monde : le trouver chez lui ne prouve rien.
    ...array_combine(ORIG_ANNUAIRES, array_map(static fn (string $hote): array => [static fn (string $ws) => origFiche($ws, $hote)], ORIG_ANNUAIRES)),
    'plateforme' => [fn (string $ws) => origFiche($ws, 'zz.wixsite.com')],
    'fiche sans SIREN' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['siren' => null, 'foreign_id' => 'zz-1'])],
    'SIREN incomplet' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['siren' => '12345678'])],
    'site à revérifier' => [fn (string $ws) => origFiche($ws, 'a.example.test', origMarqueur('a.example.test', ['statut' => 'a-verifier']))],
    'preuve du site parent' => [fn (string $ws) => origFiche($ws, 'filiale.groupe.example.test', origMarqueur('groupe.example.test'))],
    'preuve d’un sous-domaine' => [fn (string $ws) => origFiche($ws, 'groupe.example.test', origMarqueur('filiale.groupe.example.test'))],
    'adresse du domaine parent' => [fn (string $ws) => origFiche($ws, 'filiale.groupe.example.test', email: 'contact@groupe.example.test')],
    'adresse d’un domaine voisin' => [fn (string $ws) => origFiche($ws, 'a.example.test', email: 'contact@a-example.test')],
    'adresse d’un domaine qui contient celui du site' => [fn (string $ws) => origFiche($ws, 'a.example.test', email: 'contact@a.example.test.autre.test')],
    'adresse d’un domaine sosie (« а » cyrillique)' => [fn (string $ws) => origFiche($ws, 'a.example.test', email: 'contact@а.example.test')],
    'site illisible' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['website' => 'https://a.example.test:8443'])],
    'lecture datée du futur' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['created_at' => '2027-01-10 09:00:00+00'])],
    'adresse du contact remplie ensuite par une autre collecte' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['field_origins' => json_encode(['email' => 'collected'])])],
    'adresse du contact donnée par un apporteur' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['field_origins' => json_encode(['email' => 'apporteur'])])],
    'adresse du contact construite' => [fn (string $ws) => origFiche($ws, 'a.example.test', contact: ['email_pattern' => 'contact@a.example.test'])],
    'adresse remplacée depuis la lecture' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['email_generic' => 'info@a.example.test'])],
    'à ne pas démarcher' => [function (string $ws) {
        $fiche = origFiche($ws, 'a.example.test', ['siren' => '900000704']);
        DB::insert(
            'INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, fin_le, empreinte) VALUES (?, ?, ?, ?)',
            [$ws, '900000704', '2027-12-31', NePasDemarcher::empreinte('900000704', null, '2027-12-31')],
        );

        return $fiche;
    }],
    'entreprise opposée par son SIREN' => [function (string $ws) {
        $fiche = origFiche($ws, 'a.example.test', ['siren' => '130005481']);
        app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', '130005481', 'zz', 'zz');

        return $fiche;
    }],
    'page notée à la lecture sur un autre domaine' => [fn (string $ws) => origFiche($ws, 'a.example.test', ['signals' => json_encode(['adresse_lue' => [
        'page' => 'https://repreneur.example.test/contact', 'empreinte' => ListeSuppression::empreinte('contact@a.example.test')]])])],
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
        ->and($signals['adresse_lue'])->toEqual(['site' => 'https://a.example.test/', 'page' => 'non notée', 'le' => '2026-09-11', 'source' => 'mentions-legales',
            'empreinte' => ListeSuppression::empreinte('contact@a.example.test'), 'preuve_site' => 'siren-mentions', 'preuve_site_le' => '2026-11-01',
            'mode' => 'releve-anterieur', 'avant' => ['origine' => null, 'trace' => null]])
        ->and($signals)->not->toHaveKey('email_site_verifie')
        ->and(json_encode($signals['adresse_lue']))->not->toContain('contact@')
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

test('origine 7 : le même site écrit autrement et un sous-domaine de messagerie restent admis', function (string $site, string $email) {
    $fiche = origFiche($this->ws, 'a.example.test', ['website' => $site], email: $email);

    expect(origLancer(ORIG_REEL)['origines posées'])->toBe(1)->and(origOrigine($fiche))->toBe('site-verifie');
})->with([
    'www, http et majuscules' => ['http://WWW.A.example.test/', 'Contact@a.example.test'],
    'sous-domaine de messagerie' => ['https://a.example.test', 'contact@mail.a.example.test'],
]);

test('origine 8 : la trace date de la DERNIÈRE lecture et ne garde jamais d’adresse, même portée par le site', function () {
    $fiche = origFiche($this->ws, 'a.example.test', ['website' => 'https://a.example.test/?de=contact%2540a.example.test']);
    DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $fiche, 'last_name' => 'Contact', 'email' => 'contact@a.example.test', 'discovery_source' => 'mentions-legales',
        'created_at' => '2026-10-20 09:00:00+00']);

    origLancer(ORIG_REEL);

    $trace = json_decode(DB::table('companies')->where('id', $fiche)->value('signals'), true)['adresse_lue'];
    expect($trace['le'])->toBe('2026-10-20')->and($trace['site'])->toBe('https://a.example.test/')->and(rawurldecode(rawurldecode((string) json_encode($trace))))->not->toContain('@');
});

/** Joue `$geste` une fois, entre la lecture du paquet et son écriture. */
function origEntreDeux(Closure $geste): void
{
    $fait = false;
    DB::listen(function (QueryExecuted $q) use (&$fait, $geste) {
        if (! $fait && str_contains($q->sql, 'c.discovery_source = ?')) {
            $fait = true;
            $geste();
        }
    });
}

test('origine 9 : la preuve du site retirée pendant le passage, rien n’est posé', function () {
    $fiche = origFiche($this->ws, 'a.example.test');
    origEntreDeux(fn () => DB::table('companies')->where('id', $fiche)->update(origMarqueur('a.example.test', ['statut' => 'a-verifier'])));

    expect(origLancer(ORIG_REEL)['origines posées'])->toBe(0)->and(origOrigine($fiche))->toBeNull();
});

test('origine 10 : interrompu au deuxième paquet, le premier reste posé ; relancé, il finit', function () {
    $a = origFiche($this->ws, 'a.example.test');
    $b = origFiche($this->ws, 'b.example.test');
    $c = origFiche($this->ws, 'c.example.test');
    $lus = 0;
    DB::listen(function (QueryExecuted $q) use (&$lus) {
        if (str_contains($q->sql, 'c.discovery_source = ?') && ++$lus === 2) {
            throw new RuntimeException('coupure');
        }
    });

    origLancer(['--paquet' => '1'] + ORIG_REEL, 1);
    expect([origOrigine($a), origOrigine($b), origOrigine($c)])->toBe(['site-verifie', null, null])
        ->and(origLancer(['--paquet' => '1'] + ORIG_REEL)['origines posées'])->toBe(2)
        ->and([origOrigine($a), origOrigine($b), origOrigine($c)])->toBe(['site-verifie', 'site-verifie', 'site-verifie']);
});

test('origine 11 : `--defaire` est à blanc par défaut, exige la confirmation, et rend exactement l’état d’avant', function () {
    origFiche($this->ws, 'a.example.test');
    // « collected » d'avant, d'autres signaux, la marque d'un ancien relevé, et la trace d'une adresse retirée depuis.
    origFiche($this->ws, 'b.example.test', ['field_origins' => json_encode(['email_generic' => 'collected', 'phone' => 'manual']),
        'signals' => json_encode(['autre' => ['a' => 1], 'email_site_verifie' => ['url' => 'https://b.example.test/x', 'le' => '2026-08-01', 'v' => 1],
            'adresse_lue' => ['page' => 'https://b.example.test/x', 'le' => '2026-08-01', 'empreinte' => ListeSuppression::empreinte('info@b.example.test')]])]);
    // La trace d'une lecture faite avant que le site soit prouvé.
    origFiche($this->ws, 'd.example.test', ['signals' => json_encode(['adresse_lue' => ['page' => 'https://d.example.test/contact', 'le' => '2026-09-20', 'source' => 'mentions-legales',
        'empreinte' => ListeSuppression::empreinte('contact@d.example.test')]])]);
    origFiche($this->ws, 'c.example.test', ['field_origins' => json_encode(['email_generic' => 'site-verifie']),
        'signals' => json_encode(['email_site_verifie' => ['url' => 'https://c.example.test/contact', 'v' => 1]])]); // posée par le relevé, pas par ce passage
    $avant = origEtat();
    expect(origLancer(ORIG_REEL)['origines posées'])->toBe(3);
    $pose = origEtat();

    expect(origLancer(['--defaire' => true]))->toBe(['origines posées par ce passage' => 3, 'origine à retirer' => 3, 'origines retirées' => 0])
        ->and(origEtat())->toEqual($pose);
    origLancer(['--defaire' => true, '--ecrire' => true], 1);
    expect(origEtat())->toEqual($pose);

    expect(origLancer(['--defaire' => true] + ORIG_REEL)['origines retirées'])->toBe(3)
        ->and(origEtat())->toEqual($avant)
        ->and(origLancer(['--defaire' => true] + ORIG_REEL)['origine à retirer'])->toBe(0)
        ->and(origLancer(ORIG_REEL)['origines posées'])->toBe(3); // on peut le refaire
});

test('origine 12 : `--defaire` ne touche pas ce qu’un autre a écrit depuis', function (array $depuis, ?string $attendue) {
    $fiche = origFiche($this->ws, 'a.example.test', ['field_origins' => json_encode(['email_generic' => 'collected'])]);
    origLancer(ORIG_REEL);
    $signals = json_decode(DB::table('companies')->where('id', $fiche)->value('signals'), true);
    DB::table('companies')->where('id', $fiche)->update(array_map(fn (mixed $v): mixed => $v instanceof Closure ? $v($signals) : $v, $depuis));

    origLancer(['--defaire' => true] + ORIG_REEL);

    expect(origOrigine($fiche))->toBe($attendue)
        ->and(json_decode(DB::table('companies')->where('id', $fiche)->value('signals'), true)['adresse_lue']['mode'] ?? null)->toBeNull();
})->with([
    'adresse et origine saisies à la main' => [['email_generic' => 'info@a.example.test', 'field_origins' => '{"email_generic":"manual"}'], 'manual'],
    'adresse remplacée, marque restée : elle ne vaut pas pour la nouvelle' => [['email_generic' => 'contact@agence.example.test'], null],
    'adresse retirée, marque restée' => [['email_generic' => null], null],
    'nouvelle adresse notée à sa propre lecture' => [['email_generic' => 'info@a.example.test', 'signals' => fn (array $s): string => (string) json_encode(['adresse_lue' => [
        'page' => 'https://a.example.test/contact', 'empreinte' => ListeSuppression::empreinte('info@a.example.test')]] + $s)], 'site-verifie'],
]);
