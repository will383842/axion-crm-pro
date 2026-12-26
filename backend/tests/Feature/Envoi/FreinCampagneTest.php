<?php

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Campagnes\MesuresFreinCampagne;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * Frein par campagne : il ne peut QUE mettre une campagne « en_cours » en pause. Données fictives seulement (empreintes, aucune adresse).
 * `now()` de la base ne bouge pas dans la transaction d'un essai : les dates du journal, des messages et des retours sont posées à la main.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = fcEspace();
});

function fcEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Frein', 'slug' => 'frein-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** Instant : `$s` secondes après le lancement fictif (il y a 30 jours). */
function fcT(int $s): string
{
    static $t0 = [];
    $cle = spl_object_id(app());
    $t0[$cle] ??= new DateTimeImmutable('-30 days');

    return $t0[$cle]->modify("+{$s} seconds")->format('c');
}

/** Une transition journalisée à l'instant voulu (le journal refuse une ligne qui ne dit pas le statut réel). */
function fcTransition(string $ws, string $c, string $vers, string $motif = 'test', ?int $s = null): void
{
    $avant = DB::table('envoi_campagnes')->where('id', $c)->first(['statut', 'version']);
    DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => $vers, 'version' => $avant->version + 1]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $c, 'transition' => $avant->statut . '>' . $vers, 'auteur' => 'essai', 'motif' => $motif,
        'cle_idempotence' => 'cle-fc-' . Str::random(20)] + ($s === null ? [] : ['cree_le' => fcT($s)]));
}

/** Campagne lancée (en_cours) ; rend [campagne, séquence]. */
function fcCampagne(string $ws, int $nb = 2): array
{
    $c = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $c, 'workspace_id' => $ws, 'nom' => 'Nom fictif secret', 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'l']),
        'boites' => '{' . (string) Str::uuid() . '}', 'nb_etapes' => $nb, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => 'a_valider', 'version' => 2]);
    DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => 'programmee', 'version' => 3]);
    $seq = LienCampagneSequence::poser(DB::connection(), $ws, $c, 3, $nb)['sequence'];
    fcTransition($ws, $c, 'en_cours', 'lancer', 0);

    return [$c, $seq];
}

function fcN(): int
{
    static $n = 0;

    return ++$n;
}

/** Une personne contactée à l'instant $s (premier message). `$entreprise` nul = réseau (aucune entreprise). */
function fcPersonne(string $ws, string $seq, int $s, bool $reseau = false, ?int $entreprise = null): array
{
    $id = (string) Str::uuid();
    $n = fcN();
    $empreinte = hash('sha256', 'personne-' . $n);
    if ($reseau) {
        $apporteur = (string) Str::uuid();
        DB::table('reseau_apporteurs')->insert(['id' => $apporteur, 'workspace_id' => $ws, 'reference_externe' => 'ref-' . $apporteur, 'type' => 'particulier']);
    }
    $plus = $reseau ? ['population' => 'reseau', 'reseau_apporteur_id' => $apporteur] : ['contact_id' => $n, 'entreprise_id' => $entreprise ?? $n];
    DB::table('envoi_inscriptions')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq, 'empreinte_adresse' => $empreinte, 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    fcMessage($ws, $id, 1, $s);

    return ['id' => $id, 'empreinte' => $empreinte, 'entreprise' => $reseau ? null : ($entreprise ?? $n), 's' => $s];
}

function fcMessage(string $ws, string $ins, int $etape, int $s, ?string $inj = null, ?string $serveur = null): void
{
    DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $ins, 'etape' => $etape, 'statut' => 'envoye', 'message_id' => 'm-' . Str::uuid() . '@example.test',
        'id_injection' => $inj, 'id_injection_serveur' => $serveur, 'maj_le' => fcT($s)]);
}

/** @return list<array<string, mixed>> $n personnes contactées une à une, à partir de l'instant $depuis */
function fcPersonnes(string $ws, string $seq, int $n, int $depuis = 1): array
{
    $r = [];
    for ($i = 0; $i < $n; $i++) {
        $r[] = fcPersonne($ws, $seq, $depuis + $i);
    }

    return $r;
}

