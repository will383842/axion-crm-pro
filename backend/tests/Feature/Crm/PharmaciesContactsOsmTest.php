<?php

/**
 * `crm:pharmacies:contacts-osm` — fixtures FICTIVES (ZZ). Verrouillé : rapprochement par téléphone ou par
 * GPS (80 m + même code postal), ambiguïté = rien d'écrit, jamais d'écrasement, fiche protégée intacte,
 * opposition respectée, essai à blanc par défaut.
 */

use App\Crm\Pharmacies\ContactsOsm;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @param list<array<string, string>> $lignes */
function csvOsm(array $lignes): string
{
    $chemin = tempnam(sys_get_temp_dir(), 'zzosm');
    $f = fopen($chemin, 'w');
    $defauts = ['lat' => '', 'lon' => '', 'cp' => '', 'telephone' => '', 'email' => '', 'site' => ''];
    fputcsv($f, array_keys($defauts), ',', '"', '');
    foreach ($lignes as $l) {
        fputcsv($f, array_values(array_merge($defauts, $l)), ',', '"', '');
    }
    fclose($f);

    return $chemin;
}

/** @param array<string, mixed> $attrs */
function ficheOsm(string $espace, array $attrs = []): int
{
    return F::fiche($espace, 'ZZ OFFICINE', array_merge(['naf' => '47.73Z', 'legal_form' => '5499'], $attrs));
}

function lancerOsm(string $espace, string $csv, bool $apply = true): string
{
    Artisan::call('crm:pharmacies:contacts-osm', array_filter(['--osm' => $csv, '--workspace' => $espace, '--apply' => $apply ?: null]));

    return Artisan::output();
}

it('rapproche par téléphone normalisé et ajoute e-mail et site sur champs vides', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '01 40 00 00 01']);

    $sortie = lancerOsm($espace, csvOsm([['telephone' => '+33 1 40 00 00 01', 'email' => 'Contact@Zz-Pharma.test', 'site' => 'www.zz-pharma.test']]));

    $c = DB::table('companies')->where('id', $id)->first();
    expect($c->email_generic)->toBe('contact@zz-pharma.test')->and($c->website)->toBe('http://www.zz-pharma.test')->and($c->website_method)->toBe('osm');
    expect(json_decode((string) $c->field_origins, true))->toMatchArray(['email_generic' => 'osm', 'website' => 'osm']);
    $meta = json_decode((string) $c->metadata, true);
    expect($meta)->toMatchArray(['email_source' => 'osm', 'email_statut' => 'non_verifie']);
    expect($meta['contacts_osm'])->toMatchArray(['email_generic' => now()->toDateString(), 'website' => now()->toDateString(), 'licence' => 'ODbL']);
    expect($meta['contacts_osm']['attribution'])->toContain('OpenStreetMap');
    // Adresse NON vérifiée : aucune fiche de vérification, donc jamais « valide » pour les campagnes.
    expect(json_decode((string) $c->signals, true))->not->toHaveKey('email_generic_verification');
    expect($sortie)->toContain('points OSM lus : 1')->toContain('e-mails ajoutés : 1')->toContain('sites ajoutés : 1')->not->toContain('zz-pharma');
});

it('rapproche par GPS (moins de 80 m, même code postal) et ajoute le téléphone vide', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['lat' => 48.1000, 'lon' => 2.1000, 'postcode' => '99003']);

    $sortie = lancerOsm($espace, csvOsm([['lat' => '48.10040', 'lon' => '2.10000', 'cp' => '99003', 'telephone' => '04 00 00 00 02', 'email' => 'contact@zz.test']]));

    $c = DB::table('companies')->where('id', $id)->first();
    expect($c->phone)->toBe('0400000002')->and($c->email_generic)->toBe('contact@zz.test');
    expect($sortie)->toContain('rapprochés : 1')->toContain('téléphones ajoutés : 1');
});

