<?php

/**
 * Raccord MC-05/06/09 et MC-08 : ce que l'humain a CORRIGÉ à la validation, ou ANNULÉ, compte aussi dans l'avis rendu au site. Données fictives.
 * Les gestes sont les vrais : réception, validation, annulation, demande RGPD, registre, rattrapage. Aucun envoi réel.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Envoi\Conformite\ImportOppositions;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RTC_RECUE = 'recue@example.test';
const RTC_CORRIGEE = 'corrigee@example.test';
const RTC_TEL = '+33199000010';
const RTC_TEL_CORRIGE = '+33199000011';
const RTC_STANDARD = '+33199000099';

beforeEach(function (): void {
    $this->travelTo(now('Europe/Paris')->setTime(12, 0));
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $this->par = B::compte($this->ws);
    $this->actingAs($this->par);
    config(['crm.outbound.transmissions_enabled' => true, 'crm.ingest.business_workspace' => 'axion-ia', 'envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789', 'crm.ingest.hmac_secret' => str_repeat('fixture-', 6)]);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->refs = new ArrayObject;
});

function rtcPersonne(string $nom, ?string $email, ?string $tel): array
{
    [$prenom, $famille] = explode(' ', $nom, 2);

    return ['prenom' => $prenom, 'nom' => $famille, 'email' => $email, 'telephone' => $tel, 'fonction' => null];
}

/** Reçue par la vraie réception. */
function rtcRecevoir(string $cle, array $personne, ?string $carnet = null, string $siren = B::SIREN, ?string $id = null): int
{
    $id ??= (string) Str::uuid();
    $ws = test()->ws;
    B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, [
        'event_id' => $id, 'event_type' => 'reseau_enrichissement_contact', 'schema_version' => 1, 'occurred_at' => '2026-12-17T10:00:00Z', 'sequence' => 1768903200000,
        'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => $carnet ?? 'site:carnet-interlocuteur:' . Str::uuid(), 'apporteur_ref' => B::APPORTEUR,
        'entreprise' => ['siren' => $siren, 'siret' => null, 'denomination' => 'Exemple ' . $siren, 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => null, 'est_media' => false],
        'personne' => $personne, 'attestation_art13' => true, 'information_art14' => ['version' => 'information-article-14/v5'],
    ]));
    test()->refs['site:transmission:' . $id] = $cle;

    return (int) B::lire($ws, 'reseau_enrichissements', ['event_id' => $id])->id;
}

/** Validée par la vraie décision, avec ces corrections ; rend le lot. */
function rtcValider(int $id, array $corrections = [], array $choix = ['creer_nouvelle' => true]): string
{
    return app(AppliquerEnrichissement::class)->appliquer(test()->ws, $id, (string) test()->par->id, $choix + ($corrections === [] ? [] : ['valeurs' => ['personne' => $corrections]]));
}

function rtcAnnuler(string $lot): void
{
    app(AnnulerLotEnrichissement::class)->annuler(test()->ws, $lot, test()->par);
}

function rtcGeste(string $voie, string $valeur): void
{
    $ws = test()->ws;
    if (in_array($voie, ['art17', 'art21'], true)) {
        $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => $voie === 'art17' ? 'erasure' : 'opposition', 'status' => 'pending', 'subject_email' => $valeur, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        test()->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk();
    } elseif ($voie === 'numero') {
        B::dans($ws, fn () => (new OppositionParCanal)->inscrireTelephone($ws, $valeur, 'demande fictive', (string) Str::uuid()));
    } else {
        B::dans($ws, function () use ($ws, $valeur): void {
            $import = new ImportOppositions;
            $csv = "inconnue@example.test\n{$valeur}\n";
            $import->confirmer($ws, 'u1', $csv, $import->simuler($ws, 'u1', $csv)['jeton']);
        });
    }
}

/** Le geste, à chaud ou par le rattrapage ; à chaud, le rattrapage qui suit n'ajoute rien. */
function rtcJouer(string $voie, string $valeur, bool $panne): void
{
    config(['crm.outbound.transmissions_enabled' => ! $panne]);
    rtcGeste($voie, $valeur);
    config(['crm.outbound.transmissions_enabled' => true]);
    $direct = rtcRecus();
    test()->travel(1)->minutes();
    test()->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
    if (! $panne) {
        expect(rtcRecus())->toBe($direct);
    }
}

