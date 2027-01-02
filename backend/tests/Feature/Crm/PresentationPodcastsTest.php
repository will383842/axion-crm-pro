<?php

/** Lot 4b — les podcasts avec `vue=fiches` : contacts publiés, nombres des cases, e-mail publié, recherche par animateur. Données FICTIVES. */

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-pp', 'name' => 'Espace', 'settings' => []])->id;
    $this->actingAs(ppActeur($this->espace, 'admin'));
});

afterEach(fn () => Carbon::setTestNow());

function ppActeur(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => password_hash('MotDePasseDeTest2027!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/** @param array<string, mixed> $releve */
function ppPodcast(string $espace, string $nom, array $releve = []): int
{
    $id = (int) DB::table('media')->insertGetId(['workspace_id' => $espace, 'name' => $nom, 'media_type' => 'podcast',
        'source' => 'saisie', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('media_podcasts')->insert($releve + ['workspace_id' => $espace, 'media_id' => $id, 'releve_le' => '2027-01-01',
        'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function ppOpposer(string $adresse): void
{
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', $adresse), 'scope' => 'business', 'source' => 'site', 'created_at' => now()]);
}

function ppUrl(string $suite): string
{
    return "/api/v1/media?vue=fiches&filter[media_type]=podcast&per_page=100{$suite}";
}

/** @return list<string> */
function ppNoms(string $suite = ''): array
{
    return collect(test()->getJson(ppUrl($suite))->assertOk()->json('data'))->pluck('name')->all();
}

it('rend les liens publiés et un e-mail « à demander », jamais l’adresse', function () {
    ppPodcast($this->espace, 'ZZ Libre', ['podcasteur' => 'Camille Exemple', 'email' => 'camille@zz.example.test',
        'chaine_youtube' => 'https://www.youtube.com/@zz-libre', 'linkedin_a_verifier' => 'https://www.linkedin.com/in/zz-camille',
        'presentation' => 'Écrivez à camille@zz.example.test']);
    ppPodcast($this->espace, 'ZZ Vide');
    $reponse = $this->getJson(ppUrl(''))->assertOk();
    $lignes = collect($reponse->json('data'))->keyBy('name');
    expect($lignes['ZZ Libre']['canaux'])->toBe([
        'youtube' => ['etat' => 'ouvert', 'valeur' => 'https://www.youtube.com/@zz-libre'],
        'linkedin' => ['etat' => 'ouvert', 'valeur' => 'https://www.linkedin.com/in/zz-camille', 'a_verifier' => true],
        'email' => ['etat' => 'a_demander'],
    ])->and($lignes['ZZ Libre']['animateur'])->toBe('Camille Exemple')
        ->and($lignes['ZZ Libre'])->not->toHaveKey('liens_publies')
        ->and($lignes['ZZ Vide']['canaux']['email'])->toBe(['etat' => 'absent'])
        ->and($reponse->getContent())->not->toContain('camille@zz.example.test');
});

it('ne met nulle part les contacts d’un podcast dont une adresse est opposée', function () {
    ppPodcast($this->espace, 'ZZ Opposé', ['podcasteur' => 'Dominique Refus', 'email' => 'stop@zz.example.test',
        'chaine_youtube' => 'https://www.youtube.com/@zz-refus', 'linkedin' => 'https://www.linkedin.com/in/zz-refus']);
    ppOpposer('stop@zz.example.test');
    $reponse = $this->getJson(ppUrl(''))->assertOk();
    expect($reponse->json('data.0.canaux'))->toBe(['youtube' => ['etat' => 'oppose'], 'linkedin' => ['etat' => 'oppose'], 'email' => ['etat' => 'oppose']])
        ->and($reponse->json('data.0.animateur'))->toBeNull()
        ->and($reponse->getContent())->not->toContain('stop@zz')->not->toContain('zz-refus')->not->toContain('Dominique');
});

it('« e-mail » lit l’adresse publiée, sans les fermées, à l’écran comme à l’export', function () {
    ppPodcast($this->espace, 'ZZ Libre', ['email' => 'libre@zz.example.test']);
    ppPodcast($this->espace, 'ZZ Opposé', ['email' => 'stop@zz.example.test']);
    $autre = ppPodcast($this->espace, 'ZZ Sans');
    DB::table('media')->where('id', $autre)->update(['email' => 'redaction@zz.example.test']);
    ppOpposer('stop@zz.example.test');
    expect(ppNoms('&filter[coordonnee]=email'))->toBe(['ZZ Libre']);
    $csv = $this->get('/api/v1/media/export?filter[media_type]=podcast&filter[coordonnee]=email')->assertOk()->streamedContent();
    expect($csv)->toContain('ZZ Libre')->not->toContain('ZZ Opposé')->not->toContain('ZZ Sans')->not->toContain('libre@zz');
});

it('cherche par le nom du podcast ou de l’animateur, sans trahir un animateur qui a refusé', function () {
    ppPodcast($this->espace, 'ZZ Atelier', ['podcasteur' => 'Élise Témoin']);
    ppPodcast($this->espace, 'ZZ Chantier', ['podcasteur' => 'Élise Témoin', 'email' => 'stop@zz.example.test']);
    ppPodcast($this->espace, 'ZZ Temoin du matin', ['podcasteur' => 'Autre Personne', 'email' => 'stop@zz.example.test']);
    ppOpposer('stop@zz.example.test');
    expect(ppNoms('&filter[nom]=temoin'))->toBe(['ZZ Atelier', 'ZZ Temoin du matin']);
    $csv = $this->get('/api/v1/media/export?filter[media_type]=podcast&filter[nom]=temoin')->assertOk()->streamedContent();
    expect($csv)->toContain('ZZ Atelier')->not->toContain('ZZ Chantier');
    // Compte limité : le nom du podcast seul est cherché.
    $this->actingAs(ppActeur($this->espace, 'viewer'));
    expect(ppNoms('&filter[nom]=temoin'))->toBe(['ZZ Temoin du matin']);
});

it('donne pour chaque case le total de la liste ouverte sur cette case', function () {
    ppPodcast($this->espace, 'ZZ Neuf vidéo', ['nouveau' => 'oui', 'video' => 'oui']);
    ppPodcast($this->espace, 'ZZ Neuf audio', ['nouveau' => 'oui', 'format' => 'audio']);
    ppPodcast($this->espace, 'ZZ Vidéo', ['nouveau' => 'non', 'format' => 'les_deux']);
    ppPodcast($this->espace, 'ZZ À vérifier', ['video' => 'a_verifier', 'format' => 'video']);
    ppPodcast($this->espace, 'ZZ Rien');
    $nombres = $this->getJson('/api/v1/media/stats?vue=fiches&filter[media_type]=podcast')->assertOk()->json('podcasts');
    expect($nombres)->toBe(['nouveaux_video' => 1, 'video' => 2, 'sans_video' => 3, 'nouveaux' => 2, 'tous' => 5]);
    $cases = ['nouveaux_video' => '&filter[nouveau]=oui&filter[video]=1', 'video' => '&filter[video]=1', 'sans_video' => '&filter[video]=0',
        'nouveaux' => '&filter[nouveau]=oui', 'tous' => ''];
    foreach ($cases as $case => $filtres) {
        expect($this->getJson(ppUrl($filtres))->json('meta.total'))->toBe($nombres[$case], $case);
    }
    $this->getJson('/api/v1/media/stats?filter[media_type]=podcast')->assertOk()->assertJsonMissingPath('podcasts');
});

it('fait le même nombre de requêtes pour 1 et pour 50 podcasts', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->getJson(ppUrl('&filter[nom]=zz'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $releve = fn (int $i): array => ['podcasteur' => "Animation {$i}", 'email' => "a{$i}@zz.example.test",
        'linkedin' => "https://www.linkedin.com/in/zz-{$i}", 'chaine_youtube' => "https://www.youtube.com/@zz{$i}"];
    ppPodcast($this->espace, 'ZZ 0', $releve(0));
    $compter();
    $un = $compter();
    for ($i = 1; $i < 50; $i++) {
        ppPodcast($this->espace, "ZZ {$i}", $releve($i));
    }
    expect($compter())->toBe($un);
});

function ppFiche(string $espace, string $siren): int
{
    return (int) DB::table('companies')->insertGetId(['workspace_id' => $espace, 'siren' => $siren, 'denomination' => "ZZ Société {$siren}"]);
}

function ppNePasDemarcher(string $espace, string ...$sirens): void
{
    NePasDemarcher::recevoir($espace, array_map(static fn (string $s): array => ['siren' => $s, 'siret' => null, 'fin_le' => null], array_values($sirens)));
}

it('ferme les trois canaux d’un podcast « ne pas démarcher », par son SIREN ou celui de sa fiche', function () {
    $releve = fn (string $cle): array => ['podcasteur' => "Animation {$cle}", 'email' => "{$cle}@zz.example.test",
        'linkedin' => "https://www.linkedin.com/in/zz-{$cle}", 'chaine_youtube' => "https://www.youtube.com/@zz-{$cle}"];
    $direct = ppPodcast($this->espace, 'ZZ Direct', $releve('direct'));
    $lie = ppPodcast($this->espace, 'ZZ Lié', $releve('lie'));
    $sans = ppPodcast($this->espace, 'ZZ Sans contact');
    ppPodcast($this->espace, 'ZZ Libre', $releve('libre'));
    DB::table('media')->where('id', $direct)->update(['siren' => '999000333']);
    DB::table('media')->where('id', $lie)->update(['company_id' => ppFiche($this->espace, '999000444')]);
    DB::table('media')->where('id', $sans)->update(['siren' => '999000555']);
    ppNePasDemarcher($this->espace, '999000333', '999000444', '999000555');

    $reponse = $this->getJson(ppUrl(''))->assertOk();
    $lignes = collect($reponse->json('data'))->keyBy('name');
    $ferme = ['youtube' => ['etat' => 'oppose'], 'linkedin' => ['etat' => 'oppose'], 'email' => ['etat' => 'oppose']];
    foreach (['ZZ Direct', 'ZZ Lié', 'ZZ Sans contact'] as $nom) {
        expect($lignes[$nom]['canaux'])->toBe($ferme, $nom)->and($lignes[$nom]['animateur'])->toBeNull();
    }
    expect($lignes['ZZ Libre']['canaux']['email'])->toBe(['etat' => 'a_demander'])
        ->and($reponse->getContent())->not->toContain('zz-direct')->not->toContain('zz-lie')->not->toContain('Animation direct')->not->toContain('Animation lie');

    expect(ppNoms('&filter[coordonnee]=email'))->toBe(['ZZ Libre']);
    $csv = $this->get('/api/v1/media/export?filter[media_type]=podcast&filter[coordonnee]=email')->assertOk()->streamedContent();
    expect($csv)->toContain('ZZ Libre')->not->toContain('ZZ Direct')->not->toContain('ZZ Lié');
    // Le nom d’un animateur fermé ne désigne pas son podcast ; le nom du podcast, si.
    expect(ppNoms('&filter[nom]=animation'))->toBe(['ZZ Libre'])->and(ppNoms('&filter[nom]=direct'))->toBe(['ZZ Direct']);
});

it('ferme un podcast dont l’animateur a été retiré de sa fiche', function () {
    $fiche = ppFiche($this->espace, '999000666');
    DB::table('contacts')->insert(['workspace_id' => $this->espace, 'company_id' => $fiche, 'first_name' => 'Claude', 'last_name' => 'Parti',
        'deleted_at' => now()]);
    $id = ppPodcast($this->espace, 'ZZ Retiré', ['podcasteur' => 'Claude Parti', 'email' => 'parti@zz.example.test']);
    DB::table('media')->where('id', $id)->update(['company_id' => $fiche]);
    $reponse = $this->getJson(ppUrl(''))->assertOk();
    expect($reponse->json('data.0.canaux.email'))->toBe(['etat' => 'oppose'])->and($reponse->json('data.0.animateur'))->toBeNull()
        ->and(ppNoms('&filter[coordonnee]=email'))->toBe([]);
});

it('ne dit jamais « ouvert » pour un podcast quand la porte d’export ne peut pas lire', function () {
    $id = ppPodcast($this->espace, 'ZZ Libre', ['email' => 'libre@zz.example.test', 'chaine_youtube' => 'https://www.youtube.com/@zz-libre']);
    DB::table('media')->where('id', $id)->update(['siren' => '999000777']);
    DB::statement('ALTER TABLE entreprises_ne_pas_demarcher RENAME TO entreprises_ne_pas_demarcher_absente');
    $reponse = $this->getJson(ppUrl(''))->assertOk();
    expect($reponse->getContent())->not->toContain('zz-libre')
        ->and($reponse->json('data.0.canaux.email'))->toBe(['etat' => 'inconnu']);
});

it('garde le même nombre de requêtes avec fiches liées, SIREN, quarantaine et animateurs retirés', function (string $suite) {
    $compter = function () use ($suite): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->getJson(ppUrl($suite))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $ajouter = function (int $i): void {
        $fiche = ppFiche($this->espace, (string) (999100000 + $i));
        if ($i % 2 === 1) {
            DB::table('contacts')->insert(['workspace_id' => $this->espace, 'company_id' => $fiche, 'first_name' => 'Animation', 'last_name' => "Numero{$i}",
                'deleted_at' => now()]);
        }
        $id = ppPodcast($this->espace, "ZZ {$i}", ['podcasteur' => "Animation Numero{$i}", 'email' => "a{$i}@zz.example.test",
            'linkedin' => "https://www.linkedin.com/in/zz-{$i}", 'chaine_youtube' => "https://www.youtube.com/@zz{$i}"]);
        DB::table('media')->where('id', $id)->update(['company_id' => $fiche, 'siren' => (string) (999200000 + $i),
            'email' => "r{$i}@zz.example.test", 'phone' => sprintf('01 99 00 02 %02d', $i),
            'website' => "https://zz{$i}.example.test", 'website_method' => 'guessed']);
    };
    // Dès la première mesure : un animateur retiré (fiche contact) et un autre sans fiche contact (registre).
    $ajouter(0);
    $ajouter(1);
    $compter();
    $un = $compter();
    for ($i = 2; $i < 50; $i++) {
        $ajouter($i);
    }
    ppNePasDemarcher($this->espace, '999100002', '999200004');
    expect($compter())->toBe($un);
})->with(['', '&filter[nom]=zz', '&filter[coordonnee]=email']);
