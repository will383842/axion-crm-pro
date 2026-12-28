<?php

/**
 * Apporteurs par étape : copie des données, effacement, écran et cloisonnement. Données inventées seulement.
 */

use App\Crm\Rgpd\SiteGdprService;
use App\Models\RgpdRequest;
use App\Models\User;
use App\Providers\CanalPartnersServiceProvider;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RD_ADRESSE = 'zz.apporteur@example.test';
const RD_LISTE = '/api/v1/crm/reseau-apporteurs';

/** @param array<string, mixed> $plus */
function rdApporteur(string $ref, array $plus = []): string
{
    if (isset($plus['empreintes'])) {
        $plus['empreintes'] = '{' . implode(',', $plus['empreintes']) . '}';
    }

    return (string) DB::table('reseau_apporteurs')->insertGetId($plus + ['workspace_id' => test()->reseau, 'reference_externe' => $ref, 'type' => null, 'statut' => 'en_attente', 'etape' => 'prospect'], 'id');
}

function rdLigne(string $id): stdClass
{
    return DB::table('reseau_apporteurs')->where('id', $id)->first();
}

/** @return array<string, mixed> le bloc « apporteurs » du dossier, et le dossier entier en texte */
function rdDossier(?string $espace): array
{
    $exporter = fn (): array => app(GdprPortabilityService::class)->export(RD_ADRESSE);
    $r = $espace === null ? $exporter() : WorkspaceContext::run($espace, $exporter);
    $texte = Crypt::decryptString(Storage::disk('local')->get('gdpr-exports/' . hash('sha256', $r['token']) . '.enc'));

    return ['vide' => $r['vide'], 'texte' => $texte] + json_decode($texte, true, 512, JSON_THROW_ON_ERROR)['apporteurs_reseau'];
}

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Storage::fake('local');
    config(['crm.console_v2' => true, 'crm.ingest.business_workspace' => 'axion-ia']);
    $this->axion = OriginesJeu::espace('axion-ia')->id;
    $this->voisin = OriginesJeu::espace('zz-voisin')->id;
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $this->id = rdApporteur('site:candidat:zz-0001', ['prenom' => 'Zzalex', 'nom' => 'ZZFICTIF', 'etape_le' => '2026-12-02', 'empreintes' => [ListeSuppression::empreinte(RD_ADRESSE)]]);
    $this->autre = rdApporteur('site:candidat:zz-0002', ['prenom' => 'Zzcamille', 'nom' => 'ZZAUTRE', 'etape' => 'rendez_vous', 'empreintes' => [ListeSuppression::empreinte('zz.autre@example.test')]]);
});

function rdeCompte(string $role, string $espace): User
{
    return OriginesJeu::utilisateur($espace, $role, "zz.{$role}@example.invalid");
}