/** @return array<string, string> transmission → avis reçus par le site, dans l'ordre */
function rtcRecus(): array
{
    $r = [];
    foreach (TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->orderBy('id')->get(['event_type', DB::raw("payload ->> 'subject_ref' AS ref")]) as $e) {
        $cle = test()->refs[$e->ref];
        $r[$cle] = isset($r[$cle]) ? $r[$cle] . '+' . $e->event_type : $e->event_type;
    }
    ksort($r);

    return $r;
}

function rtcAttendu(string $voie, string ...$cles): array
{
    $r = array_fill_keys($cles, $voie === 'art17' ? 'erasure' : 'consent_optout');
    ksort($r);

    return $r;
}

dataset('rtc_droits', ['art. 17' => 'art17', 'art. 21' => 'art21']);
dataset('rtc_chemins', ['direct' => false, 'rattrapage' => true]);
dataset('rtc_corrections', [
    'adresse' => [['email' => RTC_CORRIGEE]],
    'adresse et nom' => [['email' => RTC_CORRIGEE, 'nom' => 'Corrigé']],
]);

// ── La personne corrigée ────────────────────────────────────────────────────

test('corrigée à la validation : retrouvée sous l’ancienne et la nouvelle adresse, lot gardé ou annulé, fiche retouchée ensuite', function (array $corrections, bool $annulee, string $adresse, string $voie, bool $panne) {
    $id = rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_RECUE, null));
    $lot = rtcValider($id, $corrections);
    if ($annulee) {
        rtcAnnuler($lot);
    } else { // plus rien sur la fiche ne garde la correction : seule la transmission la connaît
        B::dans($this->ws, fn () => DB::table('contacts')->update(['email' => 'retouche@example.test', 'person_key' => CleDePersonne::pour('retouche@example.test')]));
    }
    rtcRecevoir('voisin', rtcPersonne('Paul Voisin', 'voisin@example.test', null), siren: '732829320');
    rtcJouer($voie, $adresse, $panne);
    expect(rtcRecus())->toBe(rtcAttendu($voie, 'jeanne'));
    // Ce qui part : l'empreinte de l'adresse TRANSMISE, jamais celle que l'humain a corrigée.
    expect(DB::table('crm_outbound_events')->whereRaw("payload ->> 'subject_ref' IS NOT NULL")->selectRaw("payload ->> 'personne_email_hash' AS h")->value('h'))->toBe(hash('sha256', RTC_RECUE));
})->with('rtc_corrections')->with(['lot gardé' => false, 'lot annulé' => true])->with(['ancienne' => RTC_RECUE, 'nouvelle' => RTC_CORRIGEE])->with('rtc_droits')->with('rtc_chemins');

test('la correction relie ses autres transmissions, quand le nom est le même', function (string $adresse, string $voie, bool $panne) {
    rtcAnnuler(rtcValider(rtcRecevoir('corrigée', rtcPersonne('Jeanne Exemple', RTC_RECUE, null)), ['email' => RTC_CORRIGEE]));
    rtcRecevoir('sous l’ancienne', rtcPersonne('Jeanne Exemple', RTC_RECUE, null), siren: '732829320');
    rtcRecevoir('sous la nouvelle', rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null), siren: '552100554');
    rtcJouer($voie, $adresse, $panne);
    expect(rtcRecus())->toBe(rtcAttendu($voie, 'corrigée', 'sous l’ancienne', 'sous la nouvelle'));
})->with(['ancienne' => RTC_RECUE, 'nouvelle' => RTC_CORRIGEE])->with('rtc_droits')->with('rtc_chemins');

test('Paul transmis, corrigé en Jeanne : cette transmission est aux deux, les autres de chacun restent à chacun', function (string $qui, string $voie, bool $panne) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    rtcAnnuler(rtcValider(rtcRecevoir('corrigée', rtcPersonne('Paul Voisin', RTC_RECUE, RTC_TEL), $carnet), rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, RTC_TEL_CORRIGE)));
    rtcRecevoir('paul', rtcPersonne('Paul Voisin', RTC_RECUE, null), $carnet, '732829320');
    rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null), siren: '552100554');
    rtcJouer($voie, $qui === 'Paul' ? RTC_RECUE : RTC_CORRIGEE, $panne);
    expect(rtcRecus())->toBe(rtcAttendu($voie, 'corrigée', $qui === 'Paul' ? 'paul' : 'jeanne'));
})->with(['geste de Paul' => 'Paul', 'geste de Jeanne' => 'Jeanne'])->with('rtc_droits')->with('rtc_chemins');