/** Trace d'inscription (reponse, stop, opposition, rebond_dur). */
function fcTrace(string $ws, array $p, string $evenement, ?int $s = null): void
{
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => $p['id'], 'entreprise_id' => $p['entreprise'], 'empreinte_adresse' => $p['empreinte'],
        'evenement' => $evenement, 'recu_le' => fcT($s ?? $p['s'] + 1)]);
}

/** @param list<array<string, mixed>> $personnes */
function fcRebonds(string $ws, array $personnes, ?int $s = null): void
{
    foreach ($personnes as $p) {
        fcTrace($ws, $p, 'rebond_dur', $s);
    }
}

/** Retour relevé, rattaché au message d'étape 2 par l'une des trois formes d'identifiant. */
function fcRetour(string $ws, array $p, string $classe, string $forme = 'injection', ?int $s = null): void
{
    $uuid = (string) Str::uuid();
    DB::table('envoi_injections_locales')->insert(['workspace_id' => $ws, 'id_injection' => $uuid, 'cle_idempotence' => $forme === 'cle' ? 'seq-' . $p['id'] . '-2' : 'x-' . $uuid, 'adaptateur' => 'faux']);
    fcMessage($ws, $p['id'], 2, $p['s'], $forme === 'injection' ? $uuid : null, $forme === 'serveur' ? $uuid : null);
    $n = fcN();
    DB::table('envoi_evenements')->insert(['workspace_id' => $ws, 'boite' => 'boite-fictive', 'uid_validity' => 1, 'uid' => $n, 'empreinte_message' => hash('sha256', 'message-' . $n),
        'classe' => $classe, 'statut' => 'rattache', 'id_injection' => $uuid, 'empreinte_expediteur' => str_repeat('c', 64), 'recu_le' => fcT($s ?? $p['s'] + 1)]);
}

/** Clic de désinscription : ligne du registre des oppositions, sans aucune trace d'inscription. */
function fcClic(string $ws, string $empreinte, int $s): void
{
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => $empreinte]);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $ws, 'lien_id' => $lien, 'empreinte_adresse' => $empreinte, 'canal' => 'one_click', 'enregistree_le' => fcT($s)]);
}

function fcEvaluer(?string $ws = null): int
{
    return Artisan::call('envoi:evaluer-freins', $ws === null ? [] : ['workspace' => $ws]);
}

function fcStatut(string $c): string
{
    return (string) DB::table('envoi_campagnes')->where('id', $c)->value('statut');
}

function fcMotif(string $c): ?string
{
    return DB::table('envoi_campagnes_journal')->where('campagne_id', $c)->orderByDesc('id')->value('motif');
}

/** Campagne fautive : 3 adresses mortes sur 3 personnes. */
function fcFautive(string $ws): array
{
    [$c, $seq] = fcCampagne($ws);
    fcRebonds($ws, fcPersonnes($ws, $seq, 3));

    return [$c, $seq];
}

/** Mesure qui tombe en panne dès que la campagne visée est dans le lot. */
function fcMesureEnPanne(?string $fautive): void
{
    app()->instance(MesuresFreinCampagne::class, new class($fautive) extends MesuresFreinCampagne
    {
        public function __construct(private readonly ?string $fautive) {}

        public function mesurer(string $ws, array $ids): array
        {
            if ($this->fautive === null || in_array($this->fautive, $ids, true)) {
                throw new RuntimeException('secret-a-ne-pas-recopier');
            }

            return parent::mesurer($ws, $ids);
        }
    });
}

/** Écoute le journal ; l'objet rendu garde les alertes parties (titre et corps). */
function fcAlertes(): ArrayObject
{
    $vues = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $e) use ($vues): void {
        if (str_starts_with($e->message, '[ALERTE]') && (str_contains($e->message, 'par le frein') || str_contains($e->message, 'freins en panne'))) {
            $vues[] = $e->message . ' ' . ($e->context['corps'] ?? '');
        }
    });

    return $vues;
}

// ── Seuils ──────────────────────────────────────────────────────────────────

test('3_rebonds_des_la_3e_personne_pause', function () {
    [$c] = fcFautive($this->ws);
    expect(fcEvaluer())->toBe(0)->and(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:rebonds_durs:3/3')
        ->and(DB::table('envoi_campagnes_journal')->where('campagne_id', $c)->orderByDesc('id')->value('auteur'))->toBe('freins');
});

test('2_rebonds_sur_100_rien_3_pause', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 100);
    fcRebonds($this->ws, [$p[0], $p[50]]);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
    fcRebonds($this->ws, [$p[99]]);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:rebonds_durs:3/100');
});

