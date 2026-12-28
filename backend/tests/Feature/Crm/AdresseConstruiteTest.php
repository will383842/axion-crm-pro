<?php

/**
 * Une adresse CONSTRUITE à partir d'un nom (`contacts.email_pattern`) et jamais lue ailleurs ne part pas, même vérifiée sur un site
 * vérifié. Aperçu, liste en fichier, sélection, départ et joignabilité disent la même chose. Rien n'est effacé.
 * Fixtures FICTIVES (dépôt public), aucun envoi.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\ResolveurDestinataires;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Emails\VerificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\Ingest\ContactUpserter;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Scraping\ScrapedRecord;
use App\Crm\Scraping\ScrapedRecordIngestService;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Models\Company;
use App\Models\EmailAudience;
use App\Models\User;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\ResolveurDnsSimule;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => WorkspaceContext::clear());
afterEach(fn () => WorkspaceContext::clear());

function acVerif(string $e): array
{
    return ['statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte($e), 'type' => 'nominatif'];
}

function acFiche(string $ws, string $nom, array $plus = []): int
{
    return F::fiche($ws, $nom, O::fiche($ws, $plus + ['website' => 'https://zz-prouve.example.test', 'website_method' => 'guess',
        'metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie']])]));
}

function acPersonne(string $ws, int $fiche, string $email, ?string $construite = null, array $plus = []): int
{
    return F::contact($ws, $fiche, 'Ada', 'ZZ' . $fiche, $plus + ['email' => $email, 'email_status' => 'valid', 'email_pattern' => $construite,
        'metadata' => json_encode(['email_verification' => acVerif($email)])]);
}

/** @return array<string, array{fiche: int, contact: int, email: string, part: bool}> */
function acJeu(string $ws): array
{
    $jeu = [];
    foreach (['seule' => false, 'deux-fois' => false, 'corbeille' => false, 'fiche-corbeille' => false,
        'autre-personne' => true, 'generique' => true, 'normale' => true, 'espaces' => true, 'corrigee' => true, 'declaree' => false] as $cas => $part) {
        $email = "ada.{$cas}@zz-prouve.example.test";
        $fiche = acFiche($ws, 'ZZ ' . $cas);
        $contact = acPersonne($ws, $fiche, $email, match ($cas) {
            'normale' => null, 'espaces' => '   ', 'corrigee' => 'ada.ancienne@zz-prouve.example.test', 'seule' => ' ' . mb_strtoupper($email), default => $email,
        }, $cas === 'declaree' ? ['field_origins' => '{"email":"declared"}'] : []);
        // L'autre fiche reste HORS du segment visé.
        match ($cas) {
            'deux-fois' => acPersonne($ws, acFiche($ws, 'ZZ autre'), $email, $email),
            'corbeille' => acPersonne($ws, acFiche($ws, 'ZZ autre'), $email, null, ['deleted_at' => now()]),
            'fiche-corbeille' => acPersonne($ws, acFiche($ws, 'ZZ autre', ['deleted_at' => now()]), $email),
            'autre-personne' => acPersonne($ws, acFiche($ws, 'ZZ autre'), $email),
            'generique' => acFiche($ws, 'ZZ autre', ['email_generic' => mb_strtoupper($email)]),
            default => null,
        };
        $jeu[$cas] = ['fiche' => $fiche, 'contact' => $contact, 'email' => $email, 'part' => $part];
    }

    return $jeu;
}

/** Joue la lecture sous le rôle applicatif (RLS), comme en production. */
function acSousRls(string $ws, Closure $lecture): mixed
{
    return WorkspaceContext::run($ws, static function () use ($lecture): mixed {
        DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
        try {
            return $lecture();
        } finally {
            DB::statement('RESET ROLE');
        }
    });
}

