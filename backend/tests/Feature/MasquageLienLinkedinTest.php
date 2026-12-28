<?php

/** Le lien LinkedIn d'une PERSONNE suit la règle de son adresse e-mail : même droit (`contacts.view_pii`), aux mêmes endroits. Données fictives. */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ScraperRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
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

test('fiche d une federation : les canaux suivent la regle commune ; qui a le droit les lit tels quels', function () {
    $profils = ['https://www.linkedin.com/pub/zz-mll-a/1/2', 'https://www.linkedin.com/sales/lead/zz-mll-b,NAME', 'https://lnkd.in/zz-mll-c', 'linkedin.com%2Fin%2Fzz-mll-d', 'https://fr.linkedin.com/in/zz-mll-e',
        'https://www.linkedin.com/posts/zz-mll-f_titre-activity-1', 'zz-mll-nu'];
    $canaux = ['linkedin' => [MLL_PAGE, ...$profils], 'sites' => ['https://zz-ordinaire.example.test', 'https://www.linkedin.com/profile/view?id=zz-mll-g']];
    DB::table('companies')->where('id', $this->entreprise)->update(['signals' => json_encode(['contact_channels' => $canaux])]);

    $this->actingAs(mllCompte($this->ws, 'operator'));
    expect($this->getJson("/api/v1/federations/{$this->entreprise}")->assertOk()->json('canaux'))->toMatchArray($canaux);
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    $r = $this->getJson("/api/v1/federations/{$this->entreprise}")->assertOk();
    expect($r->json('canaux.linkedin'))->toBe([MLL_PAGE])->and($r->json('canaux.sites'))->toBe(['https://zz-ordinaire.example.test'])->and((string) $r->getContent())->not->toContain('zz-mll');
});

test('formes rares : publication, article et identifiant nu dans une liste sont masques ; les publications d une page restent', function (array $annexe) {
    $annexe += ['page' => MLL_PAGE . 'posts/', 'mots' => ['zz-ordinaire']];
    DB::table('contacts')->where('id', $this->libre)->update(['metadata' => json_encode($annexe)]);
    DB::table('business_events')->insert(['workspace_id' => $this->ws, 'action' => 'zz.essai', 'resource_type' => 'contact', 'resource_id' => '1', 'context' => json_encode($annexe)]);
    foreach (['owner' => true, 'viewer' => false] as $role => $voit) {
        $this->actingAs(mllCompte($this->ws, $role, 'audit.view'));
        foreach (["/contacts/{$this->libre}" => 'metadata', '/crm/journal' => 'data.0.details'] as $url => $cle) {
            $lu = $this->getJson('/api/v1' . $url)->assertOk()->json($cle);
            expect(str_contains((string) json_encode($lu), 'zz-mll'))->toBe($voit, "{$role} {$url}")->and($lu)->toMatchArray($voit ? $annexe : ['page' => MLL_PAGE . 'posts/', 'mots' => ['zz-ordinaire']]);
        }
    }
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    expect(json_encode(MasquageCoordonnees::masquerTableauSiRequis(['attributes' => $annexe])))->not->toContain('zz-mll');
})->with([
    'publication' => [['vu' => 'https://www.linkedin.com/posts/zz-mll-a_un-titre-activity-712-x?utm=1']],
    'article' => [['vu' => 'https://fr.linkedin.com/pulse/un-titre-zz-mll-b-x1y2/']],
    'articles d un auteur' => [['vu' => 'https://www.linkedin.com/today/author/zz-mll-c']],
    'identifiants nus en liste' => [['linkedin' => ['zz-mll-d', 'zz-mll-e']]],
    'liste sous une autre casse' => [['reseaux' => ['LinkedIn' => ['zz-mll-f']]]],
]);

