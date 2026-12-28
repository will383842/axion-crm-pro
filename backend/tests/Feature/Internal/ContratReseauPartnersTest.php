<?php

/**
 * Le contrat `docs/contrats/reseau-partners-v1.md` dit vrai : ses exemples sont rejoués, dans l'ordre, contre le code.
 */

use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\ListeSuppression;
use App\Support\Partners\ConfigurationCanalPartners;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function crpContrat(): string
{
    return (string) file_get_contents(base_path('../docs/contrats/reseau-partners-v1.md'));
}

/** @return array<string, array<string, mixed>> « genre nom » => exemple */
function crpExemples(): array
{
    preg_match_all('/<!-- exemple: (\S+ \S+) -->\n```json\n(.*?)\n```/s', crpContrat(), $m);

    return array_combine($m[1], array_map(fn (string $j): array => json_decode($j, true, 512, JSON_THROW_ON_ERROR), $m[2]));
}

function crpAppel(string $route, array $corps, ?string $cle = null): TestResponse
{
    static $n = 0;
    $chemin = "/api/internal/partners/v1/{$route}";
    [$json, $ts, $cle] = [json_encode($corps, JSON_THROW_ON_ERROR), (string) (time() + $n++), $cle ?? "cle-contrat-{$n}"];

    return test()->call('POST', $chemin, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => 'site-1', 'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$cle}.{$json}", hash('sha256', 'fixture-contrat-s'))], $json);
}

beforeEach(function () {
    $this->routes = array_values(array_diff(ConfigurationCanalPartners::ROUTES, ['ping']));
    config(['crm.partners.mode' => 'actif', 'crm.partners.entrant_secrets' => 'partners-1:' . hash('sha256', 'fixture-contrat-p'), 'crm.partners.kid_essai' => '',
        'crm.partners.site_secrets' => 'site-1:' . hash('sha256', 'fixture-contrat-s'), 'crm.partners.site_routes' => implode(',', $this->routes),
        'crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array', 'crm.ingest.business_workspace' => 'axion-ia']);
    foreach ($this->routes as $r) {
        config(['crm.partners.' . str_replace('-', '_', $r) => true]);
    }
    // MC-03 : son drapeau est rangé avec l'ingestion, et son verrou RGPD n'est levé que pour le test.
    config(['crm.ingest.reseau_enrichissements_enabled' => true, 'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte', 'crm.ingest.reseau_enrichissements_journal_classement' => 'couverte']);
    (new CanalPartnersServiceProvider(app()))->boot();
    DB::table('workspaces')->insertOrIgnore(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
});

/** @param list<string> $routes joue les demandes du contrat, dans l'ordre du contrat */
function crpJouer(array $routes): void
{
    $ex = crpExemples();
    foreach ($routes as $route) {
        $corps = $ex["demande {$route}"];
        if (isset($corps['contact'])) {
            $corps['contact'] += ['prenom' => 'Alex', 'nom' => 'Exemple']; // absents du document : dépôt public
        }
        expect(crpAppel($route, $corps)->assertOk()->json())->toBe($ex["reponse {$route}"], $route);
    }
}

test('chaque route du canal a sa demande et sa réponse, et le code répond comme le contrat', function () {
    $documentees = array_values(array_filter(array_map(fn (string $c): string => Str::after($c, 'demande '), array_filter(array_keys(crpExemples()), fn (string $c): bool => str_starts_with($c, 'demande ')))));
    expect($documentees)->toEqualCanonicalizing($this->routes);
    crpJouer($documentees);
});

test('les événements sortants ont exactement les champs et les valeurs du contrat', function () {
    $ex = crpExemples();
    crpJouer(['reseau-apporteur-synchro']);
    $adresse = 'contact.fictif@example.test';
    WorkspaceContext::run($this->reseau, function () use ($adresse): void {
        $sequence = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $this->reseau, 'nom' => 'Lettre fictive']);
        DB::table('envoi_inscriptions')->insert(['workspace_id' => $this->reseau, 'sequence_id' => $sequence, 'population' => 'reseau', 'reseau_apporteur_id' => DB::table('reseau_apporteurs')->value('id'),
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    });
    app(EnregistrerOpposition::class)->executer($this->reseau, InscriptionsEnvoi::creer($this->reseau, $adresse), EnregistrerOpposition::CANAL_PAGE);

    config(['crm.outbound_enabled' => true, 'crm.outbound.site_webhook_url' => 'https://site.test/a', 'crm.outbound.reseau_webhook_url' => 'https://site.test/b', 'crm.ingest.hmac_secret' => str_repeat('fixture-', 6)]);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->artisan('crm:flush-outbound')->assertExitCode(0);
    $emis = Http::recorded()->map(fn ($p): array => json_decode($p[0]->body(), true))->keyBy('event_type')->all();

    foreach (['consent_optout', 'reseau_apporteur_changed'] as $type) {
        $attendu = $ex["sortant {$type}"];
        expect(array_keys($emis[$type]))->toEqualCanonicalizing(array_keys($attendu));
        $variables = ['event_id' => 1, 'occurred_at' => 1, 'email_hash' => 1];
        expect(array_diff_key($emis[$type], $variables))->toEqual(array_diff_key($attendu, $variables));
    }
    expect($emis['consent_optout']['email_hash'])->toBe(hash('sha256', $adresse));
});

test('décision : idempotence sans limite, une clé reçue il y a des années est encore rejouée', function () {
    $corps = crpExemples()['demande reseau-apporteur-synchro'];
    crpAppel('reseau-apporteur-synchro', $corps, 'cle-contrat-ancienne')->assertOk();
    $this->travel(6)->years();
    config(['crm.ingest.max_clock_skew_seconds' => 10 * 366 * 86400]);
    crpAppel('reseau-apporteur-synchro', $corps, 'cle-contrat-ancienne')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
});

test('décision : statut suspendu = déclarations, compléments et contacts transmis refusés, indicateurs acceptés', function () {
    $ex = crpExemples();
    crpAppel('reseau-apporteur-synchro', ['statut' => 'suspendu'] + $ex['demande reseau-apporteur-synchro'])->assertOk();
    foreach (['reseau-apporteur-declaration', 'reseau-complement-entreprise', 'reseau-enrichissement-contact'] as $route) {
        crpAppel($route, $ex["demande {$route}"])->assertStatus(422)->assertExactJson(['erreur' => 'apporteur_inactif']);
    }
    crpAppel('reseau-apporteur-indicateurs', $ex['demande reseau-apporteur-indicateurs'])->assertOk();
});

test('contact transmis : les deux refus du contrat, puis la même clé et le même corps aboutissent', function () {
    $ex = crpExemples();
    $envoyer = fn (): TestResponse => crpAppel('reseau-enrichissement-contact', $ex['demande reseau-enrichissement-contact'], 'cle-contrat-reessai');
    $envoyer()->assertStatus(422)->assertExactJson($ex['refus apporteur-inconnu']);
    crpAppel('reseau-apporteur-synchro', ['statut' => 'en_attente'] + $ex['demande reseau-apporteur-synchro'])->assertOk();
    $envoyer()->assertStatus(422)->assertExactJson($ex['refus apporteur-inactif']);
    crpAppel('reseau-apporteur-synchro', ['emis_le' => '2026-12-02T09:00:00Z'] + $ex['demande reseau-apporteur-synchro'])->assertOk();
    $envoyer()->assertOk()->assertExactJson($ex['reponse reseau-enrichissement-contact']);
});

test('décision : indicateurs = état complet remplacé', function () {
    $corps = crpExemples()['demande reseau-apporteur-indicateurs'];
    crpJouer(['reseau-apporteur-synchro', 'reseau-apporteur-indicateurs']);
    crpAppel('reseau-apporteur-indicateurs', ['ventes' => array_slice($corps['ventes'], 1), 'emis_le' => '2026-12-06T02:00:00Z'] + $corps)->assertOk()->assertJsonPath('resultat', 'mis_a_jour');
    $ventes = WorkspaceContext::run($this->reseau, fn () => DB::table('reseau_apporteurs_indicateurs')->value('ventes'));
    expect(array_column(json_decode($ventes, true), 'jour'))->toBe(['2026-12-04']);
});

test('décisions chiffrées : limite de débit et version d’information', function () {
    $limite = RateLimiter::limiter('partners')(Request::create('/', 'POST'));
    expect([$limite->maxAttempts, $limite->decaySeconds])->toBe([600, 60])->and(crpContrat())->toContain('600 requêtes par minute et par IP');

    $version = crpExemples()['demande reseau-apporteur-declaration']['information_version'];
    expect($version)->toBe(ProvenanceTiers::PREFIXE_VERSION . ProvenanceTiers::VERSION_INFORMATION_MINIMALE)->and(ProvenanceTiers::informationInsuffisante($version))->toBeFalse();
});

it('le contrat borne le renvoi pour un apporteur terminé, et dit qu’un complément plus ancien ne remplace rien', function () {
    expect(crpContrat())->toContain('30 jours au plus après le premier envoi')->toContain('plus ancien ne remplace rien');
});