it('GPS trop loin ou code postal différent : aucun rapprochement', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['lat' => 48.1, 'lon' => 2.1, 'postcode' => '99003']);
    $b = ficheOsm($espace, ['lat' => 48.2, 'lon' => 2.2, 'postcode' => '99004']);

    $sortie = lancerOsm($espace, csvOsm([
        ['lat' => '48.1020', 'lon' => '2.1', 'cp' => '99003', 'email' => 'info@loin.zz.test'],
        ['lat' => '48.2', 'lon' => '2.2', 'cp' => '99999', 'email' => 'info@autre.zz.test'],
    ]));

    expect(DB::table('companies')->whereIn('id', [$a, $b])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('rapprochés : 0');
});

it('ambiguïté : deux fiches candidates, ou deux points pour une fiche, n\'écrivent rien', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['lat' => 48.1, 'lon' => 2.1, 'postcode' => '99003']);
    $b = ficheOsm($espace, ['lat' => 48.1001, 'lon' => 2.1001, 'postcode' => '99003']);
    $c = ficheOsm($espace, ['phone' => '0140000009']);

    $sortie = lancerOsm($espace, csvOsm([
        ['lat' => '48.1', 'lon' => '2.1', 'cp' => '99003', 'email' => 'info@zz.test'],
        ['telephone' => '0140000009', 'email' => 'accueil@zz.test'],
        ['telephone' => '0140000009', 'email' => 'contact@zz2.test'],
    ]));

    expect(DB::table('companies')->whereIn('id', [$a, $b, $c])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('ambigus (rien écrit) : 3')->toContain('e-mails ajoutés : 0');
});

it('n\'écrase jamais un e-mail, un site ou un téléphone existant', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001', 'email_generic' => 'garde@zz.test', 'website' => 'https://garde.zz.test']);

    $sortie = lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'info@nouveau.zz.test', 'site' => 'nouveau.zz.test']]));

    $c = DB::table('companies')->where('id', $id)->first();
    expect($c->email_generic)->toBe('garde@zz.test')->and($c->website)->toBe('https://garde.zz.test')->and($c->phone)->toBe('0140000001');
    expect($sortie)->toContain('e-mails ajoutés : 0')->toContain('sites ajoutés : 0');
});

it('une origine protégée (déclarée) bloque l\'écriture du champ vide', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001', 'field_origins' => json_encode(['email_generic' => 'declared'])]);

    lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'info@zz.test']]));

    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();
});

it('fiche protégée, fermée, non officine, écartée ou personne physique : intacte', function () {
    $espace = F::espace();
    $ids = [];
    $ids[] = $p = ficheOsm($espace, ['phone' => '0140000001']);
    F::proteger($espace, $p, 'src:scraping-federations-2026');
    $ids[] = ficheOsm($espace, ['phone' => '0140000002', 'insee_ferme_le' => '2020-01-01']);
    $ids[] = ficheOsm($espace, ['phone' => '0140000003', 'metadata' => json_encode(['type_etablissement' => 'non_officine'])]);
    $ids[] = ficheOsm($espace, ['phone' => '0140000004', 'metadata' => json_encode(['ecartee_motif' => 'test'])]);
    $ids[] = ficheOsm($espace, ['phone' => '0140000005', 'legal_form' => '1000']);
    $ids[] = ficheOsm($espace, ['phone' => '0140000006', 'naf' => '56.10A']);
    $ids[] = ficheOsm($espace, ['phone' => '0140000007', 'legal_form' => '']);
    $ids[] = ficheOsm($espace, ['phone' => '0140000008', 'legal_form' => null]);

    $csv = [];
    foreach (range(1, 8) as $n) {
        $csv[] = ['telephone' => '014000000' . $n, 'email' => "contact{$n}@zz.test", 'site' => "p{$n}.zz.test"];
    }
    $sortie = lancerOsm($espace, csvOsm($csv));

    expect(DB::table('companies')->whereIn('id', $ids)->where(fn ($q) => $q->whereNotNull('email_generic')->orWhereNotNull('website'))->count())->toBe(0);
    expect($sortie)->toContain('rapprochés : 0');
});

