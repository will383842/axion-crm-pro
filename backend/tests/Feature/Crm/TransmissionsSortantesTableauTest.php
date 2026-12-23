<?php

/**
 * MC-08 — TABLEAU : voie de l'opposition × transmission (aucune, une, plusieurs) × état de la file (à valider, validée, refusée, annulée)
 * × réponse du site (200, 422, 503, silence). Les gestes sont les VRAIS chemins. Données fictives (`example.test`), aucun envoi réel.
 *
 * Règle : chaque transmission de la personne part UNE fois, quel que soit l'état de la file (le site la détient dans tous les cas) ;
 * jamais celle d'un collègue au même standard ; rien en clair.
 */

use App\Crm\Collecte\EcritureProspect;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Identite\CleDePersonne;
use App\Envoi\Conformite\ImportOppositions;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MC8_EMAIL = 'transmise@example.test';
const MC8_TEL = '01 99 00 00 71';
const MC8_COLLEGUE = 'collegue@example.test';
const MC8_ETATS = ['a_valider', 'validee', 'refusee', 'annulee'];
/** Voie => type reçu par le site. */
const MC8_VOIES = ['art21' => 'consent_optout', 'art17' => 'erasure', 'registre' => 'consent_optout', 'registre_import' => 'consent_optout', 'stop_lien' => 'consent_optout', 'stop_reponse' => 'consent_optout',
    'campagne' => 'consent_optout', 'plainte' => 'consent_optout', 'presse_opposition' => 'consent_optout', 'presse_effacement' => 'erasure', 'refus_appel' => 'consent_optout', 'refus_appel_prospect' => 'consent_optout'];

