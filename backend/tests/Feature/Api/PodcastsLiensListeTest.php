<?php

/** Vue Podcasts : « Audio ou vidéo » et les liens publiés dans la liste. Données fictives. */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function plCompte(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'pl-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/**
 * @param  array<string, mixed>  $podcast
 * @param  array<string, mixed>  $media
 */
function plMedia(string $espace, string $nom, array $podcast = [], array $media = []): int
{
    $id = (int) DB::table('media')->insertGetId($media + [
        'workspace_id' => $espace, 'name' => $nom, 'media_type' => 'podcast', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('media_podcasts')->insert($podcast + ['workspace_id' => $espace, 'media_id' => $id, 'releve_le' => '2026-12-01']);

    return $id;
}

/** @return array<string, string> les deux liens d'un podcast, reconnaissables à son repère */
function plLiens(string $repere): array
{
    return [
        'chaine_youtube' => "https://www.youtube.com/@zz-{$repere}",
        'linkedin' => "https://www.linkedin.com/in/zz-{$repere}",
        'email' => "zz.{$repere}@exemple.test",
    ];
}

function plFiche(string $espace, string $repere): int
{
    return (int) DB::table('companies')->insertGetId(['workspace_id' => $espace, 'denomination' => "ZZ Fiche {$repere}", 'country_code' => 'FR',
        'foreign_id' => "presse:zz:{$repere}", 'created_at' => now(), 'updated_at' => now()]);
}

function plPersonne(string $espace, int $fiche, string $prenom, string $nom): int
{
    return (int) DB::table('contacts')->insertGetId(['workspace_id' => $espace, 'company_id' => $fiche, 'first_name' => $prenom, 'last_name' => $nom,
        // Seules ces personnes entrent au registre des retraits (`contacts_memoriser_retrait`).
        'sources' => json_encode(['federations-2026']), 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array<string, array<string, mixed>> les lignes de la liste, par nom */
function plListe(TestCase $t, string $requete = 'filter[media_type]=podcast'): array
{
    return array_column($t->getJson('/api/v1/media?per_page=100&' . $requete)->assertOk()->assertJsonMissingPath('degraded')->json('data'), null, 'name');
}

const PL_AUCUN = ['chaine_youtube' => null, 'linkedin' => null, 'linkedin_a_verifier' => null];

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pl-' . Str::random(8), 'name' => 'Pl'])->id;
    $this->actingAs(plCompte($this->ws, 'admin'));
});

test('la liste rend les liens publiés des podcasts, jamais l adresse ni le téléphone publiés', function () {
    plMedia($this->ws, 'ZZ Liens', plLiens('liens') + ['autres_emails' => 'zz.autre@exemple.test', 'telephone_source' => 'https://zz.example.invalid/tel']);
    plMedia($this->ws, 'ZZ Rien');
    plMedia($this->ws, 'ZZ Radio', plLiens('radio'), ['media_type' => 'radio']);

    $lignes = plListe($this);
    expect($lignes['ZZ Liens']['liens_publies'])->toBe([
        'chaine_youtube' => 'https://www.youtube.com/@zz-liens', 'linkedin' => 'https://www.linkedin.com/in/zz-liens', 'linkedin_a_verifier' => null,
    ])->and($lignes['ZZ Rien']['liens_publies'])->toBe(PL_AUCUN)
        ->and(json_encode($lignes))->not->toContain('zz.liens@exemple.test')->not->toContain('zz.autre@')->not->toContain('/tel');
    expect(plListe($this, 'per_page=100')['ZZ Radio'])->not->toHaveKey('liens_publies');
});

test('un profil à vérifier est rendu comme tel, qu il soit marqué ou rangé à part', function () {
    plMedia($this->ws, 'ZZ Marque', ['linkedin' => 'https://www.linkedin.com/in/zz-marque', 'linkedin_a_verifier' => 'oui']);
    plMedia($this->ws, 'ZZ Apart', ['linkedin_a_verifier' => 'https://fr.linkedin.com/in/zz-apart']);

    $lignes = plListe($this);
    expect($lignes['ZZ Marque']['liens_publies'])->toBe(['chaine_youtube' => null, 'linkedin' => null, 'linkedin_a_verifier' => 'https://www.linkedin.com/in/zz-marque'])
        ->and($lignes['ZZ Apart']['liens_publies']['linkedin_a_verifier'])->toBe('https://fr.linkedin.com/in/zz-apart');
});

test('seule une adresse http(s) dont l hôte est bien YouTube ou LinkedIn devient un lien', function (string $youtube, string $linkedin) {
    plMedia($this->ws, 'ZZ Trompeur', ['chaine_youtube' => $youtube, 'linkedin' => $linkedin]);

    expect(plListe($this)['ZZ Trompeur']['liens_publies'])->toBe(PL_AUCUN);
})->with([
    'suffixe trompeur' => ['https://youtube.com.exemple.fr/@zz', 'https://linkedin.com.exemple.fr/in/zz'],
    'préfixe trompeur' => ['https://fauxyoutube.com/@zz', 'https://fauxlinkedin.com/in/zz'],
    'identifiant avant l hôte' => ['https://youtube.com@exemple.fr/@zz', 'https://linkedin.com:x@exemple.fr/in/zz'],
    'barre inversée' => ['https://exemple.fr\\@youtube.com/@zz', 'https://exemple.fr\\.linkedin.com/in/zz'],
    'autre protocole' => ['javascript://youtube.com/@zz', 'ftp://linkedin.com/in/zz'],
    'hôte dans le chemin' => ['https://exemple.fr/youtube.com/@zz', 'https://exemple.fr/?u=linkedin.com/in/zz'],
]);

test('un opposé n a aucun lien : adresse, profil ou personne', function () {
    plMedia($this->ws, 'ZZ Adresse', plLiens('adresse'));
    plMedia($this->ws, 'ZZ Profil', plLiens('profil'));
    plMedia($this->ws, 'ZZ Personne', plLiens('personne') + ['podcasteur' => 'Zoe ZZOPPOSEE']);
    plMedia($this->ws, 'ZZ Temoin', plLiens('temoin'));
    ListeSuppression::inscrire('zz.adresse@exemple.test', ListeSuppression::PLAINTE, 'test');
    DB::table('envoi_oppositions_linkedin')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->ws,
        'empreinte' => RegistreOppositionLinkedin::empreinte('zz-profil'), 'valeur_chiffree' => 'fictif',
        'source' => 'manuel', 'motif' => 'fictif', 'auteur' => 'test']);
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'first_name' => 'Zoe', 'last_name' => 'ZZOPPOSEE', 'opt_out' => true,
        'created_at' => now(), 'updated_at' => now()]);

    $liens = array_map(static fn (array $l): array => $l['liens_publies'], plListe($this));
    expect([$liens['ZZ Adresse'], $liens['ZZ Profil'], $liens['ZZ Personne']])->toBe([PL_AUCUN, PL_AUCUN, PL_AUCUN])
        ->and($liens['ZZ Temoin']['linkedin'])->toBe('https://www.linkedin.com/in/zz-temoin');
});

