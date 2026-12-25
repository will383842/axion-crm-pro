<?php

/** Le lien LinkedIn d'une PERSONNE suit la règle de son adresse e-mail : même droit (`contacts.view_pii`), aux mêmes endroits. Données fictives. */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Models\Workspace;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MLL_PAGE = 'https://www.linkedin.com/company/zz-societe/';

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-mll', 'name' => 'WS', 'settings' => []])->id;
    $this->entreprise = Company::create(['workspace_id' => $this->ws, 'siren' => '123456789', 'denomination' => 'ZZ SOCIETE', 'linkedin_url' => MLL_PAGE, 'signals' => [], 'metadata' => []])->id;
    $creer = fn (string $nom, ?string $lien): int => (int) Contact::create(['workspace_id' => $this->ws, 'company_id' => $this->entreprise, 'last_name' => $nom,
        'email' => strtolower($nom) . '@mll.example.test', 'linkedin_url' => $lien, 'sources' => [], 'metadata' => []])->id;
    $this->libre = $creer('Libre', 'https://www.linkedin.com/in/zz-mll-libre/');
    $this->oppose = $creer('Oppose', 'https://www.linkedin.com/in/zz-mll-oppose/');
    $this->sans = $creer('Sans', null);
    WorkspaceContext::run($this->ws, fn () => (new RegistreOppositionLinkedin)->inscrire($this->ws, 'zz-mll-oppose', 'opposition fictive', 'test', 'manuel'));
    DB::table('federations')->insert(['company_id' => $this->entreprise, 'workspace_id' => $this->ws, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'email_verifie']);
    $this->media = (int) DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ GAZETTE', 'media_type' => 'presse_quotidien']);
    $this->journaliste = (int) DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'media_id' => $this->media, 'first_name' => 'Julie', 'last_name' => 'MARTIN', 'email' => 'presse@mll.example.test', 'linkedin_slug' => 'zz-mll-presse']);
});

