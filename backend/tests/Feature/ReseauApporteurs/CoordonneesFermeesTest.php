<?php

/**
 * Une coordonnée fermée n'est pas une personne opposée. Données fictives.
 *
 *  - Un rebond, ou une syntaxe invalide, ferme l'ADRESSE : la transmission n'est ni écartée ni vidée, l'adresse n'est écrite sur aucune fiche.
 *  - Un numéro que refuse le groupe d'homonymes d'une fusion (`contacts.metadata.homonymes_fusion`) n'est écrit ni remis par une transmission ; la
 *    personne transmise, elle, n'est ni opposée ni marquée.
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Ingest\SituationEnrichissement;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CFT_EMAIL = 'jeanne@example.test';
const CFT_ANCIEN = 'ancienne@example.test';
const CFT_TEL = '+33199000010';
const CFT_TEL_REFUS = '+33199000020';

beforeEach(function (): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = B::espace();
    $this->owner = B::compte($this->ws);
    $this->actingAs($this->owner);
});

function cftFermer(string $email, string $raison): void
{
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte($email), 'reason' => $raison, 'source' => 'test', 'occurrences' => 1]);
}

/** @param array<string, mixed> $personne */
function cftRecevoir(array $personne = [], ?string $carnet = null, int $sequence = 1): array
{
    $ws = test()->ws;
    $id = (string) Str::uuid();
    $statut = B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, [
        'event_id' => $id, 'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => $carnet ?? 'site:carnet-interlocuteur:' . Str::uuid(), 'apporteur_ref' => B::APPORTEUR,
        'sequence' => $sequence, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false], 'information_art14' => ['version' => 'information-article-14/v5'],
        'personne' => $personne + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Directrice', 'email' => CFT_EMAIL, 'telephone' => CFT_TEL]]));

    return [$statut, B::lire($ws, 'reseau_enrichissements', ['event_id' => $id])];
}

function cftAppliquer(int $id, array $choix = ['creer_nouvelle' => true]): string
{
    return app(AppliquerEnrichissement::class)->appliquer(test()->ws, $id, (string) test()->owner->id, $choix);
}

function cftEffet(int $id, int $contact, string $champ): ?string
{
    $d = B::dans(test()->ws, fn (): ?array => app(SituationEnrichissement::class)->detail(test()->ws, $id));

    return collect(collect($d['personnes_candidates'])->firstWhere('id', $contact)['champs'])->firstWhere('champ', $champ)['effet'] ?? null;
}

dataset('cft_faits', ['rebond dur' => ListeSuppression::REBOND_DUR, 'rebonds temporaires répétés' => ListeSuppression::REBOND_TEMPORAIRE, 'syntaxe invalide' => ListeSuppression::SYNTAXE_INVALIDE]);

// ── L'adresse fermée par un fait ────────────────────────────────────────────

test('rebond ou syntaxe invalide : la transmission est mise en file entière, puis la personne est créée sans cette adresse', function (string $raison, bool $avant) {
    $avant && cftFermer(CFT_EMAIL, $raison);
    [$statut, $l] = cftRecevoir();
    $avant || cftFermer(CFT_EMAIL, $raison);
    expect($statut)->toBe('queued')->and($l->statut)->toBe('a_valider')->and(json_decode($l->charge, true)['personne']['email'])->toBe(CFT_EMAIL);

    cftAppliquer((int) $l->id);
    $c = DB::table('contacts')->sole();
    expect([$c->first_name, $c->last_name, $c->email, $c->email_status, $c->phone, $c->title])->toBe(['Jeanne', 'Exemple', null, null, CFT_TEL, 'Directrice'])
        ->and($c->metadata === null || ! str_contains($c->metadata, 'ecarte'))->toBeTrue();
    $l = B::lire($this->ws, 'reseau_enrichissements', ['id' => $l->id]);
    expect($l->statut)->toBe('validee')->and(json_decode($l->charge, true)['personne']['email'])->toBe(CFT_EMAIL);
})->with('cft_faits')->with(['avant la réception' => true, 'avant la décision' => false]);

