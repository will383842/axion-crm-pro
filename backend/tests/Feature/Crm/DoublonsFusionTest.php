<?php

/**
 * DOUBLONS — la FUSION et son ANNULATION (`FusionFiches`,
 * `crm:doublons:fusionner`, chantier 5).
 *
 * RÈGLE DE WILL : aucun contact supprimé, aucune fiche supprimée en dur, tout
 * est réversible. Chaque garde face à son témoin, prouvée par son EFFET :
 *  - tout ce qui pointait vers la fiche absorbée pointe vers la fiche gardée
 *    (personnes, étiquettes et protection, événements, fédération et
 *    antennes, activités, affaires, audiences, collectes, médias,
 *    journalistes, praticiens, personnes de la lettre) ;
 *  - la fiche absorbée est à la CORBEILLE, jamais supprimée — et la base
 *    refuse de la supprimer en dur, purges comprises ;
 *  - l'annulation remet la base EXACTEMENT dans son état d'avant ;
 *  - chaque refus n'écrit RIEN ;
 *  - le journal ne garde aucune coordonnée ;
 *  - la fusion automatique re-vérifie la preuve, et ne reprend jamais une
 *    paire défaite par un humain.
 *
 * Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Doublons\RefusFusion;
use App\Crm\FichesProtegees;
use App\Crm\Opposition\GardeCoordonnees;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->ws = F::espace();
    $ws = $this->ws;

    // La fiche INSEE (gardée) et l'organisateur sans SIREN (absorbé) : même
    // nom, même code postal, même site.
    $this->garde = F::fiche($ws, 'ZZ Omega', ['postcode' => '69010', 'website' => 'https://zz-omega.example.invalid', 'phone' => null]);
    $this->absorbee = F::sansSiren($ws, 'ZZ Omega', [
        'postcode' => '69010', 'website' => 'https://www.zz-omega.example.invalid/',
        'email_generic' => 'contact@zz-omega.example.invalid', 'phone' => '+33 4 00 00 00 10',
    ]);
    F::proteger($ws, $this->absorbee, FichesProtegees::TAG_ORGANISATEURS);
    $commun = F::tag($ws, 'zz-commun');
    F::lier($ws, $this->garde, $commun);
    F::lier($ws, $this->absorbee, $commun);
    F::lier($ws, $this->absorbee, F::tag($ws, 'zz-seulement-absorbee'));

    // Personnes : une seule côté absorbée ; deux homonymes (la gardée n'a pas
    // d'e-mail, l'absorbée en a un).
    $this->seule = F::contact($ws, $this->absorbee, 'Zoe', 'ZZSEULE', ['email' => 'zoe@zz-omega.example.invalid']);
    $this->jumelleGarde = F::contact($ws, $this->garde, 'Zed', 'ZZJUMEAU', ['phone' => '+33 6 00 00 00 11']);
    $this->jumelleAbsorbee = F::contact($ws, $this->absorbee, 'Zed', 'ZZJUMEAU', ['email' => 'zed@zz-omega.example.invalid', 'email_status' => 'valid', 'phone' => '+33 6 00 00 00 11']);

    // Événements : un seul côté absorbée, un aux deux.
    $evt = static fn (string $ref): int => (int) DB::table('events')->insertGetId([
        'workspace_id' => $ws, 'external_ref' => $ref, 'nom' => 'ZZ ' . $ref, 'type' => 'salon', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->evtSeul = $evt('zz-evt-seul');
    $this->evtCommun = $evt('zz-evt-commun');
    foreach ([[$this->evtSeul, $this->absorbee], [$this->evtCommun, $this->absorbee], [$this->evtCommun, $this->garde]] as [$e, $c]) {
        DB::table('event_organizers')->insert(['event_id' => $e, 'company_id' => $c, 'workspace_id' => $ws, 'created_at' => now()]);
    }

    // La fiche absorbée est une fédération, avec une antenne.
    DB::table('federations')->insert(['company_id' => $this->absorbee, 'workspace_id' => $ws, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact']);
    $this->antenne = F::fiche($ws, 'ZZ Omega Antenne');
    DB::table('federations')->insert(['company_id' => $this->antenne, 'workspace_id' => $ws, 'famille' => 'ordre', 'niveau' => 'departemental', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact', 'parent_company_id' => $this->absorbee]);

    // Tout le reste de ce qui pointe vers une fiche.
    $this->evenementMetier = (int) DB::table('business_events')->insertGetId([
        'workspace_id' => $ws, 'action' => 'zz.tag', 'resource_type' => 'company', 'resource_id' => (string) $this->absorbee, 'created_at' => now(),
    ]);
    $this->activite = (int) DB::table('activities')->insertGetId(['workspace_id' => $ws, 'type' => 'note', 'kind' => 'scraped', 'subject_type' => 'company', 'subject_id' => $this->absorbee, 'created_at' => now()]);
    $pipeline = (int) DB::table('crm_pipelines')->insertGetId(['workspace_id' => $ws, 'name' => 'ZZ Pipeline', 'slug' => 'zz-pipeline']);
    $etape = (int) DB::table('pipeline_stages')->insertGetId(['workspace_id' => $ws, 'pipeline_id' => $pipeline, 'slug' => 'zz-etape', 'name' => 'ZZ Étape']);
    $this->deal = (int) DB::table('deals')->insertGetId(['workspace_id' => $ws, 'company_id' => $this->absorbee, 'pipeline_id' => $pipeline, 'stage_id' => $etape]);
    $audience = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'ZZ Audience']);
    $this->membre = (int) DB::table('audience_members')->insertGetId(['workspace_id' => $ws, 'audience_id' => $audience, 'company_id' => $this->absorbee, 'contact_id' => $this->seule]);
    $this->collecte = (int) DB::table('scraper_runs')->insertGetId(['workspace_id' => $ws, 'source' => 'zz', 'status' => 'pending', 'company_id' => $this->absorbee]);
    $this->media = (int) DB::table('media')->insertGetId(['workspace_id' => $ws, 'name' => 'ZZ Média', 'media_type' => 'blog', 'company_id' => $this->absorbee]);
    $this->journaliste = (int) DB::table('journalists')->insertGetId(['workspace_id' => $ws, 'media_id' => $this->media, 'company_id' => $this->absorbee, 'last_name' => 'ZZ Journaliste']);
    $this->praticien = (int) DB::table('health_practitioners')->insertGetId(['workspace_id' => $ws, 'company_id' => $this->absorbee, 'nom' => 'ZZ Praticien', 'rpps' => '90000000001']);
    $this->personne = (int) DB::table('personnes')->insertGetId(['workspace_id' => $ws, 'company_id' => $this->absorbee, 'person_key' => hash('sha256', 'zz-personne'), 'premiere_source' => 'newsletter', 'premiere_source_at' => now(), 'legal_basis' => 'consent']);

    $this->paire = (int) DB::table('duplicate_flags')->insertGetId([
        'workspace_id' => $ws, 'entity_type' => 'company', 'entity_a_id' => $this->garde, 'entity_b_id' => $this->absorbee,
        'similarity' => 0.99, 'motif' => Rapprochement::NOM_CP_SITE, 'fusion_auto' => true, 'detected_at' => now(),
    ]);
});

function dfFusionner(string $ws, int $garde, int $absorbee, string $mode = FusionFiches::MODE_MANUEL, ?int $paire = null, string $motif = Rapprochement::NOM_CP_SITE): int
{
    return WorkspaceContext::run($ws, fn (): int => app(FusionFiches::class)->fusionner($ws, $garde, $absorbee, $motif, $mode, $paire, null, 'test'));
}

/** @return array<string, int> */
function dfAnnuler(string $ws, int $fusion): array
{
    return WorkspaceContext::run($ws, fn (): array => app(FusionFiches::class)->annuler($ws, $fusion, 'test'));
}

function dfRefus(callable $geste): ?string
{
    try {
        $geste();
    } catch (RefusFusion $r) {
        return $r->raison;
    }

    return null;
}

/**
 * Une photographie de TOUT ce que la fusion touche — hors `updated_at` et
 * `quality_score` (recalculés par les déclencheurs de la base).
 */