test('seul le nom est corrigé, même adresse et même numéro : une personne, pas un doute', function (string $voie, string $valeur, bool $panne) {
    rtcAnnuler(rtcValider(rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_RECUE, RTC_TEL)), ['nom' => 'Corrigé']));
    rtcJouer($voie, $valeur, $panne);
    expect(rtcRecus())->toBe(rtcAttendu($voie, 'jeanne'));
})->with(['art. 17' => ['art17', RTC_RECUE], 'art. 21' => ['art21', RTC_RECUE], 'import' => ['import', RTC_RECUE], 'numéro' => ['numero', RTC_TEL]])->with('rtc_chemins');

test('numéro corrigé : l’opposition par numéro seul la retrouve sous les deux ; un collègue transmis au même numéro la rend muette, sauf si sa fiche est la seule à le porter', function (string $numero, bool $collegue, bool $panne) {
    rtcAnnuler(rtcValider(rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_RECUE, RTC_TEL)), ['telephone' => RTC_TEL_CORRIGE]));
    $collegue && rtcRecevoir('paul', rtcPersonne('Paul Voisin', 'voisin@example.test', $numero), siren: '732829320');
    rtcJouer('numero', $numero, $panne);
    // Le nouveau numéro est sur sa fiche, seule au CRM à le porter : le CRM l'a fermée aux appels, le site l'apprend, à chaud comme au rattrapage.
    expect(rtcRecus())->toBe($collegue && $numero === RTC_TEL ? [] : ['jeanne' => 'consent_optout']);
})->with(['ancien' => RTC_TEL, 'nouveau' => RTC_TEL_CORRIGE])->with(['seule' => false, 'collègue' => true])->with('rtc_chemins');

test('import d’un registre : l’adresse corrigée, connue de cette seule transmission, est concernée', function (bool $panne) {
    rtcAnnuler(rtcValider(rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_RECUE, null)), ['email' => RTC_CORRIGEE]));
    B::dans($this->ws, fn () => DB::table('contacts')->update(['email' => null, 'person_key' => null]));
    rtcJouer('import', RTC_CORRIGEE, $panne);
    expect(rtcRecus())->toBe(['jeanne' => 'consent_optout']);
})->with('rtc_chemins');

test('adresse partagée, geste sans nom : l’avis garde les traces des deux versions, une ligne vidée ensuite est retrouvée par l’autre', function () {
    rtcAnnuler($lot = rtcValider($id = rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_RECUE, null)), ['email' => RTC_CORRIGEE]));
    rtcRecevoir('paul', rtcPersonne('Paul Voisin', RTC_RECUE, null), siren: '732829320');
    rtcGeste('art17', RTC_RECUE);
    expect(rtcRecus())->toBe(['jeanne' => 'consent_optout', 'paul' => 'consent_optout']);
    B::dans($this->ws, function () use ($id): void {
        DB::table('contacts')->update(['email' => null, 'person_key' => null]);
        DB::table('reseau_enrichissements')->where('id', $id)->update(['statut' => 'opposee', 'charge' => '{}', 'cible_contact_id' => null]);
    });
    $this->travel(1)->minutes();
    rtcGeste('art17', RTC_CORRIGEE);
    expect(rtcRecus())->toBe(['jeanne' => 'consent_optout+erasure', 'paul' => 'consent_optout']);
});

test('corrigée au nom de la fiche, puis annulée : elle suit encore cette fiche, seul lien qui reste', function (string $voie, bool $panne) {
    $lot = rtcValider(rtcRecevoir('jeanne', rtcPersonne('Paul Voisin', null, null)), ['prenom' => 'Jeanne', 'nom' => 'Exemple']);
    B::dans($this->ws, fn () => DB::table('contacts')->update(['email' => RTC_CORRIGEE, 'person_key' => CleDePersonne::pour(RTC_CORRIGEE)]));
    rtcAnnuler($lot);
    rtcJouer($voie, RTC_CORRIGEE, $panne);
    expect(rtcRecus())->toBe(rtcAttendu($voie, 'jeanne'));
})->with('rtc_droits')->with('rtc_chemins');