function acSelection(string $ws, array $contacts): array
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'ZZ ' . uniqid()]);
    foreach ($contacts as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($ws, 'ZZ', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'ZZ'], [], 1, [], 'essai');
    $lot = acSousRls($ws, static fn () => (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises'));

    return [array_map(static fn ($d): int => (int) $d->contactId, $lot->destinataires), $lot->compteurs];
}

test('aperçu, sélection, départ et joignabilité sont d accord, sous RLS ; rien n est effacé', function () {
    $ws = F::espace('zz-ac');
    $cible = F::tag($ws, 'zz-cible-ac');
    $jeu = acJeu($ws);
    foreach ($jeu as $j) {
        F::lier($ws, $j['fiche'], $cible);
    }
    $photo = static fn (): string => DB::table('contacts')->orderBy('id')->get(['id', 'email', 'email_pattern', 'deleted_at'])->toJson();
    $avant = $photo();
    $attendus = array_filter($jeu, static fn (array $j): bool => $j['part']);
    $emails = array_column($attendus, 'email');
    sort($emails);

    $r = acSousRls($ws, static fn () => app(ResolveurDestinataires::class)->resoudre(
        $ws,
        ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-cible-ac']]]],
        new ReglageDestinataires(ReglageDestinataires::LES_DEUX),
        null,
    ));
    expect(collect($r['lignes'])->pluck('email')->sort()->values()->all())->toBe($emails)
        ->and($r['exclues'][EligibiliteAdresse::NON_VERIFIEE])->toBe(5);

    [$retenus, $compteurs] = acSelection($ws, array_column($jeu, 'contact'));
    expect($retenus)->toBe(array_column($attendus, 'contact'))->and($compteurs[EligibiliteAdresse::NON_VERIFIEE])->toBe(5);

    $sans = acSousRls($ws, static fn () => (new LecteurFicheDb)->sansVerification($ws, array_column($jeu, 'contact')));
    $calcul = Joignabilite::calculer($ws, array_column($jeu, 'fiche'), 'business');
    $parIndex = acSousRls($ws, static fn () => Joignabilite::calculer($ws, array_column($jeu, 'fiche'), 'business', parIndex: true));
    expect($parIndex)->toBe($calcul);
    foreach ($jeu as $cas => $j) {
        $fiche = acSousRls($ws, static fn () => (new LecteurFicheDb)->lire($ws, $j['contact']));
        $etat = $j['part'] ? Joignabilite::EMAIL_VALIDE : Joignabilite::EMAIL_NON_VERIFIE;
        expect(EligibiliteAdresse::motif($j['email'], $fiche->occurrences))->toBe($j['part'] ? null : EligibiliteAdresse::NON_VERIFIEE, "départ : {$cas}")
            ->and(isset($sans[$j['contact']]))->toBe(! $j['part'], "préparation : {$cas}")
            ->and($calcul['personnes'][$j['contact']]['apres'])->toBe($etat, $cas)
            ->and($calcul['entreprises'][$j['fiche']]['apres'])->toBe($etat, $cas);
    }
    expect($photo())->toBe($avant);
});

test('liste de campagne en fichier : même tri, compté « non vérifiées »', function () {
    $ws = F::espace('zz-ac-liste');
    config(['crm.ingest.business_workspace' => F::slug($ws)]);
    $jeu = acJeu($ws);
    foreach ($jeu as $j) {
        F::proteger($ws, $j['fiche'], FichesProtegees::TAG_ORGANISATEURS);
    }
    ResolveurDnsSimule::toutVerifier();
    $fichier = (string) tempnam(sys_get_temp_dir(), 'zz-ac-');
    try {
        Artisan::call('crm:campagne:destinataires', ['segment' => 'organisateurs-evenements', 'sortie' => $fichier]);
        $sortie = Artisan::output();
        $contenu = (string) file_get_contents($fichier);
    } finally {
        @unlink($fichier);
    }
    foreach ($jeu as $cas => $j) {
        expect(str_contains($contenu, $j['email']))->toBe($j['part'], $cas);
    }
    expect(F::compteur($sortie, 'ecartees_non_verifiees'))->toBe(5);
});

test('un collègue à l adresse lue prend la place de l adresse construite', function () {
    $ws = F::espace('zz-ac-collegue');
    $fiche = acFiche($ws, 'ZZ');
    acPersonne($ws, $fiche, 'ada.un@zz-prouve.example.test', 'ada.un@zz-prouve.example.test');
    $bob = acPersonne($ws, $fiche, 'bob.deux@zz-prouve.example.test', null, ['last_name' => 'ZZBOB']);
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'ZZ']);
    DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $fiche, 'origine' => 'coche']);
    $campagne = app(DepotCampagnes::class)->creer($ws, 'ZZ', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'ZZ'], [], 1, [], 'essai');
    $lot = acSousRls($ws, static fn () => (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises'));
    expect(array_map(static fn ($d): int => (int) $d->contactId, $lot->destinataires))->toBe([$bob]);
});