it('opposition sur le numéro ou l\'e-mail : fiche écartée', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['phone' => '0140000001']);
    $b = ficheOsm($espace, ['phone' => '0140000002']);
    DB::table('opt_out')->insert(['phone' => '+33 1 40 00 00 01', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    ListeSuppression::inscrire('contact@oppose.zz.test', ListeSuppression::MANUEL, 'test');

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'email' => 'contact@libre.zz.test'],
        ['telephone' => '0140000002', 'email' => 'contact@oppose.zz.test'],
    ]));

    expect(DB::table('companies')->whereIn('id', [$a, $b])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('écartés pour opposition : 2');
});

it('organisation opposée par son seul SIREN : fiche écartée, jamais celle d\'un autre espace', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['siren' => '940000001', 'phone' => '0140000001']);
    $b = ficheOsm($espace, ['siren' => '940000002', 'phone' => '0140000002']);
    F::opposerOrganisation($espace, '940000001');
    F::opposerOrganisation(F::espace(), '940000002');

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'email' => 'contact@a.zz.test', 'site' => 'www.a.zz.test'],
        ['telephone' => '0140000002', 'email' => 'contact@b.zz.test'],
    ]));

    $c = DB::table('companies')->where('id', $a)->first();
    expect($c->email_generic)->toBeNull()->and($c->website)->toBeNull();
    expect(DB::table('companies')->where('id', $b)->value('email_generic'))->toBe('contact@b.zz.test');
    expect($sortie)->toContain('écartés pour opposition : 1');
});

it('essai à blanc par défaut : totaux seulement, rien d\'écrit', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001']);

    $sortie = lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'info@zz.test']]), false);

    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();
    expect($sortie)->toContain('ESSAI À BLANC')->toContain('e-mails à ajouter : 1');
});

it('ignore les e-mails invalides et ne touche pas un autre espace', function () {
    $autre = F::espace();
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001']);
    $ailleurs = ficheOsm($autre, ['phone' => '0140000001']);

    lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'pas-un-email']]));
    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();

    lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'contact@ok.zz.test']]));
    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBe('contact@ok.zz.test');
    expect(DB::table('companies')->where('id', $ailleurs)->value('email_generic'))->toBeNull();
});

it('fiche protégée à 10 m d\'une fiche ouverte, point GPS sur la protégée : aucune écriture', function () {
    $espace = F::espace();
    $protegee = ficheOsm($espace, ['lat' => 48.1, 'lon' => 2.1, 'postcode' => '99003']);
    F::proteger($espace, $protegee, 'src:scraping-federations-2026');
    $voisine = ficheOsm($espace, ['lat' => 48.10009, 'lon' => 2.1, 'postcode' => '99003']);

    $sortie = lancerOsm($espace, csvOsm([['lat' => '48.1', 'lon' => '2.1', 'cp' => '99003', 'email' => 'info@zz.test']]));

    expect(DB::table('companies')->whereIn('id', [$protegee, $voisine])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('ambigus (rien écrit) : 1');
});

it('candidate unique inéligible (téléphone) : exclue, rien reporté sur la voisine', function () {
    $espace = F::espace();
    $fermee = ficheOsm($espace, ['phone' => '0140000001', 'insee_ferme_le' => '2020-01-01']);
    $ouverte = ficheOsm($espace, ['lat' => 48.1, 'lon' => 2.1, 'postcode' => '99003']);

    $sortie = lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'info@zz.test']]));

    expect(DB::table('companies')->whereIn('id', [$fermee, $ouverte])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('exclues (fiche inéligible, rien écrit) : 1')->toContain('rapprochés : 0');
});