// ── L'annulation réelle, puis le geste de l'autre personne ──────────────────

/** Paul rattaché par erreur à la fiche de Jeanne, chacun avec une autre transmission ; rend le lot. */
function rtcMauvaisRattachement(): string
{
    $ws = test()->ws;
    $entreprise = B::fiche($ws);
    $jeanne = B::contact($ws, $entreprise, ['last_name' => 'Exemple', 'email' => null, 'phone' => null]);
    rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null), siren: '732829320');
    rtcRecevoir('paul bis', rtcPersonne('Paul Voisin', RTC_RECUE, null), siren: '552100554');
    $paul = rtcRecevoir('paul', rtcPersonne('Paul Voisin', RTC_RECUE, RTC_TEL));
    B::dans($ws, fn () => DB::table('reseau_enrichissements')->where('id', $paul)->update(['candidats' => B::candidats($entreprise, $jeanne)]));
    $lot = rtcValider($paul, choix: ['entreprise_id' => $entreprise, 'contact_id' => $jeanne]);
    expect(B::lire($ws, 'contacts', ['id' => $jeanne])->email)->toBe(RTC_RECUE);

    return $lot;
}

test('rattachement annulé pour de vrai : le geste de l’un ne dit rien de l’autre', function (string $qui, string $voie, bool $panne) {
    $lot = rtcMauvaisRattachement();
    rtcAnnuler($lot);
    $jeanne = (int) B::lire($this->ws, 'contacts', ['last_name' => 'Exemple'])->id;
    B::dans($this->ws, fn () => DB::table('contacts')->where('id', $jeanne)->update(['email' => RTC_CORRIGEE, 'person_key' => CleDePersonne::pour(RTC_CORRIGEE)]));
    rtcJouer($voie, $qui === 'Paul' ? RTC_RECUE : RTC_CORRIGEE, $panne);
    expect(rtcRecus())->toBe($qui === 'Paul' ? rtcAttendu($voie, 'paul', 'paul bis') : rtcAttendu($voie, 'jeanne'));
})->with(['geste de Paul' => 'Paul', 'geste de Jeanne' => 'Jeanne'])->with('rtc_droits')->with('rtc_chemins');

test('Paul s’oppose, PUIS le lot est annulé et sa ligne vidée : l’effacement de Jeanne ne l’efface pas, le sien ne l’efface pas elle', function (string $qui, bool $panne) {
    $lot = rtcMauvaisRattachement();
    rtcGeste('art21', RTC_RECUE);
    rtcAnnuler($lot);
    $ligne = B::lire($this->ws, 'reseau_enrichissements', ['subject_ref' => array_search('paul', $this->refs->getArrayCopy(), true)]);
    expect([$ligne->statut, $ligne->charge])->toBe(['opposee', '{}'])->and($ligne->cible_contact_id)->not->toBeNull();
    B::dans($this->ws, fn () => DB::table('contacts')->where('id', $ligne->cible_contact_id)->update(['email' => RTC_CORRIGEE, 'person_key' => CleDePersonne::pour(RTC_CORRIGEE)]));
    $this->travel(1)->minutes();
    rtcJouer('art17', $qui === 'Paul' ? RTC_RECUE : RTC_CORRIGEE, $panne);
    expect(rtcRecus())->toBe($qui === 'Paul' ? ['paul' => 'consent_optout+erasure', 'paul bis' => 'consent_optout+erasure']
        : ['jeanne' => 'erasure', 'paul' => 'consent_optout', 'paul bis' => 'consent_optout']);
})->with(['geste de Paul' => 'Paul', 'geste de Jeanne' => 'Jeanne'])->with('rtc_chemins');

// ── Les traces gardées avec un avis sont celles de SA transmission ──────────

/** La transmission quitte la fiche : annulée, ou annulée ET vidée parce que la fiche est opposée (tout son carnet l'est alors). */
function rtcDetacher(string $lot, string $etat): void
{
    if ($etat === 'annulee') {
        B::dans(test()->ws, fn () => DB::table('reseau_enrichissements')->where('lot_id', $lot)->update(['statut' => 'annulee']));

        return;
    }
    rtcAnnuler($lot);
    foreach (array_intersect(['paul', 'paul, même carnet'], test()->refs->getArrayCopy()) as $cle) {
        expect(B::lire(test()->ws, 'reseau_enrichissements', ['subject_ref' => array_search($cle, test()->refs->getArrayCopy(), true)])->charge)->toBe('{}');
    }
}

