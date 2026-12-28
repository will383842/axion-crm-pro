<?php

/**
 * Suites de #1141, avant l'allumage : une panne de la base pendant une réception ou une décision n'écrit ni nom, ni adresse, ni numéro au journal
 * technique. VRAIES erreurs SQL (contrainte refusée, délai dépassé), par la requête HTTP complète. Données fictives.
 */

use App\Providers\CanalPartnersServiceProvider;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const PSC_RECEPTION = '/api/internal/partners/v1/reseau-enrichissement-contact';
const PSC_ECRAN = '/api/v1/crm/reseau/a-valider';
const PSC_PERSONNE = ['prenom' => 'Zenobie', 'nom' => 'Zztemoin', 'fonction' => null, 'email' => 'zenobie@zz-panne.example.test', 'telephone' => '+33199000077'];

beforeEach(function (): void {
    B::ouvrir();
    config([
        'crm.partners.mode' => 'actif', 'crm.partners.entrant_secrets' => 'prod-2026-12:' . hash('sha256', 'fixture-panne'), 'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '', 'crm.partners.kid_essai' => '', 'crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
    Cache::flush();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = B::espace();
    B::apporteur(); // connu et actif, sinon la réception refuse avant toute panne
    config(['crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $this->ws)->value('slug')]);
    $this->actingAs(B::compte($this->ws));
    $this->journal = [];
    // Tout le contexte, exceptions comprises : ce que le vrai journal écrirait, cause par cause.
    Log::listen(function (MessageLogged $e): void {
        $lu = $e->message . ' ' . json_encode(array_filter($e->context, static fn ($v): bool => ! $v instanceof Throwable), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        for ($x = $e->context['exception'] ?? null; $x instanceof Throwable; $x = $x->getPrevious()) {
            $lu .= ' ' . $x::class . ' ' . $x->getMessage();
        }
        $this->journal[] = $lu;
    });
});

function pscRecevoir(?string $cle = null): TestResponse
{
    $id = '00000000-0000-4000-8000-0000000000f7';
    $json = json_encode(['event_id' => $id, 'event_type' => 'reseau_enrichissement_contact', 'schema_version' => 1, 'occurred_at' => '2026-12-17T10:00:00Z', 'sequence' => 1,
        'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => 'site:carnet-interlocuteur:' . $id, 'apporteur_ref' => B::APPORTEUR,
        'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false], 'personne' => PSC_PERSONNE,
        'attestation_art13' => true, 'information_art14' => ['version' => 'information-article-14/v5']], JSON_THROW_ON_ERROR);
    $cle ??= 'psc-' . Str::lower(Str::random(16));
    static $decalage = 0;
    $ts = (string) (time() + $decalage++);

    return test()->call('POST', PSC_RECEPTION, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_PARTNERS_TIMESTAMP' => $ts,
        'HTTP_X_PARTNERS_KID' => 'prod-2026-12', 'HTTP_IDEMPOTENCY_KEY' => $cle, 'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST " . PSC_RECEPTION . ".{$cle}.{$json}", hash('sha256', 'fixture-panne'))], $json);
}

/** Une vraie panne à l'écriture dans cette table : contrainte refusée, ou délai SQL dépassé. Rend de quoi la réparer. */
function pscPanne(string $table, string $genre): Closure
{
    if ($genre === '23514') {
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT zz_psc_refus CHECK (false) NOT VALID");

        return static fn () => DB::statement("ALTER TABLE {$table} DROP CONSTRAINT zz_psc_refus");
    }
    DB::unprepared("CREATE FUNCTION pg_temp.zz_psc_lente() RETURNS trigger AS \$f\$ BEGIN PERFORM pg_sleep(5); RETURN NEW; END \$f\$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_psc_lente BEFORE INSERT OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION pg_temp.zz_psc_lente()");
    config(['database.statement_timeout_web_ms' => 400]);

    return static fn () => DB::statement("DROP TRIGGER zz_psc_lente ON {$table}");
}

function pscJournalPropre(string $titre, string $code): void
{
    $lu = implode("\n", test()->journal);
    expect($lu)->toContain($titre)->toContain('QueryException')->toContain($code)->toMatch('/"lieu":"[A-Za-z]+\.php:\d+"/');
    foreach ([PSC_PERSONNE['nom'], PSC_PERSONNE['prenom'], PSC_PERSONNE['email'], PSC_PERSONNE['telephone'], '199000077', 'zz-panne', 'insert into', 'INSERT INTO'] as $interdit) {
        expect(str_contains($lu, $interdit))->toBeFalse("le journal contient « {$interdit} »");
    }
}

dataset('psc_genres', ['contrainte refusée' => '23514', 'délai dépassé' => '57014']);

test('panne pendant une réception : ni nom ni coordonnée au journal, rien n’est mémorisé, et le même envoi passe ensuite', function (string $genre) {
    $reparer = pscPanne('reseau_enrichissements', $genre);
    $r = pscRecevoir('psc-meme-cle-0001')->assertStatus($genre === '57014' ? 503 : 500)->assertJsonPath('erreur', 'panne_interne');
    expect($r->getContent())->not->toContain('Zztemoin')->not->toContain('SQLSTATE');
    pscJournalPropre('reseau-enrichissement-contact en erreur', $genre);

    $reparer();
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
    pscRecevoir('psc-meme-cle-0001')->assertOk()->assertExactJson(['status' => 'queued']);
})->with('psc_genres');

test('panne avant le traitement (contrôle du plafond) : le journal reste propre', function () {
    DB::statement('ALTER TABLE opt_out RENAME COLUMN phone TO zz_phone');
    pscRecevoir()->assertStatus(500)->assertJsonPath('erreur', 'panne_interne');
    pscJournalPropre('reseau-enrichissement-contact en erreur', '42703');
});

test('panne pendant une décision de « À valider » : ni nom ni coordonnée au journal, rien n’est écrit', function (string $genre) {
    $id = B::file($this->ws, [], PSC_PERSONNE);
    $corps = ['action' => 'creer', 'empreinte' => $this->getJson(PSC_ECRAN . "/{$id}")->assertOk()->json('data.empreinte')];
    $avant = B::photo($this->ws);
    $reparer = pscPanne('contacts', $genre);
    $r = $this->postJson(PSC_ECRAN . "/{$id}/valider", $corps)->assertStatus($genre === '57014' ? 503 : 500)->assertJsonPath('erreur', 'panne_interne');
    expect($r->json('message'))->toBeString()->not->toContain('SQLSTATE');
    pscJournalPropre('reseau.a-valider en erreur', $genre);
    $reparer();
    expect(B::photo($this->ws))->toBe($avant);
    $this->postJson(PSC_ECRAN . "/{$id}/valider", $corps)->assertOk();
})->with('psc_genres');

test('les autres routes de « À valider » aussi', function (string $route) {
    $id = B::file($this->ws, [], PSC_PERSONNE);
    $empreinte = $this->getJson(PSC_ECRAN . "/{$id}")->json('data.empreinte');
    $lot = $this->postJson(PSC_ECRAN . "/{$id}/valider", ['action' => 'creer', 'empreinte' => $empreinte])->assertOk()->json('lot_id');
    $autre = B::file($this->ws, [], PSC_PERSONNE);
    [$table, $colonne] = ['journal' => ['reseau_enrichissements_journal', 'le'], 'refuser' => ['reseau_enrichissements', 'decidee_par']][$route] ?? ['reseau_enrichissements', 'charge'];
    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$colonne} TO zz_absente");
    $r = match ($route) {
        'liste' => $this->getJson(PSC_ECRAN), 'journal' => $this->getJson(PSC_ECRAN . '/journal'), 'détail' => $this->getJson(PSC_ECRAN . "/{$id}"),
        'refuser' => $this->postJson(PSC_ECRAN . "/{$autre}/refuser"), 'annuler' => $this->postJson(PSC_ECRAN . "/lots/{$lot}/annuler", ['apercu' => false]),
    };
    $r->assertStatus(500)->assertJsonPath('erreur', 'panne_interne');
    pscJournalPropre('reseau.a-valider en erreur', '42703');
})->with(['liste', 'journal', 'détail', 'refuser', 'annuler']);

test('ce qui n’est pas une panne ne change pas : paramètre refusé, droit manquant', function () {
    $this->getJson(PSC_ECRAN . '?apporteur=x')->assertStatus(422)->assertJsonPath('erreur', 'parametre_inconnu');
    $this->getJson(PSC_ECRAN . '?page=zz')->assertStatus(422)->assertJsonValidationErrors('page');
    $this->getJson(PSC_ECRAN . '/999999')->assertStatus(404);
    $this->actingAs(B::compte($this->ws, 'viewer'));
    $this->getJson(PSC_ECRAN)->assertStatus(403);
    expect(implode("\n", $this->journal))->not->toContain('en erreur');
});