/** @param array<string, mixed> $corps message signé du site */
function rdRecevoir(array $corps): TestResponse
{
    static $n = 0;
    $secret = hash('sha256', 'fixture-droits-etapes');
    config(['crm.partners.mode' => 'actif', 'crm.partners.entrant_secrets' => "prod-2026-12:{$secret}", 'crm.partners.kid_essai' => '', 'crm.partners.reseau_apporteur_synchro' => true, 'crm.ingest.replay_store' => 'array']);
    (new CanalPartnersServiceProvider(app()))->boot();
    $chemin = '/api/internal/partners/v1/reseau-apporteur-synchro';
    [$json, $ts, $cle] = [json_encode($corps, JSON_THROW_ON_ERROR), (string) (time() + $n++), 'rd-' . Str::lower(Str::random(16))];

    return test()->call('POST', $chemin, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => 'prod-2026-12', 'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$cle}.{$json}", $secret)], $json);
}

test('copie : la personne lit son nom, son étape et ses dates, jamais l’empreinte ni la fiche d’une autre', function () {
    foreach ([rdDossier(null), rdDossier($this->axion)] as $d) {
        expect($d['lignes'])->toHaveCount(1)->and($d['vide'])->toBeFalse()
            ->and(array_intersect_key($d['lignes'][0], ['prenom' => 1, 'nom' => 1, 'etape' => 1, 'etape_le' => 1]))->toEqual(['prenom' => 'Zzalex', 'nom' => 'ZZFICTIF', 'etape' => 'prospect', 'etape_le' => '2026-12-02'])
            ->and($d['texte'])->not->toContain(ListeSuppression::empreinte(RD_ADRESSE))->not->toContain('ZZAUTRE');
    }
    $site = app(SiteGdprService::class)->export(hash('sha256', 'zz-cle'), RD_ADRESSE);
    expect($site['business']['apporteurs_reseau']['lignes'])->toHaveCount(1)->and(json_encode($site))->not->toContain(ListeSuppression::empreinte(RD_ADRESSE));
});

test('copie demandée depuis un espace voisin : elle ne dit pas que la personne est apporteur', function () {
    $connue = rdDossier($this->voisin);
    DB::table('reseau_apporteurs')->where('id', $this->id)->update(['empreintes' => '{' . ListeSuppression::empreinte('zz.ailleurs@example.test') . '}']);
    $inconnue = rdDossier($this->voisin);
    unset($connue['texte'], $inconnue['texte']);
    expect($connue)->toBe($inconnue)->and($connue['lignes'])->toBe([]);
});

/** Une seconde fiche à la même adresse : d'un autre nom, ou sans nom. */
function rdPartager(string $cas): void
{
    DB::table('reseau_apporteurs')->where('id', test()->autre)->update(['empreintes' => '{' . ListeSuppression::empreinte(RD_ADRESSE) . '}'] + ($cas === 'sans nom' ? ['prenom' => null, 'nom' => null] : []));
}

function rdDemande(string $espace): RgpdRequest
{
    return RgpdRequest::create(['workspace_id' => $espace, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => RD_ADRESSE, 'requested_at' => now()]);
}

test('adresse partagée : la copie ne montre rien, un humain regarde', function (string $cas) {
    rdPartager($cas);
    $d = rdDossier($this->axion);
    expect($d['lignes'])->toBe([])->and($d['a_verifier'])->toBe(2)->and($d['texte'])->not->toContain('ZZFICTIF')
        ->and(app(SiteGdprService::class)->export(hash('sha256', 'zz-cle'), RD_ADRESSE)['business']['apporteurs_reseau'])->toBe(['a_verifier' => 2, 'lignes' => []]);
})->with(['autre nom', 'sans nom']);

test('adresse partagée : l’effacement ne vide aucun nom, la prospection s’arrête, la demande reste ouverte jusqu’à la note de l’opérateur', function (string $cas) {
    rdPartager($cas);
    $avant = DB::table('reseau_apporteurs')->orderBy('id')->pluck('nom')->all();
    $demande = rdDemande($this->axion);
    $this->actingAs(rdeCompte('owner', $this->axion));
    $traiter = fn (string $note = '') => $this->postJson("/api/v1/rgpd/requests/{$demande->id}/process", ['note' => $note]);

    $traiter('Déjà une note')->assertStatus(422)->assertJsonPath('apporteurs_a_verifier', 2)->assertJsonPath('prospection_arretee', true)->assertDontSee('ZZFICTIF');
    expect(DB::table('reseau_apporteurs')->orderBy('id')->pluck('nom')->all())->toBe($avant)->and($demande->fresh()->status)->toBe('pending')
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(RD_ADRESSE))->count())->toBe(2);

    // Un message suivant n'y touche pas non plus : ni nom neuf, ni nom vidé, tant qu'un humain n'a pas tranché ; seul le site peut vider.
    $message = ['reference_externe' => 'site:candidat:zz-0001', 'statut' => 'en_attente', 'etape' => 'rendez_vous', 'emis_le' => '2026-12-28T10:00:00Z'];
    rdRecevoir($message + ['nom' => 'ZZNEUF'])->assertOk()->assertJsonPath('pris_en_compte', ['etape']);
    expect(rdLigne($this->id)->nom)->toBe('ZZFICTIF');
    rdRecevoir(['emis_le' => '2026-12-28T11:00:00Z', 'prenom' => null, 'nom' => null] + $message)->assertJsonPath('pris_en_compte', ['etape', 'nom']);
    expect(rdLigne($this->id)->nom)->toBeNull();

    $traiter()->assertStatus(422); // sans note, elle reste ouverte
    $traiter('Vérifié dans la console du site')->assertOk();
    expect($demande->fresh()->status)->toBe('done')->and(DB::table('reseau_apporteurs')->whereNotNull('a_verifier_le')->count())->toBe(0);

    // La personne que l'opérateur a laissée garde son nom, même si ses messages redonnent l'adresse partagée.
    $gardee = rdLigne($this->autre);
    rdRecevoir(['reference_externe' => $gardee->reference_externe, 'empreintes' => [ListeSuppression::empreinte(RD_ADRESSE)], 'emis_le' => '2026-12-28T12:00:00Z'] + $message)->assertOk();
    expect(rdLigne($this->autre)->nom)->toBe($gardee->nom);
})->with(['autre nom', 'sans nom']);