test('un état enregistré avant la règle est corrigé à la lecture ; une adresse lue ailleurs garde le sien', function () {
    $ws = F::espace('zz-ac-photo');
    $jeu = acJeu($ws);
    DB::table('companies')->where('workspace_id', $ws)->update(['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    $ecartees = acSousRls($ws, static fn () => Joignabilite::ecarteesDepuisLeCalcul($ws, array_column($jeu, 'fiche')));
    ksort($ecartees);
    expect($ecartees)->toBe(array_fill_keys(array_column(array_filter($jeu, static fn (array $j): bool => ! $j['part']), 'fiche'), Joignabilite::EMAIL_NON_VERIFIE));
});

test('segments : jamais comptée joignable, en base comme en mémoire', function () {
    $ws = F::espace('zz-ac-segment');
    $jeu = acJeu($ws);
    $criteres = ['all' => [['field' => AudienceBuilderService::CHAMP_EMAIL_HORS_QUARANTAINE, 'op' => 'eq', 'value' => true]]];
    acSousRls($ws, static function () use ($ws, $jeu, $criteres): void {
        $service = app(AudienceBuilderService::class);
        $enMemoire = new ReflectionMethod($service, 'companyMatchesCriteria');
        $ids = $service->buildPublicQuery($ws, $criteres)->pluck('companies.id')->map(intval(...))->all();
        // Limite dite : ce critère ne relit pas la corbeille des fiches ; la sélection et le départ, si (premier essai).
        $jeu['fiche-corbeille']['part'] = true;
        foreach ($jeu as $cas => $j) {
            expect(in_array($j['fiche'], $ids, true))->toBe($j['part'], "base : {$cas}")
                ->and($enMemoire->invoke($service, Company::query()->findOrFail($j['fiche']), $criteres))->toBe($j['part'], "mémoire : {$cas}");
        }
    });
});

test('une opposition et une adresse invalide gardent leur priorité', function () {
    $ws = F::espace('zz-ac-priorite');
    $e = 'ada.refus@zz-prouve.example.test';
    $contact = acPersonne($ws, $fiche = acFiche($ws, 'ZZ'), $e, $e);
    $occ = ['status' => null, 'verification' => VerificationEmail::VALIDE, 'jamais_lue' => true];
    expect(EligibiliteAdresse::motif($e, [$occ]))->toBe(EligibiliteAdresse::NON_VERIFIEE)
        ->and(EligibiliteAdresse::motif($e, [['status' => 'invalid'] + $occ]))->toBe(EligibiliteAdresse::INVALIDE)
        ->and(EligibiliteAdresse::laissePlaceALOpposition(EligibiliteAdresse::NON_VERIFIEE, $e, [$occ]))->toBeTrue()
        ->and(EligibiliteAdresse::laissePlaceALOpposition(EligibiliteAdresse::NON_VERIFIEE, $e, [['verification' => null]]))->toBeFalse();
    $porte = static fn (): ?string => EnvoiAutorise::verifier(new DemandeEnvoi($ws, $e, [$occ], 'FR', null, 'zz.example.test', 'ZZ', now()->toDateTimeImmutable(), null, null))->refus;
    expect($porte())->toBe(EligibiliteAdresse::NON_VERIFIEE);

    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($e), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    expect(EligibiliteAdresse::motif($e, [$occ]))->toBe(EligibiliteAdresse::OPPOSITION)
        ->and(Joignabilite::calculer($ws, [$fiche], 'business')['personnes'][$contact]['apres'])->toBe(Joignabilite::EMAIL_INTERDIT);
});

/** Un propriétaire connecté dans cet espace. */
function acConnecter(object $t, string $ws): void
{
    config(['crm.ingest.business_workspace' => F::slug($ws), 'crm.console_v2' => true]);
    $t->seed(PermissionsAndRolesSeeder::class);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'ac-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
}

test('fusion : l adresse construite recopiée le reste ; l annulation passe ; lue sur l absorbée, elle ne l est plus sur la gardée', function () {
    $ws = F::espace('zz-ac-fusion');
    $e = 'ada.fusion@zz-prouve.example.test';
    $nom = ['last_name' => 'ZZFUSION'];
    $absorbee = acFiche($ws, 'ZZ absorbee');
    $source = acPersonne($ws, $absorbee, $e, $e, $nom);
    $garde = acFiche($ws, 'ZZ gardee', ['siren' => null, 'foreign_id' => 'zz-ac']);
    $contact = F::contact($ws, $garde, 'Ada', 'ZZFUSION');
    $fusionner = static fn (): int => WorkspaceContext::run($ws, static fn (): int => app(FusionFiches::class)->fusionner($ws, $garde, $absorbee, Rapprochement::NOM_CP_SITE, FusionFiches::MODE_MANUEL, null, null, 'test'));
    $motif = static fn (): ?string => EligibiliteAdresse::motif($e, array_map(
        static fn (array $o): array => ['verification' => VerificationEmail::VALIDE] + $o,
        acSousRls($ws, static fn () => (new LecteurFicheDb)->lire($ws, $contact))->occurrences,
    ));
    $mesurer = static function () use ($ws): string {
        config(['crm.ingest.business_workspace' => F::slug($ws)]);
        Artisan::call('crm:mesure:couverture-contacts');

        return Artisan::output();
    };

    $fusion = $fusionner();
    expect(DB::table('contacts')->where('id', $contact)->value('email'))->toBe($e)
        ->and($motif())->toBe(EligibiliteAdresse::NON_VERIFIEE)
        ->and($mesurer())->toContain('sans sa marque : 0')->not->toContain('@');
    // Une fusion d'avant ce report : comptée.
    DB::table('contacts')->where('id', $contact)->update(['email_pattern' => null]);
    expect($mesurer())->toContain('sans sa marque : 1')->not->toContain('@');
    DB::table('contacts')->where('id', $contact)->update(['email_pattern' => $e]);

    WorkspaceContext::run($ws, static fn (): array => app(FusionFiches::class)->annuler($ws, $fusion, 'test'));
    expect(DB::table('contacts')->where('id', $contact)->value('email'))->toBeNull()
        ->and(DB::table('contacts')->where('id', $source)->value('email'))->toBe($e);
    // Le motif resté est sans effet sur une autre adresse.
    DB::table('contacts')->where('id', $contact)->update(['email' => $e = 'ada.lue@zz-prouve.example.test']);
    expect($motif())->toBeNull();

    DB::table('contacts')->where('id', $contact)->update(['email' => $e, 'email_pattern' => $e]);
    DB::table('contacts')->where('id', $source)->update(['email' => $e, 'email_pattern' => null]);
    $fusionner();
    expect($motif())->toBeNull()->and(DB::table('contacts')->where('id', $contact)->value('email'))->toBe($e);
});

test('la même adresse lue ensuite par une collecte n est plus construite ; une autre adresse n y change rien', function () {
    $ws = F::espace('zz-ac-collecte');
    config(['crm.scrape_funnel.enabled' => true, 'crm.scrape_funnel.validate_mx' => false, 'crm.ingest.business_workspace' => F::slug($ws)]);
    $this->seed(ScrapingSourcesSeeder::class);
    $e = 'paul.zzlu@zz-prouve.example.test';
    $fiche = acFiche($ws, 'ZZ', ['siren' => '900000202']);
    $contact = acPersonne($ws, $fiche, $e, $e, ['first_name' => 'Paul', 'last_name' => 'ZZLU']);
    $collecter = static fn (string $adresse) => app(ScrapedRecordIngestService::class)->ingest(ScrapedRecord::fromArray([
        'schema_version' => 1, 'source' => 'mentions-legales', 'run_id' => (string) Str::uuid(), 'fetched_at' => now()->toIso8601String(), 'status' => 'success',
        'company' => ['siren' => '900000202', 'fields' => ['denomination' => 'ZZ']], 'persons' => [['first_name' => 'Paul', 'last_name' => 'ZZLU', 'email' => $adresse]],
    ]), false);
    $collecter('paul.autre@zz-prouve.example.test');
    expect(DB::table('contacts')->where('id', $contact)->value('email_pattern'))->toBe($e);
    $collecter($e);
    expect(DB::table('contacts')->where('id', $contact)->first(['email', 'email_pattern']))->toEqual((object) ['email' => $e, 'email_pattern' => null]);
});

test('exports : la ligne sort, la case de l adresse construite est vide et comptée', function () {
    $ws = F::espace('zz-ac-export');
    $jeu = acJeu($ws);
    acConnecter($this, $ws);
    $r = $this->post('/api/v1/crm/contacts/export', ['contact_ids' => array_column($jeu, 'contact')])->assertOk()->assertHeader('X-Adresses-Non-Verifiees', '5');
    $personnes = $r->streamedContent();
    $entreprises = $this->get('/api/v1/companies/export')->assertOk()->streamedContent();
    foreach ($jeu as $cas => $j) {
        expect(str_contains($personnes, $j['email']))->toBe($j['part'], "personnes : {$cas}")
            ->and(str_contains($entreprises, $j['email']))->toBe($j['part'], "entreprises : {$cas}")
            ->and($personnes)->toContain('ZZ' . $j['fiche'])->and($entreprises)->toContain('ZZ ' . $cas);
    }
});

test('segment presse : une adresse construite n entre pas dans les membres, ni dans l aperçu', function () {
    $ws = F::espace('zz-ac-presse');
    $fiche = acFiche($ws, 'ZZ');
    F::proteger($ws, $fiche, FichesProtegees::TAG_PRESSE);
    $journaliste = static fn (string $e): array => ['sources' => '["presse-2026"]', 'metadata' => '{"acces":"email_redaction"}', 'external_ref' => 'journaliste:' . DB::table('journalists')->insertGetId([
        'workspace_id' => $ws, 'company_id' => $fiche, 'first_name' => 'Zed', 'last_name' => 'ZZ' . Str::random(6), 'email' => $e, 'acces' => 'email_redaction', 'source' => 'wikidata', 'created_at' => now(), 'updated_at' => now()])];
    acPersonne($ws, $fiche, $ada = 'ada.presse@zz-prouve.example.test', $ada, $journaliste($ada));
    $lue = acPersonne($ws, $fiche, $bob = 'bob.presse@zz-prouve.example.test', null, ['last_name' => 'ZZBOB'] + $journaliste($bob));
    $criteres = ['all' => [['field' => 'segment', 'op' => 'eq', 'value' => 'presse']]];
    config(['crm.segments_ouverts' => 'presse']);
    $audience = EmailAudience::create(['workspace_id' => $ws, 'name' => 'ZZ', 'criteria' => $criteres, 'is_active' => true, 'auto_refresh' => false]);
    $service = app(AudienceBuilderService::class);
    expect(array_column(acSousRls($ws, static fn (): array => $service->lignesMembres($audience, [$fiche])), 'contact_id'))->toBe([$lue])
        ->and(acSousRls($ws, static fn (): array => $service->preview($ws, $criteres))['contacts'])->toBe(1);
});

test('enregistrer la fiche sans changer l adresse la laisse construite ; donnée par la personne ou lue sur le site, elle ne l est plus', function () {
    $ws = F::espace('zz-ac-geste');
    acConnecter($this, $ws);
    $e = 'ada.geste@zz-prouve.example.test';
    $contact = acPersonne($ws, $fiche = acFiche($ws, 'ZZ'), $e, $e, ['last_name' => 'ZZGESTE']);
    $motif = static fn (): ?string => EligibiliteAdresse::motif($e, acSousRls($ws, static fn () => (new LecteurFicheDb)->lire($ws, $contact))->occurrences);

    $this->patchJson("/api/v1/crm/contacts/{$contact}", ['fonction' => 'Gérante', 'email' => $e])->assertOk();
    expect(DB::table('contacts')->where('id', $contact)->first(['role', DB::raw("field_origins ->> 'email' AS origine")]))->toEqual((object) ['role' => 'Gérante', 'origine' => 'declared'])
        ->and($motif())->toBe(EligibiliteAdresse::NON_VERIFIEE);

    $donner = static fn (string $adresse) => WorkspaceContext::run($ws, static fn (): ?array => app(ContactUpserter::class)->upsert($ws, $fiche, hash('sha256', $adresse), null, $adresse, 'Ada', 'ZZGESTE', null, 'legitimate_interest_b2b'));
    expect($donner(mb_strtoupper($e))[0])->toBe($contact)->and($motif())->toBeNull();

    DB::table('contacts')->where('id', $contact)->update(['email' => $e, 'email_pattern' => $e]);
    $service = app(MentionsLegalesScraperService::class);
    (new ReflectionMethod($service, 'persistContact'))->invoke($service, Company::query()->withoutGlobalScopes()->findOrFail($fiche), $e, 'valid', null, ['first_name' => 'Ada', 'last_name' => 'ZZGESTE', 'role' => 'x', 'kind' => 'person']);
    expect(DB::table('contacts')->where('workspace_id', $ws)->pluck('email_pattern', 'id')->all())->toBe([$contact => null]);
});
