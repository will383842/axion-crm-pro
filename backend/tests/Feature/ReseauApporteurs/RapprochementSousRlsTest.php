<?php

/**
 * MC-03 — retrouver l'entreprise et la personne transmises. Données fictives.
 * La fiche au SIREN exact, et le contact à la même adresse, ne sont jamais coupés par la borne · sous le rôle applicatif, une réception ne lit pas
 * toute la table · rien d'un autre espace.
 */

use App\Crm\Ingest\ReseauEnrichissementIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    B::ouvrir();
    $this->ws = B::espace();
});

/** @param array<string, mixed> $entreprise */
function rsrRecevoir(array $entreprise, ?string $email = 'jeanne@example.test'): stdClass
{
    $ws = test()->ws;
    $id = (string) Str::uuid();
    B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, ['event_id' => $id, 'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => 'site:carnet-interlocuteur:' . Str::uuid(),
        'apporteur_ref' => B::APPORTEUR, 'sequence' => 1, 'entreprise' => $entreprise + ['siren' => null, 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'est_media' => false],
        'personne' => ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'email' => $email, 'telephone' => '+33199000010'], 'information_art14' => ['version' => 'information-article-14/v5']]));

    return B::lire($ws, 'reseau_enrichissements', ['event_id' => $id]);
}