test('déjà opposée, puis effacée avant que sa fiche existe : son nom n’entre jamais, et aucune opposition n’est touchée', function (string $voie) {
    DB::table('reseau_apporteurs')->where('id', $this->id)->update(['empreintes' => '{' . ListeSuppression::empreinte('zz.ailleurs@example.test') . '}']); // aucune fiche à son adresse
    foreach (['business', 'vivier', 'lettre'] as $portee) {
        DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(RD_ADRESSE), 'scope' => $portee, 'source' => 'newsletter_optout', 'reason' => null, 'created_at' => '2026-12-01T09:00:00Z']);
    }
    $registre = fn (): array => DB::table('opt_out')->orderBy('id')->get()->all();
    $avant = $registre();

    if ($voie === 'console') {
        $this->actingAs(rdeCompte('owner', $this->axion))->postJson('/api/v1/rgpd/requests/' . rdDemande($this->axion)->id . '/process')->assertOk();
    } else {
        app(SiteGdprService::class)->erase(hash('sha256', 'zz-cle'), RD_ADRESSE);
    }
    expect($registre())->toEqual($avant); // ni doublon, ni cause réécrite

    rdRecevoir(['reference_externe' => 'site:candidat:zz-0007', 'statut' => 'en_attente', 'etape' => 'prospect', 'nom' => 'ZZFICTIF', 'empreintes' => [ListeSuppression::empreinte(RD_ADRESSE)], 'emis_le' => '2026-12-02T10:00:00Z'])
        ->assertOk()->assertJsonPath('pris_en_compte', ['etape', 'empreintes']);
    expect(DB::table('reseau_apporteurs')->where('reference_externe', 'site:candidat:zz-0007')->value('nom'))->toBeNull();
})->with(['console', 'site']);

test('une simple opposition n’est jamais prise pour un effacement', function () {
    $this->actingAs(rdeCompte('owner', $this->axion));
    $demande = rdDemande($this->axion);
    $demande->update(['type' => 'opposition']);
    $avant = DB::table('reseau_effacements')->count(); // un essai voisin peut avoir laissé des lignes
    $this->postJson("/api/v1/rgpd/requests/{$demande->id}/process")->assertOk();
    expect(DB::table('reseau_effacements')->count())->toBe($avant)->and(rdLigne($this->id)->nom)->toBe('ZZFICTIF');
});

test('même personne sur deux fiches, même nom : les deux noms sont vidés', function () {
    DB::table('reseau_apporteurs')->where('id', $this->autre)->update(['prenom' => 'Zzalex', 'nom' => 'ZZFICTIF', 'empreintes' => '{' . ListeSuppression::empreinte(RD_ADRESSE) . '}']);
    expect(app(GdprErasureService::class)->erase(RD_ADRESSE)['apporteurs'])->toBe(['effaces' => 2, 'a_verifier' => 0]);
    expect(DB::table('reseau_apporteurs')->whereNotNull('nom')->count())->toBe(0);
});

test('effacement venu du site, adresse partagée : rien n’est vidé et sa demande attend un humain', function () {
    rdPartager('autre nom');
    $r = app(SiteGdprService::class)->erase(hash('sha256', 'zz-cle'), RD_ADRESSE);
    expect($r['mis_a_l_ecart']['business']['apporteurs_a_verifier'])->toBe(2)->and(rdLigne($this->id)->nom)->toBe('ZZFICTIF')
        ->and(DB::table('rgpd_requests')->where('workspace_id', $this->axion)->where('status', 'pending')->count())->toBe(1);
});

