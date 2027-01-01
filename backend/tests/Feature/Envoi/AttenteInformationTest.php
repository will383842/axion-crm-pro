<?php

/**
 * Article 14 : personne n'est perdu pour une campagne parce que ses départs sont étalés. Une personne dont les 30 jours tombent avant son
 * départ ATTEND, reçoit le message d'information, puis la campagne. Données FICTIVES, faux serveur, aucun réseau.
 */

use App\Envoi\Campagnes\ClotureInscriptionsCampagne;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\DestinatairesCampagne;
use App\Envoi\Campagnes\EtalementEcheances;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Conformite\InformationDonnee;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Information\AttenteInformation;
use App\Envoi\Information\FileInformation;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\Sequenceur;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancCampagne;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi', 'rgpd');

beforeEach(function () {
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('c', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.information_active' => true,
        'notice.responsable' => 'ZZ Responsable SAS', 'notice.adresse' => '1 rue de l\'Exemple, 00000 Ville-Test', 'notice.contact' => 'donnees@zz-responsable.example.test',
        'notice.duree' => '3 ans après le dernier contact', 'notice.valide' => true]);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
});

/** Campagne lancée d'une personne, gardée depuis `$jours` jours et jamais informée, dont le départ est prévu dans `$depart` jours. */
function aiBanc(int $jours, int $depart): BancCampagne
{
    $banc = BancCampagne::espace();
    $banc->avecBoites = true;
    (new DepotSocleDb)->eteindreTemoins($banc->ws, 'test-ai');
    $campagne = $banc->campagne(1, 1);
    DB::table('contacts')->where('workspace_id', $banc->ws)->update(['created_at' => BancCampagne::jour('09:00', -$jours)->format('c'), 'first_info_at' => null,
        'email_status' => 'valid', 'discovery_source' => 'annuaire-entreprises', 'sources' => '["annuaire-entreprises"]']);
    DB::table('envoi_temoins')->where('workspace_id', $banc->ws)->delete(); // un message parti vers un témoin n'informe personne
    WorkspaceContext::run($banc->ws, fn () => $banc->lancer($campagne));
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['prochaine_echeance' => BancCampagne::jour('10:00', $depart)->format('c')]);

    return $banc;
}

/** @return array<string, int> */
function aiTic(BancCampagne $banc, int $jour, string $heure = '10:00', string $mode = 'proprio'): array
{
    Carbon::setTestNow(BancCampagne::jour($heure, $jour));
    DB::table('envoi_verdicts_adresse')->where('workspace_id', $banc->ws)->update(['verifie_le' => BancCampagne::jour('07:00', $jour)->format('c')]);

    return BancCampagne::sous($mode, fn (): array => $banc->tic(BancCampagne::jour($heure, $jour)));
}

/** @return array<string, int> */
function aiInformer(BancCampagne $banc, int $jour, string $heure = '11:00', string $mode = 'proprio'): array
{
    return BancCampagne::sous($mode, fn (): array => WorkspaceContext::run($banc->ws, fn (): array => app(FileInformation::class)->passer($banc->ws, BancCampagne::jour($heure, $jour), true)));
}

/** La campagne lancée, la première de l'espace. */
function aiCampagne(BancCampagne $banc): string
{
    return (string) DB::table('envoi_campagnes')->where('workspace_id', $banc->ws)->orderBy('cree_le')->value('id');
}

function aiInscription(BancCampagne $banc, bool $information = false): ?object
{
    return DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->where('sequence_id', $information ? '=' : '<>', MessageInformation::sequence($banc->ws))->first();
}

test('DÉFAUT : gardée depuis 25 jours, départ 8 jours après : elle attend, rien ne part et rien n\'est arrêté', function () {
    $banc = aiBanc(25, 8);

    expect(aiTic($banc, 8))->toBe([Sequenceur::REPORTE => 1])->and($banc->injectes)->toBe([]);
    $i = aiInscription($banc);
    expect($i->statut)->toBe('active')->and((int) $i->reports)->toBe(0)
        ->and(DB::table('envoi_messages')->where('inscription_id', $i->id)->value('refus'))->toBe(EnvoiAutorise::ART14_DEPASSE);
});

test('départ 2 jours après : dans les temps, la campagne part', function () {
    $banc = aiBanc(25, 2);
    expect(aiTic($banc, 2))->toBe([Sequenceur::ENVOYE => 1])->and($banc->injectes)->toHaveCount(1);
});

