<?php

/**
 * Relances et rythme : les relances passent avant les nouvelles personnes, et une cible supprimée après le lancement ne bloque plus la
 * campagne. Chaque jour ouvré : préparation, un tour de séquenceur par heure, puis un dernier avant la fermeture. Données fictives, faux serveur ;
 * `envoi.reel_actif` n'est jamais modifiée.
 */

use App\Console\Commands\EnvoiCampagnesMaterialiser;
use App\Envoi\Campagnes\BorneDomaine;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\Sequence\JoursOuvres;
use App\Envoi\Verdicts\RafraichissementVerdicts;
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
        'envoi.cle_empreinte' => 'cle-de-test-rer', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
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

/** Espace dont le plafond du jour vaut $plafond, à la préparation comme à la porte d'envoi. */
function rerBanc(int $plafond): BancCampagne
{
    $banc = BancCampagne::espace();
    config(['envoi.plafond_jour' => $plafond]);
    DB::table('envoi_reglages')->insert(['workspace_id' => $banc->ws, 'cle' => 'regles.plafond_jour', 'valeur' => (string) $plafond, 'auteur' => 'essai']);

    return $banc;
}

/** @return list<DateTimeImmutable> les $n premiers jours ouvrés du banc */
function rerJours(int $n): array
{
    $jours = [];
    for ($i = 0; count($jours) < $n; $i++) {
        if (JoursOuvres::estOuvre($j = BancCampagne::jour('06:30', $i))) {
            $jours[] = $j;
        }
    }

    return $jours;
}

function rerPreparer(DateTimeImmutable $t): void
{
    Carbon::setTestNow($t);
    EnvoiCampagnesMaterialiser::$horloge = static fn (): DateTimeImmutable => $t;
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    expect(Artisan::call('envoi:campagnes:materialiser'))->toBe(0, Artisan::output());
    MaterialisationCampagne::$niveauTolere = 0;
}

function rerJournee(BancCampagne $banc, DateTimeImmutable $jour): void
{
    Carbon::setTestNow($jour);
    app(RafraichissementVerdicts::class)->passage($jour, $banc->ws); // la tâche de production : les verdicts se périment au bout de 20 jours
    rerPreparer($jour);
    for ($heure = 9; $heure < 17; $heure++) {
        Carbon::setTestNow($t = $jour->setTime($heure, 40));
        $banc->tic($t);
    }
    // Dernier tour avant la fermeture (17 h) : les créneaux tirés au hasard vont au-delà de 16 h 40, et la production passe bien plus souvent.
    Carbon::setTestNow($t = $jour->setTime(16, 59));
    $banc->tic($t);
}

/** @return array<string, int> jour (Paris) => départs */
function rerDepartsParJour(BancCampagne $banc): array
{
    $par = [];
    foreach ($banc->messagesEnvoyes() as $m) {
        $jour = (new DateTimeImmutable((string) $m->maj_le))->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->format('Y-m-d');
        $par[$jour] = ($par[$jour] ?? 0) + 1;
    }

    return $par;
}

/** Jours ouvrés écoulés après le jour $du jusqu'au jour $au compris. */
function rerRetard(DateTimeImmutable $du, DateTimeImmutable $au): int
{
    $paris = new DateTimeZone(JoursOuvres::FUSEAU);
    $cur = $du->setTimezone($paris)->setTime(0, 0);
    $fin = $au->setTimezone($paris)->setTime(0, 0);
    $n = 0;
    while ($cur < $fin) {
        $cur = $cur->modify('+1 day');
        $n += JoursOuvres::estOuvre($cur) ? 1 : 0;
    }

    return $n;
}

/** Le plus grand retard, en jours ouvrés, d'une relance sur sa date due (départ précédent + délai). */
function rerPireRetard(BancCampagne $banc, int $delai): int
{
    $pire = 0;
    foreach ($banc->messagesEnvoyes()->groupBy('inscription_id') as $messages) {
        $dates = $messages->sortBy('etape')->map(fn ($m) => new DateTimeImmutable((string) $m->maj_le))->values();
        for ($k = 1; $k < $dates->count(); $k++) {
            $pire = max($pire, rerRetard(JoursOuvres::ajouter($dates[$k - 1], $delai), $dates[$k]));
        }
    }

    return $pire;
}