it('preuves contradictoires : ambigu, rien d\'écrit', function () {
    $espace = F::espace();
    // Téléphone identique mais code postal différent.
    $a = ficheOsm($espace, ['phone' => '0140000001', 'postcode' => '99003']);
    // Téléphone identique mais à plus de 2 km.
    $b = ficheOsm($espace, ['phone' => '0140000002', 'lat' => 48.1, 'lon' => 2.1, 'postcode' => '99003']);
    // GPS proche mais numéros différents des deux côtés.
    $c = ficheOsm($espace, ['phone' => '0140000003', 'lat' => 47.1, 'lon' => 2.1, 'postcode' => '99005']);
    // GPS proche, coordonnées partagées par deux fiches (même point).
    $d = ficheOsm($espace, ['lat' => 46.1, 'lon' => 2.1, 'postcode' => '99006']);
    $e = ficheOsm($espace, ['lat' => 46.1, 'lon' => 2.1, 'postcode' => '99007']);

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'cp' => '99004', 'email' => 'info@zz.test'],
        ['telephone' => '0140000002', 'lat' => '48.5', 'lon' => '2.1', 'cp' => '99003', 'email' => 'info@zz2.test'],
        ['telephone' => '0140000099', 'lat' => '47.1', 'lon' => '2.1', 'cp' => '99005', 'email' => 'info@zz3.test'],
        ['lat' => '46.1', 'lon' => '2.1', 'cp' => '99006', 'email' => 'info@zz4.test'],
    ]));

    expect(DB::table('companies')->whereIn('id', [$a, $b, $c, $d, $e])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('ambigus (rien écrit) : 4')->toContain('rapprochés : 0');
});

it('téléphone vers la fiche A et GPS vers la fiche B : ambigu', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['phone' => '0140000001', 'lat' => 48.5, 'lon' => 2.1, 'postcode' => '99003']);
    $b = ficheOsm($espace, ['lat' => 48.10009, 'lon' => 2.1, 'postcode' => '99003']);

    $sortie = lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'lat' => '48.10009', 'lon' => '2.1', 'cp' => '99003', 'email' => 'info@zz.test']]));

    expect(DB::table('companies')->whereIn('id', [$a, $b])->whereNotNull('email_generic')->count())->toBe(0);
    expect($sortie)->toContain('ambigus (rien écrit) : 1');
});

it('opposition sur un téléphone ou un e-mail DÉJÀ présent sur la fiche : fiche écartée', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['phone' => '0140000001']);
    $b = ficheOsm($espace, ['phone' => '0140000002', 'email_generic' => 'contact@deja.zz.test']);
    DB::table('opt_out')->insert(['phone' => '+33 1 40 00 00 01', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    ListeSuppression::inscrire('contact@deja.zz.test', ListeSuppression::MANUEL, 'test');

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'email' => 'info@zz.test', 'site' => 'a.zz.test'],
        ['telephone' => '0140000002', 'site' => 'b.zz.test'],
    ]));

    expect(DB::table('companies')->whereIn('id', [$a, $b])->whereNotNull('website')->count())->toBe(0);
    expect($sortie)->toContain('écartés pour opposition : 2');
});

it('en-tête CSV incomplet : la commande échoue sans rien écrire', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001']);
    $chemin = tempnam(sys_get_temp_dir(), 'zzosm');
    file_put_contents($chemin, "lat,lon,cp\n48.1,2.1,99003\n");

    $code = Artisan::call('crm:pharmacies:contacts-osm', ['--osm' => $chemin, '--workspace' => $espace, '--apply' => true]);

    expect($code)->toBe(1)->and(Artisan::output())->toContain('Colonnes manquantes');
    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();
});

it('compte les points non rapprochés et ignore les e-mails nominatifs', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001']);

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'email' => 'prenom.nom@zz.test', 'site' => 'ok.zz.test'],
        ['telephone' => '0140000077', 'email' => 'info@zz.test'],
        ['lat' => '10', 'lon' => '10', 'cp' => '99999', 'email' => 'info@zz2.test'],
    ]));

    expect($sortie)->toContain('non rapprochés : 2')->toContain('e-mails nominatifs ignorés : 1')->toContain('e-mails ajoutés : 0')->toContain('sites ajoutés : 1');
    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();
});

it('fusionne metadata.contacts_osm champ par champ sans écraser l\'existant', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['phone' => '0140000001', 'metadata' => json_encode(['contacts_osm' => ['phone' => '2020-01-01'], 'autre' => 'garde'])]);

    lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'info@zz.test']]));

    $meta = json_decode((string) DB::table('companies')->where('id', $id)->value('metadata'), true);
    expect($meta['autre'])->toBe('garde')
        ->and($meta['contacts_osm']['phone'])->toBe('2020-01-01')
        ->and($meta['contacts_osm']['email_generic'])->toBe(now()->toDateString());
});

