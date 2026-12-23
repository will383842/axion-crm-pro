<?php

/**
 * V2-26 / V2-27 / V2-30 — l'opposition d'un apporteur à la communication du réseau, prise DANS le CRM, part vers le site :
 * `consent_optout` portée `reseau` (subject_ref, person_key null) et `reseau_apporteur_changed` (newsletter_reseau false).
 * Données fictives (`example.test`), aucun envoi réel.
 */

use App\Crm\Outbound\ConsentOutboundRecorder;
use App\Crm\Outbound\OppositionSortante;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const ORS_ADRESSE = 'apporteur.a@example.test';
const ORS_REF = 'site:apporteur:00000000-0000-4000-8000-0000000000a1';
const ORS_SITE = 'https://site.test/api/internal/crm-webhook';
const ORS_RESEAU = 'https://reseau.test/api/internal/crm-reseau';

beforeEach(function () {
    config(['envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789']);
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
});

/** Un apporteur inscrit à une campagne réseau : c'est l'inscription qui relie l'empreinte de l'adresse à sa référence. */
function orsInscrire(string $ws, string $adresse = ORS_ADRESSE, string $ref = ORS_REF, string $statut = 'terminee'): void
{
    WorkspaceContext::run($ws, function () use ($ws, $adresse, $ref, $statut): void {
        [$apporteur, $sequence] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('reseau_apporteurs')->insert(['id' => $apporteur, 'workspace_id' => $ws, 'reference_externe' => $ref, 'type' => 'particulier', 'statut' => 'actif']);
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Lettre fictive']);
        DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'population' => 'reseau', 'reseau_apporteur_id' => $apporteur,
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'prochaine_echeance' => now(), 'version_figee' => '{}', 'statut' => $statut]);
    });
}

function orsLien(string $ws, string $adresse = ORS_ADRESSE): string
{
    return '/desinscription/' . JetonDesinscription::emettre($ws, InscriptionsEnvoi::creer($ws, $adresse));
}

/** @return array<string, int> « type/portée » => nombre */
function orsFile(): array
{
    $file = DB::table('crm_outbound_events')->selectRaw("event_type || '/' || scope AS cle, count(*) AS n")->groupBy('cle')->pluck('n', 'cle')->map(fn ($n): int => (int) $n)->all();
    ksort($file);

    return $file;
}

const ORS_LES_DEUX = ['consent_optout/reseau' => 1, 'reseau_apporteur_changed/business' => 1];

/** @return list<array<string, mixed>> corps émis, avec leur adresse */
function orsEmettre(): array
{
    config(['crm.outbound_enabled' => true, 'crm.outbound.site_webhook_url' => ORS_SITE, 'crm.outbound.reseau_webhook_url' => ORS_RESEAU, 'crm.ingest.hmac_secret' => str_repeat('fixture-', 6)]);
    Http::fake(['*' => Http::response(['ok' => true])]);
    test()->artisan('crm:flush-outbound')->assertExitCode(0);

    return Http::recorded()->map(fn ($p): array => ['url' => $p[0]->url()] + json_decode($p[0]->body(), true))->values()->all();
}

test('désinscription d’une campagne réseau : portée reseau, jamais business, et deux événements émis une seule fois', function () {
    orsInscrire($this->reseau);
    $lien = orsLien($this->reseau);
    $this->post($lien)->assertOk();
    $this->post($lien)->assertOk();
    $this->post(orsLien($this->reseau))->assertOk(); // le lien d'un autre message, même personne

    expect(DB::table('opt_out')->pluck('scope')->all())->toBe(['reseau'])->and(orsFile())->toBe(ORS_LES_DEUX);

    $corps = orsEmettre();
    $parType = array_column($corps, null, 'event_type');
    $stop = $parType['consent_optout'];
    expect($corps)->toHaveCount(2)
        ->and($stop['url'])->toBe(ORS_SITE)->and($stop['scope'])->toBe('reseau')->and($stop['subject_ref'])->toBe(ORS_REF)
        ->and($stop['person_key'])->toBeNull()->and($stop['email_hash'])->toBe(ListeSuppression::empreinte(ORS_ADRESSE))
        ->and($parType['reseau_apporteur_changed']['url'])->toBe(ORS_RESEAU)
        ->and($parType['reseau_apporteur_changed']['subject_ref'])->toBe(ORS_REF)
        ->and($parType['reseau_apporteur_changed']['newsletter_reseau'])->toBeFalse();

    // Déjà parti : un nouveau clic ne renvoie rien.
    $this->post(orsLien($this->reseau))->assertOk();
    expect(orsFile())->toBe(ORS_LES_DEUX);
});

