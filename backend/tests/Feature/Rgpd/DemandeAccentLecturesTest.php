<?php

/**
 * Une demande RGPD encore en attente, enregistrée avec une majuscule accentuée : chaque lecture qui décide d'écrire ou d'appeler la retrouve, quelle que
 * soit l'écriture de la fiche. Sous `axion_app`, données fictives.
 */

use App\Crm\Campagnes\GardeConsoleClient;
use App\Crm\FichesProtegees;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionApporteurs;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Information\EligibiliteInformation;
use App\Envoi\Sequence\LecteurFicheDb;
use App\ProspectionLinkedIn\ControlesProspect;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\CasNombreux;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const DAL = 'élodie@example.test';
const DAL_ECRITURES = [DAL, 'Élodie@example.test', 'ÉLODIE@EXAMPLE.TEST'];
const DAL_LECTURES = ['campagne', 'campagne aux apporteurs', 'information', 'prospection LinkedIn', 'file de contacts', 'file, adresse de l’entreprise'];

beforeEach(function (): void {
    B::ouvrir();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'UTC')); // un mardi ouvré
    [$this->ws, $this->autre] = [B::espace(), B::espace()];
    DB::table('workspaces')->whereIn('id', [$this->ws, $this->autre])->update(['settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])])]);
});

function dalDemande(string $adresse, string $type = 'erasure', string $statut = 'pending', ?string $ws = null): void
{
    DB::table('rgpd_requests')->insert(['workspace_id' => $ws ?? test()->ws, 'type' => $type, 'status' => $statut, 'subject_email' => $adresse]);
}