test('le dernier créneau du jour (16 h 48) est servi le jour même, jamais laissé au lendemain par le banc', function () {
    $banc = rerBanc(4);
    $banc->lancer($banc->campagne(24, 2, 2));
    $jour = rerJours(1)[0];
    $dernier = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->orderBy('prochaine_echeance')->offset(3)->value('id'); // quatrième et dernière place du jour
    DB::table('envoi_inscriptions')->where('id', $dernier)->update(['prochaine_echeance' => $jour->setTime(16, 48)->format('c')]);
    rerJournee($banc, $jour);
    expect($banc->messagesEnvoyes(1)->count())->toBe(4)
        ->and($banc->messagesEnvoyes(1)->pluck('inscription_id')->all())->toContain($dernier);
});

test('2 messages, plafond 1 : aucune relance en retard de plus d\'un jour ouvré, jamais plus d\'un départ par jour, tout finit par partir', function () {
    $banc = rerBanc(1);
    $id = $banc->campagne(24, 2);
    $banc->lancer($id);
    foreach (rerJours(52) as $jour) {
        rerJournee($banc, $jour);
    }
    expect(max(rerDepartsParJour($banc)))->toBe(1)
        ->and(rerPireRetard($banc, 3))->toBeLessThanOrEqual(1)
        ->and($banc->messagesEnvoyes(1)->count())->toBe(24)
        ->and($banc->messagesEnvoyes(2)->count())->toBe(24);
});

test('3 messages, plafond 5 : aucune relance en retard de plus d\'un jour ouvré, jamais plus de cinq départs par jour', function () {
    $banc = rerBanc(5);
    $id = $banc->campagne(45, 3, 2);
    $banc->lancer($id);
    foreach (rerJours(34) as $jour) {
        rerJournee($banc, $jour);
    }
    expect(max(rerDepartsParJour($banc)))->toBe(5)
        ->and(rerPireRetard($banc, 2))->toBeLessThanOrEqual(1)
        ->and($banc->messagesEnvoyes(3)->count())->toBe(45);
});

test('la préparation réserve les relances à venir : aucun jour ne porte plus de départs prévus que le plafond', function () {
    $banc = rerBanc(5);
    $banc->campagne(80, 3, 2);
    $prevus = [];
    foreach (DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->pluck('prochaine_echeance') as $e) {
        $d = (new DateTimeImmutable((string) $e))->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU));
        foreach ([0, 2, 4] as $apres) {
            $jour = JoursOuvres::ajouter($d, $apres)->format('Y-m-d');
            $prevus[$jour] = ($prevus[$jour] ?? 0) + 1;
        }
    }
    expect(max($prevus))->toBe(5);
});

test('campagne déjà préparée sans réserve : la relance due passe avant le premier message du même jour', function () {
    $banc = rerBanc(1);
    $id = $banc->campagne(8, 2);
    $banc->lancer($id);
    // L'ancien calendrier : un premier message chaque jour ouvré, à l'ouverture, sans place gardée pour les relances.
    $jours = rerJours(30);
    foreach (DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->orderBy('prochaine_echeance')->pluck('id') as $k => $ins) {
        DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $jours[$k]->setTime(9, 5)->format('c')]);
    }
    foreach ($jours as $jour) {
        rerJournee($banc, $jour);
    }
    expect(max(rerDepartsParJour($banc)))->toBe(1)
        ->and(rerPireRetard($banc, 3))->toBeLessThanOrEqual(1)
        ->and($banc->messagesEnvoyes(1)->count())->toBe(8)
        ->and($banc->messagesEnvoyes(2)->count())->toBe(8);
});