test('plainte ou décision humaine : la personne reste opposée, comme avant', function (string $raison) {
    cftFermer(CFT_EMAIL, $raison);
    [$statut, $l] = cftRecevoir();
    expect($statut)->toBe('opposee')->and($l->charge)->toBe('{}');
})->with([ListeSuppression::PLAINTE, ListeSuppression::MANUEL]);

test('rebond : un carnet retransmis sous une adresse valable reste ouvert, et une fiche connue à cette adresse n’est pas une fiche opposée', function () {
    cftFermer(CFT_ANCIEN, ListeSuppression::REBOND_DUR);
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    cftRecevoir(['email' => CFT_ANCIEN], $carnet);
    [$statut, $l] = cftRecevoir([], $carnet, 2);
    expect($statut)->toBe('queued');
    cftAppliquer((int) $l->id);
    expect(DB::table('contacts')->sole()->email)->toBe(CFT_EMAIL);
});

test('rebond : une fiche sans adresse est complétée du reste, l’écran l’annonce, et le lot s’annule sans vider la transmission', function () {
    cftFermer(CFT_EMAIL, ListeSuppression::REBOND_DUR);
    $e = B::fiche($this->ws);
    $c = B::contact($this->ws, $e);
    [, $l] = cftRecevoir();
    expect(cftEffet((int) $l->id, $c, 'personne.email'))->toBe('laisse')->and(cftEffet((int) $l->id, $c, 'personne.telephone'))->toBe('rempli');
    $lot = cftAppliquer((int) $l->id, ['entreprise_id' => $e, 'contact_id' => $c]);
    $fiche = B::lire($this->ws, 'contacts', ['id' => $c]);
    expect([$fiche->email, $fiche->person_key, $fiche->phone])->toBe([null, null, CFT_TEL])->and(array_column(B::journal($this->ws, $lot), 'champ'))->not->toContain('email');
    app(AnnulerLotEnrichissement::class)->annuler($this->ws, $lot, $this->owner);
    $l = B::lire($this->ws, 'reseau_enrichissements', ['id' => $l->id]);
    expect($l->statut)->toBe('annulee')->and($l->charge)->toContain(CFT_EMAIL)->and(B::lire($this->ws, 'contacts', ['id' => $c])->phone)->toBeNull();
});

test('rebond : une adresse différente de celle de la fiche reste un refus, fermée ou non', function () {
    cftFermer(CFT_EMAIL, ListeSuppression::REBOND_DUR);
    $e = B::fiche($this->ws);
    $c = B::contact($this->ws, $e, ['email' => CFT_ANCIEN]);
    [, $l] = cftRecevoir();
    expect(cftEffet((int) $l->id, $c, 'personne.email'))->toBe('bloquant')
        ->and(fn () => cftAppliquer((int) $l->id, ['entreprise_id' => $e, 'contact_id' => $c]))->toThrow(EnrichissementRefuse::class);
});

// ── Le numéro refusé par le groupe d'homonymes ──────────────────────────────

/**
 * Une vraie fusion : « Marc Homonyme » est sur les deux fiches, sous deux numéros. Il refuse les appels sur la fiche ABSORBÉE : le numéro qu'il a sur
 * la fiche gardée est refusé aussi. Rend la fiche gardée.
 */