function mllCompte(string $ws, string $role, string ...$droits): User
{
    $u = accorderLectureEspace(User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.invalid', 'name' => 'U',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]));
    $u->assignRole($role);
    OriginesJeu::rattacher($u, $ws, $role);
    setPermissionsTeamId($ws);
    $u->givePermissionTo($droits);

    return $u;
}

/** @return array<string, array<int, array<string, mixed>>> les personnes de chaque réponse, par identifiant */
function mllPersonnes(TestCase $t): array
{
    $lire = static fn (string $url, string $cle): array => array_column((array) $t->getJson('/api/v1' . $url)->assertOk()->json($cle), null, 'id');

    return ['liste' => $lire('/contacts', 'data'), 'entreprise' => $lire("/companies/{$t->entreprise}", 'contacts'), 'federation' => $lire("/federations/{$t->entreprise}", 'contacts'),
        'fiche' => [$t->libre => $t->getJson("/api/v1/contacts/{$t->libre}")->assertOk()->json(), $t->oppose => $t->getJson("/api/v1/contacts/{$t->oppose}")->assertOk()->json()]];
}

test('un role qui voit l adresse voit le lien, tel quel et sans drapeau', function (string $role) {
    $this->actingAs(mllCompte($this->ws, $role));
    foreach (mllPersonnes($this) as $ou => $p) {
        expect($p[$this->libre]['email'])->toBe('libre@mll.example.test', $ou)->and($p[$this->libre]['linkedin_url'])->toBe('https://www.linkedin.com/in/zz-mll-libre/', $ou)
            ->and($p[$this->libre])->not->toHaveKey('linkedin_masque');
    }
    expect($this->getJson("/api/v1/journalists/{$this->journaliste}")->json('data.linkedin_slug'))->toBe('zz-mll-presse')
        ->and($this->getJson("/api/v1/media/{$this->media}")->json('data.journalists.0.linkedin_slug'))->toBe('zz-mll-presse');
})->with(['owner', 'admin', 'operator']);

test('la lecture seule recoit « masque », pareil pour une personne opposee, et rien pour qui n a pas de lien', function () {
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    foreach (mllPersonnes($this) as $ou => $p) {
        foreach ([$this->libre, $this->oppose] as $id) {
            expect($p[$id]['email'])->toContain('***')->and($p[$id]['linkedin_url'])->toBeNull($ou)->and($p[$id]['linkedin_masque'] ?? null)->toBeTrue($ou);
        }
        expect($p[$this->sans] ?? [])->not->toHaveKey('linkedin_masque');
    }
    foreach (["/journalists/{$this->journaliste}" => 'data', "/media/{$this->media}" => 'data.journalists.0', '/journalists' => 'data.0'] as $url => $cle) {
        $r = $this->getJson('/api/v1' . $url)->assertOk();
        expect($r->json("{$cle}.linkedin_slug"))->toBeNull()->and($r->json("{$cle}.linkedin_masque"))->toBeTrue($url)->and((string) $r->getContent())->not->toContain('zz-mll');
    }
    // Masqué dans la réponse, intact en base ; la file LinkedIn reste au propriétaire.
    expect(Contact::find($this->libre)->linkedin_url)->toContain('zz-mll-libre');
    config(['prospection_linkedin.active' => true]);
    $this->getJson('/api/v1/prospection-linkedin/file')->assertForbidden();
});

test('la page LinkedIn de l entreprise reste visible ; le profil d une personne a sa place, non', function () {
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    foreach (["/companies/{$this->entreprise}", "/federations/{$this->entreprise}"] as $url) {
        expect($this->getJson('/api/v1' . $url)->json('linkedin_url'))->toBe(MLL_PAGE, $url);
    }
    Company::whereKey($this->entreprise)->update(['linkedin_url' => 'https://www.linkedin.com/in/zz-mll-gerant']);
    foreach (["/companies/{$this->entreprise}", "/federations/{$this->entreprise}"] as $url) {
        expect($this->getJson('/api/v1' . $url)->json())->toMatchArray(['linkedin_url' => null, 'linkedin_masque' => true]);
    }
});

test('une ecriture ne rend pas le lien a qui ne voit pas les adresses', function () {
    $this->actingAs(mllCompte($this->ws, 'viewer', 'companies.update', 'companies.create'));
    $reponses = [
        $this->patchJson("/api/v1/crm/contacts/{$this->libre}", ['fonction' => 'Gérante'])->assertOk(),
        $this->patchJson("/api/v1/journalists/{$this->journaliste}", ['beat' => 'economie'])->assertOk(),
        $this->postJson('/api/v1/journalists', ['last_name' => 'NOUVELLE', 'email' => 'nouvelle@mll.example.test', 'linkedin_url' => 'https://www.linkedin.com/in/zz-mll-nouvelle'])->assertCreated(),
    ];
    foreach ($reponses as $r) {
        expect($r->json('data.linkedin_masque'))->toBeTrue()->and($r->json('data.email'))->toContain('***')->and((string) $r->getContent())->not->toContain('zz-mll');
    }
    expect(DB::table('journalists')->where('last_name', 'NOUVELLE')->value('linkedin_slug'))->toBe('zz-mll-nouvelle');
});

test('prospects, propositions, recherche et journal : le profil est masque sans le droit, rendu avec', function () {
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'domaine' => 'annuaire.exemple.test']);
    [$a, $b] = [(string) Str::uuid(), (string) Str::uuid()];
    foreach ([$a => 'un', $b => 'deux'] as $id => $n) {
        $page = ['workspace_id' => $this->ws, 'site_id' => $site, 'url' => "https://www.linkedin.com/in/zz-mll-{$n}"];
        DB::table('commerciaux_collectes')->insert($page + ['id' => $id, 'moteur' => 'http', 'nom' => "ZZ AGENT {$n}"]);
        DB::table('commerciaux_collectes_sources')->insert($page + ['id' => $source = (string) Str::uuid(), 'commercial_id' => $id]);
        DB::table('commerciaux_collectes_valeurs')->insert(['workspace_id' => $this->ws, 'commercial_id' => $id, 'champ' => 'nom', 'valeur' => "ZZ AGENT {$n}", 'origine' => 'collecte', 'source_id' => $source]);
    }
    DB::table('commerciaux_collectes_propositions')->insert(['workspace_id' => $this->ws, 'type' => 'fusion', 'commercial_id' => $a, 'autre_id' => $b, 'motif' => 'meme_nom_code_postal']);
    DB::table('business_events')->insert(['workspace_id' => $this->ws, 'action' => 'zz.essai', 'resource_type' => 'contact', 'resource_id' => '1', 'context' => json_encode(['note' => 'vu sur https://fr.linkedin.com/in/zz-mll-note?x=1 hier'])]);
    $lectures = ["/prospects-apporteurs/{$a}", '/prospects-apporteurs', '/prospects-apporteurs/propositions', '/search?q=AGENT', '/crm/journal'];

    foreach (['owner' => true, 'viewer' => false] as $role => $voit) {
        $this->actingAs(mllCompte($this->ws, $role, 'audit.view'));
        foreach ($lectures as $url) {
            $corps = (string) $this->getJson('/api/v1' . $url)->assertOk()->getContent();
            expect(str_contains($corps, 'zz-mll-'))->toBe($voit, "{$role} {$url}");
        }
    }
    expect($this->getJson('/api/v1/crm/journal')->json('data.0.details.note'))->toBe('vu sur linkedin.com/in/*** hier');
});