function rerMaterialisation(string $id): string
{
    return (string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->value('etat');
}

test('liste supprimée après le lancement : plus personne n\'est ajouté, les inscrits continuent, pause et reprise passent, l\'écran le sait', function () {
    $banc = rerBanc(1);
    $id = $banc->campagne(30, 1);
    $banc->lancer($id);
    $jours = rerJours(10);
    rerJournee($banc, $jours[0]);
    expect(app(LectureCampagnes::class)->fiche($banc->ws, $id)['preparation']['cible_supprimee'] ?? false)->toBeFalse();
    $liste = (int) json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('cible'), true)['reference'];
    $inscrits = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->count();
    Carbon::setTestNow($jours[1]);
    app(GestesCampagne::class)->pause($banc->ws, $id, 'essai', null);
    DB::table('listes_manuelles')->where('id', $liste)->update(['deleted_at' => now()]);
    expect(app(LectureCampagnes::class)->fiche($banc->ws, $id)['preparation']['cible_supprimee'] ?? false)->toBeTrue();
    app(GestesCampagne::class)->reprendre($banc->ws, $id, 'essai', null);
    foreach (array_slice($jours, 1) as $jour) {
        rerJournee($banc, $jour);
    }
    $fiche = app(LectureCampagnes::class)->fiche($banc->ws, $id);
    expect(rerMaterialisation($id))->toBe('terminee')
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->count())->toBe($inscrits)
        ->and($banc->messagesEnvoyes()->count())->toBe(10)
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('statut', 'arretee')->count())->toBe(0)
        ->and($fiche['campagne']['statut'])->toBe('en_cours')
        ->and($fiche['campagne']['blocage'])->toBeNull()
        ->and($fiche['preparation']['cible_supprimee'])->toBeTrue();
});

test('segment supprimé après le lancement : la préparation se termine et la personne inscrite reçoit ; une sortie antérieure reste une sortie', function () {
    $banc = rerBanc(1);
    $id = $banc->campagne(30, 1);
    $banc->lancer($id);
    $segment = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $banc->ws, 'name' => 'Segment banc', 'refreshed_at' => now()]);
    $inscrits = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->orderBy('prochaine_echeance')->get();
    $sorti = $inscrits[1];
    foreach ($inscrits as $i) {
        if ($i->id !== $sorti->id) {
            DB::table('audience_members')->insert(['workspace_id' => $banc->ws, 'audience_id' => $segment, 'company_id' => $i->entreprise_id]);
        }
    }
    DB::statement('SET LOCAL session_replication_role = replica'); // la cible d'une campagne lancée est figée par la base
    DB::table('envoi_campagnes')->where('id', $id)->update(['cible' => json_encode(['type' => 'audience', 'reference' => (string) $segment, 'libelle' => 'Segment banc'])]);
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::table('email_audiences')->where('id', $segment)->update(['deleted_at' => now()]);
    foreach (rerJours(4) as $jour) {
        rerJournee($banc, $jour);
    }
    expect(rerMaterialisation($id))->toBe('terminee')
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->count())->toBe($inscrits->count())
        ->and($banc->messagesEnvoyes()->count())->toBeGreaterThanOrEqual(3)
        ->and(DB::table('envoi_inscriptions')->where('id', $sorti->id)->value('motif_arret'))->toBe('retire_de_la_cible');
});

/** Remet les premiers messages non partis à 9 h 05, un par jour ouvré à partir de $depuis, sans place gardée : un calendrier d'avant cette règle. */
function rerCalendrierPlein(BancCampagne $banc, int $depuis = 0): void
{
    $jours = rerJours(40);
    foreach (DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('etape_courante', 1)->where('statut', 'active')->orderBy('prochaine_echeance')->pluck('id') as $k => $ins) {
        DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $jours[$depuis + $k]->setTime(9, 5)->format('c')]);
    }
}

/** Les soirs où une relance due attendait encore alors qu'un premier message est parti le même jour. */
function rerSoirsFautifs(BancCampagne $banc, DateTimeImmutable $jour): bool
{
    $soir = $jour->setTime(23, 59)->format('c');
    $attend = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('statut', 'active')->where('etape_courante', '>', 1)
        ->whereRaw("(prochaine_echeance <= ? OR EXISTS (SELECT 1 FROM envoi_messages m WHERE m.inscription_id = envoi_inscriptions.id AND m.etape = envoi_inscriptions.etape_courante AND m.statut = 'reporte' AND m.maj_le >= ?))", [$soir, $jour->setTime(0, 0)->format('c')])->exists();

    return $attend && $banc->messagesEnvoyes(1)->contains(fn ($m) => (new DateTimeImmutable((string) $m->maj_le)) >= $jour->setTime(0, 0) && (new DateTimeImmutable((string) $m->maj_le)) <= $jour->setTime(23, 59));
}