beforeEach(function () {
    $this->travelTo(now()->setTime(12, 0));
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $this->utilisateur = (string) Str::uuid();
    $utilisateur = User::create(['id' => $this->utilisateur, 'email' => 'console@example.test', 'name' => 'Console', 'password_hash' => 'x',
        'current_workspace_id' => $this->espace, 'first_login_completed_at' => now()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace);
    $utilisateur->assignRole('owner');
    $this->actingAs($utilisateur);
    config(['crm.outbound.transmissions_enabled' => true, 'crm.ingest.business_workspace' => 'axion-ia', 'envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789',
        'crm.outbound_enabled' => true, 'crm.outbound.site_webhook_url' => 'https://site.test/a', 'crm.outbound.reseau_webhook_url' => 'https://site.test/b',
        'crm.ingest.hmac_secret' => str_repeat('fixture-', 6), 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.person_key.secret' => str_repeat('p', 32)]);
    $this->reponse = 200;
    Http::fake(fn () => $this->reponse === 'silence' ? throw new ConnectionException('délai dépassé (fictif)') : Http::response(['ok' => $this->reponse === 200], $this->reponse));
    $this->entreprise = mc8Dans(fn (): int => (int) DB::table('companies')->insertGetId(['workspace_id' => $this->espace, 'siren' => '123456782', 'denomination' => 'Exemple SAS', 'discovery_source' => 'test',
        'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
});

function mc8Dans(Closure $f): mixed
{
    return WorkspaceContext::run(test()->espace, $f);
}

/** @param array<string, mixed> $plus */
function mc8Contact(array $plus = []): int
{
    $plus += ['email' => MC8_EMAIL];

    return mc8Dans(fn (): int => (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => test()->espace, 'company_id' => test()->entreprise, 'first_name' => 'Jeanne', 'last_name' => 'Fictive', 'phone' => MC8_TEL,
        'person_key' => CleDePersonne::pour($plus['email']), 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
}

/**
 * Une transmission dans cet état ; validée ou annulée, elle a aussi laissé une provenance sur la fiche.
 *
 * @param  array<string, mixed>  $personne
 * @param  array<string, mixed>  $plus
 */
function mc8Transmission(string $etat, ?int $contact, array $personne = [], ?string $carnet = null, array $plus = []): string
{
    $ref = 'site:transmission:' . Str::uuid();
    $charge = ['sequence' => 1, 'carnet_ref' => $carnet ?? 'site:carnet-interlocuteur:' . Str::uuid(), 'entreprise' => ['siren' => '123456782', 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => $personne + ['prenom' => 'Jeanne', 'nom' => 'Fictive', 'email' => MC8_EMAIL, 'telephone' => MC8_TEL]];
    $decidee = in_array($etat, ['validee', 'refusee', 'annulee'], true);
    $appliquee = in_array($etat, ['validee', 'annulee'], true);
    mc8Dans(function () use ($ref, $charge, $decidee, $appliquee, $etat, $contact, $plus): void {
        DB::table('reseau_enrichissements')->insert($plus + ['workspace_id' => test()->espace, 'event_id' => (string) Str::uuid(), 'subject_ref' => $ref, 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
            'type' => 'entreprise_interlocuteur', 'charge' => json_encode($charge), 'candidats' => '[]', 'action_proposee' => 'creer', 'statut' => $etat, 'cible_contact_id' => $appliquee ? $contact : null,
            'decidee_par' => $decidee ? (string) Str::uuid() : null, 'decidee_le' => $decidee ? now() : null, 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now()]);
        if ($appliquee && $contact !== null) {
            DB::table('contacts_provenances_tiers')->insert(['workspace_id' => test()->espace, 'contact_id' => $contact, 'origine' => 'apporteur', 'reference_externe' => $ref, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    return $ref;
}

function mc8Geste(string $voie): void
{
    $t = test();
    $ws = $t->espace;
    $rgpd = static function (string $type) use ($t, $ws): void {
        $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => $type, 'status' => 'pending', 'subject_email' => MC8_EMAIL, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $t->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk();
    };
    $retour = static function (string $type) use ($t): void {
        $f = (string) tempnam(sys_get_temp_dir(), 'mc8-');
        file_put_contents($f, json_encode(['type' => $type, 'email' => MC8_EMAIL, 'campagne' => 'c1']) . "\n");
        $t->artisan('crm:campagne:retours', ['file' => $f])->assertExitCode(0)->run();
        unlink($f);
    };
    $journaliste = static fn (): int => (int) DB::table('journalists')->insertGetId(['workspace_id' => $ws, 'first_name' => 'Jeanne', 'last_name' => 'Fictive', 'email' => MC8_EMAIL, 'source' => 'ours', 'opt_out' => false, 'created_at' => now(), 'updated_at' => now()]);
    match ($voie) {
        'art21' => $rgpd('opposition'),
        'art17' => $rgpd('erasure'),
        'registre' => mc8Dans(fn () => (new RegistreOppositionManuel)->inscrire($ws, 'adresse', MC8_EMAIL, 'demande fictive', 'test')),
        'registre_import' => mc8Dans(function () use ($ws): void {
            $import = new ImportOppositions;
            $csv = "autre@example.test\n" . MC8_EMAIL . "\n";
            $import->confirmer($ws, 'u1', $csv, $import->simuler($ws, 'u1', $csv)['jeton']);
        }),
        'stop_lien' => $t->post('/desinscription/' . JetonDesinscription::emettre($ws, InscriptionsEnvoi::creer($ws, MC8_EMAIL)))->assertOk(),
        'stop_reponse' => mc8Dans(fn () => (new OpposerAdresse(app(EnregistrerOpposition::class)))->executer($ws, ListeSuppression::empreinte(MC8_EMAIL), EnregistrerOpposition::CANAL_REPONSE)),
        'campagne' => $retour('desinscription'),
        'plainte' => $retour('plainte'),
        'presse_opposition' => $t->postJson('/api/v1/journalists/' . $journaliste() . '/opt-out')->assertOk(),
        'presse_effacement' => $t->deleteJson('/api/v1/journalists/' . $journaliste())->assertNoContent(),
        'refus_appel' => app(CanauxContact::class)->ecarter($ws, (string) CleDePersonne::pour(MC8_EMAIL), 'telephone', $t->utilisateur),
        'refus_appel_prospect' => mc8Dans(fn () => DB::transaction(fn () => EcritureProspect::opposer($ws, mc8Prospect(), 'appel'))),
    };
}

/** @param array<string, mixed> $plus */
function mc8Prospect(array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => test()->espace, 'domaine' => substr($id, 0, 8) . '.example.test']);
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => test()->espace, 'site_id' => $id, 'url' => "https://annuaire.example/{$id}", 'moteur' => 'http', 'nom' => 'Jeanne Fictive', 'telephone' => '+33199000071',
        'email_empreinte' => ListeSuppression::empreinte(MC8_EMAIL)]);

    return $id;
}

/** @return Collection<int, stdClass> les événements de transmission, accusé neutre exclu */
function mc8Evenements(): Collection
{
    return DB::table('crm_outbound_events')->whereIn('event_type', ['consent_optout', 'erasure'])->whereRaw("payload ->> 'subject_ref' LIKE 'site:transmission:%'")->orderBy('id')
        ->get(['*', DB::raw("payload ->> 'subject_ref' AS ref")]);
}

/** @return list<string> « type référence », triés */
function mc8Recus(): array
{
    return mc8Evenements()->map(fn (stdClass $e): string => $e->event_type . ' ' . $e->ref)->sort()->values()->all();
}

/** @param list<string> $refs */
function mc8Attendus(string $type, array $refs): array
{
    $l = array_map(static fn (string $r): string => "{$type} {$r}", $refs);
    sort($l);

    return $l;
}

/** Rien de la personne en clair dans l'outbox, ni un sha256 nu de son numéro. */
function mc8RienEnClair(string $texte): void
{
    foreach ([MC8_EMAIL, 'Jeanne', 'Fictive', '99000071', '99 00 00 71', hash('sha256', '+33199000071'), hash('sha256', '0199000071')] as $interdit) {
        expect(str_contains($texte, $interdit))->toBeFalse("« {$interdit} » ne doit pas sortir");
    }
}

dataset('mc8_tableau', function () {
    foreach (array_keys(MC8_VOIES) as $voie) {
        yield "{$voie} · aucune transmission" => [$voie, 0, null];
        foreach ([1, 2] as $nombre) {
            foreach (MC8_ETATS as $etat) {
                yield "{$voie} · " . ($nombre === 1 ? 'une' : 'plusieurs') . " · {$etat}" => [$voie, $nombre, $etat];
            }
        }
    }
});

test('chaque transmission de la personne part une fois, et chaque réponse du site laisse le bon état', function (string $voie, int $nombre, ?string $etat) {
    $contact = mc8Contact();
    $collegue = mc8Contact(['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => MC8_COLLEGUE]); // même standard
    mc8Transmission('validee', $collegue, ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => MC8_COLLEGUE]);
    $refs = [];
    for ($i = 0; $i < $nombre; $i++) {
        $refs[] = mc8Transmission((string) $etat, $contact);
    }

    mc8Geste($voie);
    $attendus = mc8Attendus(MC8_VOIES[$voie], $refs);
    expect(mc8Recus())->toBe($attendus);
    if ($voie !== 'refus_appel_prospect') { // un prospect ne se crée pas deux fois
        $this->travel(1)->minutes();
        mc8Geste($voie);
        expect(mc8Recus())->toBe($attendus);
    }
    mc8RienEnClair(json_encode(DB::table('crm_outbound_events')->get(), JSON_THROW_ON_ERROR));

    $depart = now()->toImmutable();
    foreach ([200 => ['sent', 1, 'acquitte'], 422 => ['gave_up', 1, 'abandonne'], 503 => ['pending', 0, 'en_attente'], 'silence' => ['pending', 0, 'en_attente']] as $reponse => [$statut, $essais, $suivi]) {
        $this->travelTo($depart);
        DB::update("UPDATE crm_outbound_events SET status = 'pending', attempts = 0, sent_at = NULL, last_error = NULL, next_attempt_at = now() - interval '10 days', payload = payload - 'alerte_24h_le' - 'suivi_72h_le' - 'suivi_72h_etat'");
        $this->reponse = $reponse;
        $avant = Http::recorded()->count();
        $this->artisan('crm:flush-outbound')->assertExitCode(0)->run();
        expect(mc8Evenements()->map(fn (stdClass $e): array => [$e->status, $e->attempts])->unique()->values()->all())->toBe($nombre === 0 ? [] : [[$statut, $essais]], "réponse {$reponse}");
        if ($reponse !== 'silence') { // un site muet n'est pas enregistré par le simulateur
            $corps = Http::recorded()->slice($avant)->map(fn ($p): array => json_decode($p[0]->body(), true))->filter(fn (array $c): bool => str_starts_with($c['subject_ref'] ?? '', 'site:transmission:'));
            expect($corps->pluck('subject_ref')->sort()->values()->all())->toBe(collect($refs)->sort()->values()->all());
            foreach ($corps as $c) {
                expect($c['event_type'])->toBe(MC8_VOIES[$voie])->and($c['email_hash'])->toBe(hash('sha256', MC8_EMAIL))->and($c['telephone_hash'])->toBe(hash_hmac('sha256', '+33199000071', str_repeat('k', 32)));
                mc8RienEnClair(json_encode($c, JSON_THROW_ON_ERROR));
            }
        }
        foreach ([[25, $reponse === 200 ? 0 : $nombre, 0], [73, $reponse === 200 ? 0 : $nombre, $nombre]] as [$heures, $alertes, $suivis]) {
            $this->travelTo($depart->addHours($heures));
            $this->artisan('crm:flush-outbound')->assertExitCode(0)->run();
            $p = mc8Evenements()->map(fn (stdClass $e): array => json_decode($e->payload, true));
            expect($p->whereNotNull('alerte_24h_le')->count())->toBe($alertes, "alerte, {$reponse}, {$heures} h")->and($p->where('suivi_72h_etat', $suivi)->count())->toBe($suivis, "suivi, {$reponse}, {$heures} h");
        }
    }
})->with('mc8_tableau');

test('file en panne pendant le geste : le geste reste acquis, et le rattrapage rend exactement la même case, une fois', function (string $voie, int $nombre, ?string $etat) {
    $contact = mc8Contact();
    $refs = [];
    for ($i = 0; $i < $nombre; $i++) {
        $refs[] = mc8Transmission((string) $etat, $contact);
    }
    DB::statement('ALTER TABLE crm_outbound_events ADD CONSTRAINT panne_fictive CHECK (false)');
    mc8Geste($voie);
    expect(DB::table('crm_outbound_events')->count())->toBe(0)
        ->and(DB::table('opt_out')->count() + mc8Dans(fn (): int => DB::table('contacts')->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->count()))->toBeGreaterThan(0);
    DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT panne_fictive');
    $geste = now()->toImmutable();
    $this->travel(2)->days();

    // Un effacement de presse ne laisse pas de trace qui le distingue d'une opposition de presse.
    $attendus = mc8Attendus($voie === 'presse_effacement' ? 'consent_optout' : MC8_VOIES[$voie], $refs);
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01'])->assertExitCode(0)->run();
    expect(mc8Recus())->toBe([]);
    foreach ([1, 2] as $_) {
        $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
        expect(mc8Recus())->toBe($attendus);
    }
    foreach (mc8Evenements() as $e) { // l'heure du geste, au jour près : ni celle du rattrapage, ni le futur
        expect(json_decode($e->payload, true)['geste_le'])->toBeLessThanOrEqual($geste->endOfDay()->toIso8601String());
    }
})->with('mc8_tableau');