test('Paul validé par erreur sur la fiche de Jeanne ; elle s’oppose, on annule, puis l’un demande son effacement : jamais celui de l’autre', function (string $qui, string $etat, bool $seule, bool $panne) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $entreprise = B::fiche($this->ws);
    $jeanne = B::contact($this->ws, $entreprise, ['email' => null, 'phone' => RTC_TEL_CORRIGE]);
    $paul = rtcRecevoir('paul', rtcPersonne('Paul Voisin', null, RTC_TEL), $carnet);
    rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null), siren: '732829320');
    B::dans($this->ws, fn () => DB::table('reseau_enrichissements')->where('id', $paul)->update(['candidats' => B::candidats($entreprise, $jeanne),
        'charge' => DB::raw("jsonb_set(charge, '{personne,email}', '\"" . RTC_RECUE . "\"')")]));
    $lot = rtcValider($paul, choix: ['entreprise_id' => $entreprise, 'contact_id' => $jeanne]);
    B::dans($this->ws, fn () => DB::table('contacts')->where('id', $jeanne)->update(['email' => RTC_CORRIGEE, 'person_key' => CleDePersonne::pour(RTC_CORRIGEE)]));
    $seule || rtcRecevoir('paul, même carnet', rtcPersonne('Paul Voisin', RTC_RECUE, null), $carnet, '552100554');

    rtcGeste('art21', RTC_CORRIGEE);
    expect(rtcRecus())->toBe(['jeanne' => 'consent_optout', 'paul' => 'consent_optout']);
    if ($qui === 'Paul') { // déjà dit pour la première : aucun nouvel avis ne porterait ses traces
        $this->travel(1)->minutes();
        rtcGeste('art21', RTC_RECUE);
    }
    rtcDetacher($lot, $etat);
    $this->travel(1)->minutes();
    rtcJouer('art17', $qui === 'Paul' ? RTC_RECUE : RTC_CORRIGEE, $panne);
    expect(rtcRecus())->toBe($qui === 'Paul'
        ? ['jeanne' => 'consent_optout', 'paul' => 'consent_optout+erasure'] + ($seule ? [] : ['paul, même carnet' => 'consent_optout+erasure'])
        : ['jeanne' => 'consent_optout+erasure', 'paul' => 'consent_optout']);
})->with(['effacement de Jeanne' => 'Jeanne', 'effacement de Paul' => 'Paul'])->with(['annulée' => 'annulee', 'annulée et vidée' => 'vidée'])->with(['seule de son carnet' => true, 'avec une autre ligne' => false])->with('rtc_chemins');

test('Paul corrigé en Jeanne, l’un s’oppose, la ligne est vidée : elle répond encore à l’autre, sans réunir leurs autres transmissions', function (string $premier, string $second, bool $panne) {
    $lignes = [rtcRecevoir('corrigée', rtcPersonne('Paul Voisin', RTC_RECUE, null)), rtcRecevoir('paul', rtcPersonne('Paul Voisin', RTC_RECUE, null), siren: '732829320'), rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null), siren: '552100554')];
    rtcAnnuler(rtcValider($lignes[0], rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null)));
    rtcGeste('art21', $premier);
    rtcGeste('art21', $second);
    B::dans($this->ws, function () use ($lignes): void { // plus rien ne porte leurs noms : il ne reste que les traces
        DB::table('contacts')->update(['email' => null, 'person_key' => null, 'last_name' => 'Vide']);
        DB::table('reseau_enrichissements')->whereIn('id', $lignes)->update(['statut' => 'opposee', 'charge' => '{}', 'cible_contact_id' => null]);
    });
    $this->travel(1)->minutes();
    rtcJouer('art17', $second, $panne);
    $sienne = $second === RTC_RECUE ? 'paul' : 'jeanne';
    expect(rtcRecus())->toBe(['corrigée' => 'consent_optout+erasure', 'jeanne' => $sienne === 'jeanne' ? 'consent_optout+erasure' : 'consent_optout', 'paul' => $sienne === 'paul' ? 'consent_optout+erasure' : 'consent_optout']);
})->with(['Paul puis Jeanne' => [RTC_RECUE, RTC_CORRIGEE], 'Jeanne puis Paul' => [RTC_CORRIGEE, RTC_RECUE]])->with('rtc_chemins');

