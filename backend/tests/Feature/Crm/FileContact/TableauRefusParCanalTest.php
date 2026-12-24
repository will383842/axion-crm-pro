<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Rgpd\SiteGdprService;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Http\Controllers\Api\RgpdRequestsController;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V4-15 — LE TABLEAU PAR CANAL : voie du refus × table où A est connue × numéro × canal lu. Données fictives.
 *
 * Un refus d'e-mail seul ne ferme jamais les appels ; un refus d'appel ne coupe jamais les e-mails ; une opposition générale ou un effacement
 * ferme les deux. B, au même numéro, n'est jamais marquée ; son portable et son adresse restent ouverts.
 */
const TPC_FIXE = '01 99 00 00 70';
const TPC_PORTABLE = '06 99 00 00 72';
const TPC_A = 'a@fictive.example.invalid';

/** Voie → [appels fermés, e-mails fermés]. */
const TPC_VOIES = [
    'désinscription d’e-mail' => [false, true],
    'inscription d’une adresse' => [false, true],
    'inscription d’un numéro' => [true, false],
    'refus d’appel' => [true, false],
    'console presse' => [true, true],
    'demande art. 21' => [true, true],
    'effacement, console' => [true, true],
    'effacement, site' => [true, true],
];

const TPC_TABLES = ['contacts', 'personnes', 'journalists', 'journalists, reliée', 'health_practitioners', 'contacts sans numéro, et journalists', 'contacts sans numéro, et health_practitioners'];

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.ingest.business_workspace' => 'axion-ia', 'crm.person_key.secret' => 'secret-de-test']);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    Queue::fake();
    $this->ws = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'Tpc'])->id);
});

function tpcSociete(?string $telephone = null): int
{
    return DB::table('companies')->insertGetId(['workspace_id' => test()->ws, 'denomination' => 'Fictive', 'siren' => (string) random_int(100000000, 999999999), 'phone' => $telephone]);
}

function tpcFiche(string $lettre, ?string $telephone, array $champs = []): int
{
    return DB::table('contacts')->insertGetId($champs + ['workspace_id' => test()->ws, 'company_id' => tpcSociete(), 'first_name' => $lettre, 'last_name' => 'Fictif', 'phone' => $telephone,
        'email' => strtolower($lettre) . '@fictive.example.invalid', 'person_key' => 'p-' . $lettre, 'legal_basis' => 'legitimate_interest_b2b']);
}

/** A dans une table, au fixe. Rend sa fiche contact si elle en a une. */
function tpcConnaitre(string $table): ?int
{
    $elle = ['workspace_id' => test()->ws, 'email' => TPC_A, 'phone' => TPC_FIXE];
    $fiche = match (true) {
        $table === 'contacts', $table === 'journalists, reliée' => tpcFiche('A', TPC_FIXE),
        str_starts_with($table, 'contacts sans numéro') => tpcFiche('A', null),
        default => null,
    };
    if (str_contains($table, 'journalists')) {
        $media = DB::table('media')->insertGetId(['workspace_id' => test()->ws, 'name' => 'Media fictif', 'media_type' => 'presse_quotidien', 'media_family' => 'editorial', 'source' => 'cppap', 'enrich_status' => 'pending']);
        DB::table('journalists')->insert($elle + ['first_name' => 'A', 'last_name' => 'Fictif', 'media_id' => $media, 'source' => 'wikidata', 'contact_id' => $table === 'journalists, reliée' ? $fiche : null]);
    } elseif (str_contains($table, 'health_practitioners')) {
        DB::table('health_practitioners')->insert($elle + ['prenom' => 'A', 'nom' => 'Fictif', 'source' => 'annuaire_sante']);
    } elseif ($table === 'personnes') {
        DB::table('personnes')->insert($elle + ['person_key' => 'p-A', 'email_hash' => ListeSuppression::empreinte(TPC_A), 'first_name' => 'A', 'last_name' => 'Fictif',
            'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']);
    }

    return $fiche;
}