test('elle attend aussi longtemps qu\'il faut, jamais arrêtée par le nombre de reports', function () {
    $banc = aiBanc(25, 8);
    foreach ([8, 9, 10, 11, 14, 15, 16, 17, 18, 21, 22, 23] as $jour) {
        expect(aiTic($banc, $jour, '16:59'))->toBe([Sequenceur::REPORTE => 1]);
    }
    expect(aiInscription($banc)->statut)->toBe('active')->and((int) aiInscription($banc)->reports)->toBe(0);
});

test('une opposition prime toujours sur l\'attente', function () {
    $banc = aiBanc(25, 8);
    F::opposerDomaine($banc->ws, 'societe.example.test');

    expect(aiTic($banc, 8))->toBe([Sequenceur::REFUSE => 1])->and(aiInscription($banc)->motif_arret)->toBe('garde:' . EnvoiAutorise::OPPOSITION_REGISTRE);
});

test('DE BOUT EN BOUT : elle attend, reçoit le message d\'information, puis la campagne après 15 jours pleins', function (string $mode) {
    $banc = aiBanc(25, 8);
    aiTic($banc, 8, mode: $mode);

    // La mise en file prend la place de l'inscription qui attend : une seule est active par adresse.
    expect(aiInformer($banc, 8, mode: $mode)['mis_en_file'])->toBe(1)
        ->and(aiInscription($banc)->statut)->toBe('arretee')->and(aiInscription($banc)->motif_arret)->toBe(AttenteInformation::MOTIF)
        ->and(aiInscription($banc, true)->statut)->toBe('active');
    $liste = WorkspaceContext::run($banc->ws, fn (): array => app(DestinatairesCampagne::class)->page($banc->ws, aiCampagne($banc), null, null, '', 1, 20, false));
    expect($liste['data'][0]['motif'])->toBe('Attend le message d’information, puis 15 jours : la campagne partira ensuite');

    expect(aiTic($banc, 8, '12:00', $mode))->toBe([Sequenceur::ENVOYE => 1])->and($banc->injectes)->toHaveCount(1)->and($banc->injectes[0]->sujet)->toBe(MessageInformation::OBJET);
    $cle = (string) DB::table('envoi_injections_locales')->where('workspace_id', $banc->ws)->where('cle_idempotence', Sequenceur::cleDepart((string) aiInscription($banc, true)->id, 1))->value('id_injection');
    WorkspaceContext::run($banc->ws, fn () => DB::transaction(fn () => (new InformationDonnee)->livre($banc->ws, $cle)));

    aiTic($banc, 9, mode: $mode); // l'inscription à la campagne revient d'elle-même
    expect(aiInscription($banc)->statut)->toBe('active')->and(aiInscription($banc)->motif_arret)->toBeNull();
    foreach ([14, 21, 22, 23] as $jour) {
        aiTic($banc, $jour, '16:59', $mode);
    }
    expect($banc->injectes)->toHaveCount(1);

    foreach ([24, 25] as $jour) {
        aiTic($banc, $jour, '16:59', $mode);
    }
    expect($banc->injectes)->toHaveCount(2)->and($banc->injectes[1]->sujet)->toBe('Objet 1')->and(aiInscription($banc)->statut)->toBe('terminee');
})->with(['app', 'proprio']);

test('campagne arrêtée entre-temps : l\'inscription mise de côté ne revient pas', function () {
    $banc = aiBanc(25, 8);
    aiTic($banc, 8);
    aiInformer($banc, 8);
    DB::table('envoi_campagnes')->where('id', aiCampagne($banc))->update(['statut' => 'arretee', 'version' => DB::raw('version + 1')]);
    aiTic($banc, 8, '12:00');
    aiTic($banc, 9);

    expect(aiInscription($banc)->statut)->toBe('arretee')
        ->and(WorkspaceContext::run($banc->ws, fn (): int => app(ClotureInscriptionsCampagne::class)->clore($banc->ws, aiCampagne($banc), BancCampagne::jour('10:00', 9))))->toBe(0);
});