test('une personne retirée de la fiche, effacée de son registre, ou des contacts effacés : aucun lien', function () {
    $corbeille = plFiche($this->ws, 'corbeille');
    plMedia($this->ws, 'ZZ Corbeille', plLiens('corbeille') + ['podcasteur' => 'Ali ZZCORBEILLE'], ['company_id' => $corbeille]);
    DB::table('contacts')->where('id', plPersonne($this->ws, $corbeille, 'Ali', 'ZZCORBEILLE'))->update(['deleted_at' => now()]);

    $registre = plFiche($this->ws, 'registre');
    plMedia($this->ws, 'ZZ Registre', plLiens('registre') + ['podcasteur' => 'Lia ZZREGISTRE'], ['company_id' => $registre]);
    DB::table('contacts')->where('id', plPersonne($this->ws, $registre, 'Lia', 'ZZREGISTRE'))->delete(); // mise en place : le déclencheur alimente `contacts_retires`

    $temoin = plFiche($this->ws, 'temoin');
    plMedia($this->ws, 'ZZ Temoin', plLiens('temoin') + ['podcasteur' => 'Max ZZTEMOIN'], ['company_id' => $temoin]);
    plPersonne($this->ws, $temoin, 'Max', 'ZZTEMOIN');
    plMedia($this->ws, 'ZZ Efface', ['contacts_effaces_le' => now()]);

    $liens = array_map(static fn (array $l): array => $l['liens_publies'], plListe($this));
    expect([$liens['ZZ Corbeille'], $liens['ZZ Registre'], $liens['ZZ Efface']])->toBe([PL_AUCUN, PL_AUCUN, PL_AUCUN])
        ->and($liens['ZZ Temoin']['linkedin'])->toBe('https://www.linkedin.com/in/zz-temoin');
});