/** Prépare la fiche à cette adresse ; rend la lecture, qui dit si l'adresse peut encore être démarchée. */
function dalPreparer(string $lecture, string $adresse): Closure
{
    $ws = test()->ws;
    static $n = 900000000;
    $dEntreprise = $lecture === 'file, adresse de l’entreprise';
    $entreprise = B::fiche($ws, ($lecture === 'campagne' ? O::fiche($ws, ['siren' => O::siren()]) : [])
        + ['siren' => (string) ++$n, 'legal_form' => '5710', 'email_generic' => $dEntreprise ? $adresse : null]);
    $contact = B::contact($ws, $entreprise, ['email' => $dEntreprise ? null : $adresse, 'phone' => '+33199000071', 'discovery_source' => 'annuaire-entreprises', 'sources' => '["annuaire-entreprises"]',
        // Campagne : collectée depuis moins de 30 jours, sinon elle attendrait l'information (art. 14) et ne serait pas lue ici.
        'created_at' => now()->subDays($lecture === 'campagne' ? 10 : 60)]);
    $inserer = static fn (string $table, array $ligne): mixed => B::dans($ws, fn () => DB::table($table)->insert($ligne + ['workspace_id' => $ws]));
    $id = (string) Str::uuid();

    return match ($lecture) {
        'campagne' => (function () use ($ws, $contact, $inserer): Closure {
            $liste = B::dans($ws, fn (): int => (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste']));
            $inserer('listes_manuelles_membres', ['liste_id' => $liste, 'contact_id' => $contact, 'origine' => 'coche']);
            $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible'], [], 1, [], 'le fondateur');

            return static function () use ($ws, $campagne): bool {
                $lot = (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises', 0, 200)->compteurs;
                expect($lot['retenus'] + $lot['rgpd_en_cours'])->toBe(1);

                return $lot['retenus'] === 1;
            };
        })(),
        'campagne aux apporteurs' => (function () use ($ws, $adresse, $inserer, $id): Closure {
            // R1-C : la sélection exige aussi un espace commercial, distinct de celui du réseau.
            config(['crm.ingest.business_workspace' => 'commercial-' . substr($id, 0, 8)]);
            DB::table('workspaces')->insert(['id' => (string) Str::uuid(), 'name' => 'Commercial', 'slug' => (string) config('crm.ingest.business_workspace'), 'created_at' => now(), 'updated_at' => now()]);
            $inserer('reseau_apporteurs', ['id' => $id, 'reference_externe' => 'ref-' . substr($id, 0, 12), 'type' => 'particulier', 'statut' => 'actif', 'contrat_signe_le' => '2026-11-01']);

            return static function () use ($ws, $id, $adresse): bool {
                $lot = (new SelectionApporteurs(static fn (): array => [$id => $adresse]))->lot($ws)->compteurs;
                expect($lot['retenus'] + $lot['rgpd_en_cours'])->toBe(1);

                return $lot['retenus'] === 1;
            };
        })(),
        'information' => static function () use ($ws, $contact): bool {
            $motif = app(EligibiliteInformation::class)->examiner($ws, (new LecteurFicheDb)->lire($ws, $contact), now()->toDateTimeImmutable())['motif'];
            expect($motif)->toBeIn([null, EligibiliteInformation::OPPOSE]);

            return $motif === null;
        },
        'prospection LinkedIn' => (function () use ($ws, $contact, $inserer, $id): Closure {
            DB::table('users')->insert(['id' => $id, 'email' => "{$id}@example.test", 'name' => 'Expediteur', 'created_at' => now(), 'updated_at' => now()]);
            $inserer('pl_prospects', ['id' => $id, 'expediteur_user_id' => $id, 'linkedin_slug' => 'exemple-' . substr($id, 0, 8), 'source' => 'recherche', 'source_le' => '2026-11-01', 'score' => 80, 'etat' => 'qualifie', 'contact_id' => $contact]);

            return static function () use ($ws, $id): bool {
                $r = (new ControlesProspect)->verifier($ws, DB::table('pl_prospects')->where('id', $id)->get()->all(), CarbonImmutable::now());
                expect($r['erreur'])->toBeFalse()->and($r['refuses'])->toBe($r['ok'] === [] ? [$id => 'rgpd_en_cours'] : []);

                return $r['ok'] !== [];
            };
        })(),
        default => (function () use ($ws, $entreprise, $contact, $inserer): Closure {
            $inserer('deals', ['company_id' => $entreprise, 'primary_contact_id' => $contact]);

            return static function () use ($ws): bool {
                $file = (new FileContact)->construire($ws);
                expect($file['fermeture'])->toBeNull();

                return $file['proposables'] !== [];
            };
        })(),
    };
}

function dalOuverte(Closure $lecture): bool
{
    return B::sousRls(fn (): bool => B::dans(test()->ws, $lecture));
}

test('demande en attente à la même adresse, écrite autrement : fermée ; la voisine, l’autre espace et la demande refusée ne ferment rien', function (string $lecture, string $demandee, string $enBase) {
    $ouverte = dalPreparer($lecture, $enBase);
    dalDemande('Elodie@example.test');                         // sans accent : quelqu'un d'autre
    dalDemande('Élodie@homonyme.example.test');
    dalDemande($demandee, statut: 'rejected');
    // L'information se tait dans TOUS les espaces : pour elle, l'autre espace n'est pas un témoin.
    $lecture === 'information' ?: dalDemande($demandee, ws: $this->autre);
    expect(dalOuverte($ouverte))->toBeTrue();
    dalDemande($demandee);
    expect(dalOuverte($ouverte))->toBeFalse();
})->with(DAL_LECTURES)->with(DAL_ECRITURES)->with(DAL_ECRITURES);

test('« ß » et « ss » : la demande de l’un ne ferme pas la fiche de l’autre', function (string $lecture, string $demandee, string $enBase) {
    $ouverte = dalPreparer($lecture, $enBase);
    dalDemande($demandee);
    expect(dalOuverte($ouverte))->toBeTrue();
    dalDemande($enBase);
    expect(dalOuverte($ouverte))->toBeFalse();
})->with(DAL_LECTURES)->with([['strauß@example.test', 'strauss@example.test'], ['strauss@example.test', 'strauß@example.test']]);

test('information : une demande d’un autre espace compte aussi', function () {
    $ouverte = dalPreparer('information', DAL);
    dalDemande(DAL_ECRITURES[1], ws: $this->autre);
    expect(dalOuverte($ouverte))->toBeFalse();
});

test('client de la console : son adresse est écartée des campagnes, quelle que soit l’écriture', function (string $enBase, bool $generique) {
    $fiche = B::fiche($this->ws, ['email_generic' => $generique ? $enBase : null]);
    $generique ? F::lier($this->ws, $fiche, F::tag($this->ws, FichesProtegees::TAG_CONSOLE_CLIENT)) : B::contact($this->ws, $fiche, ['email' => $enBase, 'discovery_source' => 'console']);
    B::contact($this->ws, $fiche, ['email' => 'elodie@example.test', 'last_name' => 'Voisine', 'discovery_source' => 'test']);
    $lues = B::sousRls(fn (): array => B::dans($this->ws, fn (): array => GardeConsoleClient::exclues($this->ws, [DAL, 'elodie@homonyme.example.test'])));
    expect($lues)->toBe([DAL => true]);
})->with(DAL_ECRITURES)->with([false, true]);

test('la recherche des demandes passe par un index, avec toutes les écritures', function () {
    DB::insert("INSERT INTO rgpd_requests (workspace_id, type, status, subject_email) SELECT ?::uuid, 'erasure', 'pending', 'volume' || g || '@example.test' FROM generate_series(1, 5000) g", [$this->ws]);
    DB::statement('ANALYZE rgpd_requests');
    $vues = [];
    foreach (array_slice(DAL_LECTURES, 0, 5) as $lecture) {
        $ouverte = dalPreparer($lecture, DAL_ECRITURES[1]);
        DB::listen(function ($q) use (&$vues, $lecture): void {
            if (in_array(test()->ws, $q->bindings, true) && preg_match('/^select .*from "?rgpd_requests"? where .*subject_email"? (in|= any)/is', $q->sql) === 1 && str_contains($q->sql, 'processing') !== in_array('processing', $q->bindings, true)) {
                $vues[$lecture] ??= [$q->sql, $q->bindings];
            }
        });
        dalOuverte($ouverte);
        DB::getEventDispatcher()->forget(QueryExecuted::class);
        expect($vues)->toHaveKey($lecture)->and(json_encode($vues[$lecture][1], JSON_UNESCAPED_UNICODE))->toContain('Élodie@example.test')->toContain(DAL);
        $plan = implode("\n", array_column(DB::select('EXPLAIN ' . $vues[$lecture][0], $vues[$lecture][1]), 'QUERY PLAN')); // sous le propriétaire : `citext =` n'est pas leakproof, la RLS ne laisse qu'idx_rgpd_workspace
        expect($plan)->toContain('idx_rgpd_subject')->not->toContain('Seq Scan');
    }
});