test('listes, fiches et journaux qui rendent un texte ou un lien suivent la meme regle', function () {
    $lien = 'https://www.linkedin.com/in/zz-mll-texte';
    $activite = fn (string $type, int $id, string $genre, array $plus = []) => DB::table('activities')->insert($plus + ['workspace_id' => $this->ws, 'subject_type' => $type, 'subject_id' => $id, 'type' => $genre, 'kind' => $genre,
        'title' => "Vu {$lien}", 'content' => "Note {$lien}", 'occurred_at' => now()]);
    $activite('journalist', $this->journaliste, 'press_reply');
    $activite('media', $this->media, 'press_reply');
    $activite('company', $this->entreprise, 'task', ['payload' => json_encode(['contexte' => $lien])]);
    $evenement = (int) DB::table('events')->insertGetId(['workspace_id' => $this->ws, 'external_ref' => 'zz-salon', 'nom' => 'ZZ SALON', 'type' => 'salon', 'source_url' => $lien, 'lien_evenement' => $lien, 'lien_inscription' => 'https://zz-ordinaire.example.test/', 'notes' => "Note {$lien}"]);
    $campagne = (int) DB::table('scraping_campaigns')->insertGetId(['workspace_id' => $this->ws, 'created_by' => mllCompte($this->ws, 'owner')->id, 'name' => 'ZZ', 'description' => "Vu {$lien}", 'paused_reason' => "Vu {$lien}"]);
    $passage = (int) DB::table('scraper_runs')->insertGetId(['workspace_id' => $this->ws, 'campaign_id' => $campagne, 'source' => 'zz', 'status' => 'failed', 'error' => "Refus {$lien}", 'request_payload' => json_encode(['url' => $lien])]);
    DB::table('media')->where('id', $this->media)->update(['email' => 'zz-mll-redac@exemple.test']);
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => 'SANS MEDIA', 'media_raw' => 'ZZ GAZETTE']);
    $urls = ["/journalists/{$this->journaliste}", "/media/{$this->media}", '/presse/envois', "/companies/{$this->entreprise}/taches", '/crm/taches', "/evenements/{$evenement}",
        '/scraper-runs', "/scraper-runs/{$passage}", '/campaigns', "/campaigns/{$campagne}", "/campaigns/{$campagne}/stats", '/journalists/rattachement'];
    foreach (['operator' => true, 'viewer' => false] as $role => $voit) {
        $this->actingAs(mllCompte($this->ws, $role));
        $visibles = array_values(array_filter($urls, fn (string $url): bool => str_contains((string) $this->getJson('/api/v1' . $url)->assertOk()->getContent(), str_ends_with($url, 'rattachement') ? 'zz-mll-redac' : 'zz-mll-texte')));
        expect($visibles)->toBe($voit ? $urls : [], $role);
    }
    // Un modèle pas encore relu en base : son JSON porte des barres échappées.
    expect(MasquageCoordonnees::masquerSiRequis(new ScraperRun(['request_payload' => ['url' => $lien]]))->request_payload)->toBe(['url' => MasquageCoordonnees::PROFIL_MASQUE]);
    expect($this->getJson("/api/v1/evenements/{$evenement}")->json())->toMatchArray(['lien_evenement' => null, 'lien_inscription' => 'https://zz-ordinaire.example.test/', 'notes' => 'Note linkedin.com/in/***']);
});

test('annuler ou relancer un passage repond selon la meme regle', function () {
    $lien = 'https://www.linkedin.com/in/zz-mll-geste';
    Queue::fake(); // seul un passage qu'une tâche sait refaire se relance
    $passage = fn (string $statut): int => (int) DB::table('scraper_runs')->insertGetId(['workspace_id' => $this->ws, 'source' => 'insee', 'status' => $statut, 'error' => "Refus {$lien}", 'request_payload' => json_encode(['url' => $lien, 'type' => 'coverage_launch', 'department' => '69'])]);
    foreach (['operator' => true, 'viewer' => false] as $role => $voit) {
        $this->actingAs(mllCompte($this->ws, $role, 'scraping.run'));
        foreach ([$this->postJson('/api/v1/scraper-runs/' . $passage('pending') . '/cancel')->assertOk(), $this->postJson('/api/v1/scraper-runs/' . $passage('failed') . '/retry')->assertCreated()] as $r) {
            expect($r->json('request_payload.url'))->toBe($voit ? $lien : MasquageCoordonnees::PROFIL_MASQUE, $role);
        }
    }
    // La base garde la valeur, le passage relancé compris.
    expect(DB::table('scraper_runs')->pluck('request_payload')->filter(fn (string $j): bool => ! str_contains($j, 'zz-mll-geste'))->all())->toBe([]);
});

test('ligne brute : une colonne JSON reste lisible une fois masquee, identifiant nu compris', function () {
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    $lire = fn (string $json): string => MasquageCoordonnees::masquerSiRequis((object) ['charge' => $json])->charge;
    $lu = $lire((string) json_encode(['linkedin' => ['zz-mll-nu'], 'note' => 'dit "https://www.linkedin.com/in/zz-mll-cite" hier']));
    expect(json_decode($lu, true))->toBe(['linkedin' => [MasquageCoordonnees::PROFIL_MASQUE], 'note' => 'dit "' . MasquageCoordonnees::PROFIL_MASQUE . '" hier'])
        ->and($lire('{"vide": {}, "n": 1.0}'))->toBe('{"vide": {}, "n": 1.0}');
});

