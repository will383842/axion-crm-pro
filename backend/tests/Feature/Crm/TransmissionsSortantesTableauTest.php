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
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Outbound\AccuseTransmissions;
use App\Crm\Outbound\TransmissionsSortantes;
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

function mc8Geste(string $voie, string $email = MC8_EMAIL, ?string $prospect = null): void
{
    $t = test();
    $ws = $t->espace;
    $rgpd = static function (string $type) use ($t, $ws, $email): void {
        $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => $type, 'status' => 'pending', 'subject_email' => $email, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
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
        'refus_appel' => app(CanauxContact::class)->ecarter($ws, (string) CleDePersonne::pour($email), 'telephone', $t->utilisateur),
        'refus_appel_prospect' => mc8Dans(fn () => DB::transaction(fn () => EcritureProspect::opposer($ws, $prospect ?? mc8Prospect(), 'appel'))),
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
            // La base admet le retour neutre : il part à part, vers la console du réseau, sans rien dire de l'opposition.
            [$neutres, $corps] = $corps->partition(fn (array $c): bool => $c['event_type'] === AccuseTransmissions::EVENT_TYPE);
            expect($neutres->flatMap(fn (array $c): array => array_keys($c))->unique()->diff(['schema_version', 'event_id', 'event_type', 'subject_ref', 'origin', 'occurred_at'])->all())->toBe([]);
            expect($corps->pluck('subject_ref')->sort()->values()->all())->toBe(collect($refs)->sort()->values()->all());
            foreach ($corps as $c) {
                expect($c['event_type'])->toBe(MC8_VOIES[$voie])->and($c['email_hash'])->toBe(hash('sha256', MC8_EMAIL))->and($c)->not->toHaveKey('telephone_hash');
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

// ── Suite de gestes × état × ce que porte la transmission × fiche × voisins × chemin ────────────────────────────

/** Suite => [ses gestes, avis attendus, avis attendus si la file a manqué TOUS les gestes (un effacement vaut opposition)]. */
const MC8_SUITES = [
    'un seul refus' => [['art21'], ['consent_optout'], ['consent_optout']],
    'un seul refus d’appel' => [['refus_appel'], ['consent_optout'], ['consent_optout']],
    'opposition puis effacement' => [['art21', 'art17'], ['consent_optout', 'erasure'], ['erasure']],
    'refus d’appel puis opposition' => [['refus_appel', 'art21'], ['consent_optout'], ['consent_optout']],
    'deux fois le même' => [['art17', 'art17'], ['erasure'], ['erasure']],
];
/** Ce que porte chaque transmission de la personne : [adresse, numéro]. Adresse et numéro, seule : le tableau du haut. */
const MC8_PORTE = ['adresse seule' => [[true, false]], 'numéro seul' => [[false, true]], 'les trois à la fois' => [[true, true], [true, false], [false, true]]];

dataset('mc8_suites', function () {
    foreach (array_keys(MC8_SUITES) as $suite) {
        foreach ([true, false] as $fiche) {
            foreach (['direct', 'rattrapage du dernier geste', 'rattrapage de tous les gestes'] as $chemin) {
                if ($chemin !== 'rattrapage du dernier geste' || count(MC8_SUITES[$suite][0]) > 1) {
                    yield "{$suite} · fiche " . ($fiche ? 'présente' : 'absente') . " · {$chemin}" => [$suite, $fiche, $chemin];
                }
            }
        }
    }
});

/** Une transmission dans un autre espace. */
function mc8Ailleurs(string $espace, Closure $f): mixed
{
    [$ici, test()->espace] = [test()->espace, $espace];
    try {
        return $f();
    } finally {
        test()->espace = $ici;
    }
}

/** La réception, ou la décision, ferme le carnet de chacune de ces transmissions : la ligne est vidée. */
function mc8Vider(array $refs): void
{
    foreach (DB::table('reseau_enrichissements')->whereIn('subject_ref', $refs)->get() as $l) {
        $carnet = json_decode($l->charge, true)['carnet_ref'] ?? null;
        if ($carnet !== null) {
            WorkspaceContext::run($l->workspace_id, fn () => app(ReseauEnrichissementIngest::class)->ecarterCarnet($l->workspace_id, $carnet));
        }
    }
    // Un effacement au CRM met à l'écart SANS vider (`TransmissionsDuDemandeur`) : ces lignes sont vidées ici à la main, comme à l'échéance.
    DB::table('reseau_enrichissements')->whereIn('subject_ref', $refs)->where('statut', 'opposee')->whereRaw("jsonb_exists(charge, 'mise_a_l_ecart')")->update(['charge' => '{}']);
    expect(DB::table('reseau_enrichissements')->whereIn('subject_ref', $refs)->pluck('charge')->unique()->all())->toBe(['{}']);
}

test('chaque transmission de CETTE personne reçoit le bon avis, une fois, et jamais un voisin', function (string $suite, bool $avecFiche, string $chemin) {
    [$gestes, $direct, $toutManque] = MC8_SUITES[$suite];
    $autreEspace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'autre', 'name' => 'Autre', 'settings' => []])->id;
    $lettre = static fn (int $i): string => chr(97 + intdiv($i, 26)) . chr(97 + $i % 26);
    $personnes = $attendus = $noms = [];
    $i = 0;
    foreach ([...MC8_ETATS, 'opposee'] as $etat) { // toutes dans la même base : chacune est aussi la voisine des autres
        foreach (MC8_PORTE as $porte => $lots) {
            $nom = ['prenom' => 'Jeanne', 'nom' => 'Fictive' . $lettre($i++)];
            $email = "personne{$i}@example.test";
            $tel = '+33199' . sprintf('%06d', $i);
            $depart = $etat === 'opposee' ? 'a_valider' : $etat;
            $contact = $avecFiche ? mc8Contact(['first_name' => $nom['prenom'], 'last_name' => $nom['nom'], 'email' => $email, 'phone' => $tel]) : null;
            $transmettre = static fn (array $lot): string => mc8Transmission($depart, null, $nom + ['email' => $lot[0] ? $email : null, 'telephone' => $lot[1] ? $tel : null]);
            $siennes = array_map($transmettre, $lots);
            $loin = mc8Ailleurs($autreEspace, fn (): string => $transmettre($lots[0]));
            // Voisins : un collègue au même standard, un homonyme ; et les mêmes, déjà opposés, sur une ligne vidée d'un autre carnet.
            $voisins = [];
            // Sur les deux portées où le numéro compte : ailleurs, les personnes de la base sont déjà des voisines.
            foreach ($porte === 'adresse seule' ? [] : ['collegue' => ['prenom' => 'Paul', 'nom' => 'Voisin' . $lettre($i)], 'homonyme' => $nom] as $genre => $voisin) {
                $numero = static fn (string $prefixe): string => $genre === 'collegue' ? $tel : $prefixe . sprintf('%06d', $i);
                $noms[$voisins[] = mc8Transmission($depart, null, $voisin + ['email' => "{$genre}{$i}@example.test", 'telephone' => $numero('+33198')])] = "{$etat}, {$porte}, {$genre}";
                $deja = ['email' => "{$genre}bis{$i}@example.test", 'telephone' => $numero('+33197')] + ($genre === 'collegue' ? ['nom' => 'Autre' . $lettre($i)] : []) + $voisin;
                $noms[$oppose = mc8Transmission('a_valider', null, $deja)] = "{$etat}, {$porte}, {$genre} déjà opposé";
                (new TransmissionsSortantes)->signaler(PersonneDuRefus::parAdresse($deja['email']), 'rgpd_art21', 'essai');
                mc8Vider([$oppose]);
                $attendus[$oppose] = ['consent_optout'];
            }
            foreach ($siennes as $n => $ref) {
                $noms[$ref] = "{$etat}, {$porte}, transmission {$n}";
            }
            $noms[$loin] = "{$etat}, {$porte}, autre espace";
            // Sans fiche ni prospect, un numéro transmis seul ne dit rien de l'adresse qui s'oppose : personne ne peut les relier.
            $reliable = $porte !== 'numéro seul' || $avecFiche || in_array('refus_appel', $gestes, true);
            // Limite écrite : une ligne vidée alors que la file n'a rien su ne dit plus de qui il s'agit.
            $perdue = $etat === 'opposee' && $chemin === 'rattrapage de tous les gestes';
            $avis = ! $reliable || $perdue ? [] : ($chemin === 'rattrapage de tous les gestes' ? $toutManque : $direct);
            // Un refus d'appel ne vaut que dans son espace : seul, il ne dit rien de l'autre ; et la ligne vidée après lui y est perdue.
            $rienLoin = $gestes[0] === 'refus_appel' && (count($gestes) === 1 || $etat === 'opposee');
            $attendus += array_fill_keys($siennes, $avis) + [$loin => $rienLoin ? [] : $avis] + array_fill_keys($voisins, []);
            $prospect = ! $avecFiche && in_array('refus_appel', $gestes, true)
                ? mc8Dans(fn (): string => mc8Prospect(['nom' => $nom['prenom'] . ' ' . $nom['nom'], 'telephone' => $tel, 'email_empreinte' => ListeSuppression::empreinte($email)])) : null;
            $personnes[] = ['email' => $email, 'prospect' => $prospect, 'vider' => $etat === 'opposee' ? [...$siennes, $loin] : []];
        }
    }

    foreach ($gestes as $n => $geste) {
        $panne = $chemin === 'rattrapage de tous les gestes' || ($chemin === 'rattrapage du dernier geste' && $n === count($gestes) - 1);
        if ($panne) {
            DB::statement('ALTER TABLE crm_outbound_events ADD CONSTRAINT panne_fictive CHECK (false) NOT VALID');
        }
        foreach ($personnes as $p) {
            mc8Geste($geste === 'refus_appel' && ! $avecFiche ? 'refus_appel_prospect' : $geste, $p['email'], $p['prospect']);
            if ($n === 0 && $p['vider'] !== []) {
                mc8Vider($p['vider']);
            }
        }
        if ($panne) {
            DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT panne_fictive');
        }
        $this->travel(1)->minutes();
    }
    // Sur le chemin direct aussi : le rattrapage qui suit n'ajoute rien.
    $recus = static function () use ($noms): array {
        $r = array_fill_keys(array_values($noms), []);
        foreach (mc8Evenements() as $e) {
            $r[$noms[$e->ref]][] = $e->event_type;
        }

        return array_map(static fn (array $t): array => collect($t)->sort()->values()->all(), $r);
    };
    $voulu = [];
    foreach ($noms as $ref => $nom) {
        $voulu[$nom] = $attendus[$ref];
    }
    if ($chemin === 'direct') {
        expect($recus())->toBe($voulu);
    }
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
    expect($recus())->toBe($voulu);
    $contenu = json_encode(DB::table('crm_outbound_events')->get(), JSON_THROW_ON_ERROR);
    expect($contenu)->not->toContain('@example.test')->not->toContain('Jeanne')->not->toContain('ictive')->not->toContain('+33199')->not->toContain(hash('sha256', '+33199000001'));
})->with('mc8_suites');