test('donnees annexes : aucune forme de lien de personne ne sort sans le droit, colonne socials comprise ; la page d une entreprise reste', function () {
    $formes = ['https://www.linkedin.com/profile/view?id=zz-mll-a', 'https://www.linkedin.com/sales/lead/zz-mll-b,NAME', 'https://www.linkedin.com/mwlite/in/zz-mll-c', 'linkedin.com:443/comm/in/zz-mll-d',
        'https://exemple.test/?u=https%3A%2F%2Ffr.linkedin.com%2Fin%2Fzz-mll-e', 'https://www.linkedin.com/talent/profile/zz-mll-f', 'https://lnkd.in/zz-mll-g', 'https://fr.linkedin.com/pub/zz-mll-h/1/2'];
    $annexes = json_encode(['vus' => $formes, 'linkedin' => 'zz-mll-nu', 'profil' => ['linkedin_slug' => 'zz-mll-slug'], 'page' => MLL_PAGE]);
    $canaux = json_encode(['linkedin' => 'zz-mll-nu', 'contact_channels' => ['emails' => ['zz-mll-redac@exemple.test'], 'phones' => ['0100000099']], 'page' => MLL_PAGE]);
    DB::table('contacts')->where('id', $this->libre)->update(['metadata' => $annexes, 'sources' => $annexes]);
    DB::table('companies')->where('id', $this->entreprise)->update(['signals' => $annexes, 'metadata' => $annexes]);
    DB::table('journalists')->update(['socials' => $annexes]);
    DB::table('media')->where('id', $this->media)->update(['socials' => $canaux]);

    foreach (['viewer' => false, 'operator' => true] as $role => $voit) {
        $this->actingAs(mllCompte($this->ws, $role));
        foreach (["/contacts/{$this->libre}", "/companies/{$this->entreprise}", '/journalists', "/journalists/{$this->journaliste}", '/media', "/media/{$this->media}"] as $url) {
            $corps = str_replace('\/', '/', (string) $this->getJson('/api/v1' . $url)->assertOk()->getContent());
            expect(str_contains($corps, 'zz-mll-'))->toBe($voit, "{$role} {$url}")->and($corps)->toContain(MLL_PAGE);
            expect(! $voit && str_contains($corps, '0100000099'))->toBeFalse("{$role} {$url}");
        }
    }
    // Les deux autres portes : ligne brute et tableau projeté.
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    $ligne = MasquageCoordonnees::masquerSiRequis(DB::table('journalists')->where('id', $this->journaliste)->first(['last_name', 'socials']));
    expect($ligne->socials)->not->toContain('zz-mll')->and(json_encode(MasquageCoordonnees::masquerTableauSiRequis(['socials' => $annexes])))->not->toContain('zz-mll');
});