test('3 rebonds étalés sur plus de 100 personnes : rien', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 101);
    fcRebonds($this->ws, [$p[0], $p[50], $p[100]]);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
});

test('rebonds_etales_sur_3_jours_pause', function () {
    [$c, $seq] = fcCampagne($this->ws);
    foreach ([1, 86400, 172800] as $s) {
        fcRebonds($this->ws, [fcPersonne($this->ws, $seq, $s)]);
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause');
});

test('1000_propres_puis_mauvaise_serie_pause', function () {
    [$c, $seq] = fcCampagne($this->ws);
    fcPersonnes($this->ws, $seq, 1000);
    fcRebonds($this->ws, fcPersonnes($this->ws, $seq, 3, 2000));
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause');
});

test('relances_ne_diluent_pas_les_rebonds', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 100);
    foreach ($p as $i => $x) {
        fcMessage($this->ws, $x['id'], 2, 500 + $i);
    }
    fcRebonds($this->ws, [$p[0], $p[1], $p[99]]);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:rebonds_durs:3/100');
});

test('rebonds_arrives_apres_150_autres_envois_pause', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $mauvais = fcPersonnes($this->ws, $seq, 3);
    fcPersonnes($this->ws, $seq, 150, 100);
    fcRebonds($this->ws, $mauvais, 1000);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause');
});

test('oppositions : 3 sur 200 rien, 4 pause ; la 4e hors de la fenêtre ne compte pas', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 201);
    foreach ([0, 1, 2, 200] as $i) {
        fcTrace($this->ws, $p[$i], 'stop');
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
    fcTrace($this->ws, $p[3], 'opposition');
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:oppositions:4/200');
});

// ── Comptage ────────────────────────────────────────────────────────────────

test('une_desinscription_quatre_collegues_compte_une', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = [];
    for ($i = 1; $i <= 5; $i++) {
        $p[] = fcPersonne($this->ws, $seq, $i, false, 777);
    }
    fcTrace($this->ws, $p[0], 'opposition');
    DB::table('envoi_inscriptions')->whereIn('id', array_column($p, 'id'))->update(['statut' => 'arretee', 'motif_arret' => 'opposition', 'arretee_le' => fcT(10)]);
    fcClic($this->ws, $p[0]['empreinte'], 10);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
});

test('lien_de_desinscription_compte', function () {
    [$c, $seq] = fcCampagne($this->ws);
    foreach (fcPersonnes($this->ws, $seq, 4) as $p) {
        fcRetour($this->ws, $p, 'desinscription');
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:oppositions:4/4');
});

test('retour_sous_les_trois_formes_d_identifiant', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 3);
    foreach (['injection', 'serveur', 'cle'] as $i => $forme) {
        fcRetour($this->ws, $p[$i], 'rebond_dur', $forme);
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause');
});

test('rebond_mou_ne_compte_pas', function () {
    [$c, $seq] = fcCampagne($this->ws);
    foreach (fcPersonnes($this->ws, $seq, 5) as $p) {
        fcRetour($this->ws, $p, 'rebond_mou');
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
});

test('deux_plaintes_pause', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 30);
    fcRetour($this->ws, $p[0], 'hostile');
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
    fcRetour($this->ws, $p[29], 'hostile');
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:plaintes:2/30');
});

test('reseau_une_etape_clic_desinscription_compte', function () {
    [$c, $seq] = fcCampagne($this->ws, 1);
    $p = [];
    for ($i = 1; $i <= 4; $i++) {
        $p[] = fcPersonne($this->ws, $seq, $i * 10, true);
    }
    DB::table('envoi_inscriptions')->whereIn('id', array_column($p, 'id'))->update(['statut' => 'terminee']);
    fcClic($this->ws, $p[0]['empreinte'], 1);      // AVANT son premier message : ne compte pas
    foreach ([1, 2, 3] as $i) {
        fcClic($this->ws, $p[$i]['empreinte'], 500);
    }
    fcClic(fcEspace(), $p[0]['empreinte'], 500);   // autre espace : ne compte pas
    fcEvaluer($this->ws);
    expect(fcStatut($c))->toBe('en_cours');
    fcClic($this->ws, $p[0]['empreinte'], 600);
    fcEvaluer($this->ws);
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:oppositions:4/4');
});