function tpcRefuser(string $voie): void
{
    match ($voie) {
        'désinscription d’e-mail' => app(DeduplicationService::class)->addOptOutParEmpreinte(ListeSuppression::empreinte(TPC_A), null, 'desinscription_lien', 'unsubscribe', ['business']),
        'inscription d’une adresse' => (new RegistreOppositionManuel)->inscrire(test()->ws, 'adresse', TPC_A, 'test', 'test'),
        'inscription d’un numéro' => (new OppositionParCanal)->inscrireTelephone(test()->ws, TPC_FIXE, 'test', 'test'),
        'refus d’appel' => app(CanauxContact::class)->ecarter(test()->ws, 'p-A', 'telephone', 'test'),
        'console presse' => LienJournalisteContact::opposer((int) DB::table('journalists')->value('id')),
        'demande art. 21' => (new ReflectionMethod(RgpdRequestsController::class, 'executerOpposition'))->invoke(app(RgpdRequestsController::class), TPC_A, false),
        'effacement, console' => app(GdprErasureService::class)->erase(TPC_A),
        'effacement, site' => app(SiteGdprService::class)->erase('p-A', TPC_A),
    };
}

/** @return array{appel: string, email: bool} ce que lisent les deux canaux */
function tpcLire(int $fiche, string $adresse): array
{
    $email = EligibiliteCampagne::peutRecevoir($adresse);
    expect((new StatutOpposition)->pourLignes(test()->ws, [['email' => $adresse, 'siren' => null]])[0]['opposee'])->toBe(! $email);

    return ['appel' => (new StatutTelephone)->pourContacts(test()->ws, [$fiche])[$fiche], 'email' => $email];
}

/** Toutes les combinaisons qui existent : le bouton « ne plus appeler » demande une fiche ou une personne, la console presse un journaliste. */
dataset('tpc', function (): Generator {
    foreach (array_keys(TPC_VOIES) as $voie) {
        foreach (TPC_TABLES as $table) {
            if (($voie === 'refus d’appel' && ! str_contains($table, 'contacts') && $table !== 'personnes' && $table !== 'journalists, reliée') || ($voie === 'console presse' && ! str_contains($table, 'journalists'))) {
                continue;
            }
            foreach (['propre', 'partagé par deux noms', 'standard d’entreprise'] as $numero) {
                yield "{$voie} / {$table} / {$numero}" => [$voie, $table, $numero];
            }
        }
    }
});

test('tableau par canal', function (string $voie, string $table, string $numero) {
    [$appelsFermes, $emailsFermes] = TPC_VOIES[$voie];
    $a = tpcConnaitre($table);
    $b = $numero === 'partagé par deux noms' ? tpcFiche('B', TPC_FIXE) : null;
    $portable = $b === null ? null : tpcFiche('B', TPC_PORTABLE, ['person_key' => null]);
    if ($numero === 'standard d’entreprise') {
        tpcSociete(TPC_FIXE);
    }

    tpcRefuser($voie);
    $apres = tpcFiche('A', '0199000070', ['email' => null, 'person_key' => null]); // la même personne, collectée après son refus

    foreach (array_filter([$a !== null && $table !== 'contacts' && str_starts_with($table, 'contacts') ? null : $a, $apres]) as $fiche) {
        expect(tpcLire($fiche, TPC_A))->toBe(['appel' => $appelsFermes ? 'oppose' : 'ouvert', 'email' => ! $emailsFermes]);
    }
    if ($b !== null) {
        expect(DB::table('contacts')->whereIn('id', [$b, $portable])->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->count())->toBe(0)
            ->and(tpcLire($portable, 'b@fictive.example.invalid'))->toBe(['appel' => 'ouvert', 'email' => true]);
        if (! $appelsFermes) {
            expect(tpcLire($b, 'b@fictive.example.invalid')['appel'])->toBe('ouvert');
        }
    }
    if (! $emailsFermes) { // un refus d'appel ne touche pas la ligne de presse : elle écarterait l'adresse
        expect(DB::table('journalists')->where('opt_out', true)->count())->toBe(0);
    }
})->with('tpc');