/** Plus rien ne porte leurs noms ni leurs adresses : il ne reste que les traces gardées avec les avis. */
function rtcToutVider(): void
{
    B::dans(test()->ws, function (): void {
        DB::table('contacts')->update(['email' => null, 'phone' => null, 'person_key' => null, 'last_name' => 'Vide']);
        DB::table('reseau_enrichissements')->update(['statut' => 'opposee', 'charge' => '{}', 'cible_contact_id' => null, 'lot_id' => null]);
    });
    test()->travel(1)->minutes();
}

test('seule transmission connue, corrigée sous un autre nom puis vidée : l’effacement de chacun la retrouve', function (string $adresse, bool $panne) {
    rtcAnnuler(rtcValider(rtcRecevoir('corrigée', rtcPersonne('Paul Voisin', RTC_RECUE, null)), rtcPersonne('Jeanne Exemple', RTC_CORRIGEE, null)));
    rtcGeste('art21', RTC_RECUE);
    rtcToutVider();
    rtcJouer('art17', $adresse, $panne);
    expect(rtcRecus())->toBe(['corrigée' => 'consent_optout+erasure']);
})->with(['ancienne' => RTC_RECUE, 'nouvelle' => RTC_CORRIGEE])->with('rtc_chemins');

test('Paul et Jeanne à la même adresse, une transmission corrigée de l’un à l’autre, tout est vidé : elle ne les réunit pas, aucun effacement ne part', function (bool $panne) {
    // L'avis de la transmission à deux noms est le premier lu : c'est elle qui pourrait apprendre un nom à l'autre.
    $lot = rtcValider(rtcRecevoir('corrigée', rtcPersonne('Paul Voisin', RTC_RECUE, null), id: '00000000-0000-4000-8000-00000000000a'), ['prenom' => 'Jeanne', 'nom' => 'Exemple']);
    rtcAnnuler($lot);
    rtcRecevoir('paul', rtcPersonne('Paul Voisin', RTC_RECUE, null), siren: '732829320', id: 'eeeeeeee-0000-4000-8000-00000000000b');
    rtcRecevoir('jeanne', rtcPersonne('Jeanne Exemple', RTC_RECUE, null), siren: '552100554', id: 'ffffffff-0000-4000-8000-00000000000c');
    rtcGeste('art21', RTC_RECUE);
    $dits = ['corrigée' => 'consent_optout', 'jeanne' => 'consent_optout', 'paul' => 'consent_optout'];
    expect(rtcRecus())->toBe($dits);
    rtcToutVider();
    rtcJouer('art17', RTC_RECUE, $panne);
    expect(rtcRecus())->toBe($dits);
})->with('rtc_chemins');

// ── L'ancien numéro partagé ─────────────────────────────────────────────────