test('effacement traité dans un espace voisin : même réponse que pour une inconnue ; l’espace principal est prévenu s’il faut vérifier', function (bool $partagee) {
    if ($partagee) {
        rdPartager('autre nom');
    }
    $this->actingAs(rdeCompte('owner', $this->voisin));
    $traiter = function (string $email): array {
        $demande = rdDemande($this->voisin);
        $demande->update(['subject_email' => $email]);
        $r = $this->postJson("/api/v1/rgpd/requests/{$demande->id}/process")->assertOk();

        return [$r->json('result'), $r->json('request.status'), array_keys($r->json()), $demande->fresh()->metadata];
    };
    $connue = $traiter(RD_ADRESSE);
    expect($connue)->toEqual($traiter('zz.inconnue@example.test'))->and(json_encode($connue))->not->toMatch('/"apporteurs|apporteurs_(reseau|a_verifier)/');
    $ouvertes = DB::table('rgpd_requests')->where('workspace_id', $this->axion)->where('type', 'erasure')->where('status', 'pending')->pluck('subject_email')->all();
    expect($ouvertes)->toBe($partagee ? [RD_ADRESSE] : [])->and(rdLigne($this->id)->nom)->toBe($partagee ? 'ZZFICTIF' : null);
})->with(['seule à son adresse' => [false], 'adresse partagée' => [true]]);

test('avant la migration : la liste et la fiche le disent (503), l’effacement et la copie passent', function () {
    $this->actingAs(rdeCompte('owner', $this->axion));
    DB::statement('ALTER TABLE reseau_apporteurs RENAME COLUMN nom TO zz_nom');
    foreach (['', '/' . $this->id] as $suite) {
        $this->getJson(RD_LISTE . $suite)->assertStatus(503)->assertJsonPath('erreur', 'mise_a_jour_en_cours');
    }
    expect(app(GdprErasureService::class)->erase(RD_ADRESSE)['apporteurs'])->toBe(['effaces' => 0, 'a_verifier' => 0])->and(rdDossier(null)['lignes'])->toBe([]);
});

test('effacement : le nom est vidé, l’empreinte et la ligne restent, un message suivant ne remet pas le nom', function (string $voie) {
    $voie === 'console'
        ? app(GdprErasureService::class)->erase(RD_ADRESSE)
        : app(SiteGdprService::class)->erase(hash('sha256', 'zz-cle'), mb_strtoupper(RD_ADRESSE));

    $l = rdLigne($this->id);
    expect([$l->prenom, $l->nom, $l->etape, $l->statut])->toBe([null, null, 'prospect', 'en_attente'])
        ->and($l->efface_le)->not->toBeNull()->and($l->empreintes)->toBe('{' . ListeSuppression::empreinte(RD_ADRESSE) . '}')
        ->and(rdLigne($this->autre)->nom)->toBe('ZZAUTRE')->and(DB::table('reseau_apporteurs')->count())->toBe(2);
    expect(json_encode(DB::table('audit_logs')->get()))->not->toContain('ZZFICTIF');

    foreach ([$l->reference_externe, 'site:candidat:zz-0003'] as $ref) { // la même fiche, puis une fiche neuve à la même adresse
        rdRecevoir(['reference_externe' => $ref, 'statut' => 'en_attente', 'etape' => 'rendez_vous', 'prenom' => 'Zzalex', 'nom' => 'ZZFICTIF', 'empreintes' => [ListeSuppression::empreinte(RD_ADRESSE)], 'emis_le' => '2026-12-28T10:00:00Z'])
            ->assertOk()->assertJsonPath('pris_en_compte', ['etape', 'empreintes']);
    }
    expect(DB::table('reseau_apporteurs')->where('nom', 'ZZFICTIF')->count())->toBe(0)->and(rdLigne($this->id)->etape)->toBe('rendez_vous');
})->with(['console', 'site']);

test('effacement limité au vivier : l’apporteur n’est pas touché', function () {
    app(SiteGdprService::class)->erase(hash('sha256', 'zz-cle'), RD_ADRESSE, 'vivier');
    expect(rdLigne($this->id)->nom)->toBe('ZZFICTIF');
});