function dfPhoto(string $ws): string
{
    $photo = [];
    $tables = [
        'companies' => ['id', 'deleted_at', 'email_generic', 'phone', 'website', 'linkedin_url', 'first_info_at'],
        'contacts' => ['id', 'company_id', 'first_name', 'last_name', 'email', 'email_status', 'phone', 'linkedin_url', 'deleted_at'],
        'company_tag' => ['company_id', 'tag_id', 'assigned_by'],
        'event_organizers' => ['event_id', 'company_id'],
        'federations' => ['company_id', 'parent_company_id'],
        'activities' => ['id', 'subject_type', 'subject_id'],
        'deals' => ['id', 'company_id'],
        'audience_members' => ['id', 'company_id', 'contact_id'],
        'scraper_runs' => ['id', 'company_id'],
        'media' => ['id', 'company_id'],
        'journalists' => ['id', 'company_id'],
        'health_practitioners' => ['id', 'company_id'],
        'personnes' => ['id', 'company_id'],
        'duplicate_flags' => ['id', 'reviewed_at', 'resolution'],
        'business_events' => ['id', 'resource_type', 'resource_id'],
    ];
    foreach ($tables as $table => $colonnes) {
        $photo[$table] = DB::table($table)->where('workspace_id', $ws)->orderBy($colonnes[0])->orderBy($colonnes[1])->get($colonnes)->map(fn ($l) => (array) $l)->all();
    }

    return json_encode($photo, JSON_THROW_ON_ERROR);
}

test('la fusion rattache TOUT à la fiche gardée et met l absorbée à la corbeille, sans rien supprimer', function () {
    $contactsAvant = DB::table('contacts')->where('workspace_id', $this->ws)->count();
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);

    $absorbee = DB::table('companies')->where('id', $this->absorbee)->first();
    expect($fusion)->toBeGreaterThan(0)
        // À la corbeille, jamais supprimée.
        ->and($absorbee)->not->toBeNull()
        ->and($absorbee->deleted_at)->not->toBeNull()
        // Aucune personne supprimée.
        ->and(DB::table('contacts')->where('workspace_id', $this->ws)->count())->toBe($contactsAvant)
        ->and(DB::table('contacts')->where('id', $this->seule)->value('company_id'))->toBe($this->garde)
        // L'homonyme reste sur la fiche absorbée ; le sien reçoit l'e-mail qu'il n'avait pas, garde son téléphone.
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('company_id'))->toBe($this->absorbee)
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->value('email'))->toBe('zed@zz-omega.example.invalid')
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->value('email_status'))->toBe('valid')
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->value('phone'))->toBe('+33 6 00 00 00 11')
        // Étiquettes, protection comprise : la gardée en HÉRITE.
        ->and(F::slugs($this->garde))->toBe([FichesProtegees::TAG_ORGANISATEURS, 'zz-commun', 'zz-seulement-absorbee'])
        ->and(FichesProtegees::estProtegee($this->garde))->toBeTrue()
        // Événements, sans doubler le lien commun.
        ->and(DB::table('event_organizers')->where('company_id', $this->garde)->orderBy('event_id')->pluck('event_id')->all())->toBe([$this->evtSeul, $this->evtCommun])
        // Fédération et antenne.
        ->and(DB::table('federations')->where('company_id', $this->garde)->exists())->toBeTrue()
        ->and(DB::table('federations')->where('company_id', $this->antenne)->value('parent_company_id'))->toBe($this->garde)
        // Tout le reste.
        ->and(DB::table('activities')->where('id', $this->activite)->value('subject_id'))->toBe($this->garde)
        ->and(DB::table('business_events')->where('id', $this->evenementMetier)->value('resource_id'))->toBe((string) $this->garde)
        ->and(DB::table('deals')->where('id', $this->deal)->value('company_id'))->toBe($this->garde)
        ->and(DB::table('audience_members')->where('id', $this->membre)->value('company_id'))->toBe($this->garde)
        ->and(DB::table('scraper_runs')->where('id', $this->collecte)->value('company_id'))->toBe($this->garde)
        ->and(DB::table('media')->where('id', $this->media)->value('company_id'))->toBe($this->garde)
        ->and(DB::table('journalists')->where('id', $this->journaliste)->value('company_id'))->toBe($this->garde)
        ->and(DB::table('health_practitioners')->where('id', $this->praticien)->value('company_id'))->toBe($this->garde)
        ->and(DB::table('personnes')->where('id', $this->personne)->value('company_id'))->toBe($this->garde)
        // Les coordonnées que la gardée n'avait pas.
        ->and(DB::table('companies')->where('id', $this->garde)->value('email_generic'))->toBe('contact@zz-omega.example.invalid')
        ->and(DB::table('companies')->where('id', $this->garde)->value('phone'))->toBe('+33 4 00 00 00 10')
        // La paire est traitée, le journal écrit.
        ->and(DB::table('duplicate_flags')->where('id', $this->paire)->value('resolution'))->toBe('merge')
        ->and(DB::table('fusions_fiches')->where('id', $fusion)->value('absorbee_id'))->toBe($this->absorbee);
});

test('le journal ne garde AUCUNE coordonnée : des identifiants et des empreintes', function () {
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    $journal = (string) DB::table('fusions_fiches')->where('id', $fusion)->value('journal');
    expect($journal)->not->toContain('zz-omega.example.invalid')
        ->and($journal)->not->toContain('00 00 00 10')
        ->and($journal)->not->toContain('@')
        // S1 — ni en clair, ni par une empreinte NON SALÉE qu'on retrouverait
        // en essayant des adresses connues : l'empreinte est salée par la clé
        // de la base (`doublons_empreinte`).
        ->and($journal)->not->toContain(hash('sha256', 'contact@zz-omega.example.invalid'))
        // Les empreintes vivent À PART, illisibles par le rôle applicatif.
        ->and($journal)->not->toContain(F::empreinteAdresse('contact@zz-omega.example.invalid'))
        ->and(DB::table('fusions_empreintes')->where('fusion_id', $fusion)->where('chemin', 'champs.email_generic')->value('empreinte'))
        ->toBe(F::empreinteAdresse('contact@zz-omega.example.invalid'));
});

test('la marque de provenance suit la valeur recopiée : une saisie à la main reste protégée, et l annulation la reprend', function () {
    DB::table('companies')->where('id', $this->absorbee)->update([
        'linkedin_url' => 'https://www.linkedin.com/company/zz-omega-fictive',
        'field_origins' => '{"phone":"manual","linkedin_url":"manual"}',
        'field_origins_at' => '{"phone":"2026-12-01T00:00:00+00:00"}',
    ]);
    $marques = fn (string $colonne): array => (array) json_decode((string) DB::table('companies')->where('id', $this->garde)->value($colonne), true);

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect($marques('field_origins'))->toMatchArray(['phone' => 'manual', 'linkedin_url' => 'manual'])
        ->and($marques('field_origins_at'))->toMatchArray(['phone' => '2026-12-01T00:00:00+00:00']);

    dfAnnuler($this->ws, $fusion);

    expect($marques('field_origins'))->not->toHaveKeys(['phone'])->not->toHaveKey('linkedin_url')
        ->and($marques('field_origins_at'))->not->toHaveKey('phone');
});

test('un numéro FINESS sans marque de champ est marqué à la recopie, et l annulation reprend la marque', function () {
    DB::table('companies')->where('id', $this->absorbee)->update(['metadata' => '{"telephone_source":"finess_ej"}']);
    $marques = fn (): array => (array) json_decode((string) DB::table('companies')->where('id', $this->garde)->value('field_origins'), true);

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect($marques())->toMatchArray(['phone' => 'finess']);

    dfAnnuler($this->ws, $fusion);

    expect($marques())->not->toHaveKey('phone');
});

test('l annulation remet la base EXACTEMENT dans son état d avant', function () {
    $avant = dfPhoto($this->ws);
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);
    expect(dfPhoto($this->ws))->not->toBe($avant);

    $bilan = dfAnnuler($this->ws, $fusion);

    expect(dfPhoto($this->ws))->toBe($avant)
        ->and($bilan['non_retrouves'])->toBe(0)
        ->and($bilan['champs_modifies_depuis'])->toBe(0)
        ->and(FichesProtegees::estProtegee($this->garde))->toBeFalse()
        ->and(FichesProtegees::estProtegee($this->absorbee))->toBeTrue()
        ->and(DB::table('fusions_fiches')->where('id', $fusion)->value('annulee_at'))->not->toBeNull()
        // Deux fois : refusé.
        ->and(dfRefus(fn () => dfAnnuler($this->ws, $fusion)))->toBe('deja_annulee');
});