it('une fiche visée par un point contradictoire et un point valide est ambiguë : rien d\'écrit', function () {
    $espace = F::espace();
    // Le premier point vise la fiche par téléphone mais à plus de 2 km (contradictoire), le second est propre.
    $id = ficheOsm($espace, ['phone' => '0140000001', 'lat' => 48.1, 'lon' => 2.1, 'postcode' => '99003']);

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'lat' => '49.5', 'lon' => '2.1', 'cp' => '99003', 'email' => 'info@a.zz.test'],
        ['telephone' => '0140000001', 'lat' => '48.1', 'lon' => '2.1', 'cp' => '99003', 'email' => 'contact@b.zz.test'],
    ]));

    expect(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();
    expect($sortie)->toContain('ambigus (rien écrit) : 2')->toContain('rapprochés : 0');
});

it('une fiche inéligible visée par deux points est ambiguë, pas exclue', function () {
    $espace = F::espace();
    ficheOsm($espace, ['phone' => '0140000001', 'insee_ferme_le' => '2020-01-01']);

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'email' => 'info@a.zz.test'],
        ['telephone' => '0140000001', 'email' => 'contact@b.zz.test'],
    ]));

    expect($sortie)->toContain('ambigus (rien écrit) : 2')->toContain('exclues (fiche inéligible, rien écrit) : 0');
});

it('ignore un e-mail ou un site présent sur deux points OSM ou plus et les compte', function () {
    $espace = F::espace();
    $a = ficheOsm($espace, ['phone' => '0140000001']);
    $b = ficheOsm($espace, ['phone' => '0140000002']);
    $c = ficheOsm($espace, ['phone' => '0140000003']);

    $sortie = lancerOsm($espace, csvOsm([
        ['telephone' => '0140000001', 'email' => 'info@reseau.zz.test', 'site' => 'www.a.zz.test'],
        ['telephone' => '0140000002', 'email' => 'INFO@reseau.zz.test', 'site' => 'www.b.zz.test'],
        ['telephone' => '0140000003', 'email' => 'info@c.zz.test', 'site' => 'www.reseau2.zz.test'],
        ['telephone' => '0140000099', 'site' => 'WWW.reseau2.zz.test'],
    ]));

    expect(DB::table('companies')->where('id', $a)->value('email_generic'))->toBeNull();
    expect(DB::table('companies')->where('id', $b)->value('email_generic'))->toBeNull();
    expect(DB::table('companies')->where('id', $a)->value('website'))->toBe('http://www.a.zz.test');
    expect(DB::table('companies')->where('id', $c)->value('email_generic'))->toBe('info@c.zz.test');
    expect(DB::table('companies')->where('id', $c)->value('website'))->toBeNull();
    expect($sortie)->toContain('valeurs partagées ignorées (e-mail ou site sur 2 points OSM ou plus) : 4');
});

it('rejette les réseaux sociaux et annuaires comme site', function () {
    foreach (['https://www.facebook.com/zz', 'instagram.com/zz', 'fr.linkedin.com/zz', 'twitter.com/zz', 'x.com/zz', 'm.youtube.com/zz', 'www.pagesjaunes.fr/zz', 'www.doctolib.fr/zz', 'maps.google.com/zz', 'www.mappy.com/zz'] as $site) {
        expect(ContactsOsm::normaliserSite($site))->toBeNull();
    }
    expect(ContactsOsm::normaliserSite('www.zz-pharma.test'))->toBe('http://www.zz-pharma.test')
        ->and(ContactsOsm::normaliserSite('https://netx.com.test'))->toBe('https://netx.com.test');
});