test('ligne brute : cles relues, nombres et objets vides conserves, jamais de reponse vide', function (string $json, string $attendu) {
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    expect(MasquageCoordonnees::masquerSiRequis((object) ['charge' => $json])->charge)->toBe($attendu);
})->with([
    'objet vide et 1.0' => ['{"linkedin":"zz-mll-nu","vide":{},"liste":[],"n":1.0}', '{"linkedin":"linkedin.com/in/***","vide":{},"liste":[],"n":1.0}'],
    'cle, deux fois le meme masque' => ['{"lnkd.in/zz-mll-a":1,"lnkd.in/zz-mll-b":2}', '{"linkedin.com/in/***":1,"linkedin.com/in/*** (2)":2}'],
    'nombre hors limites' => ['{"n":1e999,"linkedin":["zz-mll-nu"]}', '{"n":null,"linkedin":["linkedin.com/in/***"]}'],
    'nombre hors limites, rien a masquer' => ['{"n": 1e999}', '{"n": 1e999}'],
    'liste a cles numeriques' => ['{"linkedin":{"1":"zz-mll-nu"}}', '{"linkedin":{"1":"linkedin.com/in/***"}}'],
    'texte entre guillemets' => ['"vu sur https://lnkd.in/zz-mll-a"', '"vu sur linkedin.com/in/***"'],
    'cle que PHP ne lit pas en objet' => ['{"\u0000a":{"linkedin":["zz-mll-nu"],"n":1.0}}', '{"\u0000a":{"linkedin":["linkedin.com/in/***"],"n":1.0}}'],
]);

test('modele : un identifiant nu est masque dans toute colonne JSON, le reste ne bouge pas', function () {
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    $passage = MasquageCoordonnees::masquerSiRequis(new ScraperRun(['source' => 'zz', 'request_payload' => ['linkedin' => ['zz-mll-nu'], 'n' => 2], 'response_payload' => ['mots' => ['zz-ordinaire']]]));
    expect($passage->request_payload)->toBe(['linkedin' => [MasquageCoordonnees::PROFIL_MASQUE], 'n' => 2])->and($passage->response_payload)->toBe(['mots' => ['zz-ordinaire']])->and($passage->source)->toBe('zz');
});

test('un lien que le motif abandonne est masque, pas rendu', function () {
    $this->actingAs(mllCompte($this->ws, 'viewer'));
    $lien = 'https://www.linkedin.com' . str_repeat('/', 20_000) . 'zz-mll';
    expect(MasquageCoordonnees::masquerSiRequis((object) ['url' => $lien])->url)->toBeNull()->and(MasquageCoordonnees::masquerTableauSiRequis(['url' => $lien])['url'])->toBeNull();
});

test('recherche des collectes : un lien masque ne se cherche pas ; un mot ordinaire, si, et « % » n est pas un joker', function () {
    foreach (['Vu https://www.linkedin.com/in/zz-mll-cherche', 'zz-ordinaire'] as $i => $texte) {
        DB::table('scraping_campaigns')->insert(['workspace_id' => $this->ws, 'created_by' => mllCompte($this->ws, 'owner')->id, 'name' => "ZZ {$i}", 'description' => $texte]);
    }
    DB::table('scraping_campaigns')->insert(['workspace_id' => $this->ws, 'created_by' => mllCompte($this->ws, 'owner')->id, 'name' => 'Nom https://lnkd.in/zz-mll-cherche']);
    foreach (['owner' => 2, 'viewer' => 0] as $role => $trouves) {
        $this->actingAs(mllCompte($this->ws, $role));
        foreach (['mll-cherche' => $trouves, ' zz-ordinaire ' => 1, 'zz%ordinaire' => 0] as $mot => $attendus) {
            expect($this->getJson('/api/v1/campaigns?' . http_build_query(['search' => $mot]))->assertOk()->json('meta.total'))->toBe($attendus, "{$role} {$mot}");
        }
    }
});

test('un tres long texte sans espace se lit en temps lineaire, et un lien y est encore masque', function (string $motif) {
    $debut = hrtime(true);
    $lu = MasquageCoordonnees::sansProfil(str_repeat($motif, intdiv(100_000, strlen($motif))) . '%2Ffr.linkedin.com/in/zz-mll-loin');
    expect((hrtime(true) - $debut) / 1e9)->toBeLessThan(1.0)->and($lu)->not->toContain('zz-mll');
})->with(['lettres' => ['a'], 'points' => ['a.'], 'tirets' => ['-'], 'domaine' => ['linkedin.com/m/']]);