test('annuler par la commande ; une valeur changée depuis la fusion est laissée, et comptée', function () {
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);
    DB::table('companies')->where('id', $this->garde)->update(['phone' => '+33 4 99 99 99 99']);

    $code = Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws, '--annuler' => (string) $fusion]);
    $sortie = Artisan::output();

    expect($code)->toBe(0)
        ->and(F::compteur($sortie, 'champs_modifies_depuis'))->toBe(1)
        ->and(DB::table('companies')->where('id', $this->garde)->value('phone'))->toBe('+33 4 99 99 99 99')
        ->and(DB::table('companies')->where('id', $this->garde)->value('email_generic'))->toBeNull()
        ->and(DB::table('companies')->where('id', $this->absorbee)->value('deleted_at'))->toBeNull();
});

test('l annulation est refusée si la fiche absorbée a quitté la corbeille entre-temps', function () {
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);
    DB::table('companies')->where('id', $this->absorbee)->update(['deleted_at' => null]);
    $avant = dfPhoto($this->ws);

    expect(dfRefus(fn () => dfAnnuler($this->ws, $fusion)))->toBe('absorbee_modifiee')
        ->and(dfPhoto($this->ws))->toBe($avant);
});

test('la base REFUSE de supprimer en dur une fiche absorbée ; TÉMOIN : après annulation, elle le permet', function () {
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);
    // La protection est passée à la fiche gardée : seul le verrou des fusions tient l'absorbée.
    expect(FichesProtegees::estProtegee($this->absorbee))->toBeFalse();

    $refus = null;
    DB::beginTransaction();
    try {
        DB::table('companies')->where('id', $this->absorbee)->delete();
    } catch (QueryException $e) {
        $refus = $e->getMessage();
    }
    DB::rollBack();
    expect($refus)->toContain('fiche_absorbee');

    // S4 — la fiche GARDÉE non plus : elle porte les personnes rattachées.
    $refusGarde = null;
    DB::beginTransaction();
    try {
        DB::table('companies')->where('id', $this->garde)->delete();
    } catch (QueryException $e) {
        $refusGarde = $e->getMessage();
    }
    DB::rollBack();
    expect($refusGarde)->toContain('fiche_absorbee');

    dfAnnuler($this->ws, $fusion);
    DB::table('company_tag')->where('company_id', $this->absorbee)->delete();
    DB::table('federations')->where('company_id', $this->antenne)->update(['parent_company_id' => null]);
    expect(DB::table('companies')->where('id', $this->absorbee)->delete())->toBe(1);
});

test('les purges écartent les fiches absorbée ET gardée au lieu d échouer', function () {
    // Sans protection : seule la fusion en cours doit les écarter.
    DB::table('company_tag')->where('company_id', $this->absorbee)->delete();
    dfFusionner($this->ws, $this->garde, $this->absorbee);
    expect(FichesProtegees::estProtegee($this->garde))->toBeFalse();
    // L3c-0 : la purge est neutralisée, même la fiche ordinaire reste (témoin).
    $temoin = F::fiche($this->ws, 'ZZ Temoin purge');

    $code = Artisan::call('prospection:purge-non-commercial', ['--force' => true]);

    expect($code)->toBe(1)
        ->and(DB::table('companies')->where('id', $temoin)->exists())->toBeTrue()
        ->and(DB::table('companies')->where('id', $this->absorbee)->exists())->toBeTrue()
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->exists())->toBeTrue()
        // S4 — la fiche gardée (sans forme juridique ici) et les personnes
        // qu'elle a reçues restent : l'annulation reste possible.
        ->and(DB::table('companies')->where('id', $this->garde)->exists())->toBeTrue()
        ->and(DB::table('contacts')->where('id', $this->seule)->value('company_id'))->toBe($this->garde);
});

test('S4 — la purge de rétention RGPD épargne les personnes d une fiche gardée par une fusion en cours', function () {
    config(['crm.purges_enabled' => true]);
    // Sans protection : seule la fusion en cours doit les épargner.
    DB::table('company_tag')->where('company_id', $this->absorbee)->delete();
    dfFusionner($this->ws, $this->garde, $this->absorbee);
    DB::table('contacts')->where('workspace_id', $this->ws)->update(['created_at' => now()->subYears(4), 'legal_basis' => 'legitimate_interest_b2b']);
    // L3c-0 : la purge est neutralisée, la personne ordinaire reste aussi.
    $ordinaire = F::fiche($this->ws, 'ZZ Ordinaire purge');
    $temoin = F::contact($this->ws, $ordinaire, 'Zut', 'ZZTEMOINPURGE', ['created_at' => now()->subYears(4), 'legal_basis' => 'legitimate_interest_b2b']);

    Artisan::call('rgpd:purge-business-prospects');

    expect(DB::table('contacts')->where('id', $temoin)->exists())->toBeTrue()
        ->and(DB::table('contacts')->where('id', $this->seule)->exists())->toBeTrue()
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->exists())->toBeTrue()
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->exists())->toBeTrue();
});

/** Un refus : la bonne raison, et RIEN d'écrit. */
function dfRefusSansEcriture(string $ws, string $raison, int $garde, int $absorbee, string $mode = FusionFiches::MODE_MANUEL, ?int $paire = null): void
{
    $avant = dfPhoto($ws);

    expect(dfRefus(fn () => dfFusionner($ws, $garde, $absorbee, $mode, $paire)))->toBe($raison)
        ->and(dfPhoto($ws))->toBe($avant)
        ->and(DB::table('fusions_fiches')->where('workspace_id', $ws)->count())->toBe(0);
}

test('REFUS — deux SIREN différents : jamais fusionnées', function () {
    dfRefusSansEcriture($this->ws, 'sirens_differents', $this->garde, F::fiche($this->ws, 'ZZ Omega'));
});