test('plafond qui baisse puis remonte en cours de campagne : jamais de dépassement, jamais un premier message un soir où une relance attend', function () {
    $banc = rerBanc(4);
    $banc->lancer($banc->campagne(24, 2, 2));
    foreach (rerJours(28) as $k => $jour) {
        $plafond = $k < 3 ? 4 : ($k < 8 ? 1 : 3);
        config(['envoi.plafond_jour' => $plafond]);
        DB::table('envoi_reglages')->where('workspace_id', $banc->ws)->where('cle', 'regles.plafond_jour')->update(['valeur' => (string) $plafond]);
        rerJournee($banc, $jour);
        expect(rerDepartsParJour($banc)[$jour->format('Y-m-d')] ?? 0)->toBeLessThanOrEqual($plafond)
            ->and(rerSoirsFautifs($banc, $jour))->toBeFalse($jour->format('Y-m-d'));
    }
    expect($banc->messagesEnvoyes(2)->count())->toBe(24);
});

test('une relance retenue par une demande de validation ne bloque pas les premiers messages', function () {
    $banc = rerBanc(1);
    $banc->lancer($banc->campagne(6, 2));
    $jours = rerJours(12);
    rerJournee($banc, $jours[0]);
    $retenue = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('etape_courante', 2)->value('id');
    $evenement = (int) DB::table('envoi_evenements')->insertGetId(['workspace_id' => $banc->ws, 'boite' => $banc->boite, 'uid_validity' => 1, 'uid' => 9001, 'empreinte_message' => hash('sha256', 'rer-evenement'),
        'classe' => 'validation_demandee', 'statut' => 'a_rattacher', 'empreinte_expediteur' => hash('sha256', 'rer-expediteur'), 'recu_le' => $jours[0]->format('c')]);
    DB::table('envoi_validations')->insert(['workspace_id' => $banc->ws, 'evenement_id' => $evenement, 'inscription_id' => $retenue, 'filtre' => 'filtre-essai']);
    rerCalendrierPlein($banc, 1);
    foreach (array_slice($jours, 1) as $jour) {
        rerJournee($banc, $jour);
    }
    expect($banc->messagesEnvoyes(1)->count())->toBe(6)
        ->and($banc->messagesEnvoyes(2)->pluck('inscription_id')->all())->not->toContain($retenue)
        ->and(max(rerDepartsParJour($banc)))->toBe(1);
});

test('une relance reportée chaque jour ne prend pas la place des premiers messages pour toujours', function () {
    $banc = rerBanc(1);
    $banc->lancer($banc->campagne(4, 2));
    $jours = rerJours(9);
    rerJournee($banc, $jours[0]);
    $coincee = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('etape_courante', 2)->first();
    rerCalendrierPlein($banc, 4);
    foreach (array_slice($jours, 1) as $jour) {
        // Adresse plus vérifiée : la porte reporte cette relance au lendemain, sans compteur et sans fin.
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('envoi_verdicts_adresse')->where('workspace_id', $banc->ws)->where('empreinte_adresse', $coincee->empreinte_adresse)->delete();
        DB::statement('SET LOCAL session_replication_role = origin');
        DB::table('envoi_inscriptions')->where('id', $coincee->id)->where('prochaine_echeance', '<', $jour->setTime(23, 0)->format('c'))->update(['prochaine_echeance' => $jour->setTime(13, 5)->format('c')]);
        for ($heure = 9; $heure < 17; $heure++) {
            Carbon::setTestNow($t = $jour->setTime($heure, 40));
            $banc->tic($t);
        }
    }
    expect(DB::table('envoi_inscriptions')->where('id', $coincee->id)->first(['statut', 'etape_courante']))->toMatchArray(['statut' => 'active', 'etape_courante' => 2])
        ->and($banc->messagesEnvoyes(1)->count())->toBe(4)
        ->and(max(rerDepartsParJour($banc)))->toBe(1);
});