test('réseau : une inscription encore active arrêtée « opposition » compte par son motif', function () {
    [$c, $seq] = fcCampagne($this->ws);
    for ($i = 1; $i <= 4; $i++) {
        $p = fcPersonne($this->ws, $seq, $i, true);
        DB::table('envoi_inscriptions')->where('id', $p['id'])->update(['statut' => 'arretee', 'motif_arret' => 'stop', 'arretee_le' => fcT(100)]);
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause');
});

// ── Effets ──────────────────────────────────────────────────────────────────

test('campagne_a_en_pause_b_continue_meme_domaine', function () {
    [$a] = fcFautive($this->ws);
    [$b, $seqB] = fcCampagne($this->ws);
    fcPersonnes($this->ws, $seqB, 3);
    fcEvaluer();
    expect(fcStatut($a))->toBe('en_pause')->and(fcStatut($b))->toBe('en_cours');
});

test('aucune_inscription_fermee_reports_inchanges_oppositions_intactes', function () {
    [$c, $seq] = fcFautive($this->ws);
    fcClic($this->ws, str_repeat('e', 64), 5);
    $etat = fn () => [DB::table('envoi_inscriptions')->orderBy('id')->get()->toArray(), DB::table('envoi_oppositions')->orderBy('id')->get()->toArray(), DB::table('envoi_messages')->orderBy('id')->get()->toArray()];
    $avant = $etat();
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and($etat())->toEqual($avant);
});

test('pauses_et_quotas_existants_inchanges', function () {
    [$c] = fcFautive($this->ws);
    app(DepotChauffe::class)->ouvrirPause($this->ws, 'plaintes', null, now()->toDateTimeImmutable(), 24);
    $etat = fn () => [DB::table('envoi_pauses')->orderBy('id')->get()->toArray(), DB::table('envoi_compteur_espace')->get()->toArray(), DB::table('envoi_reglages')->get()->toArray()];
    $avant = $etat();
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and($etat())->toEqual($avant);
});

test('campagne_non_en_cours_jamais_touchee', function () {
    $campagnes = [];
    foreach (['en_pause', 'terminee', 'arretee'] as $statut) {
        [$c] = fcFautive($this->ws);
        fcTransition($this->ws, $c, $statut);
        $campagnes[$c] = DB::table('envoi_campagnes')->where('id', $c)->first();
    }
    fcEvaluer();
    foreach ($campagnes as $c => $avant) {
        expect(DB::table('envoi_campagnes')->where('id', $c)->first())->toEqual($avant);
    }
});

test('autre_espace_jamais_touche', function () {
    $autre = fcEspace();
    [$a] = fcFautive($this->ws);
    [$b] = fcFautive($autre);
    fcEvaluer($this->ws);
    expect(fcStatut($a))->toBe('en_pause')->and(fcStatut($b))->toBe('en_cours');
});

// ── Rejeu et concurrence ────────────────────────────────────────────────────

test('deux_evaluations_une_pause_une_alerte', function () {
    $journal = fcAlertes();
    [$c] = fcFautive($this->ws);
    fcEvaluer();
    fcEvaluer();
    $alertes = $journal->getArrayCopy();
    expect(DB::table('envoi_campagnes_journal')->where('campagne_id', $c)->where('transition', 'en_cours>en_pause')->count())->toBe(1)
        ->and($alertes)->toHaveCount(1)
        ->and($alertes[0])->toContain($c)->toContain('Déjà mise en pause 1 fois par le frein')->not->toContain('Nom fictif secret');
});

test('reprise_humaine_pas_de_nouvelle_pause_sans_nouveau_retour', function () {
    [$c, $seq] = fcCampagne($this->ws);
    $p = fcPersonnes($this->ws, $seq, 30);
    fcRebonds($this->ws, array_slice($p, 0, 3));
    fcRetour($this->ws, $p[3], 'hostile');
    fcRetour($this->ws, $p[4], 'hostile');
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause');
    $reprise = 31 * 86400;
    fcTransition($this->ws, $c, 'en_cours', 'reprise', $reprise);
    foreach (array_slice($p, 3) as $i => $x) {
        DB::table('envoi_messages')->where('inscription_id', $x['id'])->where('etape', 2)->exists() || fcMessage($this->ws, $x['id'], 2, $reprise + $i);
    }
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
});

test('apres_reprise_3_nouveaux_rebonds_nouvelle_pause', function () {
    [$c, $seq] = fcFautive($this->ws);
    fcEvaluer();
    $reprise = 31 * 86400;
    fcTransition($this->ws, $c, 'en_cours', 'reprise', $reprise);
    $p = fcPersonnes($this->ws, $seq, 3, $reprise + 1);
    fcRebonds($this->ws, array_slice($p, 0, 2));
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_cours');
    fcRebonds($this->ws, [$p[2]]);
    $journal = fcAlertes();
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toBe('frein:rebonds_durs:3/3')
        ->and($journal[0])->toContain('Déjà mise en pause 2 fois par le frein');
});

test('pause_humaine_puis_reprise_ne_remet_pas_a_zero', function () {
    [$c, $seq] = fcCampagne($this->ws);
    fcRebonds($this->ws, fcPersonnes($this->ws, $seq, 3));
    fcTransition($this->ws, $c, 'en_pause', 'pause', 100);
    fcTransition($this->ws, $c, 'en_cours', 'reprise', 200);
    fcEvaluer();
    expect(fcStatut($c))->toBe('en_pause')->and(fcMotif($c))->toStartWith('frein:rebonds_durs');
});

test('reprise_entre_mesure_et_verrou_rien_ecrit', function () {
    [$c] = fcFautive($this->ws);
    $mesuree = (int) DB::table('envoi_campagnes')->where('id', $c)->value('version');
    fcTransition($this->ws, $c, 'en_pause', 'pause');
    fcTransition($this->ws, $c, 'en_cours', 'reprise');
    $lignes = DB::table('envoi_campagnes_journal')->count();
    expect(app(GestesCampagne::class)->pauserParFrein($this->ws, $c, $mesuree, 'frein:rebonds_durs:3/3'))->toBeFalse()
        ->and(app(GestesCampagne::class)->pauserParFrein($this->ws, (string) Str::uuid(), 1, 'frein:rebonds_durs:3/3'))->toBeFalse()
        ->and(fcStatut($c))->toBe('en_cours')->and(DB::table('envoi_campagnes_journal')->count())->toBe($lignes);
});

test('arret_humain_simultane_reste_arretee', function () {
    [$c] = fcFautive($this->ws);
    $mesuree = (int) DB::table('envoi_campagnes')->where('id', $c)->value('version');
    app(GestesCampagne::class)->arreter($this->ws, $c, 'responsable', null);
    expect(app(GestesCampagne::class)->pauserParFrein($this->ws, $c, $mesuree, 'frein:rebonds_durs:3/3'))->toBeFalse()->and(fcStatut($c))->toBe('arretee');
});

test('verrou_occupe_repris_au_passage_suivant', function () {
    [$c] = fcFautive($this->ws);
    config(['database.connections.frein_autre' => config('database.connections.' . config('database.default'))]);
    $autre = DB::connection('frein_autre');
    $autre->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', ['envoi_campagne:' . $c]);
    try {
        expect(fcEvaluer())->toBe(1)->and(fcStatut($c))->toBe('en_cours');
    } finally {
        $autre->select('SELECT pg_advisory_unlock_all()');
        DB::purge('frein_autre');
    }
    expect(fcEvaluer())->toBe(0)->and(fcStatut($c))->toBe('en_pause');
});

// ── Pannes ──────────────────────────────────────────────────────────────────

test('freins_espace_en_panne_campagnes_evaluees_sans_battement', function () {
    $journal = fcAlertes();
    [$c] = fcFautive($this->ws);
    app(DepotChauffe::class)->incrementer($this->ws, 'b@example.test', JourEnvoi::de(), 'autre', 'rebonds_durs', 3);
    DB::unprepared("CREATE OR REPLACE FUNCTION test_frein_panne() RETURNS trigger AS \$f\$ BEGIN RAISE EXCEPTION 'secret-a-ne-pas-recopier'; END; \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER test_frein_panne BEFORE INSERT ON envoi_pauses FOR EACH ROW EXECUTE FUNCTION test_frein_panne()');
    expect(fcEvaluer())->toBe(1)->and(fcStatut($c))->toBe('en_pause')
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'evaluation_freins')->count())->toBe(0);
    $pannes = array_values(array_filter($journal->getArrayCopy(), fn ($a) => str_contains($a, 'en panne')));
    expect($pannes)->toHaveCount(1)->and($pannes[0])->toContain($this->ws)->not->toContain('secret-a-ne-pas-recopier');
});