test('REFUS — deux fédérations', function () {
    DB::table('federations')->insert(['company_id' => $this->garde, 'workspace_id' => $this->ws, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact']);
    dfRefusSansEcriture($this->ws, 'deux_federations', $this->garde, $this->absorbee);
});

test('REFUS — l une est la tête de réseau de l autre', function () {
    DB::table('federations')->where('company_id', $this->absorbee)->delete();
    DB::table('federations')->where('company_id', $this->antenne)->update(['parent_company_id' => null]);
    DB::table('federations')->insert(['company_id' => $this->absorbee, 'workspace_id' => $this->ws, 'famille' => 'ordre', 'niveau' => 'departemental', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact', 'parent_company_id' => $this->garde]);
    dfRefusSansEcriture($this->ws, 'lien_de_reseau_entre_les_deux', $this->garde, $this->absorbee);
});

test('REFUS — homonymes aux e-mails différents', function () {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['email' => 'autre@zz-omega.example.invalid']);
    dfRefusSansEcriture($this->ws, 'personnes_homonymes_en_conflit', $this->garde, $this->absorbee);
    expect(RefusFusion::MESSAGES['personnes_homonymes_en_conflit'])->toContain('corrigez', 'ne fusionnez pas');
});

test('REFUS — homonymes aux téléphones différents', function () {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['phone' => '+33 6 99 99 99 99']);
    dfRefusSansEcriture($this->ws, 'personnes_homonymes_en_conflit', $this->garde, $this->absorbee);
});

test('REFUS — fusion automatique dont la preuve ne tient plus (site changé)', function () {
    DB::table('companies')->where('id', $this->absorbee)->update(['website' => 'https://zz-ailleurs.example.invalid']);
    dfRefusSansEcriture($this->ws, 'preuve_insuffisante', $this->garde, $this->absorbee, FusionFiches::MODE_AUTO, $this->paire);
});

test('TÉMOIN — la même fusion automatique passe quand la preuve tient', function () {
    expect(dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_AUTO, $this->paire))->toBeGreaterThan(0);
});

test('REFUS — paire déjà écartée', function () {
    DB::table('duplicate_flags')->where('id', $this->paire)->update(['reviewed_at' => now(), 'resolution' => 'keep_both']);
    dfRefusSansEcriture($this->ws, 'deja_traitee', $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);
});

test('REFUS — la paire désigne d autres fiches', function () {
    // Deux fiches qui PEUVENT être fusionnées (un seul SIREN), mais pas cette paire-là.
    dfRefusSansEcriture($this->ws, 'paire_inconnue', $this->antenne, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);
});

test('REFUS — une fiche à la corbeille', function () {
    DB::table('companies')->where('id', $this->garde)->update(['deleted_at' => now()]);
    dfRefusSansEcriture($this->ws, 'fiche_a_la_corbeille', $this->garde, $this->absorbee);
});

test('REFUS — une fiche d un autre espace', function () {
    dfRefusSansEcriture($this->ws, 'fiche_introuvable', F::fiche(F::espace(), 'ZZ Omega'), $this->absorbee);
});

test('la commande ne fusionne que les paires CERTAINES, re-vérifiées ; l essai à blanc n écrit rien et dit le même bilan', function () {
    // Une seconde paire marquée certaine, mais dont la preuve ne tient plus.
    $autre = F::fiche($this->ws, 'ZZ Sigma', ['postcode' => '69011', 'website' => 'https://zz-sigma.example.invalid']);
    $autreEvt = F::sansSiren($this->ws, 'ZZ Sigma', ['postcode' => '69012', 'website' => 'https://zz-sigma.example.invalid']);
    DB::table('duplicate_flags')->insert([
        'workspace_id' => $this->ws, 'entity_type' => 'company', 'entity_a_id' => $autre, 'entity_b_id' => $autreEvt,
        'similarity' => 0.99, 'motif' => Rapprochement::NOM_CP_SITE, 'fusion_auto' => true,
    ]);
    // Une paire à vérifier : jamais fusionnée par la commande.
    $b = F::fiche($this->ws, 'ZZ Tau', ['postcode' => '69013']);
    $bEvt = F::sansSiren($this->ws, 'ZZ Tau', ['postcode' => '69013']);
    DB::table('duplicate_flags')->insert([
        'workspace_id' => $this->ws, 'entity_type' => 'company', 'entity_a_id' => $b, 'entity_b_id' => $bEvt,
        'similarity' => 0.85, 'motif' => Rapprochement::NOM_CP, 'fusion_auto' => false,
    ]);
    $avant = dfPhoto($this->ws);

    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws, '--dry-run' => true]);
    $blanc = Artisan::output();
    expect(dfPhoto($this->ws))->toBe($avant)
        ->and(DB::table('fusions_fiches')->where('workspace_id', $this->ws)->count())->toBe(0);

    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]);
    $reel = Artisan::output();

    expect(F::bilan($blanc))->toBe(F::bilan($reel))
        ->and(F::compteur($reel, 'fusionnees'))->toBe(1)
        ->and(F::compteur($reel, 'refusees'))->toBe(1)
        ->and(F::compteur($reel, 'refus_preuve_insuffisante'))->toBe(1)
        ->and(DB::table('companies')->where('id', $this->absorbee)->value('deleted_at'))->not->toBeNull()
        ->and(DB::table('companies')->where('id', $autreEvt)->value('deleted_at'))->toBeNull()
        ->and(DB::table('companies')->where('id', $bEvt)->value('deleted_at'))->toBeNull()
        ->and($reel)->toMatch('/Verrous tenus au plus pendant une fusion : \d+/');
});

test('crm:doublons:fusionner : une paire refusée par un verrou ou un délai est annoncée, et le passage suivant la fusionne', function (string $code, string $raison) {
    $panne = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$panne, $code): void {
        if ($panne && str_contains($sql, 'FROM companies') && str_contains($sql, 'FOR UPDATE')) {
            $e = new PDOException('verrou simulé');
            (new ReflectionProperty(Exception::class, 'code'))->setValue($e, $code);
            throw new QueryException('pgsql', $sql, [], $e);
        }
    });

    expect(Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]))->toBe(0);
    $sortie = Artisan::output();
    expect(F::compteur($sortie, "refus_{$raison}"))->toBe(1)->and(F::compteur($sortie, 'a_relancer'))->toBe(1)
        ->and($sortie)->toContain('à relancer sans --depuis-id');

    $panne = false;
    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]);
    $sortie = Artisan::output();
    expect(F::compteur($sortie, 'fusionnees'))->toBe(1)
        ->and($sortie)->not->toContain('à relancer');
})->with([['55P03', 'concurrence'], ['57014', 'delai_depasse']]);

test('une paire dont la fusion a été ANNULÉE ne repart jamais seule', function () {
    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]);
    $fusion = (int) DB::table('fusions_fiches')->where('workspace_id', $this->ws)->value('id');
    dfAnnuler($this->ws, $fusion);
    expect(DB::table('duplicate_flags')->where('id', $this->paire)->value('reviewed_at'))->toBeNull();

    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]);
    $sortie = Artisan::output();

    expect(F::compteur($sortie, 'paires_lues'))->toBe(0)
        ->and(DB::table('companies')->where('id', $this->absorbee)->value('deleted_at'))->toBeNull()
        // Mais un humain peut toujours la fusionner depuis l'écran.
        ->and(dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire))->toBeGreaterThan(0);
});

test('GARDE DE COUVERTURE — toute clé étrangère vers companies est rattachée par la fusion', function () {
    $references = DB::table('pg_constraint as k')
        ->join('pg_class as t', 't.oid', '=', 'k.conrelid')
        ->join('pg_class as r', 'r.oid', '=', 'k.confrelid')
        ->join('pg_attribute as a', function ($j) {
            $j->on('a.attrelid', '=', 'k.conrelid')->whereRaw('a.attnum = ANY(k.conkey)');
        })
        ->where('k.contype', 'f')
        ->where('r.relname', 'companies')
        ->selectRaw("t.relname || '.' || a.attname AS ref")
        ->pluck('ref')
        ->map(fn ($r): string => (string) $r)
        ->unique()
        ->sort()
        ->values()
        ->all();

    // TÉMOIN : le catalogue répond (sinon la garde serait verte sur du vide).
    expect($references)->toContain('contacts.company_id');
    expect($references)->toBe(FusionFiches::REFERENCES);
});

test('GARDE DE COUVERTURE — les références SANS clé étrangère (`*_type = company`) sont toutes connues', function () {
    // Le catalogue ne voit pas une référence polymorphe : on balaye le code
    // qui ÉCRIT ou LIT « <préfixe>_type = 'company' ».
    $prefixes = [];
    $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($iter as $fichier) {
        if (! $fichier->isFile() || $fichier->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($fichier->getPathname());
        preg_match_all("/'(\\w+)_type'\\s*=>\\s*'company'|\\b(\\w+)_type\\s*=\\s*'company'/", $source, $m, PREG_SET_ORDER);
        foreach ($m as $trouve) {
            $prefixes[($trouve[1] ?? '') !== '' ? $trouve[1] : ($trouve[2] ?? '')] = true;
        }
    }
    $prefixes = array_keys($prefixes);
    sort($prefixes);

    // `entity` : la file des doublons elle-même (`duplicate_flags`), qui
    // désigne des PAIRES et n'a pas à être rattachée.
    $connus = ['entity' => null];
    foreach (array_keys(FusionFiches::REFERENCES_SANS_CLE) as $colonne) {
        [$table] = explode('.', $colonne);
        $connus[$table === 'activities' ? 'subject' : 'resource'] = $colonne;
    }
    $attendus = array_keys($connus);
    sort($attendus);

    // TÉMOIN : le balayage voit bien les écritures connues.
    expect($prefixes)->toContain('subject')->toContain('resource');
    expect($prefixes)->toBe($attendus);
    expect(array_keys(FusionFiches::REFERENCES_SANS_CLE))->toBe(['activities.subject_id', 'business_events.resource_id']);
});

test('E3 — une personne SUPPRIMÉE de la fiche absorbée ne transmet rien et ne bloque rien', function () {
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['deleted_at' => now(), 'email' => 'autre@zz-omega.example.invalid']);

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect($fusion)->toBeGreaterThan(0)
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->value('email'))->toBeNull()
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('company_id'))->toBe($this->absorbee);
});

test('E3 — une personne VIVANTE dont l homonyme de la fiche gardée est supprimé : fusion refusée', function () {
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['deleted_at' => now()]);

    dfRefusSansEcriture($this->ws, 'homonyme_supprime_sur_la_fiche_gardee', $this->garde, $this->absorbee);
});