test('limite d\'une boîte plus basse que le plafond du jour : la relance de cette boîte passe avant les premiers messages', function () {
    $banc = rerBanc(20);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire); // jamais de DNS
    app()->forgetInstance(GardeChauffe::class);
    [$banc->avecBoites, $banc->avecChauffe] = [true, true];
    $banc->lancer($banc->campagne(24, 2, 1));
    $jours = rerJours(4);
    rerCalendrierPlein($banc);
    // Tous les premiers messages dès le deuxième jour, à l'ouverture : la boîte est pleine avant l'heure des relances.
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('prochaine_echeance', '>', $jours[1]->format('c'))->update(['prochaine_echeance' => $jours[1]->setTime(9, 5)->format('c')]);
    foreach ($jours as $jour) {
        for ($heure = 9; $heure < 17; $heure++) {
            Carbon::setTestNow($t = $jour->setTime($heure, 40));
            app(DepotChauffe::class)->noterBattement($t);
            $banc->tic($t);
        }
        expect(rerSoirsFautifs($banc, $jour))->toBeFalse($jour->format('Y-m-d'));
    }
    expect(max(rerDepartsParJour($banc)))->toBe(10) // premier palier d'une boîte
        ->and($banc->messagesEnvoyes(2)->count())->toBeGreaterThan(5);
});

test('une relance en retard est comptée dans la charge du jour de son domaine', function () {
    $banc = rerBanc(5);
    $banc->lancer($banc->campagne(1, 2));
    $jours = rerJours(8);
    rerJournee($banc, $jours[0]);
    $t = $jours[6]->setTime(9, 0);
    Carbon::setTestNow($t);
    $domaines = app(BorneDomaine::class)->prevuParDomaine($banc->ws, $t);
    expect(array_sum(array_map(static fn (array $j): int => $j[$t->format('Y-m-d')] ?? 0, $domaines)))->toBe(1);
});

test('liste supprimée AVANT le lancement : la campagne ne se lance pas, rien ne part', function () {
    $banc = rerBanc(5);
    $id = $banc->campagne(3, 1);
    DB::table('listes_manuelles')->where('workspace_id', $banc->ws)->update(['deleted_at' => now()]);
    expect(rerMaterialisation($id))->toBe('terminee')
        ->and(fn () => $banc->lancer($id))->toThrow(CampagneRefusee::class)
        ->and(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('programmee')
        ->and(app(LectureCampagnes::class)->fiche($banc->ws, $id)['preparation']['cible_supprimee'] ?? false)->toBeTrue();
    rerJournee($banc, rerJours(1)[0]);
    expect($banc->messagesEnvoyes()->count())->toBe(0);
});

test('segment ou étiquette supprimé pendant une pause : la campagne se reprend et les inscrits reçoivent', function (string $type) {
    $banc = rerBanc(2);
    $id = $banc->campagne(45, 1);
    $banc->lancer($id);
    $jours = rerJours(4);
    if ($type === 'audience') {
        $ref = (string) DB::table('email_audiences')->insertGetId(['workspace_id' => $banc->ws, 'name' => 'Segment banc', 'refreshed_at' => now()]);
        DB::statement('INSERT INTO audience_members (workspace_id, audience_id, company_id) SELECT workspace_id, ?, entreprise_id FROM envoi_inscriptions WHERE workspace_id = ?', [(int) $ref, $banc->ws]);
    } else {
        $ref = 'essai-supprimee';
        DB::table('tags')->insert(['workspace_id' => $banc->ws, 'slug' => $ref, 'name' => $ref, 'category' => 'custom', 'kind' => 'manual', 'rules' => '[]', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('envoi_campagnes')->where('id', $id)->update(['cible' => json_encode(['type' => $type, 'reference' => $ref, 'libelle' => 'Cible banc'])]);
    DB::statement('SET LOCAL session_replication_role = origin');
    Carbon::setTestNow($jours[0]);
    app(GestesCampagne::class)->pause($banc->ws, $id, 'essai', null);
    $type === 'audience' ? DB::table('email_audiences')->where('id', (int) $ref)->update(['deleted_at' => now()]) : DB::table('tags')->where('workspace_id', $banc->ws)->where('slug', $ref)->delete();
    app(GestesCampagne::class)->reprendre($banc->ws, $id, 'essai', null);
    $inscrits = DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->count();
    foreach ($jours as $jour) {
        rerJournee($banc, $jour);
    }
    expect(rerMaterialisation($id))->toBe('terminee')
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->count())->toBe($inscrits)
        ->and($banc->messagesEnvoyes()->count())->toBe(8);
})->with(['audience', 'etiquette']);