test('campagne_en_erreur_les_autres_evaluees : mesure (lot rejoué une à une) et écriture', function () {
    [$a] = fcFautive($this->ws);
    [$b] = fcFautive($this->ws);
    [$d] = fcFautive($this->ws);
    fcMesureEnPanne($a);
    DB::unprepared("CREATE OR REPLACE FUNCTION test_frein_ecriture() RETURNS trigger AS \$f\$ BEGIN
        IF NEW.campagne_id = '{$b}'::uuid THEN RAISE EXCEPTION 'panne simulée'; END IF; RETURN NEW; END; \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER test_frein_ecriture BEFORE INSERT ON envoi_campagnes_journal FOR EACH ROW EXECUTE FUNCTION test_frein_ecriture()');
    expect(fcEvaluer())->toBe(1)->and(fcStatut($a))->toBe('en_cours')->and(fcStatut($b))->toBe('en_cours')->and(fcStatut($d))->toBe('en_pause');
});

test('campagnes_en_panne_alerte_envoyee : une par jour, classe seulement, battement des freins gardé', function () {
    $journal = fcAlertes();
    [$c] = fcFautive($this->ws);
    fcMesureEnPanne(null);
    expect(fcEvaluer())->toBe(1)->and(fcEvaluer())->toBe(1);
    $alertes = $journal->getArrayCopy();
    expect($alertes)->toHaveCount(1)->and($alertes[0])->toContain($this->ws)->toContain('RuntimeException')->not->toContain('secret-a-ne-pas-recopier')
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'alerte_panne_freins')->count())->toBe(1)
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'evaluation_freins')->count())->toBe(1)
        ->and(fcStatut($c))->toBe('en_cours');
});

