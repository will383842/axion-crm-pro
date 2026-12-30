<?php

/**
 * Bout en bout d'une campagne plus grande que son calendrier : 30 entreprises, plafond d'un message par jour, avec ou sans relance.
 * Chaque jour ouvré, dans l'ordre réel : la tâche de préparation, puis le séquenceur. Pause au jour 5, reprise au jour 8, opposition au
 * jour 10, arrêt au jour 21. Données fictives, faux serveur ; `envoi.reel_actif` n'est jamais modifiée.
 */

use App\Console\Commands\EnvoiCampagnesMaterialiser;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Sequence\DepotSequences;
use App\Envoi\Sequence\JoursOuvres;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BancCampagne;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config([
        'envoi.cle_empreinte' => 'cle-de-test-bebf', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 1,
    ]);
    Http::preventStrayRequests();
    Mail::fake();
    BancCampagne::espionnerFlux();
});

afterEach(function () {
    EnvoiCampagnesMaterialiser::$horloge = null;
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
    BancCampagne::libererFlux();
});

/** @return list<DateTimeImmutable> les $n premiers jours ouvrés du banc (jour 1 = lundi) */
function bebfJours(int $n): array
{
    $jours = [];
    for ($i = 0; count($jours) < $n; $i++) {
        if (JoursOuvres::estOuvre($j = BancCampagne::jour('06:30', $i))) {
            $jours[] = $j;
        }
    }

    return $jours;
}

function bebfPreparer(DateTimeImmutable $t): void
{
    Carbon::setTestNow($t);
    EnvoiCampagnesMaterialiser::$horloge = static fn (): DateTimeImmutable => $t;
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    expect(Artisan::call('envoi:campagnes:materialiser'))->toBe(0, Artisan::output());
    MaterialisationCampagne::$niveauTolere = 0;
}

/** Une journée : préparation avant l'ouverture, puis un tour de séquenceur par heure ; préparation rejouée à midi. */
function bebfJournee(BancCampagne $banc, DateTimeImmutable $jour): void
{
    bebfPreparer($jour);
    for ($heure = 9; $heure < 17; $heure++) {
        Carbon::setTestNow($t = $jour->setTime($heure, 40));
        $banc->tic($t);
        if ($heure === 12) {
            bebfPreparer($t);
        }
    }
}

/** @return array{int, int, int, string} inscrits, partis depuis le début, encore actifs, état de la préparation */
function bebfPhoto(BancCampagne $banc, string $id): array
{
    $i = fn () => DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws);

    return [$i()->count(), count($banc->injectes), $i()->where('statut', 'active')->count(),
        (string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->value('etat')];
}

/** @return array<int, array{int, int, int, string}> la photo du soir, jour ouvré par jour ouvré */
function bebfHistoire(BancCampagne $banc, string $id): array
{
    $gestes = app(GestesCampagne::class);
    $photos = [];
    $avant = 0;
    $envoyes = fn (string $inscription): int => DB::table('envoi_messages')->where('inscription_id', $inscription)->where('statut', 'envoye')->count();
    foreach (bebfJours(23) as $k => $jour) {
        $n = $k + 1;
        Carbon::setTestNow($jour);
        match ($n) {
            5 => $gestes->pause($banc->ws, $id, 'banc', null),
            8 => $gestes->reprendre($banc->ws, $id, 'banc', null),
            21 => $gestes->arreter($banc->ws, $id, 'banc', null),
            default => null,
        };
        if ($n === 10) { // la prochaine personne à servir s'oppose avant l'ouverture
            $opposee = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('statut', 'active')->orderBy('prochaine_echeance')->first();
            ListeSuppression::inscrire($banc->adresseInscrite($opposee), 'manual', 'banc');
            $dejaRecus = $envoyes($opposee->id);
        }
        bebfJournee($banc, $jour);
        $photos[$n] = bebfPhoto($banc, $id);
        $partis = $photos[$n][1] - $avant;
        $avant = $photos[$n][1];
        expect($partis)->toBeLessThanOrEqual(1, "jour {$n} : jamais plus que le plafond");
        if (in_array($n, [5, 6, 7], true) || $n >= 21) {
            expect($partis)->toBe(0, "jour {$n} : en pause ou arrêtée");
        }
        if ($photos[$n][3] === 'en_cours' && $n < 21) { // la suite arrive : ni la campagne ni sa séquence ne se disent finies
            expect(collect(app(DepotSequences::class)->lister($banc->ws))->firstWhere('campagne.id', $id)['statut'])->not->toBe('terminee', "jour {$n}");
        }
    }
    // Personne deux fois le même message, et plus rien pour la personne opposée.
    $cles = DB::table('envoi_messages')->where('workspace_id', $banc->ws)->where('statut', 'envoye')->get(['inscription_id', 'etape'])->map(fn ($m) => $m->inscription_id . '|' . $m->etape);
    expect($cles->unique()->count())->toBe($cles->count())->and($cles->count())->toBe(count($banc->injectes))
        ->and($envoyes($opposee->id))->toBe($dejaRecus);

    return $photos;
}

test('un message par personne : 30 entreprises, un départ par jour, pause, reprise, opposition, arrêt ; la photo de chaque soir', function () {
    $banc = BancCampagne::espace();
    $id = $banc->campagne(30, 1);
    expect(bebfPhoto($banc, $id))->toBe([20, 0, 20, 'en_cours']);
    $banc->lancer($id);
    expect(bebfHistoire($banc, $id))->toBe([
        // jour => [inscrits, partis, encore actifs, préparation]
        1 => [20, 1, 19, 'en_cours'], 2 => [21, 2, 19, 'en_cours'], 3 => [22, 3, 19, 'en_cours'], 4 => [23, 4, 19, 'en_cours'],
        5 => [23, 4, 19, 'en_cours'], 6 => [23, 4, 19, 'en_cours'], 7 => [23, 4, 19, 'en_cours'],   // en pause : personne d'inscrit, rien ne part
        8 => [24, 5, 19, 'en_cours'], 9 => [25, 6, 19, 'en_cours'],
        10 => [26, 6, 19, 'en_cours'],   // la personne du jour s'est opposée : rien ne part, une place se libère
        11 => [27, 7, 19, 'en_cours'], 12 => [28, 8, 19, 'en_cours'], 13 => [29, 9, 19, 'en_cours'],
        14 => [30, 10, 19, 'en_cours'],
        15 => [30, 11, 18, 'terminee'], 16 => [30, 12, 17, 'terminee'], 17 => [30, 13, 16, 'terminee'], 18 => [30, 14, 15, 'terminee'],
        19 => [30, 15, 14, 'terminee'], 20 => [30, 16, 13, 'terminee'],
        21 => [30, 16, 0, 'terminee'], 22 => [30, 16, 0, 'terminee'], 23 => [30, 16, 0, 'terminee'],   // arrêtée
    ]);
});

test('avec une relance : premiers messages et relances partagent le même plafond d\'un départ par jour', function () {
    $banc = BancCampagne::espace();
    $id = $banc->campagne(30, 2);
    $banc->lancer($id);
    expect(bebfPhoto($banc, $id)[0])->toBe(11); // la place de chaque relance est gardée : 20 jours ouvrés portent deux fois moins de personnes
    $photos = bebfHistoire($banc, $id);
    expect($banc->messagesEnvoyes(2)->count())->toBeGreaterThan(0)->and($photos[14][0])->toBeGreaterThan(13)->toBeLessThan(20)->and($photos[14][3])->toBe('en_cours')->and($photos[21][2])->toBe(0);
});