it('ecrire n\'écrit rien sur une fiche à forme juridique vide', function () {
    $espace = F::espace();
    $id = ficheOsm($espace, ['legal_form' => null]);

    $n = WorkspaceContext::run($espace, function () use ($espace, $id): int {
        $m = new ReflectionMethod(ContactsOsm::class, 'ecrire');

        return $m->invoke(new ContactsOsm, $espace, $id, 'email_generic', 'info@zz.test');
    });

    expect($n)->toBe(0)->and(DB::table('companies')->where('id', $id)->value('email_generic'))->toBeNull();
});

it('ecrire respecte la garde field_origins declared ou manual', function () {
    $espace = F::espace();
    $declaree = ficheOsm($espace, ['field_origins' => json_encode(['email_generic' => 'declared'])]);
    $manuelle = ficheOsm($espace, ['field_origins' => json_encode(['email_generic' => 'manual'])]);
    $libre = ficheOsm($espace);

    $n = WorkspaceContext::run($espace, function () use ($espace, $declaree, $manuelle, $libre): array {
        $m = new ReflectionMethod(ContactsOsm::class, 'ecrire');
        $o = new ContactsOsm;

        return [
            $m->invoke($o, $espace, $declaree, 'email_generic', 'info@zz.test'),
            $m->invoke($o, $espace, $manuelle, 'email_generic', 'info@zz.test'),
            $m->invoke($o, $espace, $libre, 'email_generic', 'info@zz.test'),
        ];
    });

    expect($n)->toBe([0, 0, 1])
        ->and(DB::table('companies')->whereIn('id', [$declaree, $manuelle])->whereNotNull('email_generic')->count())->toBe(0);
});

it('numéro au registre de l\'espace : fiche écartée, jamais pour le refus d\'un autre espace', function () {
    $espace = F::espace();
    $ids = [ficheOsm($espace, ['phone' => '0140000001']), ficheOsm($espace, ['phone' => '0140000002'])];
    F::opposerNumero($espace, '0140000001');
    F::opposerNumero(F::espace(), '0140000002');

    lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'contact@a.zz.test'], ['telephone' => '0140000002', 'email' => 'contact@b.zz.test']]));

    expect(DB::table('companies')->whereIn('id', $ids)->orderBy('id')->pluck('email_generic')->all())->toBe([null, 'contact@b.zz.test']);
});

it('adresse lue sur OSM : domaine opposé, fiche écartée ; rebond dur, seule l\'adresse l\'est ; un autre espace ne compte pas', function () {
    $espace = F::espace();
    foreach (['refus', 'rebond', 'ailleurs'] as $i => $cas) {
        $ids[] = ficheOsm($espace, ['phone' => "014000000{$i}"]);
        $lignes[] = ['telephone' => "014000000{$i}", 'email' => "contact@{$cas}.zz.test", 'site' => "www.{$cas}.zz.test"];
    }
    F::opposerDomaine($espace, 'refus.zz.test');
    F::opposerDomaine(F::espace(), 'ailleurs.zz.test');
    ListeSuppression::inscrire('contact@rebond.zz.test', ListeSuppression::REBOND_DUR, 'test');

    lancerOsm($espace, csvOsm($lignes));

    expect(DB::table('companies')->whereIn('id', $ids)->orderBy('id')->get(['email_generic', 'website'])->map(fn ($c): array => array_values((array) $c))->all())
        ->toBe([[null, null], [null, 'http://www.rebond.zz.test'], ['contact@ailleurs.zz.test', 'http://www.ailleurs.zz.test']]);
});

it('numéro refusé par un contact resté sur une fiche absorbée : cette fiche seule est écartée', function () {
    $espace = F::espace();
    $ids = [ficheOsm($espace, ['phone' => '0140000001']), ficheOsm($espace, ['phone' => '0140000002'])];
    F::refusChezUneAbsorbee($espace, $ids[0], '01 40 00 00 01');

    lancerOsm($espace, csvOsm([['telephone' => '0140000001', 'email' => 'contact@a.zz.test'], ['telephone' => '0140000002', 'email' => 'contact@b.zz.test']]));

    expect(DB::table('companies')->whereIn('id', $ids)->orderBy('id')->pluck('email_generic')->all())->toBe([null, 'contact@b.zz.test']);
});