test('liste : étape, nom, nombre par étape, filtre et recherche ; jamais l’empreinte', function () {
    rdApporteur('zz-ancien-0001', ['etape' => null, 'type' => 'societe', 'statut' => 'actif']);
    rdApporteur('zz-ancien-0002', ['etape' => null]);
    rdApporteur('site:candidat:zz-0009', ['etape' => 'sans_suite', 'type' => 'societe', 'statut' => 'termine']);
    OriginesJeu::rattacher($u = rdeCompte('viewer', $this->axion), $this->reseau, 'viewer');
    $this->actingAs($u);

    $r = $this->getJson(RD_LISTE)->assertOk()->assertDontSee(ListeSuppression::empreinte(RD_ADRESSE));
    expect($r->json('meta.par_etape'))->toEqual(['prospect' => 1, 'rendez_vous' => 1, 'contrat_envoye' => 0, 'contrat_signe' => 0, 'actif' => 1, 'suspendu' => 0, 'termine' => 0, 'sans_suite' => 1, 'non_precisee' => 1]);
    $refs = fn (string $q): array => $this->getJson(RD_LISTE . $q)->assertOk()->json('data.*.reference_externe');
    expect($refs('?etape=actif'))->toBe(['zz-ancien-0001'])->and($refs('?etape=termine'))->toBe([])->and($refs('?etape=non_precisee'))->toBe(['zz-ancien-0002'])
        ->and($refs('?q=' . urlencode('zzfictif zzalex')))->toBe(['site:candidat:zz-0001'])->and($refs('?q=zz-0002'))->toBe(['site:candidat:zz-0002'])->and($refs('?q=%25'))->toBe([]);
    rdApporteur('zz-fini-0001', ['etape' => 'termine', 'type' => 'societe', 'statut' => 'termine']);
    expect(array_slice($refs(''), 0, 2))->toBe(['zz-ancien-0001', 'zz-fini-0001']);
    // Sous contrat d'abord (les contrats terminés à leur suite), puis pas encore signé, puis sans suite, qui peut être mis à part.
    expect($refs('')[0])->toBe('zz-ancien-0001')->and(array_slice($refs(''), -1))->toBe(['site:candidat:zz-0009'])
        ->and($refs('?masquer_sans_suite=1'))->toHaveCount(5)->not->toContain('site:candidat:zz-0009')
        ->and($this->getJson(RD_LISTE . '?masquer_sans_suite=1')->json('meta.par_etape.sans_suite'))->toBe(1);
    $filtree = $this->getJson(RD_LISTE . '?q=zzfictif&etape=actif')->json('meta');
    expect($filtree['total'])->toBe(0)->and($filtree['par_etape']['prospect'])->toBe(1); // le nombre suit la recherche, pas le filtre
    $this->getJson(RD_LISTE . '?etape=inconnue')->assertStatus(422);
});

test('compte opérateur : il lit la liste s’il est membre de l’espace du réseau, et rien sinon', function () {
    $u = rdeCompte('operator', $this->axion);
    $this->actingAs($u)->getJson(RD_LISTE)->assertOk()->assertExactJson(['data' => [], 'meta' => ['total' => 0, 'lisible' => false]]);
    $this->getJson(RD_LISTE . '/' . $this->id)->assertStatus(404)->assertDontSee('ZZFICTIF');

    OriginesJeu::rattacher($u, $this->reseau, 'operator');
    setPermissionsTeamId($this->axion);
    $this->actingAs($u->fresh())->getJson(RD_LISTE)->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson(RD_LISTE . '/' . $this->id)->assertOk()->assertJsonPath('data.nom', 'ZZFICTIF')->assertJsonPath('data.nom_efface', false);
});

test('espace voisin invisible : sous le rôle de l’application, un autre espace ne voit ni n’écrit aucune colonne neuve', function () {
    DB::statement('SET LOCAL ROLE axion_app');
    try {
        $lire = fn (string $ws): int => WorkspaceContext::run($ws, fn (): int => DB::table('reseau_apporteurs')->whereNotNull('nom')->count());
        expect($lire($this->reseau))->toBe(2)->and($lire($this->voisin))->toBe(0)->and($lire($this->axion))->toBe(0);
        expect(WorkspaceContext::run($this->voisin, fn (): int => DB::table('reseau_apporteurs')->update(['nom' => null])))->toBe(0);
        expect(WorkspaceContext::run($this->reseau, fn (): int => DB::table('reseau_apporteurs')->where('id', $this->id)->update(['prenom' => 'Zzb', 'etape' => 'rendez_vous'])))->toBe(1);
    } finally {
        DB::statement('RESET ROLE');
    }
    // Un propriétaire de l'espace voisin ne lit rien non plus par l'écran.
    $this->actingAs(rdeCompte('owner', $this->voisin))->getJson(RD_LISTE)->assertJsonPath('meta.lisible', false)->assertDontSee('ZZFICTIF');
});