test('un lien masque renvoye a l API est refuse, et rien ne change', function () {
    $this->actingAs(mllCompte($this->ws, 'owner'));
    foreach (['https://' . MasquageCoordonnees::PROFIL_MASQUE, 'https://www.linkedin.com/in/%2A%2A%2A/'] as $masque) {
        $this->putJson("/api/v1/companies/{$this->entreprise}", ['linkedin_url' => $masque])->assertStatus(422)->assertJsonValidationErrors('linkedin_url');
        $this->patchJson("/api/v1/journalists/{$this->journaliste}", ['linkedin_url' => $masque])->assertStatus(422);
        $this->postJson('/api/v1/journalists', ['last_name' => 'MASQUE', 'linkedin_url' => $masque])->assertStatus(422);
    }
    expect(Company::find($this->entreprise)->linkedin_url)->toBe(MLL_PAGE)->and(DB::table('journalists')->pluck('linkedin_slug')->all())->toBe(['zz-mll-presse']);
    $this->putJson("/api/v1/companies/{$this->entreprise}", ['linkedin_url' => MLL_PAGE])->assertOk();
});

test('journal : un texte qui porte a la fois une adresse et un lien ne laisse sortir ni l une ni l autre', function (string $note) {
    DB::table('business_events')->insert(['workspace_id' => $this->ws, 'action' => 'zz.essai', 'resource_type' => 'contact', 'resource_id' => '1', 'context' => json_encode(['note' => $note])]);
    $this->actingAs(mllCompte($this->ws, 'viewer', 'audit.view'));
    expect($this->getJson('/api/v1/crm/journal')->assertOk()->json('data.0.details.note'))->toBeString()->not->toContain('zz-mll')->not->toContain('zz.adresse');
})->with(['lien après' => ['zz.adresse@exemple.test vu sur https://www.linkedin.com/in/zz-mll-note'], 'lien avant' => ['https://www.linkedin.com/in/zz-mll-note puis zz.adresse@exemple.test'],
    'adresse dans le lien' => ['zz.adresse@exemple.test https://www.linkedin.com/in/zz-mll-note?de=zz.adresse@exemple.test']]);

test('recherche des prospects : un lien masque ne se cherche pas plus qu un telephone ; une page ordinaire, si', function () {
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'domaine' => 'annuaire.exemple.test']);
    foreach (['https://www.linkedin.com/in/zz-mll-cherche', 'https://annuaire.exemple.test/zz-ordinaire'] as $i => $url) {
        DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'site_id' => $site, 'url' => $url, 'moteur' => 'http', 'nom' => "ZZ AGENT {$i}"]);
    }
    foreach (['owner' => 1, 'viewer' => 0] as $role => $trouves) {
        $this->actingAs(mllCompte($this->ws, $role));
        foreach (['mll-cherche' => $trouves, 'zz-ordinaire' => 1] as $mot => $attendus) {
            expect($this->getJson("/api/v1/prospects-apporteurs?q={$mot}")->assertOk()->json('total'))->toBe($attendus, "{$role} {$mot}")
                ->and(substr_count((string) $this->getJson("/api/v1/search?q={$mot}")->assertOk()->getContent(), 'ZZ AGENT'))->toBe($attendus, "{$role} {$mot}");
        }
    }
});