test('campagne de prospection : la portée reste business et le corps émis ne change pas', function () {
    $this->post(orsLien(F::espace('zz-ors')))->assertOk();

    expect(DB::table('opt_out')->pluck('scope')->all())->toBe(['business'])->and(orsFile())->toBe(['consent_optout/business' => 1]);
    $corps = orsEmettre();
    expect($corps[0])->not->toHaveKey('subject_ref');
});

test('STOP en réponse à une campagne réseau : portée reseau aussi', function () {
    orsInscrire($this->reseau);
    WorkspaceContext::run($this->reseau, fn () => app(OpposerAdresse::class)->executer($this->reseau, ListeSuppression::empreinte(ORS_ADRESSE), EnregistrerOpposition::CANAL_REPONSE));

    expect(DB::table('opt_out')->pluck('scope')->all())->toBe(['reseau'])->and(orsFile())->toBe(ORS_LES_DEUX);
});

test('opposition générale à l’écran d’un apporteur connu : business ET reseau ; une adresse inconnue du réseau : business seul', function () {
    orsInscrire($this->reseau);
    $ws = F::espace('zz-ors');
    WorkspaceContext::run($ws, fn () => (new RegistreOppositionManuel)->inscrire($ws, 'adresse', ORS_ADRESSE, 'demande fictive', 'test'));
    expect(orsFile())->toBe(['consent_optout/business' => 1] + ORS_LES_DEUX);

    WorkspaceContext::run($ws, fn () => (new RegistreOppositionManuel)->inscrire($ws, 'adresse', 'autre@example.test', 'demande fictive', 'test'));
    expect(orsFile())->toBe(['consent_optout/business' => 2] + ORS_LES_DEUX);
});

test('se désinscrire de la prospection n’est pas une opposition à la lettre du réseau', function () {
    orsInscrire($this->reseau);
    $this->post(orsLien(F::espace('zz-ors')))->assertOk();

    expect(orsFile())->toBe(['consent_optout/business' => 1]);
});

test('anti-boucle : une opposition réseau reçue du site ne repart jamais, même après un clic ou une opposition générale', function () {
    orsInscrire($this->reseau);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(ORS_ADRESSE), 'scope' => 'reseau', 'source' => 'site-sync:opt_out', 'created_at' => now()]);

    $this->post(orsLien($this->reseau))->assertOk();
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0);
    expect(orsFile())->toBe([]);

    $ws = F::espace('zz-ors');
    WorkspaceContext::run($ws, fn () => (new RegistreOppositionManuel)->inscrire($ws, 'adresse', ORS_ADRESSE, 'demande fictive', 'test'));
    expect(orsFile())->toBe(['consent_optout/business' => 1]);
});

test('jamais perdue : référence introuvable = en file sans essai consommé, puis complétée dès que la référence est connue', function () {
    $empreinte = ListeSuppression::empreinte(ORS_ADRESSE);
    DB::table('opt_out')->insert(['email_hash' => $empreinte, 'scope' => 'reseau', 'source' => 'desinscription_lien', 'created_at' => now()]);
    expect((new OppositionSortante)->signaler($empreinte, 'reseau', 'desinscription_lien', 'page'))->not->toBeNull();

    $corps = orsEmettre();
    $ligne = DB::table('crm_outbound_events')->first();
    expect($corps)->toBe([])->and($ligne->status)->toBe('pending')->and((int) $ligne->attempts)->toBe(0)->and($ligne->last_error)->toContain('subject_ref');

    orsInscrire($this->reseau);
    DB::table('crm_outbound_events')->update(['next_attempt_at' => now()->subMinute()]);
    $corps = orsEmettre();
    expect(array_column($corps, 'subject_ref'))->toContain(ORS_REF)->and(orsFile())->toBe(ORS_LES_DEUX);
});