test('E1/E2 — la preuve désigne DEUX fiches INSEE : aucune fusion automatique, à blanc comme en vrai', function () {
    // X sans SIREN : même nom, même code postal, même site que A et B, deux
    // fiches INSEE aux SIREN différents. Des paires marquées « certaines »
    // (détection d'hier, données changées depuis) ne doivent pas partir.
    $a = F::fiche($this->ws, 'ZZ Ambigu', ['postcode' => '69020', 'website' => 'https://zz-ambigu.example.invalid']);
    $b = F::fiche($this->ws, 'ZZ Ambigu', ['postcode' => '69020', 'website' => 'https://www.zz-ambigu.example.invalid']);
    $x = F::sansSiren($this->ws, 'ZZ Ambigu', ['postcode' => '69020', 'website' => 'zz-ambigu.example.invalid']);
    DB::table('duplicate_flags')->where('id', $this->paire)->update(['fusion_auto' => false]);
    foreach ([$a, $b] as $garde) {
        DB::table('duplicate_flags')->insert([
            'workspace_id' => $this->ws, 'entity_type' => 'company', 'entity_a_id' => $garde, 'entity_b_id' => $x,
            'similarity' => 0.99, 'motif' => Rapprochement::NOM_CP_SITE, 'fusion_auto' => true,
        ]);
    }

    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws, '--dry-run' => true]);
    $blanc = Artisan::output();
    Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]);
    $reel = Artisan::output();

    expect(F::bilan($blanc))->toBe(F::bilan($reel))
        ->and(F::compteur($reel, 'fusionnees'))->toBe(0)
        ->and(F::compteur($reel, 'refus_preuve_ambigue'))->toBe(2)
        ->and(DB::table('companies')->where('id', $x)->value('deleted_at'))->toBeNull()
        ->and(DB::table('duplicate_flags')->where('entity_b_id', $x)->whereNull('reviewed_at')->count())->toBe(2);
    // TÉMOIN : une fusion MANUELLE reste possible (un humain choisit).
    expect(dfFusionner($this->ws, $a, $x))->toBeGreaterThan(0);
});

test('E1 — plus de 50 homonymes à SIREN : l unicité ne se vérifie pas, la fusion automatique est refusée (preuve_ambigue)', function () {
    // 51 homonymes qui ne satisfont PAS la preuve (autre code postal) : la
    // recherche s'arrête avant d'avoir tout vu, elle ne conclut donc rien.
    for ($i = 0; $i < 51; $i++) {
        F::fiche($this->ws, 'ZZ Omega', ['postcode' => '69099']);
    }

    dfRefusSansEcriture($this->ws, 'preuve_ambigue', $this->garde, $this->absorbee, FusionFiches::MODE_AUTO, $this->paire);
});

test('TÉMOIN — à 50 homonymes non concluants, la fusion automatique passe', function () {
    for ($i = 0; $i < 50; $i++) {
        F::fiche($this->ws, 'ZZ Omega', ['postcode' => '69099']);
    }

    expect(dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_AUTO, $this->paire))->toBeGreaterThan(0);
});

test('IDCC / OPCO (O14) : la ligne de l absorbée passe à la gardée qui n en a pas, et revient à l annulation', function () {
    DB::table('companies_opco')->insert([
        'workspace_id' => $this->ws, 'company_id' => $this->absorbee, 'siret' => null,
        'idcc' => '1486', 'opco' => 'atlas', 'opco_gestion' => null, 'source' => 'saisie', 'releve_le' => null,
    ]);
    $ligne = (int) DB::table('companies_opco')->where('company_id', $this->absorbee)->value('id');

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);
    expect(DB::table('companies_opco')->where('id', $ligne)->value('company_id'))->toBe($this->garde);

    dfAnnuler($this->ws, $fusion);
    expect(DB::table('companies_opco')->where('id', $ligne)->value('company_id'))->toBe($this->absorbee)
        ->and(DB::table('companies_opco')->where('workspace_id', $this->ws)->count())->toBe(1);
});

test('IDCC / OPCO (O14) : la gardée garde la sienne, celle de l absorbée reste sur l absorbée (rien supprimé), le conflit est tracé', function () {
    foreach ([[$this->garde, '1486'], [$this->absorbee, '2216']] as [$id, $idcc]) {
        DB::table('companies_opco')->insert([
            'workspace_id' => $this->ws, 'company_id' => $id, 'siret' => null,
            'idcc' => $idcc, 'opco' => 'atlas', 'opco_gestion' => null, 'source' => 'saisie', 'releve_le' => null,
        ]);
    }
    $ligneAbsorbee = (int) DB::table('companies_opco')->where('company_id', $this->absorbee)->value('id');

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);

    expect(DB::table('companies_opco')->where('company_id', $this->garde)->value('idcc'))->toBe('1486')
        ->and(DB::table('companies_opco')->where('company_id', $this->absorbee)->value('idcc'))->toBe('2216')
        ->and(DB::table('companies_opco')->where('workspace_id', $this->ws)->count())->toBe(2);
    $journal = json_decode((string) DB::table('fusions_fiches')->where('id', $fusion)->value('journal'), true);
    expect($journal['deplacements']['companies_opco_restees'])->toBe([$ligneAbsorbee])
        ->and($journal['deplacements']['companies_opco_echanges'])->toBe([]);

    dfAnnuler($this->ws, $fusion);
    expect(DB::table('companies_opco')->where('company_id', $this->garde)->value('idcc'))->toBe('1486')
        ->and(DB::table('companies_opco')->where('company_id', $this->absorbee)->value('idcc'))->toBe('2216')
        ->and(DB::table('companies_opco')->where('workspace_id', $this->ws)->count())->toBe(2);
});

test('IDCC / OPCO (O14) : gardée siro, absorbée saisie — la SAISIE passe sur la gardée, et revient à l annulation', function () {
    DB::table('companies_opco')->insert([
        'workspace_id' => $this->ws, 'company_id' => $this->garde, 'siret' => '00000000000017',
        'idcc' => '1486', 'opco' => 'atlas', 'opco_gestion' => 'atlas', 'source' => 'siro', 'releve_le' => '2026-07-01',
    ]);
    DB::table('companies_opco')->insert([
        'workspace_id' => $this->ws, 'company_id' => $this->absorbee, 'siret' => null,
        'idcc' => '2216', 'opco' => 'akto', 'opco_gestion' => null, 'source' => 'saisie', 'releve_le' => null,
    ]);
    $ligneGarde = (int) DB::table('companies_opco')->where('company_id', $this->garde)->value('id');
    $ligneAbsorbee = (int) DB::table('companies_opco')->where('company_id', $this->absorbee)->value('id');
    $lire = fn (int $company): array => (array) DB::table('companies_opco')->where('company_id', $company)
        ->first(['id', 'idcc', 'opco', 'source', 'siret']);

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee, FusionFiches::MODE_MANUEL, $this->paire);

    expect($lire($this->garde))->toMatchArray(['id' => $ligneGarde, 'idcc' => '2216', 'opco' => 'akto', 'source' => 'saisie', 'siret' => null])
        ->and($lire($this->absorbee))->toMatchArray(['id' => $ligneAbsorbee, 'idcc' => '1486', 'opco' => 'atlas', 'source' => 'siro', 'siret' => '00000000000017'])
        ->and(DB::table('companies_opco')->where('workspace_id', $this->ws)->count())->toBe(2);
    $journal = json_decode((string) DB::table('fusions_fiches')->where('id', $fusion)->value('journal'), true);
    expect($journal['deplacements']['companies_opco_restees'])->toBe([$ligneAbsorbee])
        ->and($journal['deplacements']['companies_opco_echanges'][0]['garde'])->toBe($ligneGarde)
        ->and($journal['deplacements']['companies_opco_echanges'][0]['absorbee'])->toBe($ligneAbsorbee);

    dfAnnuler($this->ws, $fusion);

    expect($lire($this->garde))->toMatchArray(['id' => $ligneGarde, 'idcc' => '1486', 'opco' => 'atlas', 'source' => 'siro', 'siret' => '00000000000017'])
        ->and($lire($this->absorbee))->toMatchArray(['id' => $ligneAbsorbee, 'idcc' => '2216', 'opco' => 'akto', 'source' => 'saisie', 'siret' => null])
        ->and(DB::table('companies_opco')->where('workspace_id', $this->ws)->count())->toBe(2);
});

// ── Oppositions : la fusion reste permise, seule la recopie est filtrée ────