/** Des fiches d'un nom voisin, même code postal et même ville, enregistrées AVANT la bonne. */
function rsrVoisines(int $nombre): void
{
    B::dans(test()->ws, fn () => DB::insert("INSERT INTO companies (workspace_id, siren, denomination, postcode, city, website, discovery_source, legal_basis, created_at, updated_at)
        SELECT ?::uuid, lpad((500000000 + g)::text, 9, '0'), 'Exemple SAS ' || g, '75000', 'Paris', 'https://www.exemple.test/' || g, 'test', 'legitimate_interest_b2b', now(), now() FROM generate_series(1, ?::int) g", [test()->ws, $nombre]));
}

test('la fiche au SIREN exact est retrouvée derrière plus de 30 noms voisins, par le SIREN comme par le SIRET', function (array $identifiant, bool $corbeille) {
    rsrVoisines(40);
    $bonne = B::fiche($this->ws, ['denomination' => 'Tout Autre Nom', 'deleted_at' => $corbeille ? now() : null]);
    $l = rsrRecevoir($identifiant + ['site_web' => 'https://exemple.test']);
    expect(json_decode($l->candidats, true))->toHaveCount(1)->and(json_decode($l->candidats, true)[0])->toMatchArray(['id' => $bonne, 'motif' => 'meme_siren', 'a_la_corbeille' => $corbeille])
        ->and($l->action_proposee)->toBe($corbeille ? 'a_arbitrer' : 'mettre_a_jour');
})->with(['SIREN' => [['siren' => B::SIREN]], 'SIRET' => [['siret' => B::SIREN . '00002']]])->with(['vivante' => false, 'à la corbeille' => true]);

test('une fiche connue par son seul SIRET est retrouvée par le SIREN, derrière les mêmes voisines', function () {
    rsrVoisines(40);
    $bonne = B::fiche($this->ws, ['siren' => null, 'siret' => B::SIREN . '00002', 'foreign_id' => 'zz-1', 'country_code' => 'BE', 'denomination' => 'Tout Autre Nom']);
    expect(json_decode(rsrRecevoir(['siren' => B::SIREN])->candidats, true)[0]['id'])->toBe($bonne);
});

test('le contact à la même adresse est retrouvé derrière plus de 90 collègues', function () {
    $entreprise = B::fiche($this->ws);
    B::dans($this->ws, fn () => DB::insert("INSERT INTO contacts (workspace_id, company_id, first_name, last_name, discovery_source, legal_basis, created_at, updated_at)
        SELECT ?::uuid, ?::bigint, 'Collègue', 'Voisin' || g, 'test', 'legitimate_interest_b2b', now(), now() FROM generate_series(1, 120) g", [$this->ws, $entreprise]));
    $bon = B::contact($this->ws, B::fiche($this->ws, ['siren' => '732829320', 'denomination' => 'Ailleurs']), ['first_name' => 'J.', 'last_name' => 'Ex', 'email' => 'Jeanne@Example.test']);
    $c = collect(json_decode(rsrRecevoir(['siren' => B::SIREN], 'JEANNE@example.test')->candidats, true))->firstWhere('entite', 'personne');
    expect($c)->toMatchArray(['id' => $bon, 'motif' => 'meme_email']);
});

test('le choix est le même à chaque réception, et les noms les plus proches passent d’abord', function () {
    rsrVoisines(60);
    $proche = B::fiche($this->ws, ['siren' => '732829320', 'denomination' => 'Exemple SAS', 'postcode' => '75000', 'city' => 'Paris']);
    $a = json_decode(rsrRecevoir([])->candidats, true);
    expect(array_column($a, 'id'))->toContain($proche)->and(json_decode(rsrRecevoir([])->candidats, true))->toEqual($a);
});

test('table remplie, rôle applicatif : une réception lit quelques fiches, jamais toute la table', function () {
    B::dans($this->ws, function (): void {
        DB::insert("INSERT INTO companies (workspace_id, siren, denomination, postcode, city, website, discovery_source, legal_basis, created_at, updated_at)
            SELECT ?::uuid, lpad((600000000 + g)::text, 9, '0'), (ARRAY['Boulangerie', 'Garage', 'Cabinet', 'Transports'])[1 + g % 4] || ' ' || md5(g::text), lpad((1000 + g % 9000)::text, 5, '0'), 'Ville' || g % 900,
                CASE WHEN g % 3 = 0 THEN 'https://www.site' || g || '.example.test/' END, 'test', 'legitimate_interest_b2b', now(), now() FROM generate_series(1, 8000) g", [$this->ws]);
        DB::insert("INSERT INTO contacts (workspace_id, company_id, last_name, email, discovery_source, legal_basis, created_at, updated_at)
            SELECT c.workspace_id, c.id, 'Personne' || c.id, 'p' || c.id || '@example.test', 'test', 'legitimate_interest_b2b', now(), now() FROM companies c WHERE c.workspace_id = ?::uuid ORDER BY c.id LIMIT 3000", [$this->ws]);
    });
    B::fiche($this->ws);
    DB::statement('ANALYZE companies');
    DB::statement('ANALYZE contacts');
    $lues = static fn (string $t): int => (int) DB::selectOne('SELECT seq_tup_read + idx_tup_fetch AS n FROM pg_stat_xact_user_tables WHERE relname = ?', [$t])->n;
    $avant = [$lues('companies'), $lues('contacts')];
    $l = B::sousRls(fn (): stdClass => rsrRecevoir(['siren' => B::SIREN, 'denomination' => 'Garage du Lac', 'code_postal' => '01007', 'ville' => 'Ville7', 'site_web' => 'https://site9.example.test/contact'], 'p1@example.test'));
    expect(json_decode($l->candidats, true)[0]['motif'])->toBe('meme_siren')
        ->and($lues('companies') - $avant[0])->toBeLessThan(500)->and($lues('contacts') - $avant[1])->toBeLessThan(500);
    // Témoin : l'instrument sait voir une lecture entière, celle que faisait l'ancienne requête sous ce rôle.
    $avant = $lues('companies');
    B::sousRls(fn () => B::dans($this->ws, fn () => DB::table('companies')->where('workspace_id', $this->ws)->where('website', 'ilike', '%site9.example.test%')->limit(30)->pluck('id')));
    expect($lues('companies') - $avant)->toBeGreaterThan(2000);
});

test('forme des deux fonctions : aucune lecture de table n’est triée ni bornée sur place, chaque recherche est isolée', function () {
    // 8 000 lignes ne le montrent pas : au volume réel, « ORDER BY id LIMIT 30 » sur la table fait parcourir la clé primaire en entier (4,4 M de lignes).
    $fautes = static function (string $sql): array {
        $sql = (string) preg_replace('/--[^\n]*/', '', $sql);
        preg_match_all('/(\w+)\s+AS\s+MATERIALIZED\s*(\((?:[^()]++|(?2))*\))/i', $sql, $isolees);
        $reste = str_replace($isolees[2], '()', $sql);

        return [...array_filter($isolees[2], static fn (string $s): bool => preg_match('/\b(ORDER\s+BY|LIMIT)\b/i', $s) === 1), ...(preg_match('/\bFROM\s+public\./i', $reste) === 1 ? ['lecture de table hors d’une recherche isolée'] : []), ...($isolees[2] === [] ? ['rien d’isolé'] : [])];
    };
    foreach (['reseau_rapprocher_entreprises' => 4, 'reseau_contacts_a_l_adresse' => 1] as $nom => $recherches) {
        $source = (string) DB::selectOne('SELECT prosrc FROM pg_proc WHERE proname = ?', [$nom])->prosrc;
        expect($fautes($source))->toBe([], $nom)->and(preg_match_all('/AS MATERIALIZED/', (string) preg_replace('/--[^\n]*/', '', $source)))->toBe($recherches);
    }
    // Témoins : la forme qui lisait toute la table, et un tri resté dans la recherche isolée.
    expect($fautes('SELECT c.id FROM public.companies c WHERE c.siret = p_siret ORDER BY c.id LIMIT 30'))->not->toBe([])
        ->and($fautes('WITH a AS MATERIALIZED (SELECT c.id FROM public.companies c ORDER BY c.id LIMIT 30) SELECT id FROM a'))->not->toBe([]);
});

test('les deux fonctions ne rendent rien d’un autre espace, même demandé, et ne sont pas ouvertes à tous', function () {
    $autre = B::espace();
    B::contact($autre, B::fiche($autre), ['email' => 'jeanne@example.test']);
    $appels = [['SELECT count(*) AS n FROM reseau_rapprocher_entreprises(?::uuid, ?, NULL, ?, NULL, NULL, NULL, 30)', [$autre, B::SIREN, 'Exemple SAS']], ['SELECT count(*) AS n FROM reseau_contacts_a_l_adresse(?::uuid, ?, 30)', [$autre, 'jeanne@example.test']]];
    foreach ($appels as [$sql, $valeurs]) {
        $lire = fn (string $ws): int => (int) B::sousRls(fn () => B::dans($ws, fn () => DB::selectOne($sql, $valeurs)->n));
        expect($lire($autre))->toBe(1)->and($lire($this->ws))->toBe(0)->and((int) DB::selectOne($sql, $valeurs)->n)->toBe(0); // son espace ; un autre ; aucun
    }
    foreach (DB::select("SELECT proname, prosecdef, proconfig::text AS config, proacl::text AS droits FROM pg_proc WHERE proname IN ('reseau_rapprocher_entreprises', 'reseau_contacts_a_l_adresse')") as $f) {
        expect($f->prosecdef)->toBeTrue()->and($f->config)->toContain('search_path=pg_catalog, public')->and($f->droits)->not->toMatch('/[{,]=X/');
    }
    expect(rsrRecevoir(['siren' => B::SIREN])->candidats)->toBe('[]');
});