test('une adresse portée par deux apporteurs : chacun a son événement', function () {
    orsInscrire($this->reseau);
    orsInscrire($this->reseau, ref: 'site:apporteur:00000000-0000-4000-8000-0000000000a2');
    $this->post(orsLien($this->reseau))->assertOk();

    expect(orsFile())->toBe(['consent_optout/reseau' => 2, 'reseau_apporteur_changed/business' => 2]);
});

test('rattrapage : couvre la portée reseau et les oppositions générales d’un apporteur, une seule fois', function () {
    orsInscrire($this->reseau);
    orsInscrire($this->reseau, 'apporteur.b@example.test', 'site:apporteur:00000000-0000-4000-8000-0000000000b1');
    foreach ([[ORS_ADRESSE, 'reseau', 'desinscription_lien'], ['apporteur.b@example.test', 'business', 'registre_manuel']] as [$a, $portee, $source]) {
        DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($a), 'scope' => $portee, 'source' => $source, 'created_at' => now()]);
    }
    // L'opposition générale était déjà partie en business, avant que le réseau ne soit couvert.
    (new ConsentOutboundRecorder)->recordForEmail('consent_optout', 'apporteur.b@example.test', 'business');

    $commande = fn (bool $appliquer) => $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => $appliquer])->assertExitCode(0)->run();
    $commande(false);
    expect(orsFile())->toBe(['consent_optout/business' => 1]);
    $commande(true);
    $commande(true);
    expect(orsFile())->toBe(['consent_optout/business' => 1, 'consent_optout/reseau' => 2, 'reseau_apporteur_changed/business' => 2]);
});

test('même transaction que l’opposition : annulée avec elle, et une panne de la file ne défait jamais l’opposition', function () {
    orsInscrire($this->reseau);
    $reference = InscriptionsEnvoi::creer($this->reseau, ORS_ADRESSE);
    try {
        DB::transaction(function () use ($reference): void {
            app(EnregistrerOpposition::class)->executer($this->reseau, $reference, EnregistrerOpposition::CANAL_PAGE);
            throw new RuntimeException('annulation fictive');
        });
    } catch (RuntimeException) {
    }
    expect(DB::table('opt_out')->count())->toBe(0)->and(orsFile())->toBe([]);

    DB::statement("ALTER TABLE crm_outbound_events ADD CONSTRAINT panne_fictive CHECK (event_type <> 'reseau_apporteur_changed')");
    app(EnregistrerOpposition::class)->executer($this->reseau, $reference, EnregistrerOpposition::CANAL_PAGE);
    expect(DB::table('opt_out')->pluck('scope')->all())->toBe(['reseau'])->and(orsFile())->toBe([]);

    // Les effets restent « à terminer » : la relance planifiée reprend sans nouveau clic.
    DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT panne_fictive');
    $this->artisan('envoi:relancer-effets-opposition')->assertExitCode(0);
    expect(orsFile())->toBe(ORS_LES_DEUX);
});

test('un apporteur qui s’oppose ou répond arrête SES envois, jamais ceux des autres apporteurs', function () {
    orsInscrire($this->reseau, statut: 'active');
    orsInscrire($this->reseau, 'apporteur.b@example.test', 'site:apporteur:00000000-0000-4000-8000-0000000000b1', 'active');
    orsInscrire($this->reseau, 'apporteur.c@example.test', 'site:apporteur:00000000-0000-4000-8000-0000000000c1', 'active');
    $statuts = fn (): array => WorkspaceContext::run($this->reseau, fn () => DB::table('envoi_inscriptions')->pluck('statut', 'empreinte_adresse')->all());

    $this->post(orsLien($this->reseau))->assertOk();
    $s = $statuts();
    expect($s[ListeSuppression::empreinte(ORS_ADRESSE)])->toBe('arretee')->and(array_count_values($s))->toEqual(['arretee' => 1, 'active' => 2])
        ->and(WorkspaceContext::run($this->reseau, fn () => DB::table('envoi_oppositions')->whereNull('effets_termines_le')->count()))->toBe(0);

    WorkspaceContext::run($this->reseau, function (): void {
        $b = (string) DB::table('envoi_inscriptions')->where('empreinte_adresse', ListeSuppression::empreinte('apporteur.b@example.test'))->value('id');
        (new Inscriptions(new LecteurFicheDb))->evenement($this->reseau, $b, Evenement::REPONSE, new DateTimeImmutable);
    });
    expect(array_count_values($statuts()))->toEqual(['arretee' => 2, 'active' => 1]);
});