test('un premier message déjà réservé ou parti n\'est jamais mis de côté', function (string $statut) {
    $banc = aiBanc(40, 8);
    $i = aiInscription($banc);
    DB::table('envoi_messages')->insert(['workspace_id' => $banc->ws, 'inscription_id' => $i->id, 'etape' => 1, 'statut' => $statut, 'message_id' => '<x@envoi.example.test>', 'cree_le' => now(), 'maj_le' => now()]);

    aiTic($banc, 0, '08:00'); // contrôles du jour
    expect(aiInformer($banc, 0))->toMatchArray(['mis_en_file' => 0, 'en_attente:autre_sequence_active' => 1])->and(aiInscription($banc)->statut)->toBe('active');
})->with(['reserve', 'envoye']);

/** Sélection de la campagne, départ dans `$depart` jours. */
function aiSelection(BancCampagne $banc, ?int $depart): array
{
    Carbon::setTestNow(BancCampagne::jour('07:00'));
    $cible = (array) json_decode((string) DB::table('envoi_campagnes')->where('id', aiCampagne($banc))->value('cible'), true);
    $saisie = $depart === null ? [] : ['contenu' => ['debut_le' => BancCampagne::jour('09:00', $depart)->format('c')]];
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['statut' => 'terminee']);
    $id = app(DepotCampagnes::class)->creer($banc->ws, 'Autre', $cible, [], 1, $saisie, 'test');
    $lot = app(SelectionDestinataires::class)->lot($banc->ws, $id, 'entreprises');

    return [count($lot->destinataires), $lot->compteurs['information_a_donner'], $lot->destinataires[0]->informerAvant ?? null];
}

test('le choix des destinataires juge à la date du départ', function (?int $jours, ?int $informee, ?int $depart, int $retenus) {
    $banc = aiBanc($jours, 8);
    DB::table('contacts')->where('workspace_id', $banc->ws)->update(['first_info_at' => $informee === null ? null : BancCampagne::jour('09:00', -$informee)->format('c')]);

    expect(array_slice(aiSelection($banc, $depart), 0, 2))->toBe([$retenus, 1 - $retenus]);
})->with([
    'informée il y a 10 jours, départ tout de suite : pas encore' => [90, 10, null, 0],
    'informée il y a 10 jours, départ dans 10 jours : oui' => [90, 10, 10, 1],
    'jamais informée, 25 jours, départ dans 8 jours : inscrite, elle attendra' => [25, null, 8, 1],
    'jamais informée, 40 jours : à informer d\'abord' => [40, null, 8, 0],
]);

test('la date limite d\'information suit la personne retenue : minuit de Paris du 30e jour', function () {
    expect(aiSelection(aiBanc(25, 8), null)[2]?->format('c'))->toBe('2026-11-21T00:00:00+01:00');
});

test('étalement : les personnes dont les 30 jours approchent partent en premier ; trop tard pour elles, elles ne prennent la place de personne', function () {
    $le = fn (string $jour): DateTimeImmutable => new DateTimeImmutable($jour, new DateTimeZone('Europe/Paris'));
    $limites = ['sans' => null, 'loin' => $le('2026-12-10'), 'proche' => $le('2026-11-18'), 'manquee' => $le('2026-11-16')];

    expect(EtalementEcheances::parUrgence($limites, $le('2026-11-16 09:00')))->toBe(['proche', 'loin', 'sans', 'manquee'])
        ->and(EtalementEcheances::parUrgence(['b' => null, 'a' => null], $le('2026-11-16')))->toBe(['b', 'a']);
});

test('à la préparation : la personne dont les 30 jours approchent prend la première place', function () {
    config(['envoi.plafond_jour' => 1]);
    $banc = BancCampagne::espace();
    $premiere = $banc->campagne(3, 1);
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['statut' => 'terminee']);
    $limite = (int) DB::table('contacts')->where('workspace_id', $banc->ws)->max('id');
    DB::table('contacts')->where('id', $limite)->update(['first_info_at' => null, 'created_at' => BancCampagne::jour('09:00', -28)->format('c')]);

    $seconde = $banc->campagneSurMemeCible($premiere, 'Campagne banc ter', [['Autre objet', 'Autre corps']]);
    $sequence = DB::table('envoi_campagnes')->where('id', $seconde)->value('sequence_id');
    $ordre = DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->orderBy('prochaine_echeance')->pluck('contact_id')->map(intval(...))->all();
    expect($ordre)->toBe([$limite, $limite - 2, $limite - 1]);
});