test('recopie : une coordonnée opposée reste sur la fiche absorbée, jamais posée sur la gardée', function (string $cas, array $attendu) {
    $siren = (string) DB::table('companies')->where('id', $this->garde)->value('siren');
    DB::table('companies')->where('id', $this->garde)->update(['website' => null]);
    match ($cas) {
        'fiche gardée opposée' => F::opposerOrganisation($this->ws, $siren),
        'valeurs opposées' => [F::opposerNumero($this->ws, '0400000010'), ListeSuppression::inscrire('contact@zz-omega.example.invalid', ListeSuppression::MANUEL, 'test')],
        'témoin, autre espace' => [F::opposerOrganisation($autre = F::espace(), $siren), F::opposerNumero($autre, '0400000010')],
    };
    $lire = fn (int $id): array => array_values((array) DB::table('companies')->where('id', $id)->first(['website', 'phone', 'email_generic']));
    $absorbee = $lire($this->absorbee);

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect(array_map(is_string(...), $lire($this->garde)))->toBe($attendu)->and($lire($this->absorbee))->toBe($absorbee);
    dfAnnuler($this->ws, $fusion);
    expect($lire($this->garde))->toBe([null, null, null]);
})->with([
    ['fiche gardée opposée', [false, false, false]],
    ['valeurs opposées', [true, false, false]],
    ['témoin, autre espace', [true, true, true]],
]);

test('oppositions illisibles : la fusion est refusée, rien d’écrit', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    dfRefusSansEcriture($this->ws, 'oppositions_illisibles', $this->garde, $this->absorbee);
});

test('recopie des métadonnées de presse et des homonymes : mêmes oppositions, annulation exacte', function (string $cas, array $attendu) {
    $siren = (string) DB::table('companies')->where('id', $this->garde)->value('siren');
    DB::table('companies')->where('id', $this->absorbee)->update(['metadata' => json_encode([
        'site_media' => ['url' => 'https://zz-omega.example.invalid'],
        'emails_liste_presse' => ['a@zz-refus.example.invalid', 'b@zz-omega.example.invalid'],
    ])]);
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['email' => 'zed@zz-refus.example.invalid', 'linkedin_url' => 'https://www.linkedin.com/in/zz-fictif']);
    match ($cas) {
        'fiche gardée opposée' => F::opposerOrganisation($this->ws, $siren),
        'valeurs opposées' => F::opposerDomaine($this->ws, 'zz-refus.example.invalid'),
        'témoin, autre espace' => [F::opposerOrganisation($autre = F::espace(), $siren), F::opposerDomaine($autre, 'zz-refus.example.invalid')],
    };
    $lire = function (): array {
        $m = json_decode((string) DB::table('companies')->where('id', $this->garde)->value('metadata'), true) ?? [];
        $c = DB::table('contacts')->where('id', $this->jumelleGarde)->first();

        return [isset($m['site_media']), $m['emails_liste_presse'] ?? [], $c->email, $c->email_status, $c->linkedin_url !== null];
    };
    $avant = $lire();
    $metaAvant = DB::table('companies')->where('id', $this->garde)->value('metadata');

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect($lire())->toBe($attendu)
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('email'))->toBe('zed@zz-refus.example.invalid');
    dfAnnuler($this->ws, $fusion);
    expect($lire())->toBe($avant)->and(DB::table('companies')->where('id', $this->garde)->value('metadata'))->toBe($metaAvant);
})->with([
    ['fiche gardée opposée', [false, [], null, null, false]],
    ['valeurs opposées', [true, ['b@zz-omega.example.invalid'], null, null, true]],
    ['témoin, autre espace', [true, ['a@zz-refus.example.invalid', 'b@zz-omega.example.invalid'], 'zed@zz-refus.example.invalid', 'valid', true]],
]);

test('crm:doublons:fusionner, oppositions illisibles : arrêt en échec, la paire reste à fusionner', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    expect(Artisan::call('crm:doublons:fusionner', ['--workspace' => $this->ws]))->toBe(1)
        ->and(DB::table('duplicate_flags')->where('id', $this->paire)->value('reviewed_at'))->toBeNull();
});

test('numéro refusé par un homonyme resté sur l’absorbée, rien au registre : jamais recopié, le refus suit la personne', function (string $marque, bool $corbeille) {
    $numero = '+33 4 00 00 00 10'; // celui de la fiche absorbée : un standard
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['phone' => $numero, 'metadata' => json_encode([$marque => '2026-12-01']), 'deleted_at' => $corbeille ? now() : null]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['phone' => null]);
    $lire = fn (): array => [DB::table('companies')->where('id', $this->garde)->value('phone'), DB::table('contacts')->where('id', $this->jumelleGarde)->value('phone')];

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect($lire())->toBe([null, null])
        ->and(DB::table('companies')->where('id', $this->garde)->value('email_generic'))->toBe('contact@zz-omega.example.invalid')
        ->and(str_contains((string) DB::table('contacts')->where('id', $this->jumelleGarde)->value('metadata'), 'telephone_ecarte_le'))->toBe($marque === 'telephone_ecarte_le')
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
    dfAnnuler($this->ws, $fusion);
    expect($lire())->toBe([null, null])->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('phone'))->toBe($numero);
})->with([
    'refus d’appel' => ['telephone_ecarte_le', false],
    'refus de la presse' => ['opposition_presse_le', false],
    'refus d’appel, à la corbeille' => ['telephone_ecarte_le', true],
]);

test('LinkedIn d’un homonyme : non recopié s’il est au registre LinkedIn de l’espace, jamais pour un autre espace', function (bool $memeEspace) {
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['linkedin_url' => 'https://www.linkedin.com/in/zz-fictif']);
    DB::table('envoi_oppositions_linkedin')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $memeEspace ? $this->ws : F::espace(),
        'empreinte' => RegistreOppositionLinkedin::empreinte('zz-fictif'), 'valeur_chiffree' => 'fictif', 'source' => 'manuel', 'motif' => 'fictif', 'auteur' => 'test']);

    dfFusionner($this->ws, $this->garde, $this->absorbee);

    $c = DB::table('contacts')->where('id', $this->jumelleGarde)->first();
    expect($c->linkedin_url)->toBe($memeEspace ? null : 'https://www.linkedin.com/in/zz-fictif')->and($c->email)->toBe('zed@zz-omega.example.invalid');
})->with(['opposé' => [true], 'témoin, autre espace' => [false]]);

test('fusions en chaîne : un standard refusé par un homonyme resté plus haut ne passe pas, personne d’autre n’est marqué', function (string $cas, ?string $attendu, ?string $jumelle = null) {
    $standard = '+33 4 00 00 00 10';
    $marque = $cas === 'témoin, aucun refus' ? '{}' : json_encode([$cas === 'refus de la presse' ? 'opposition_presse_le' : 'telephone_ecarte_le' => '2026-12-01']);
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['phone' => $standard, 'metadata' => $marque]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['phone' => null]);
    DB::table('companies')->where('id', $this->garde)->update(['phone' => $standard]); // le même standard, déjà connu de B
    $collegue = F::contact($this->ws, $this->garde, 'Zia', 'ZZCOLLEGUE', ['phone' => null]);
    $c = F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);
    $jumelleC = F::contact($this->ws, $c, 'Zed', 'ZZJUMEAU');
    $marques = fn (): array => DB::table('contacts')->where('workspace_id', $this->ws)->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->orderBy('id')->pluck('id')->all();
    $tel = fn (): array => [DB::table('companies')->where('id', $c)->value('phone'), DB::table('contacts')->where('id', $jumelleC)->value('phone')];

    if ($cas === 'refus chez la gardée') { // A dans C, puis B dans C
        $premiere = dfFusionner($this->ws, $c, $this->absorbee);
        DB::table('companies')->where('id', $c)->update(['phone' => null]);
    } else {
        $premiere = dfFusionner($this->ws, $this->garde, $this->absorbee);
    }
    if ($cas === 'trois niveaux') { // B dans une fiche au même standard, elle-même dans C
        $d = F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010', 'phone' => $standard]);
        dfFusionner($this->ws, $d, $this->garde);
    }
    $seconde = dfFusionner($this->ws, $c, $d ?? $this->garde);

    expect($tel())->toBe([$attendu, $jumelle])
        ->and($marques())->not->toContain($collegue)->not->toContain($this->seule)
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
    dfAnnuler($this->ws, $seconde);
    expect($tel())->toBe([null, null])->and(DB::table('companies')->where('id', $d ?? $this->garde)->value('phone'))->toBe($standard)
        ->and($premiere)->toBeGreaterThan(0);
})->with([
    'refus d’appel' => ['refus d’appel', null],
    'refus de la presse' => ['refus de la presse', null],
    'refus chez la gardée' => ['refus chez la gardée', null],
    'trois niveaux' => ['trois niveaux', null],
    'témoin' => ['témoin, aucun refus', '+33 4 00 00 00 10', '+33 4 00 00 00 10'],
]);