/** Qui refuse d'être appelé au standard, et comment. */
function rtcRefuserAuStandard(string $qui): void
{
    $ws = test()->ws;
    $contact = static fn (string $nom, string $prenom, ?string $email): int => B::contact($ws, B::fiche($ws, ['siren' => $nom === 'Voisin' ? '732829320' : '383960135', 'denomination' => 'Ailleurs']), ['last_name' => $nom, 'first_name' => $prenom, 'email' => $email, 'phone' => RTC_STANDARD, 'person_key' => CleDePersonne::pour($email)]);
    if ($qui === 'collègue et inconnue') { // cette adresse est peut-être l'une des siennes
        DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'inconnue@example.test'), 'phone' => RTC_STANDARD, 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
        $qui = 'collègue';
    }
    if ($qui === 'numéro seul') {
        DB::table('opt_out')->insert(['phone' => RTC_STANDARD, 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    } elseif ($qui === 'collègue, non marqué') { // il porte le numéro, mais rien ne dit que c'est lui qui a refusé
        $contact('Voisin', 'Paul', 'voisin@example.test');
        DB::table('opt_out')->insert(['phone' => RTC_STANDARD, 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    } else {
        $ids = [...($qui === 'même nom' ? [] : [$contact('Voisin', 'Paul', 'voisin@example.test')]), ...($qui === 'collègue' ? [] : [$contact('Exemple', 'Jeanne', null)])];
        B::dans($ws, fn () => (new OppositionParCanal)->inscrireChamp($ws, RTC_STANDARD, 'refus fictif', 'test'));
        foreach ($ids as $id) {
            B::dans($ws, fn () => EcartTelephone::marquerFiche($ws, $id));
        }
    }
}

test('ancien numéro partagé : le refus du collègue ferme le numéro, pas la personne ; le sien, ou un refus sans nom, la ferme', function (string $qui, bool $ferme, string $etat) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $t1 = rtcRecevoir('t1', rtcPersonne('Jeanne Exemple', RTC_RECUE, RTC_STANDARD), $carnet);
    $lot = rtcValider($t1, ['telephone' => RTC_TEL_CORRIGE]); // le standard est l'ancien numéro : reçu, puis remplacé
    $etat === 'lot annulé avant' && rtcAnnuler($lot);
    $t2 = rtcRecevoir('t2', rtcPersonne('Jeanne Exemple', null, null), $carnet, '552100554');
    rtcRefuserAuStandard($qui);
    if ($etat === 'lot annulé après') {
        rtcAnnuler($lot);
        expect(B::lire($this->ws, 'reseau_enrichissements', ['id' => $t1])->statut)->toBe($ferme ? 'opposee' : 'annulee');
    }
    $decider = static function (int $id): string {
        try {
            rtcValider($id);
        } catch (EnrichissementRefuse $e) {
            return $e->motif;
        }

        return 'aucun';
    };
    $motif = $decider($t2);
    expect($motif === 'aucun')->toBe(! $ferme)->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $t2])->statut)->toBe($ferme ? 'opposee' : 'validee');
    // Le numéro, lui, reste fermé : transmis de nouveau, il écarte la transmission, à la réception ou au plus tard à la décision.
    $t3 = rtcRecevoir('t3', rtcPersonne('Jeanne Exemple', null, RTC_STANDARD), siren: '443061841');
    $decider($t3);
    expect(B::lire($this->ws, 'reseau_enrichissements', ['id' => $t3])->statut)->toBe('opposee');
})->with([
    'collègue' => ['collègue', false], 'collègue, non marqué' => ['collègue, non marqué', true], 'même nom' => ['même nom', true], 'les deux' => ['les deux', true], 'numéro seul' => ['numéro seul', true],
    'collègue, et une adresse inconnue' => ['collègue et inconnue', true],
])->with(['lot gardé', 'lot annulé avant', 'lot annulé après']);

test('numéro saisi à la main puis remplacé, refusé ensuite au standard : l’annulation ne le remet jamais, et ne ferme la personne que si c’est elle', function (string $qui, bool $ferme) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $entreprise = B::fiche($this->ws);
    $jeanne = B::contact($this->ws, $entreprise, ['phone' => RTC_STANDARD, 'field_origins' => '{"phone":"declared"}']);
    $t1 = rtcRecevoir('t1', rtcPersonne('Jeanne Exemple', RTC_RECUE, RTC_TEL), $carnet);
    $lot = rtcValider($t1, choix: ['entreprise_id' => $entreprise, 'contact_id' => $jeanne, 'mettre_a_jour' => true, 'conflits_acceptes' => ['personne' => ['phone']]]);
    expect(B::lire($this->ws, 'contacts', ['id' => $jeanne])->phone)->toBe(RTC_TEL);
    $t2 = rtcRecevoir('t2', rtcPersonne('Jeanne Exemple', null, null), $carnet, '552100554');
    rtcRefuserAuStandard($qui);
    rtcAnnuler($lot);
    expect(B::lire($this->ws, 'contacts', ['id' => $jeanne])->phone)->toBe(RTC_TEL)
        ->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $t1])->statut)->toBe($ferme ? 'opposee' : 'annulee')
        ->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $t2])->statut)->toBe($ferme ? 'opposee' : 'a_valider');
    if (! $ferme) {
        rtcValider($t2);
        expect(B::lire($this->ws, 'reseau_enrichissements', ['id' => $t2])->statut)->toBe('validee');
    }
})->with(['collègue' => ['collègue', false], 'même nom' => ['même nom', true], 'numéro seul' => ['numéro seul', true], 'collègue, et une adresse inconnue' => ['collègue et inconnue', true]]);