test('la mesure est bornée par un délai de 15 secondes', function () {
    fcFautive($this->ws);
    $vues = [];
    DB::listen(function ($q) use (&$vues) {
        $vues[] = $q->sql;
    });
    fcEvaluer();
    expect(implode("\n", $vues))->toContain("SET LOCAL statement_timeout = '15000'");
});

test('role_applicatif_la_campagne_fautive_est_bien_mise_en_pause', function () {
    [$c] = fcFautive($this->ws);
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        expect((string) DB::selectOne('SELECT rolsuper::text AS s FROM pg_roles WHERE rolname = current_user')->s)->toBe('false');
        $code = fcEvaluer();
    } finally {
        DB::statement('RESET ROLE');
    }
    expect($code)->toBe(0)->and(fcStatut($c))->toBe('en_pause');
});

// ── Écran ───────────────────────────────────────────────────────────────────

test('fiche_et_liste_disent_le_motif', function () {
    [$c] = fcFautive($this->ws);
    fcEvaluer();
    $lecture = new LectureCampagnes;
    foreach ([$lecture->fiche($this->ws, $c)['campagne'], $lecture->liste($this->ws, null, null, 1, 10)['data'][0]] as $vue) {
        expect($vue['frein']['code'])->toBe('rebonds_durs')
            ->and($vue['frein']['message'])->toBe('Mise en pause par le frein : 3 adresses mortes sur 3 personnes. Vérifiez la liste avant de reprendre.')
            ->and($vue['frein']['le'])->toEndWith('Z')->and($vue['pauses_frein'])->toBe(1)
            ->and(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $vue))->toBe([]);
    }
});

test('pause_humaine_sans_motif_frein', function () {
    [$c] = fcCampagne($this->ws);
    app(DepotCampagnes::class)->transitionner($this->ws, $c, 'en_pause', (int) DB::table('envoi_campagnes')->where('id', $c)->value('version'), 'responsable', 'pause', 'cle-humaine-' . Str::random(8));
    $vue = (new LectureCampagnes)->fiche($this->ws, $c)['campagne'];
    expect($vue['frein'])->toBeNull()->and($vue['pauses_frein'])->toBe(0);
});