test('un compte sans droit sur les coordonnées ne reçoit aucun lien, comme sur la fiche', function () {
    $id = plMedia($this->ws, 'ZZ Masque', plLiens('masque') + ['linkedin_a_verifier' => 'https://www.linkedin.com/in/zz-autre']);
    $this->actingAs(plCompte($this->ws, 'viewer'));

    $corps = json_encode(plListe($this));
    expect(plListe($this)['ZZ Masque']['liens_publies'])->toBe(PL_AUCUN)
        ->and($corps)->not->toContain('linkedin.com')->not->toContain('youtube.com');
    expect($this->getJson("/api/v1/media/{$id}")->assertOk()->json('data.podcast.contact_publie'))->not->toHaveKeys(['linkedin', 'chaine_youtube']);
    expect(plListe($this, 'filter[linkedin]=true'))->toBe([])->and(plListe($this, 'filter[youtube]=true'))->toBe([]);
});

test('un autre espace ne reçoit rien', function () {
    plMedia($this->ws, 'ZZ Ici', plLiens('ici'));
    $voisin = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pv-' . Str::random(8), 'name' => 'Pv'])->id;
    $sien = plMedia($voisin, 'ZZ Voisin', plLiens('voisin'));
    // Un relevé voisin posé sur un média d'ici ne se lit pas non plus.
    $nu = (int) DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ Nu', 'media_type' => 'podcast', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('media_podcasts')->where('media_id', $sien)->update(['media_id' => $nu]);

    $lignes = plListe($this);
    expect(array_keys($lignes))->toBe(['ZZ Ici', 'ZZ Nu'])
        ->and($lignes['ZZ Nu']['liens_publies'])->toBe(PL_AUCUN)
        ->and(json_encode($lignes))->not->toContain('zz-voisin');
});

test('🔴 même nombre de requêtes à 1 et à 50 lignes', function () {
    $poser = function (int $i): void {
        $fiche = plFiche($this->ws, "n{$i}");
        plMedia($this->ws, sprintf('ZZ N%02d', $i), plLiens("n{$i}") + ['podcasteur' => "Noa ZZN{$i}"], ['company_id' => $fiche]);
    };
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        plListe($this);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $poser(1);
    plListe($this); // droits et réglages mis en mémoire
    $une = $compter();
    foreach (range(2, 50) as $i) {
        $poser($i);
    }

    expect($compter())->toBe($une)
        ->and(plListe($this)['ZZ N50']['liens_publies']['linkedin'])->toBe('https://www.linkedin.com/in/zz-n50');
});

/** @return list<array{format: ?string, video: ?string, pastille: string, filtre: string}> la table que l'écran lit aussi */
function plTable(): array
{
    return json_decode((string) file_get_contents(base_path('../frontend/tests/fixtures/audio-ou-video.json')), true, 512, JSON_THROW_ON_ERROR);
}

test('le filtre « Audio ou vidéo » dit la même chose que la pastille, pour toutes les combinaisons', function () {
    $attendu = ['true' => [], 'audio' => [], 'a_verifier' => []];
    foreach (plTable() as $i => $cas) {
        $nom = sprintf('ZZ C%02d', $i);
        plMedia($this->ws, $nom, ['format' => $cas['format'], 'video' => $cas['video']]);
        $attendu[$cas['filtre']][] = $nom;
    }
    DB::table('media')->insert(['workspace_id' => $this->ws, 'name' => 'ZZ Sans relevé', 'media_type' => 'podcast', 'created_at' => now(), 'updated_at' => now()]);
    $attendu['a_verifier'][] = 'ZZ Sans relevé';

    expect(count(plTable()))->toBe(20);
    foreach ($attendu as $filtre => $noms) {
        expect(array_keys(plListe($this, "filter[video]={$filtre}")))->toBe($noms);
    }
    // Ancienne valeur : tout ce qui n'est pas une vidéo sûre ou probable.
    $tout = array_keys(plListe($this));
    expect(array_keys(plListe($this, 'filter[video]=false')))->toBe(array_values(array_diff($tout, $attendu['true'])));
});

test('filtres « avec une chaîne YouTube » et « avec un LinkedIn »', function () {
    plMedia($this->ws, 'ZZ Deux', plLiens('deux'));
    plMedia($this->ws, 'ZZ Possible', ['linkedin_a_verifier' => 'https://www.linkedin.com/in/zz-possible']);
    plMedia($this->ws, 'ZZ Trompeur', ['chaine_youtube' => 'https://youtube.com.exemple.fr/@zz', 'linkedin_a_verifier' => 'oui']);

    expect(array_keys(plListe($this, 'filter[youtube]=true')))->toBe(['ZZ Deux'])
        ->and(array_keys(plListe($this, 'filter[linkedin]=true')))->toBe(['ZZ Deux', 'ZZ Possible']);
});

