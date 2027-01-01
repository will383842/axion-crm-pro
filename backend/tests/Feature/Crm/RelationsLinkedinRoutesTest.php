<?php

/**
 * Relations LinkedIn (lot A) — les trois routes : contrôle à blanc, import confirmé par l'empreinte du fichier, liste du
 * propriétaire. Personnes et profils entièrement fictifs.
 */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RLR = '/api/v1/crm/relations-linkedin';

beforeEach(function () {
    // La notice est prête : sans elle, l'import réel est fermé (essayé à part, `RelationsLinkedinGestesTest`).
    config([
        'crm.console_v2' => true,
        'notice.responsable' => 'Société Fictive', 'notice.adresse' => '1 rue Fictive', 'notice.contact' => 'contact@example.test', 'notice.valide' => true, 'notice.relations_valide' => true,
    ]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-rlr-a', 'name' => 'Espace RLR', 'settings' => []])->id;
    $this->entreprise = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->ws, 'siren' => '900000801', 'denomination' => 'ZZ Atelier', 'discovery_source' => 'site', 'quality_score' => 0,
        'signals' => '{}', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->owner = rlrActeur($this->ws, 'owner');
    $this->actingAs($this->owner);
});

function rlrActeur(string $ws, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

function rlrContact(string $ws, int $entreprise, string $prenom, string $nom, ?string $lien = null): int
{
    return (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => $prenom, 'last_name' => $nom, 'linkedin_url' => $lien,
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function rlrLigne(int $n, string $prenom, string $nom, string $slug, string $date = '30 Dec 2025'): array
{
    return ['ligne' => $n, 'prenom' => $prenom, 'nom' => $nom, 'url' => $slug === '' ? '' : "https://www.linkedin.com/in/{$slug}", 'date' => $date];
}

/** Deux nouvelles, une déjà au CRM, une à vérifier. @return list<array<string, mixed>> */
function rlrFichier(): array
{
    return [rlrLigne(2, 'Nadia', 'Neuve', 'nadia-neuve'), rlrLigne(3, 'Noé', 'Nouveau', 'noe-nouveau', '2 janv. 2024'),
        rlrLigne(4, 'Ines', 'Connue', 'ines-connue'), rlrLigne(5, 'Paul', 'Sanslien', 'paul-zz')];
}

function rlrContacts(object $t): void
{
    rlrContact($t->ws, $t->entreprise, 'Ines', 'Connue', 'https://www.linkedin.com/in/ines-connue');
    rlrContact($t->ws, $t->entreprise, 'Paul', 'Sanslien');
}

/** @return array<string, mixed> le « oui » : ce que le contrôle a rendu, renvoyé avec les mêmes lignes */
function rlrOui(object $t, array $lignes): array
{
    $c = $t->postJson(RLR . '/controle', ['lignes' => $lignes])->assertOk()->json();

    return ['lignes' => $lignes, 'empreinte' => $c['empreinte'], 'comptes' => $c['comptes']];
}

test('seul le propriétaire : les autres rôles reçoivent 403 sur les trois routes, et le drapeau éteint rend 404', function () {
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs(rlrActeur($this->ws, $role));
        $this->postJson(RLR . '/controle', ['lignes' => rlrFichier()])->assertForbidden();
        $this->postJson(RLR . '/importer', ['lignes' => rlrFichier()])->assertForbidden();
        $this->getJson(RLR)->assertForbidden();
    }
    $this->actingAs($this->owner);
    config(['crm.console_v2' => false]);
    $this->getJson(RLR)->assertNotFound();
    expect(DB::table('relations_linkedin')->count())->toBe(0);
});

test('contrôle : des comptes et des numéros de ligne, aucun nom, et rien n’est écrit', function () {
    rlrContacts($this);
    $r = $this->postJson(RLR . '/controle', ['lignes' => rlrFichier()])->assertOk()
        ->assertJsonPath('comptes.total', 4)->assertJsonPath('comptes.nouvelles', 2)->assertJsonPath('comptes.deja_crm', 1)
        ->assertJsonPath('comptes.a_verifier', 1)->assertJsonPath('a_verifier', [5]);
    expect($r->getContent())->not->toContain('Nadia')->not->toContain('nadia')->not->toContain('classes')
        ->and($r->json('empreinte'))->toBeString()
        ->and(DB::table('relations_linkedin')->count())->toBe(0);
});

test('import : sans le oui, rien ; une empreinte d’un autre fichier ou des comptes changés rendent 409', function () {
    $lignes = rlrFichier();
    $this->postJson(RLR . '/importer', ['lignes' => $lignes])->assertStatus(422);
    $oui = rlrOui($this, $lignes);
    $this->postJson(RLR . '/importer', ['lignes' => $lignes, 'empreinte' => $oui['empreinte']])->assertStatus(422);
    $this->postJson(RLR . '/importer', ['lignes' => [rlrLigne(2, 'Autre', 'Fichier', 'autre')], 'empreinte' => $oui['empreinte'], 'comptes' => $oui['comptes']])
        ->assertStatus(409)->assertJsonPath('error', 'fichier_change');
    rlrContact($this->ws, $this->entreprise, 'Nadia', 'Neuve');
    $this->postJson(RLR . '/importer', $oui)->assertStatus(409)->assertJsonPath('error', 'comptes_changes')->assertJsonPath('controle.comptes.a_verifier', 1);
    expect(DB::table('relations_linkedin')->count())->toBe(0);
});

test('import : ajoute les nouvelles et les douteuses, relie celle déjà au CRM sans garder son nom, puis le même fichier n’ajoute rien', function () {
    rlrContacts($this);
    $this->postJson(RLR . '/importer', rlrOui($this, rlrFichier()))->assertOk()->assertJsonPath('ajoutees', 3)->assertJsonPath('reliees', 1);

    $lignes = DB::table('relations_linkedin')->orderBy('id')->get();
    expect($lignes->pluck('etat')->all())->toBe(['a_rattacher', 'a_rattacher', 'rattachee', 'a_trancher'])
        ->and($lignes[1]->prenom)->toBe('Noé')->and($lignes[1]->relation_le)->toBe('2024-01-02')
        ->and($lignes[2]->nom)->toBeNull()->and($lignes[2]->contact_id)->not->toBeNull()
        ->and(DB::table('contacts')->count())->toBe(2);

    DB::table('relations_linkedin')->update(['vue_le' => '2020-01-01 00:00:00+00']);
    $this->postJson(RLR . '/importer', rlrOui($this, rlrFichier()))->assertOk()->assertJsonPath('ajoutees', 0)->assertJsonPath('reliees', 0);
    expect(DB::table('relations_linkedin')->count())->toBe(4)
        ->and(DB::table('relations_linkedin')->where('vue_le', '<', '2021-01-01')->count())->toBe(0);
});

test('un double clic (même clé) n’importe qu’une fois et rend le même compte rendu', function () {
    $oui = rlrOui($this, rlrFichier());
    $cle = ['Idempotency-Key' => 'relations-' . Str::uuid()];
    $premier = $this->postJson(RLR . '/importer', $oui, $cle)->assertOk()->json();
    $this->postJson(RLR . '/importer', $oui, $cle)->assertOk()->assertExactJson($premier)->assertHeader('Idempotent-Replayed', 'true');
    expect(DB::table('relations_linkedin')->count())->toBe(4);
});

test('un profil opposé n’est jamais gardé, et le journal ne porte que des comptes', function () {
    (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/nadia-neuve', 'essai fictif', 'test', 'manuel');
    $this->postJson(RLR . '/importer', rlrOui($this, rlrFichier()))->assertOk()->assertJsonPath('ajoutees', 3)->assertJsonPath('comptes.refusees', 1);

    expect(DB::table('relations_linkedin')->where('nom', 'Neuve')->count())->toBe(0);
    $journal = DB::table('business_events')->get()->toJson() . DB::table('audit_logs')->get()->toJson();
    expect($journal)->toContain('relations_linkedin.importees')->not->toContain('Nouveau')->not->toContain('noe-nouveau')->not->toContain('Neuve');
});

test('liste : les siennes, par état, avec recherche ; ni retirées ni opposées ; le nom d’une rattachée vient de la fiche', function () {
    rlrContacts($this);
    $this->postJson(RLR . '/importer', rlrOui($this, rlrFichier()))->assertOk();

    $this->getJson(RLR . '?etat=a_rattacher')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.nom', 'Neuve')
        ->assertJsonPath('data.0.lien', 'https://www.linkedin.com/in/nadia-neuve')->assertJsonPath('compteurs.a_trancher', 1);
    $this->getJson(RLR . '?etat=rattachee')->assertOk()->assertJsonPath('data.0.nom', 'Connue')->assertJsonPath('data.0.prenom', 'Ines');
    $this->getJson(RLR . '?etat=a_rattacher&q=noe')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.prenom', 'Noé');
    $this->getJson(RLR . '?etat=a_rattacher&tri=ancien')->assertOk()->assertJsonPath('data.0.prenom', 'Noé');
    $this->getJson(RLR . '?etat=retiree')->assertStatus(422);

    (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/nadia-neuve', 'essai fictif', 'test', 'manuel');
    DB::table('relations_linkedin')->where('prenom', 'Noé')->update(['etat' => 'retiree', 'prenom' => null, 'nom' => null, 'profil' => null]);
    $this->getJson(RLR . '?etat=a_rattacher')->assertOk()->assertJsonPath('total', 0);

    $this->actingAs(rlrActeur($this->ws, 'owner'));
    $this->getJson(RLR . '?etat=a_trancher')->assertOk()->assertJsonPath('total', 0);
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-rlr-b', 'name' => 'Espace B', 'settings' => []])->id;
    $this->actingAs(rlrActeur($autre, 'owner'));
    $this->getJson(RLR . '?etat=a_trancher')->assertOk()->assertJsonPath('total', 0);
});

test('les bornes : lignes illisibles, plus de 30 000 lignes, plus de 5 Mo', function () {
    $this->postJson(RLR . '/controle', ['lignes' => []])->assertStatus(422);
    $this->postJson(RLR . '/controle', ['lignes' => ['pas une ligne']])->assertStatus(422);
    $this->postJson(RLR . '/controle', ['lignes' => [['ligne' => 2, 'nom' => ['x']]]])->assertStatus(422);
    $this->postJson(RLR . '/controle', ['lignes' => array_fill(0, 30001, ['ligne' => 2])])->assertStatus(422);
    $this->postJson(RLR . '/controle', ['lignes' => array_fill(0, 20000, ['ligne' => 2, 'nom' => str_repeat('a', 290)])])->assertStatus(413);
});

test('5 000 lignes : contrôle puis import en un temps raisonnable', function () {
    $lignes = [];
    for ($i = 0; $i < 5000; $i++) {
        $lignes[] = rlrLigne($i + 2, "Prenom{$i}", "Nomzz{$i}", "profil-fictif-{$i}");
    }
    $debut = microtime(true);
    $this->postJson(RLR . '/importer', rlrOui($this, $lignes))->assertOk()->assertJsonPath('ajoutees', 5000);
    $duree = microtime(true) - $debut;
    fwrite(STDERR, sprintf("\n[relations] 5000 lignes : contrôle + import en %.1f s\n", $duree));
    expect($duree)->toBeLessThan(60);
});

test('les deux routes du fichier se donnent la mémoire d’un gros fichier (PHP en a 128 Mo par défaut)', function () {
    $avant = (string) ini_get('memory_limit');
    try {
        ini_set('memory_limit', '400M');
        $this->postJson(RLR . '/controle', ['lignes' => rlrFichier()])->assertOk();
        expect(ini_get('memory_limit'))->toBe('512M');
    } finally {
        ini_set('memory_limit', $avant);
    }
});

test('ARCHITECTURE — rien de l’envoi, des campagnes, des segments, des listes ni des exports ne connaît la table', function () {
    $autorises = ['app/Crm/RelationsLinkedin/', 'app/Http/Controllers/Api/Crm/RelationsLinkedinController.php', 'app/Crm/Ingest/RattachementsDepuis.php',
        // RGPD : l'effacement et la portabilité DOIVENT lire la table (aucun des deux n'envoie ni ne liste des contacts).
        'app/Services/Rgpd/GdprErasureService.php', 'app/Services/Rgpd/GdprPortabilityService.php',
        // Conservation (3 ans) : lit la seule date de la relation, pour ne pas lister à tort une personne en contact ; n'envoie rien.
        'app/Crm/Conservation/DernierContact.php'];
    $citent = [];
    $lus = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if (! $f->isFile() || $f->getExtension() !== 'php') {
            continue;
        }
        $lus++;
        $chemin = 'app/' . ltrim(str_replace(app_path(), '', $f->getPathname()), '/');
        if (preg_match('/relations_linkedin|RelationsLinkedin/', (string) file_get_contents($f->getPathname())) !== 1) {
            continue;
        }
        if (array_filter($autorises, static fn (string $a): bool => str_starts_with($chemin, $a)) === []) {
            $citent[] = $chemin;
        }
    }
    expect($citent)->toBe([])->and($lus)->toBeGreaterThan(300);
    // Les dossiers nommés par la règle existent : la liste blanche ci-dessus les couvre tous.
    foreach (['Envoi', 'Crm/Campagnes', 'Services/Audiences', 'Crm/Listes'] as $dossier) {
        expect(is_dir(app_path($dossier)))->toBeTrue($dossier);
    }
    // Et rien dans la base ne la lit : ni fonction, ni vue.
    expect(DB::selectOne("SELECT count(*) AS n FROM pg_proc WHERE prosrc ILIKE '%relations_linkedin%'")->n)->toBe(0)
        ->and(DB::selectOne("SELECT count(*) AS n FROM pg_views WHERE definition ILIKE '%relations_linkedin%'")->n)->toBe(0)
        ->and(DB::selectOne("SELECT count(*) AS n FROM pg_matviews WHERE definition ILIKE '%relations_linkedin%'")->n)->toBe(0);
});

test('le contrôle n’écrit rien : aucune requête d’écriture hors du journal technique, aucun fichier gardé', function () {
    rlrContacts($this);
    $fichiers = static fn (): array => array_map(strval(...), iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(storage_path(), FilesystemIterator::SKIP_DOTS)), false));
    $avant = $fichiers();
    $ecritures = [];
    DB::listen(function ($q) use (&$ecritures): void {
        if (preg_match('/\b(insert\s+into|update\s+\S+\s+set|delete\s+from|truncate|merge\s+into|copy)\b/i', $q->sql) === 1 && ! str_contains($q->sql, 'audit_logs')) {
            $ecritures[] = $q->sql;
        }
    });
    $this->postJson(RLR . '/controle', ['lignes' => rlrFichier()])->assertOk();
    expect($ecritures)->toBe([])->and($fichiers())->toBe($avant);
});

test('fichier hostile : formule, nom ou lien très long, caractères de contrôle ; la ligne est comptée, le reste passe, aucun nom au journal', function () {
    Log::spy();
    $lignes = [
        rlrLigne(2, '=HYPERLINK("http://zz.test")', '+Zzformule', 'zz-formule'),
        rlrLigne(3, 'Zz', str_repeat('Zzlong', 60), 'zz-long'),
        rlrLigne(4, "Zz\u{0000}\r\n\tNul", "Zzcontrole\u{001B}", 'zz%00controle'),
        rlrLigne(5, 'Zz', 'Zzarabe', str_repeat('%D9%85', 60)),
        rlrLigne(6, "Zz'); DROP TABLE contacts;--", '{"a\\', "zz'{}\\\"x"),
    ];
    $this->postJson(RLR . '/importer', rlrOui($this, $lignes))->assertOk()
        ->assertJsonPath('ajoutees', 4)->assertJsonPath('comptes.illisibles', 1);
    expect(DB::table('relations_linkedin')->where('prenom', '=HYPERLINK("http://zz.test")')->count())->toBe(1)
        ->and(DB::table('relations_linkedin')->where('prenom', 'Zz Nul')->where('nom', 'Zzcontrole')->count())->toBe(1)
        ->and(DB::table('relations_linkedin')->where('nom', 'Zzarabe')->value('profil'))->toBe(str_repeat('م', 60));
    $this->getJson(RLR)->assertOk();
    $journal = DB::table('business_events')->get()->toJson() . DB::table('audit_logs')->get()->toJson();
    expect($journal)->not->toContain('Zzformule')->not->toContain('Zzarabe');
    foreach (['warning', 'error', 'info', 'debug'] as $niveau) {
        Log::shouldNotHaveReceived($niveau);
    }
});

test('liste : un profil refusé sous l’autre écriture des accents n’est plus montré ; une recherche vide de lettres ne rend pas tout', function () {
    $lignes = [rlrLigne(2, 'Hélène', 'Zzaccent', "h\u{00E9}l\u{00E8}ne-zz"), rlrLigne(3, 'Noé', 'Nouveau', 'noe-nouveau')];
    $this->postJson(RLR . '/importer', rlrOui($this, $lignes))->assertOk()->assertJsonPath('ajoutees', 2);
    $this->getJson(RLR . '?q=-')->assertOk()->assertJsonPath('total', 0);
    (new RegistreOppositionLinkedin)->inscrire($this->ws, "https://www.linkedin.com/in/he\u{0301}le\u{0300}ne-zz", 'essai fictif', 'test', 'manuel');
    $this->getJson(RLR)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('compteurs.a_rattacher', 1)->assertJsonPath('data.0.nom', 'Nouveau');
});

test('journal impossible à écrire : rien n’est importé, et la réponse ne dit pas « fait »', function () {
    $oui = rlrOui($this, rlrFichier());
    DB::statement("ALTER TABLE business_events ADD CONSTRAINT zz_refus CHECK (action <> 'relations_linkedin.importees')");
    $this->postJson(RLR . '/importer', $oui)->assertStatus(500);
    expect(DB::table('relations_linkedin')->count())->toBe(0);
});

test('limite de débit : le contrôle est borné, sans consommer les imports', function () {
    $lignes = [rlrLigne(2, 'Nadia', 'Neuve', 'nadia-neuve')];
    $oui = rlrOui($this, $lignes);
    for ($i = 0; $i < 9; $i++) {
        $this->postJson(RLR . '/controle', ['lignes' => $lignes])->assertOk();
    }
    $this->postJson(RLR . '/controle', ['lignes' => $lignes])->assertStatus(429);
    $this->postJson(RLR . '/importer', $oui)->assertOk();
});

it('ajout fermé par défaut : le contrôle répond, l’import est refusé et rien n’est écrit ; la liste le dit', function () {
    // Le réglage d'essai l'ouvre : on relit ici le fichier de configuration sans cette variable.
    $avant = [getenv('CRM_RELATIONS_LINKEDIN_IMPORT'), $_ENV['CRM_RELATIONS_LINKEDIN_IMPORT'] ?? null, $_SERVER['CRM_RELATIONS_LINKEDIN_IMPORT'] ?? null];
    try {
        putenv('CRM_RELATIONS_LINKEDIN_IMPORT');
        unset($_ENV['CRM_RELATIONS_LINKEDIN_IMPORT'], $_SERVER['CRM_RELATIONS_LINKEDIN_IMPORT']);
        $defaut = (require config_path('crm.php'))['relations_linkedin_import'];
    } finally {
        $avant[0] === false ? putenv('CRM_RELATIONS_LINKEDIN_IMPORT') : putenv('CRM_RELATIONS_LINKEDIN_IMPORT=' . $avant[0]);
        $avant[1] === null ?: $_ENV['CRM_RELATIONS_LINKEDIN_IMPORT'] = $avant[1];
        $avant[2] === null ?: $_SERVER['CRM_RELATIONS_LINKEDIN_IMPORT'] = $avant[2];
    }
    expect($defaut)->toBeFalse();

    $this->getJson(RLR)->assertOk()->assertJsonPath('import_ouvert', true);
    config(['crm.relations_linkedin_import' => $defaut]);
    $oui = rlrOui($this, rlrFichier());
    $this->postJson(RLR . '/importer', $oui)->assertStatus(409)->assertJsonPath('error', 'import_ferme');
    expect(DB::table('relations_linkedin')->count())->toBe(0);
    $this->getJson(RLR)->assertOk()->assertJsonPath('import_ouvert', false);
});