function cftGroupe(bool $refus): int
{
    $ws = test()->ws;
    $garde = B::fiche($ws);
    $absorbee = B::fiche($ws, ['siren' => null, 'foreign_id' => 'zz-1', 'country_code' => 'BE']);
    $reste = B::contact($ws, $absorbee, ['first_name' => 'Marc', 'last_name' => 'Homonyme', 'phone' => CFT_TEL_REFUS]);
    $jumeau = B::contact($ws, $garde, ['first_name' => 'Marc', 'last_name' => 'Homonyme']);
    B::dans($ws, fn (): int => app(FusionFiches::class)->fusionner($ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
    expect(json_decode((string) B::lire($ws, 'contacts', ['id' => $reste])->metadata, true)[FusionFiches::CLE_HOMONYMES])->toBe([$jumeau]);
    B::dans($ws, fn () => DB::table('contacts')->where('id', $jumeau)->update(['phone' => CFT_TEL])); // corrigé à la main depuis
    $refus && cftRefuser();

    return $garde;
}

/** « Marc Homonyme » refuse les appels, sur la fiche absorbée seulement : aucune liste n'est touchée. */
function cftRefuser(): void
{
    B::dans(test()->ws, fn () => DB::table('contacts')->where('phone', CFT_TEL_REFUS)->update(['metadata' => DB::raw("metadata || '{\"telephone_ecarte_le\": \"2026-12-01\"}'")]));
}

test('numéro refusé par le groupe d’homonymes : la personne est créée sans lui, ni opposée ni marquée ; sans refus, il est écrit', function (bool $refus) {
    $garde = cftGroupe($refus);
    [, $l] = cftRecevoir();
    // L'écran l'annonce avant : dans cette entreprise, pas pour une nouvelle.
    $d = B::dans($this->ws, fn (): ?array => app(SituationEnrichissement::class)->detail($this->ws, (int) $l->id));
    expect($d['entreprises_candidates'][0]['coordonnees_fermees'])->toBe($refus ? ['telephone'] : [])->and($d['coordonnees_fermees'])->toBe([]);
    cftAppliquer((int) $l->id, ['entreprise_id' => $garde, 'creer_nouvelle' => true]);
    $c = DB::table('contacts')->where('last_name', 'Exemple')->sole();
    expect($c->phone)->toBe($refus ? null : CFT_TEL)->and($c->email)->toBe(CFT_EMAIL)->and($c->metadata === null || ! str_contains($c->metadata, 'telephone_ecarte_le'))->toBeTrue()
        ->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $l->id])->statut)->toBe('validee');
})->with(['refus' => true, 'sans refus' => false]);

test('numéro refusé par le groupe : une fiche existante n’est ni complétée ni proposée avec lui, et l’écran l’annonce', function (?string $actuel, bool $refus) {
    $garde = cftGroupe($refus);
    $c = B::contact($this->ws, $garde, ['phone' => $actuel]);
    [, $l] = cftRecevoir(['email' => null]);
    expect(cftEffet((int) $l->id, $c, 'personne.telephone'))->toBe($refus ? 'laisse' : ($actuel === null ? 'rempli' : 'conflit'));
    cftAppliquer((int) $l->id, ['entreprise_id' => $garde, 'contact_id' => $c]);
    expect(B::lire($this->ws, 'contacts', ['id' => $c])->phone)->toBe($refus || $actuel !== null ? $actuel : CFT_TEL)
        ->and(DB::table('propositions_champs')->where('champ', 'phone')->count())->toBe(! $refus && $actuel !== null ? 1 : 0);
})->with(['numéro vide' => null, 'autre numéro' => '+33199000030'])->with(['refus' => true, 'sans refus' => false]);

test('annuler un lot ne remet pas un ancien numéro que le groupe a refusé depuis', function (string $cas) {
    $garde = cftGroupe(false);
    $c = B::contact($this->ws, $garde, ['phone' => $cas === 'numéro' ? CFT_TEL : '+33199000030']);
    [, $l] = cftRecevoir(['email' => null, 'telephone' => '+33199000040']);
    $lot = cftAppliquer((int) $l->id, ['entreprise_id' => $garde, 'contact_id' => $c, 'conflits_acceptes' => ['personne' => ['phone']]]);
    $cas === 'numéro' && cftRefuser();
    $r = app(AnnulerLotEnrichissement::class)->annuler($this->ws, $lot, $this->owner);
    expect(B::lire($this->ws, 'contacts', ['id' => $c])->phone)->toBe($cas === 'numéro' ? '+33199000040' : '+33199000030')
        ->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $l->id])->statut)->toBe('annulee');
    if ($cas === 'numéro') {
        expect(collect($r['laissees'])->firstWhere('champ', 'phone')['message'])->toContain('ancien numéro refusé');
    }
})->with(['numéro', 'témoin']);