test('les indicateurs en cache ne passent pas d un droit à l autre', function (string $premier, string $second) {
    plMedia($this->ws, 'ZZ Cache', plLiens('cache'));
    $attendu = ['admin' => 1, 'viewer' => 0];
    $comptes = ['admin' => plCompte($this->ws, 'admin'), 'viewer' => plCompte($this->ws, 'viewer')];

    foreach (['youtube', 'linkedin'] as $filtre) {
        foreach ([$premier, $second] as $role) {
            $this->actingAs($comptes[$role]);
            $total = $this->getJson("/api/v1/media/stats?filter[{$filtre}]=true")->assertOk()->json('total');
            expect([$filtre, $role, $total])->toBe([$filtre, $role, $attendu[$role]]);
        }
    }
})->with([
    'administrateur puis lecteur' => ['admin', 'viewer'],
    'lecteur puis administrateur' => ['viewer', 'admin'],
]);

test('les filtres de liens trouvent l adresse là où la liste la trouve', function (string $avant, string $apres) {
    plMedia($this->ws, 'ZZ Texte', [
        'chaine_youtube' => $avant . 'https://www.youtube.com/@zz-texte' . $apres,
        'linkedin' => $avant . 'https://www.linkedin.com/in/zz-texte' . $apres,
    ]);

    expect(plListe($this)['ZZ Texte']['liens_publies']['chaine_youtube'])->toBe('https://www.youtube.com/@zz-texte')
        ->and(array_keys(plListe($this, 'filter[youtube]=true')))->toBe(['ZZ Texte'])
        ->and(array_keys(plListe($this, 'filter[linkedin]=true')))->toBe(['ZZ Texte']);
})->with([
    'texte avant' => ['Notre page : ', ''],
    'après une virgule' => ['https://exemple.fr/a,', ''],
    'après un point-virgule' => ['https://exemple.fr/a;', ''],
    'après une barre verticale' => ['https://exemple.fr/a|', ''],
    'plusieurs adresses' => ['https://exemple.fr/a ', ' https://exemple.fr/b'],
    'sur une autre ligne' => ["voir\n", "\nmerci"],
]);

test('un domaine piégé au milieu d un texte n est retenu ni par la liste ni par les filtres', function (string $youtube, string $linkedin) {
    plMedia($this->ws, 'ZZ Piege', ['chaine_youtube' => $youtube, 'linkedin' => $linkedin]);

    expect(plListe($this)['ZZ Piege']['liens_publies'])->toBe(PL_AUCUN)
        ->and(plListe($this, 'filter[youtube]=true'))->toBe([])
        ->and(plListe($this, 'filter[linkedin]=true'))->toBe([]);
})->with([
    'suffixe trompeur' => ['voir https://youtube.com.exemple.fr/@zz', 'voir https://linkedin.com.exemple.fr/in/zz'],
    'préfixe trompeur' => ['a, https://fauxyoutube.com/@zz', 'a, https://fauxlinkedin.com/in/zz'],
    'adresse dans une autre' => ['voir https://exemple.fr/?u=https://youtube.com/@zz', 'voir https://exemple.fr/https://linkedin.com/in/zz'],
    'collée à un mot' => ['voirhttps://youtube.com/@zz', 'voirhttps://linkedin.com/in/zz'],
    'barre inversée après l hôte' => ['voir https://youtube.com/\\zz', 'voir https://linkedin.com/in/\\zz'],
]);

test('la liste dit si les liens sont masqués pour le compte, sans rien dire podcast par podcast', function () {
    plMedia($this->ws, 'ZZ Avec', plLiens('avec'));
    plMedia($this->ws, 'ZZ Sans');
    $this->getJson('/api/v1/media')->assertOk()->assertJsonPath('meta.liens_masques', false);

    $this->actingAs(plCompte($this->ws, 'viewer'));
    $this->getJson('/api/v1/media?filter[media_type]=podcast')->assertOk()->assertJsonPath('meta.liens_masques', true);
    $lignes = plListe($this);
    expect($lignes['ZZ Avec']['liens_publies'])->toBe($lignes['ZZ Sans']['liens_publies']);
});