test('audit de la fusion : les nombres de coordonnées non recopiées sont ceux des valeurs écartées', function (string $cas, array $attendu) {
    DB::table('companies')->where('id', $this->garde)->update(['website' => null]);
    DB::table('companies')->where('id', $this->absorbee)->update(['metadata' => json_encode([
        'site_media' => ['url' => 'https://zz-omega.example.invalid'],
        'emails_liste_presse' => ['a@zz-refus.example.invalid', 'b@zz-refus.example.invalid', 'c@zz-omega.example.invalid'],
    ])]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['phone' => null]);
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['email' => 'zed@zz-refus.example.invalid']);
    match ($cas) {
        'fiche gardée opposée' => F::opposerOrganisation($this->ws, (string) DB::table('companies')->where('id', $this->garde)->value('siren')),
        'valeurs opposées' => [F::opposerNumero($this->ws, '0400000010'), F::opposerDomaine($this->ws, 'zz-refus.example.invalid')],
        'témoin' => null,
    };
    // La chaîne d'audit ne garde qu'une EMPREINTE du détail : on la recalcule. Le journal est repris tel qu'envoyé, car la base en trie les clés.
    $journal = $audit = null;
    DB::listen(function ($q) use (&$journal): void {
        if (str_starts_with($q->sql, 'insert into "fusions_fiches"')) {
            $journal = json_decode((string) collect($q->bindings)->sole(fn ($b): bool => is_string($b) && str_starts_with($b, '{"deplacements"')), true);
        }
    });
    $this->mock(AuditHashChain::class)->shouldReceive('record')->once()->withArgs(function (array $ligne) use (&$audit): bool {
        $audit = $ligne;

        return true;
    })->andReturn(1);

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect($audit['method'])->toBe('FUSION_FICHES')->and($audit['payload_hash'])->toBe(hash('sha256', json_encode([
        'fusion' => $fusion, 'garde' => $this->garde, 'absorbee' => $this->absorbee, 'motif' => Rapprochement::NOM_CP_SITE, 'mode' => FusionFiches::MODE_MANUEL,
        'deplacements' => $journal['deplacements'], 'champs' => array_keys($journal['champs']), 'jumeaux' => 1,
        'metadonnees' => array_keys($journal['metadonnees'] ?? []), 'non_recopies_opposition' => $attendu,
    ], JSON_THROW_ON_ERROR)));
})->with([
    // Homonyme : son adresse et son numéro (jamais le statut de l'adresse). Métadonnées : le site et chaque adresse de la liste.
    'fiche gardée opposée' => ['fiche gardée opposée', ['champs' => ['email_generic', 'phone', 'website'], 'homonymes' => 2, 'metadonnees' => 4]],
    'valeurs opposées' => ['valeurs opposées', ['champs' => ['phone'], 'homonymes' => 1, 'metadonnees' => 2]],
    'témoin' => ['témoin', ['champs' => [], 'homonymes' => 0, 'metadonnees' => 0]],
]);

test('crm:doublons:fusionner, espace demandé inconnu, inactif ou à la corbeille : dit, échec, rien de fusionné ; annuler reste possible', function (string $cas) {
    $demande = $cas === 'inconnu' ? (string) Str::uuid() : $this->ws;
    DB::table('workspaces')->where('id', $this->ws)->update(match ($cas) {
        'inactif' => ['is_active' => false],
        'corbeille' => ['deleted_at' => now()],
        default => ['is_active' => true],
    });

    expect(Artisan::call('crm:doublons:fusionner', ['--workspace' => $demande]))->toBe(1)
        ->and(Artisan::output())->toContain($cas === 'inactif' ? 'Espace inactif' : 'Espace introuvable')
        ->and(DB::table('fusions_fiches')->count())->toBe(0);
    if ($cas === 'inactif') {
        $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);
        expect(Artisan::call('crm:doublons:fusionner', ['--workspace' => $demande, '--annuler' => (string) $fusion]))->toBe(0);
    }
})->with(['inconnu', 'inactif', 'corbeille']);

/** Zed refuse, sur A, le standard qu'il y porte ; son homonyme de B n'a pas de numéro. */
function dfRefusSurA(object $t, string $marque = 'telephone_ecarte_le'): string
{
    DB::table('contacts')->where('id', $t->jumelleAbsorbee)->update(['phone' => '+33 4 00 00 00 10', 'metadata' => json_encode([$marque => '2026-12-01'])]);
    DB::table('contacts')->where('id', $t->jumelleGarde)->update(['phone' => null]);

    return '0400000010';
}

/** @return list<string> ceux de ces numéros qu'on peut écrire sur la fiche */
function dfPermis(string $ws, int $fiche, array $numeros): array
{
    return WorkspaceContext::run($ws, fn (): array => GardeCoordonnees::filtrer($ws, [], $numeros, null, null, $fiche)['numeros']);
}

test('après une fusion, un standard refusé par un homonyme resté sur la fiche absorbée n’est plus écrit sur la gardée', function (string $marque) {
    $standard = dfRefusSurA($this, $marque);
    expect(dfPermis($this->ws, $this->garde, [$standard]))->toBe([$standard]); // témoin : avant la fusion

    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);
    $c = F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);
    $etrangere = F::fiche($this->ws, 'ZZ Etrangere');

    expect(dfPermis($this->ws, $this->garde, [$standard, '0400000099']))->toBe(['0400000099'])
        ->and(dfPermis($this->ws, $etrangere, [$standard]))->toBe([$standard]); // le numéro n'est fermé que pour cette organisation

    $seconde = dfFusionner($this->ws, $c, $this->garde); // en chaîne
    expect(dfPermis($this->ws, $c, [$standard]))->toBe([]);
    // Une boucle dans le journal ne bloque pas, et une fusion d'un autre espace ne compte pas.
    $ligne = fn (string $ws, int $garde, int $absorbee): array => ['workspace_id' => $ws, 'garde_id' => $garde, 'absorbee_id' => $absorbee, 'motif' => Rapprochement::NOM_CP, 'mode' => 'manuel', 'absorbee_supprimee_le' => now()];
    DB::table('fusions_fiches')->insert([$ligne($this->ws, $this->absorbee, $c), $ligne(F::espace('zz-autre'), $etrangere, $this->absorbee)]);
    expect(dfPermis($this->ws, $c, [$standard]))->toBe([])->and(dfPermis($this->ws, $etrangere, [$standard]))->toBe([$standard])
        ->and([$fusion, $seconde])->each->toBeGreaterThan(0);
})->with(['refus d’appel' => ['telephone_ecarte_le'], 'refus de la presse' => ['opposition_presse_le']]);

test('fusion annulée sans aucun refus : la fiche absorbée ne compte plus, l’homonyme n’en garde que l’identifiant', function () {
    $fusion = dfFusionner($this->ws, $this->garde, $this->absorbee);
    F::contact($this->ws, $this->absorbee, 'Zac', 'ZZAUTRE', ['phone' => '0400000010', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]);
    expect(dfPermis($this->ws, $this->garde, ['0400000010']))->toBe([]);

    dfAnnuler($this->ws, $fusion);

    expect(dfPermis($this->ws, $this->garde, ['0400000010']))->toBe(['0400000010'])
        ->and(DB::table('contacts')->where('id', $this->jumelleGarde)->value('metadata'))->toBe('{"homonymes_fusion": [' . $this->jumelleAbsorbee . ']}');
});

test('fusion annulée : le standard refusé reste fermé pour la fiche de l’homonyme, puis pour celle qui l’absorbe', function (string $cas) {
    $standard = dfRefusSurA($this, $cas === 'refus de la presse' ? 'opposition_presse_le' : 'telephone_ecarte_le');
    $collegue = F::contact($this->ws, $this->garde, 'Zia', 'ZZCOLLEGUE');
    $marques = fn (): array => DB::table('contacts')->where('workspace_id', $this->ws)->whereRaw("COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL")->orderBy('id')->pluck('id')->all();
    $source = $this->absorbee;
    if ($cas === 'en chaîne') { // A dans D (en cours), puis D dans B (annulée) : le numéro est deux fiches plus haut
        $source = F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);
        F::contact($this->ws, $source, 'Zed', 'ZZJUMEAU');
        dfFusionner($this->ws, $source, $this->absorbee);
    }
    $fusion = dfFusionner($this->ws, $this->garde, $source);
    $avant = $marques();

    dfAnnuler($this->ws, $fusion);
    if ($cas === 'refaite puis annulée') {
        dfAnnuler($this->ws, dfFusionner($this->ws, $this->garde, $source));
        expect(json_decode((string) DB::table('contacts')->where('id', $this->jumelleGarde)->value('metadata'), true)['homonymes_fusion'])->toBe([$this->jumelleAbsorbee]);
    }

    expect(dfPermis($this->ws, $this->garde, [$standard, '0400000099']))->toBe(['0400000099']);
    DB::table('companies')->where('id', $this->garde)->update(['phone' => '+33 4 00 00 00 10']); // le même standard, déjà connu de B
    $c = F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);
    $jumelleC = F::contact($this->ws, $c, 'Zed', 'ZZJUMEAU');
    $derniere = dfFusionner($this->ws, $c, $this->garde);
    expect(DB::table('companies')->where('id', $c)->value('phone'))->toBeNull();
    dfAnnuler($this->ws, $derniere);
    expect(dfPermis($this->ws, $c, [$standard]))->toBe([]) // annulée à son tour : suivi aussi
        ->and(array_diff($marques(), $avant, [$jumelleC]))->toBe([])
        ->and($marques())->not->toContain($collegue)->not->toContain($this->seule)
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
})->with(['refus d’appel', 'refus de la presse', 'en chaîne', 'refaite puis annulée']);

test('fusion annulée, TÉMOIN : sans refus, le standard passe de B à C', function () {
    dfRefusSurA($this);
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['metadata' => '{}']);
    dfAnnuler($this->ws, dfFusionner($this->ws, $this->garde, $this->absorbee));
    DB::table('companies')->where('id', $this->garde)->update(['phone' => '+33 4 00 00 00 10']);
    $c = F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);

    dfFusionner($this->ws, $c, $this->garde);

    expect(DB::table('companies')->where('id', $c)->value('phone'))->toBe('+33 4 00 00 00 10');
});

test('homonyme qui CHANGE de fiche entre deux fusions : le refus est retrouvé, quel que soit l’ordre des annulations', function (string $cas) {
    // A dans D (homonymes a et d), D dans B (d passe sur B, sans homonyme), B dans E (homonymes d et e).
    $standard = dfRefusSurA($this);
    $tardif = in_array($cas, ['refus arrivé après les fusions', 'témoin, aucun refus'], true);
    $tardif && DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['metadata' => '{}']);
    $fiche = fn (): int => F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);
    [$d, $b, $e] = [$fiche(), $fiche(), $fiche()];
    $contactD = F::contact($this->ws, $d, 'Zed', 'ZZJUMEAU');
    $contactE = F::contact($this->ws, $e, 'Zed', 'ZZJUMEAU');
    dfFusionner($this->ws, $d, $this->absorbee);
    DB::table('companies')->where('id', $d)->update(['phone' => null]);
    $tardif && DB::table('contacts')->whereIn('id', [$contactD, $contactE])->update(['phone' => null]);
    $milieu = dfFusionner($this->ws, $b, $d);
    expect((int) DB::table('contacts')->where('id', $contactD)->value('company_id'))->toBe($b);
    $derniere = dfFusionner($this->ws, $e, $b);
    if ($cas === 'refus arrivé après les fusions') {
        DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['metadata' => json_encode(['telephone_ecarte_le' => '2026-12-02'])]);
    }

    if ($cas === 'celle du milieu d’abord') {
        dfAnnuler($this->ws, $milieu);
        expect(dfPermis($this->ws, $e, [$standard]))->toBe([]);
    }
    dfAnnuler($this->ws, $derniere);

    expect(dfPermis($this->ws, $e, [$standard, '0400000099']))->toBe($cas === 'témoin, aucun refus' ? [$standard, '0400000099'] : ['0400000099'])
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
})->with(['la dernière', 'refus arrivé après les fusions', 'celle du milieu d’abord', 'témoin, aucun refus']);

test('la personne de la fiche gardée a refusé, sans numéro : celui de son homonyme n’est écrit ni sur elle ni sur sa fiche', function (bool $refus) {
    $p = '+33 4 00 00 00 10'; // aussi le standard de l'absorbée
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['phone' => $p]);
    DB::table('contacts')->where('id', $this->jumelleGarde)->update(['phone' => null, 'metadata' => $refus ? json_encode(['telephone_ecarte_le' => '2026-12-01']) : '{}']);

    dfFusionner($this->ws, $this->garde, $this->absorbee);

    expect([DB::table('companies')->where('id', $this->garde)->value('phone'), DB::table('contacts')->where('id', $this->jumelleGarde)->value('phone')])->toBe($refus ? [null, null] : [$p, $p])
        ->and(DB::table('contacts')->where('id', $this->jumelleAbsorbee)->value('phone'))->toBe($p);
})->with(['refus' => [true], 'témoin' => [false]]);

test('fusions en cours faites AVANT les liens d’homonymes : l’annulation de l’une relie aussi les autres', function (string $annulee, bool $refus) {
    // A dans D, D dans B, B dans E ; homonymes a, d, b (resté sur B, donc sans homonyme sur E) ou a, d, e.
    DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['phone' => '+33 4 00 00 00 10']);
    $fiche = fn (): int => F::sansSiren($this->ws, 'ZZ Omega', ['postcode' => '69010']);
    [$d, $b, $e] = [$fiche(), $fiche(), $fiche()];
    foreach ($annulee === 'sous l’absorbée' ? [$d, $b] : [$d, $e] as $f) {
        F::contact($this->ws, $f, 'Zed', 'ZZJUMEAU');
    }
    dfFusionner($this->ws, $d, $this->absorbee);
    $milieu = dfFusionner($this->ws, $b, $d);
    if ($annulee === 'au-dessus de la gardée') {
        dfFusionner($this->ws, $e, $b);
    }
    DB::update("UPDATE contacts SET metadata = metadata - 'homonymes_fusion' WHERE workspace_id = ?", [$this->ws]); // comme avant ce code

    dfAnnuler($this->ws, $milieu);
    if ($refus) { // tardif
        DB::table('contacts')->where('id', $this->jumelleAbsorbee)->update(['metadata' => DB::raw("metadata || '{\"telephone_ecarte_le\": \"2026-12-02\"}'")]);
    }

    expect(dfPermis($this->ws, $annulee === 'sous l’absorbée' ? $b : $e, ['0400000010']))->toBe($refus ? [] : ['0400000010']);
})->with(['sous l’absorbée', 'au-dessus de la gardée'])->with(['refus tardif' => [true], 'témoin' => [false]]);

test('SIGTERM pendant la pause : aucune fusion de plus, la reprise est annoncée', function () {
    $ws = F::espace();
    foreach (['Un', 'Deux'] as $i => $nom) {
        $plus = ['postcode' => '6900' . $i, 'website' => 'https://zz-' . $i . '.example.invalid'];
        F::fiche($ws, 'ZZ Arret ' . $nom, $plus);
        F::sansSiren($ws, 'ZZ Arret ' . $nom, $plus);
    }
    Artisan::call('crm:doublons:detecter', ['--workspace' => $ws]);
    pcntl_async_signals(true);
    $avant = pcntl_signal_get_handler(SIGTERM);
    pcntl_signal(SIGTERM, static function (): void {});
    Sleep::fake();
    Sleep::whenFakingSleep(static fn () => posix_kill(posix_getpid(), SIGTERM));

    try {
        Artisan::call('crm:doublons:fusionner', ['--workspace' => $ws, '--pause-ms' => 10]);
        $sortie = Artisan::output();
    } finally {
        pcntl_signal(SIGTERM, $avant);
    }

    expect($sortie)->toContain('Arrêt demandé. Reprendre avec : --depuis-id=')
        ->and(DB::table('companies')->where('workspace_id', $ws)->whereNotNull('deleted_at')->count())->toBe(1);
});
