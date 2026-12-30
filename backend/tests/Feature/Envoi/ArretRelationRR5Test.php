<?php

/**
 * RR-5C (cahier docs/envoi/lots/D3-D6-cahier.md § 10) — le séquenceur s'arrête sur un rendez-vous pris ou une entreprise
 * devenue cliente. Séquenceur réel, faux serveur, horloge figée, aucun réseau. Adresses en `*.example.test`.
 * Les tests de cloisonnement tournent sous `pgsql_app` (RLS) ET sous le propriétaire (seul le filtre d'espace protège).
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\AppartenanceCible;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\RelationAvancee;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Services\Audiences\SuiviCalcul;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RR5_DOMAINE = 'zz-envoi.example.test';

beforeEach(function () {
    $this->ws = AuteurRegistre::espace('zz-rr5c');
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    FonctionsEspace::regler($this->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-rr5c');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_domaines')->insert([
        'workspace_id' => $this->ws, 'nom' => RR5_DOMAINE, 'achete_le' => '2026-01-01',
        'dmarc_verifie_le' => $this->lundi->format('c'), 'spf_verifie_le' => $this->lundi->format('c'), 'dkim_verifie_le' => $this->lundi->format('c'),
    ]);
    $this->faux = new FauxServeurEnvoi;
    $this->seq = fn (): Sequenceur => new Sequenceur(
        new PasserelleLocale($this->faux, new DepotSocleDb, true, 300, fn () => $this->lundi, $this->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        rr5Composeur(),
        new ParametresExpedition(RR5_DOMAINE, 'from@' . RR5_DOMAINE, 'ZZ Expediteur SAS'),
    );
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
        // transaction avortée : rien d'autre à nettoyer
    }
});

/** Exécute sous le mode : « app » = rôle applicatif sous RLS, « proprio » = propriétaire. */
function rr5Sous(string $mode, Closure $f): mixed
{
    if ($mode === 'app') {
        DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function rr5Composeur(): ComposeurSequence
{
    return new class implements ComposeurSequence
    {
        public function composer(DemandeComposition $d): string
        {
            return "Message-ID: {$d->messageId}\r\nSubject: {$d->sujet}\r\n\r\n{$d->corps}";
        }
    };
}

/** Une inscription prête à partir (séquence d'une étape, fenêtre 9-17) : [entreprise, contact, inscription]. */
function rr5Inscrit(object $t, string $email, ?int $entreprise = null): array
{
    if (! isset($t->sid)) {
        $t->sid = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $t->sid, 'workspace_id' => $t->ws, 'nom' => 'Séquence RR-5C', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $t->sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps']);
    }
    $avant = $t->lundi->modify('-3 days')->format('c');
    if ($entreprise === null) {
        $entreprise = F::fiche($t->ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $avant]);
        F::lier($t->ws, $entreprise, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
    }
    $contact = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $t->ws, 'company_id' => $entreprise, 'last_name' => 'Dupont-' . substr(md5($email), 0, 6),
        'email' => $email, 'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant,
    ]);
    DB::table('envoi_verdicts_adresse')->insert([
        'workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email),
        'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test',
    ]);
    $ins = (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $t->sid, $contact, $t->lundi);
    // `inscrite_le` vaut `now()` côté Postgres (date réelle du jour) : on la fige sur le lundi du test, sinon la fenêtre
    // de 30 jours du rendez-vous glisse avec le calendrier réel et l'E3 (60 j / 10 j avant) échoue passé le 6 décembre 2026.
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['inscrite_le' => $t->lundi->format('c')]);

    return [$entreprise, $contact, $ins];
}

function rr5Statut(string $ins): array
{
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->first();

    return [$l->statut, $l->motif_arret];
}

function rr5Activite(string $ws, array $attrs): void
{
    DB::table('activities')->insert(array_merge([
        'workspace_id' => $ws, 'type' => 'note', 'kind' => 'calendly_booked', 'subject_type' => 'company',
        'created_at' => '2026-11-14 09:00:00+01',
    ], $attrs));
}

function rr5Messages(string $ins): int
{
    return DB::table('envoi_messages')->where('inscription_id', $ins)->count();
}

test('E1 : entreprise passée client après l\'inscription ⇒ arrêt motif client, rien de réservé ni envoyé, collègue aussi', function () {
    [$e, , $ins1] = rr5Inscrit($this, 'a@zz-client.example.test');
    [, , $ins2] = rr5Inscrit($this, 'b@zz-client.example.test', $e);
    DB::table('companies')->where('id', $e)->update(['lifecycle_stage' => 'client']);

    $bilan = ($this->seq)()->executer($this->ws, $this->lundi);

    expect($bilan)->toBe([Sequenceur::ARRETEE => 2])
        ->and(rr5Statut($ins1))->toBe(['arretee', 'client'])
        ->and(rr5Statut($ins2))->toBe(['arretee', 'client'])
        ->and(rr5Messages($ins1) + rr5Messages($ins2))->toBe(0)
        ->and(DB::table('envoi_messages')->where('workspace_id', $this->ws)->count())->toBe(0)
        ->and($this->faux->appels)->toBe(0);
});

test('E2 : calendly_booked sur l\'entreprise ⇒ rendez_vous ; tâche genre rendez_vous sur le contact ⇒ rendez_vous', function () {
    [$e, , $ins] = rr5Inscrit($this, 'c@zz-client.example.test');
    rr5Activite($this->ws, ['subject_id' => $e]);
    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ARRETEE => 1])
        ->and(rr5Statut($ins))->toBe(['arretee', 'rendez_vous']);

    [, $c2, $ins2] = rr5Inscrit($this, 'd@zz-client.example.test');
    rr5Activite($this->ws, ['kind' => 'task', 'subject_type' => 'contact', 'subject_id' => $c2, 'payload' => json_encode(['genre' => 'rendez_vous'])]);
    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ARRETEE => 1])
        ->and(rr5Statut($ins2))->toBe(['arretee', 'rendez_vous']);
});

test('E2 bis : une tâche d\'un autre genre ne vaut pas rendez-vous', function () {
    [$e, , $ins] = rr5Inscrit($this, 'e@zz-client.example.test');
    rr5Activite($this->ws, ['kind' => 'task', 'subject_id' => $e, 'payload' => json_encode(['genre' => 'rappel'])]);

    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ENVOYE => 1])
        ->and(rr5Messages($ins))->toBe(1);
});

test('E3 : rendez-vous 60 jours avant l\'inscription ⇒ l\'envoi part ; 10 jours avant ⇒ arrêt', function () {
    [$e, , $ins] = rr5Inscrit($this, 'f@zz-client.example.test');
    rr5Activite($this->ws, ['subject_id' => $e, 'created_at' => $this->lundi->modify('-60 days')->format('c')]);
    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ENVOYE => 1])
        ->and(rr5Messages($ins))->toBe(1);

    [$e2, , $ins2] = rr5Inscrit($this, 'g@zz-client.example.test');
    rr5Activite($this->ws, ['subject_id' => $e2, 'created_at' => $this->lundi->modify('-10 days')->format('c')]);
    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ARRETEE => 1])
        ->and(rr5Statut($ins2))->toBe(['arretee', 'rendez_vous']);
});

test('E4 : une entreprise cliente ou une activité de l\'Espace B n\'arrête rien dans l\'Espace A', function (string $mode) {
    $b = F::espace('zz-rr5c-b');
    [$e, , $ins] = rr5Inscrit($this, 'h@zz-client.example.test');
    $eB = F::fiche($b, 'ZZ Entreprise B', ['lifecycle_stage' => 'client']);
    // Activités de B portant l'identifiant numérique de l'entreprise de A : sans filtre d'espace, A s'arrêterait.
    rr5Activite($b, ['subject_id' => $e]);
    rr5Activite($b, ['kind' => 'task', 'subject_type' => 'company', 'subject_id' => $e, 'payload' => json_encode(['genre' => 'rendez_vous'])]);
    expect($eB)->not->toBe($e);

    $bilan = rr5Sous($mode, fn () => ($this->seq)()->executer($this->ws, $this->lundi));

    expect($bilan)->toBe([Sequenceur::ENVOYE => 1])
        ->and(rr5Statut($ins)[0])->not->toBe('arretee')
        ->and(rr5Messages($ins))->toBe(1);
})->with(['app', 'proprio']);

test('E4 bis : RelationAvancee ne lit pas une entreprise cliente d\'un autre espace (la base fige l\'entreprise des inscriptions)', function (string $mode) {
    $b = F::espace('zz-rr5c-b2');
    $eB = F::fiche($b, 'ZZ Entreprise B', ['lifecycle_stage' => 'client']);

    $motif = rr5Sous($mode, fn () => (new RelationAvancee)->motif($this->ws, $eB, 0, $this->lundi));

    expect($motif)->toBeNull();
})->with(['app', 'proprio']);

test('E5 : entreprise opportunité ou perdue ⇒ l\'envoi part (aucun faux arrêt)', function (string $etape) {
    [$e, , $ins] = rr5Inscrit($this, 'i@zz-client.example.test');
    DB::table('companies')->where('id', $e)->update(['lifecycle_stage' => $etape]);

    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ENVOYE => 1])
        ->and(rr5Messages($ins))->toBe(1);
})->with(['opportunite', 'perdu']);

test('E6 : le contrôle ajoute au plus 2 requêtes par tirage', function () {
    rr5Inscrit($this, 'j@zz-client.example.test');
    $n = 0;
    DB::listen(function ($q) use (&$n) {
        if (preg_match('/lifecycle_stage|"activities"/', $q->sql)) {
            $n++;
        }
    });

    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ENVOYE => 1])
        ->and($n)->toBeLessThanOrEqual(2);
});

// ── Audit jour J : le public n'est pas figé à la préparation (revérifié à chaque départ) ────────────────────────

/** Campagne + séquence liée sur cette cible : les inscriptions suivantes de `rr5Inscrit` y vont. */
function rr5Cible(object $t, string $type, string $reference, int $etapes = 1): void
{
    $campagne = app(DepotCampagnes::class)->creer($t->ws, 'ZZ Campagne', ['type' => $type, 'reference' => $reference, 'libelle' => 'x'], [], $etapes, [], 'responsable');
    app(DepotCampagnes::class)->transitionner($t->ws, $campagne, 'a_valider', 1, 'responsable', 'test', 'cle-jj-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $t->ws, 'campagne_id' => $campagne, 'transition' => 'a_valider>programmee', 'auteur' => 'responsable',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);
    $t->sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $t->sid, 'workspace_id' => $t->ws, 'nom' => 'Séquence jour J', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $campagne]);
    foreach (range(1, $etapes) as $rang) {
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $t->sid, 'rang' => $rang, 'delai_jours_ouvres' => $rang - 1, 'sujet' => 'Sujet ' . $rang, 'corps' => 'Corps ' . $rang]);
    }
    DB::table('envoi_campagnes')->where('id', $campagne)->update(['sequence_id' => $t->sid, 'version' => 4]);
    DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $campagne, 'workspace_id' => $t->ws, 'sequence_id' => $t->sid]);
    DB::table('envoi_campagnes_materialisations')->where('campagne_id', $campagne)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => json_encode(['inscrits' => 1, 'membres' => 1, 'retenus' => 1])]);
    DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => 'en_cours', 'version' => 5]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $t->ws, 'campagne_id' => $campagne, 'transition' => 'programmee>en_cours', 'auteur' => 'responsable',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12)]);
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $t->sid, 'geste' => 'reprise', 'auteur' => 'test', 'cree_le' => now()->addSecond()]);
}

function rr5Liste(string $ws): int
{
    return (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'ZZ Liste ' . Str::random(6)]);
}

function rr5Membre(string $ws, int $liste, ?int $entreprise, ?int $contact = null): int
{
    return (int) DB::table('listes_manuelles_membres')->insertGetId(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $entreprise, 'contact_id' => $contact, 'origine' => 'coche']);
}

test('JJ-P1 liste : entreprise retirée, ou personne retirée alors que son entreprise reste ⇒ arrêt, rien ne part ; le membre resté reçoit', function () {
    $liste = rr5Liste($this->ws);
    rr5Cible($this, 'liste', (string) $liste);
    [$e1, , $retiree] = rr5Inscrit($this, 'a@zz-jj1.example.test');
    [$e2, $c2, $personne] = rr5Inscrit($this, 'b@zz-jj2.example.test');
    [$e3, , $restee] = rr5Inscrit($this, 'c@zz-jj3.example.test');
    $m1 = rr5Membre($this->ws, $liste, $e1);
    rr5Membre($this->ws, $liste, $e2);
    $m2 = rr5Membre($this->ws, $liste, null, $c2);
    rr5Membre($this->ws, $liste, $e3);
    DB::table('listes_manuelles_membres')->whereIn('id', [$m1, $m2])->update(['retire_le' => now()]);

    ($this->seq)()->executer($this->ws, $this->lundi);

    expect(rr5Statut($retiree))->toBe(['arretee', 'retire_de_la_cible'])->and(rr5Statut($personne))->toBe(['arretee', 'retire_de_la_cible'])
        ->and(rr5Messages($retiree) + rr5Messages($personne))->toBe(0)->and(rr5Messages($restee))->toBe(1);
});

test('JJ-P2 suite commencée : retiré après le premier message, la relance ne part pas', function () {
    $liste = rr5Liste($this->ws);
    rr5Cible($this, 'liste', (string) $liste, 2);
    [$e, , $ins] = rr5Inscrit($this, 'a@zz-jj4.example.test');
    $m = rr5Membre($this->ws, $liste, $e);
    rr5Membre($this->ws, $liste, F::fiche($this->ws, 'ZZ Autre membre')); // une liste entièrement vidée retient, sans arrêter
    ($this->seq)()->executer($this->ws, $this->lundi);
    expect(rr5Messages($ins))->toBe(1);
    DB::table('listes_manuelles_membres')->where('id', $m)->update(['retire_le' => now()]);
    $this->lundi = $this->lundi->modify('+1 day');

    ($this->seq)()->executer($this->ws, $this->lundi);

    expect(rr5Statut($ins))->toBe(['arretee', 'retire_de_la_cible'])->and(rr5Messages($ins))->toBe(1);
});

test('JJ-P3 liste supprimée après le lancement : le membre reçoit, la personne déjà retirée non ; segment en recalcul : au doute on retient, sans arrêter ; puis sorti du segment ⇒ arrêt', function () {
    $liste = rr5Liste($this->ws);
    rr5Cible($this, 'liste', (string) $liste);
    [$e, , $insListe] = rr5Inscrit($this, 'a@zz-jj5.example.test');
    rr5Membre($this->ws, $liste, $e);
    [$r, , $insRetiree] = rr5Inscrit($this, 'c@zz-jj5b.example.test');
    rr5Membre($this->ws, $liste, $r);
    DB::table('listes_manuelles_membres')->where('liste_id', $liste)->where('company_id', $r)->update(['retire_le' => now()]);
    DB::table('listes_manuelles')->where('id', $liste)->update(['deleted_at' => now()]);

    $segment = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ Segment', 'refreshed_at' => null]);
    rr5Cible($this, 'audience', (string) $segment);
    [$f, , $insSegment] = rr5Inscrit($this, 'b@zz-jj6.example.test');

    ($this->seq)()->executer($this->ws, $this->lundi);

    expect(rr5Messages($insListe))->toBe(1)->and(rr5Statut($insRetiree))->toBe(['arretee', 'retire_de_la_cible'])->and(rr5Messages($insRetiree))->toBe(0)
        ->and(rr5Statut($insSegment))->toBe(['active', null])->and(rr5Messages($insSegment))->toBe(0);

    DB::table('email_audiences')->where('id', $segment)->update(['refreshed_at' => now()]); // recalculé : il n'y est plus, un autre y est
    DB::table('audience_members')->insert(['workspace_id' => $this->ws, 'audience_id' => $segment, 'company_id' => F::fiche($this->ws, 'ZZ Autre membre')]);
    $this->lundi = $this->lundi->modify('+1 day');
    ($this->seq)()->executer($this->ws, $this->lundi);
    expect(rr5Statut($insSegment))->toBe(['arretee', 'retire_de_la_cible'])->and(rr5Messages($insSegment))->toBe(0);
});

test('JJ-P4 segment et étiquette : le membre reçoit, l’entreprise sortie ne reçoit rien', function () {
    $segment = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ Segment', 'refreshed_at' => now()]);
    rr5Cible($this, 'audience', (string) $segment);
    [$e, $c, $dedans] = rr5Inscrit($this, 'a@zz-jj7.example.test');
    [, , $dehors] = rr5Inscrit($this, 'b@zz-jj8.example.test');
    DB::table('audience_members')->insert(['workspace_id' => $this->ws, 'audience_id' => $segment, 'company_id' => $e, 'contact_id' => $c]);

    rr5Cible($this, 'etiquette', 'zz-jj-etiquette');
    $tag = F::tag($this->ws, 'zz-jj-etiquette');
    [$g, , $marquee] = rr5Inscrit($this, 'c@zz-jj9.example.test');
    [, , $demarquee] = rr5Inscrit($this, 'd@zz-jj10.example.test');
    F::lier($this->ws, $g, $tag);

    ($this->seq)()->executer($this->ws, $this->lundi);

    expect(rr5Messages($dedans))->toBe(1)->and(rr5Messages($marquee))->toBe(1)
        ->and(rr5Statut($dehors))->toBe(['arretee', 'retire_de_la_cible'])->and(rr5Statut($demarquee))->toBe(['arretee', 'retire_de_la_cible']);
});

// ── Relecture de la #1333 : fusions de fiches, cible vidée, segment recalculé, erreur SQL ────────────────────────

/** Deux fiches sans SIREN (fusionnables), un inscrit chacune : [gardée, contact, inscription], [absorbée, contact, inscription]. */
function rr5Deux(object $t, string $cle): array
{
    $fiche = function () use ($t): int {
        $e = F::sansSiren($t->ws, 'ZZ Jumelle', ['country_code' => 'FR', 'first_info_at' => $t->lundi->modify('-3 days')->format('c')]);
        F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));

        return $e;
    };

    return [rr5Inscrit($t, "garde@zz-{$cle}.example.test", $fiche()), rr5Inscrit($t, "absorbe@zz-{$cle}.example.test", $fiche())];
}

function rr5Fusionner(string $ws, int $gardee, int $absorbee): void
{
    app(FusionFiches::class)->fusionner($ws, $gardee, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
}

function rr5Ou(object $t, int $entreprise, int $contact): string
{
    return AppartenanceCible::de($t->ws, $t->sid, $entreprise, $contact);
}

function rr5Homonymes(string $ws, int ...$contacts): void
{
    DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', $contacts)->update(['first_name' => 'Zed', 'last_name' => 'ZZHOMONYME', 'email' => null]);
}

/** Un segment calculé, avec ces lignes [entreprise, contact|null]. */
function rr5Segment(string $ws, array ...$lignes): int
{
    $segment = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'ZZ Segment ' . Str::random(6), 'refreshed_at' => now()]);
    foreach ($lignes as [$e, $c]) {
        DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $segment, 'company_id' => $e, 'contact_id' => $c]);
    }

    return $segment;
}

test('JJ-F1 deux fiches de la cible fusionnées : retirer la gardée arrête aussi les personnes de l’absorbée ; sans retrait, une seule personne reçoit', function (string $type, bool $retrait) {
    $liste = $type === 'liste' ? rr5Liste($this->ws) : 0;
    $tag = $type === 'liste' ? 0 : F::tag($this->ws, 'zz-jj-fusion');
    rr5Cible($this, $type, $type === 'liste' ? (string) $liste : 'zz-jj-fusion');
    [[$gardee, , $insGardee], [$absorbee, , $insAbsorbee]] = rr5Deux($this, 'jj11');
    $reste = F::fiche($this->ws, 'ZZ Autre membre'); // la cible n'est pas vide après le retrait
    foreach ([$gardee, $absorbee, $reste] as $e) {
        $type === 'liste' ? rr5Membre($this->ws, $liste, $e) : F::lier($this->ws, $e, $tag);
    }
    rr5Fusionner($this->ws, $gardee, $absorbee);
    if ($retrait) {
        $type === 'liste' ? DB::table('listes_manuelles_membres')->where('liste_id', $liste)->where('company_id', $gardee)->update(['retire_le' => now()])
            : DB::table('company_tag')->where('tag_id', $tag)->where('company_id', $gardee)->delete();
    }

    ($this->seq)()->executer($this->ws, $this->lundi);

    // Une seule personne par entreprise, toujours : fusionnées après la préparation, les deux fiches sont la même entreprise au départ.
    $attendu = $retrait ? [['arretee', 'retire_de_la_cible'], ['arretee', 'retire_de_la_cible']] : [['arretee', 'garde:deja_recu_campagne'], ['terminee', null]];
    $obtenu = [rr5Statut($insGardee), rr5Statut($insAbsorbee)]; // même échéance : l'ordre de passage n'est pas fixé
    sort($obtenu);
    expect($obtenu)->toBe($attendu)->and($this->faux->appels)->toBe($retrait ? 0 : 1);
})->with(['liste', 'etiquette'])->with(['retirée' => true, 'sans retrait' => false]);

test('JJ-F2 carnet : la fiche visée est absorbée par une autre, l’inscription n’est pas arrêtée ; plus aucune fiche vivante, elle est retenue', function () {
    [[$gardee], [$absorbee, $c]] = rr5Deux($this, 'jj12');
    rr5Cible($this, 'carnet', (string) $absorbee);
    rr5Fusionner($this->ws, $gardee, $absorbee);
    expect(rr5Ou($this, $absorbee, $c))->toBe(AppartenanceCible::DEDANS);

    DB::table('companies')->where('id', $gardee)->update(['deleted_at' => now()]);
    expect(rr5Ou($this, $absorbee, $c))->toBe(AppartenanceCible::ILLISIBLE);
});

test('JJ-F3 personne cochée seule, sa ligne reportée sur son homonyme de la fiche gardée : encore dedans ; homonyme retiré ⇒ arrêt ; lien perdu ⇒ retenue', function () {
    $liste = rr5Liste($this->ws);
    [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] = rr5Deux($this, 'jj13');
    rr5Cible($this, 'liste', (string) $liste);
    rr5Homonymes($this->ws, $cGarde, $cAbsorbe);
    rr5Membre($this->ws, $liste, null, $cAbsorbe);
    rr5Membre($this->ws, $liste, F::fiche($this->ws, 'ZZ Autre membre'));
    rr5Fusionner($this->ws, $gardee, $absorbee);
    expect(DB::table('listes_manuelles_membres')->where('liste_id', $liste)->where('contact_id', $cGarde)->exists())->toBeTrue()
        ->and(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::DEDANS);

    DB::table('contacts')->where('id', $cAbsorbe)->update(['metadata' => '{}']); // fusion d'avant les liens entre homonymes
    expect(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::ILLISIBLE);
    DB::table('contacts')->where('id', $cAbsorbe)->update(['metadata' => json_encode([FusionFiches::CLE_HOMONYMES => [$cGarde]])]);

    DB::table('listes_manuelles_membres')->where('liste_id', $liste)->where('contact_id', $cGarde)->update(['retire_le' => now()]);
    expect(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::RETIREE);
});

test('JJ-F4 deux homonymes cochés puis fusionnés : retirer celui de la fiche gardée vaut pour l’autre, dont la ligne invisible reste active', function () {
    $liste = rr5Liste($this->ws);
    [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] = rr5Deux($this, 'jj14');
    rr5Cible($this, 'liste', (string) $liste);
    rr5Homonymes($this->ws, $cGarde, $cAbsorbe);
    rr5Membre($this->ws, $liste, null, $cGarde);
    rr5Membre($this->ws, $liste, null, $cAbsorbe);
    rr5Membre($this->ws, $liste, F::fiche($this->ws, 'ZZ Autre membre'));
    rr5Fusionner($this->ws, $gardee, $absorbee);
    expect(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::DEDANS);

    DB::table('listes_manuelles_membres')->where('liste_id', $liste)->where('contact_id', $cGarde)->update(['retire_le' => now()]);
    expect(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::RETIREE);
});

test('JJ-F5 fusions en chaîne A→B→C : la personne se suit d’homonyme en homonyme', function () {
    $liste = rr5Liste($this->ws);
    [[$b, $cB], [$a, $cA]] = rr5Deux($this, 'jj15');
    [[$c, $cC]] = rr5Deux($this, 'jj16');
    rr5Cible($this, 'liste', (string) $liste);
    rr5Homonymes($this->ws, $cA, $cB, $cC);
    rr5Membre($this->ws, $liste, null, $cA);
    rr5Fusionner($this->ws, $b, $a);
    rr5Fusionner($this->ws, $c, $b);

    expect(rr5Ou($this, $a, $cA))->toBe(AppartenanceCible::DEDANS);
});

test('JJ-F6 une fusion validée pendant le contrôle ne fait jamais arrêter : on retient', function () {
    $liste = rr5Liste($this->ws);
    [[$gardee], [$absorbee, $c]] = rr5Deux($this, 'jj17');
    rr5Cible($this, 'liste', (string) $liste);
    $m = rr5Membre($this->ws, $liste, $absorbee);
    rr5Membre($this->ws, $liste, F::fiche($this->ws, 'ZZ Autre membre'));
    DB::table('listes_manuelles_membres')->where('id', $m)->update(['retire_le' => now()]);
    expect(rr5Ou($this, $absorbee, $c))->toBe(AppartenanceCible::RETIREE);

    $fait = false;
    DB::beforeExecuting(function (string $sql) use (&$fait, $gardee, $absorbee): void {
        if (! $fait && str_contains($sql, 'listes_manuelles_membres')) {
            $fait = true;
            rr5Fusionner($this->ws, $gardee, $absorbee);
        }
    });
    expect(rr5Ou($this, $absorbee, $c))->toBe(AppartenanceCible::ILLISIBLE)->and($fait)->toBeTrue();
});

test('JJ-V cible entièrement vidée (liste, segment, étiquette) : on retient, on n’arrête personne', function (string $type) {
    $liste = rr5Liste($this->ws);
    F::tag($this->ws, 'zz-jj-vide');
    rr5Cible($this, $type, match ($type) {
        'liste' => (string) $liste, 'audience' => (string) rr5Segment($this->ws), default => 'zz-jj-vide'
    });
    [$e, , $ins] = rr5Inscrit($this, 'a@zz-jj18.example.test');
    DB::table('listes_manuelles_membres')->where('id', rr5Membre($this->ws, $liste, $e))->update(['retire_le' => now()]);

    ($this->seq)()->executer($this->ws, $this->lundi);

    expect(rr5Statut($ins))->toBe(['active', null])->and(rr5Messages($ins))->toBe(0);
})->with(['liste', 'audience', 'etiquette']);

test('JJ-S1 segment : état et membres lus dans la MÊME instruction, un recalcul ne s’intercale jamais', function () {
    [$e, $c] = rr5Inscrit($this, 'a@zz-jj19.example.test');
    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, [$e, $c]));
    $lues = [];
    DB::listen(function ($q) use (&$lues): void {
        if (preg_match('/audience_members|email_audiences|job_batches/', $q->sql)) {
            $lues[] = $q->sql;
        }
    });

    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::DEDANS)->and($lues)->toHaveCount(1)
        ->and($lues[0])->toContain('audience_members')->toContain('email_audiences')->toContain('refreshed_at');
});

test('JJ-S2 segment : la ligne qui porte la personne passée dans une autre entreprise vaut ; sans elle, arrêt', function () {
    [$e, $c] = rr5Inscrit($this, 'a@zz-jj20.example.test');
    $ailleurs = F::fiche($this->ws, 'ZZ Nouvelle entreprise');
    DB::table('contacts')->where('id', $c)->update(['company_id' => $ailleurs]);

    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, [$ailleurs, $c]));
    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::DEDANS);
    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, [$ailleurs, null]));
    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::RETIREE);
});

test('JJ-S3 segment recalculé après une fusion : il nomme l’homonyme de la fiche gardée, la personne absorbée n’est pas arrêtée', function () {
    [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] = rr5Deux($this, 'jj21');
    rr5Homonymes($this->ws, $cGarde, $cAbsorbe);
    rr5Fusionner($this->ws, $gardee, $absorbee);
    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, [$gardee, $cGarde]));
    expect(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::DEDANS);

    DB::table('contacts')->where('id', $cAbsorbe)->update(['metadata' => '{}']); // lien absent : on ne sait plus
    expect(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::ILLISIBLE);
});

test('JJ-A cible indisponible : un seul avertissement par campagne et par cycle, dit à l’écran de la campagne, puis effacé quand elle revient', function () {
    $segment = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ Segment', 'refreshed_at' => now()]);
    rr5Cible($this, 'audience', (string) $segment);
    $campagne = (string) DB::table('envoi_sequences')->where('id', $this->sid)->value('campagne_id');
    $blocage = fn (): ?array => app(RaisonBlocage::class)->pour($this->ws, DB::table('envoi_campagnes')->where('id', $campagne)->get()->all())[$campagne];
    foreach (['a', 'b', 'c'] as $n) {
        [$e, , $ins] = rr5Inscrit($this, "{$n}@zz-jj22{$n}.example.test");
        DB::table('audience_members')->insert(['workspace_id' => $this->ws, 'audience_id' => $segment, 'company_id' => $e]);
    }
    DB::table('envoi_domaines')->update(['achete_le' => now()->subYear()]);
    expect($blocage())->toBeNull();
    DB::table('email_audiences')->where('id', $segment)->update(['is_active' => false]); // une liste supprimée, elle, laisse partir (JJ-P3)
    $avis = [];
    Log::listen(function ($m) use (&$avis): void {
        if ($m->message === 'envoi.sequenceur_cible_indisponible') {
            $avis[] = $m->context['campagne_id'];
        }
    });

    $seq = ($this->seq)();
    expect($seq->executer($this->ws, $this->lundi))->toBe([Sequenceur::REPORTE => 3])->and($avis)->toBe([$campagne]);
    $dit = $blocage();
    expect($dit['code'])->toBe('cible_indisponible')->and($dit['message'])->toContain('Personne n’est arrêté')->toContain('Nouvel essai')
        ->and(mb_strlen($dit['message']))->toBeLessThanOrEqual(300);

    $this->lundi = $this->lundi->modify('+1 day');
    $seq->executer($this->ws, $this->lundi);
    expect($avis)->toHaveCount(2); // un nouveau cycle, un nouvel avertissement

    DB::table('email_audiences')->where('id', $segment)->update(['is_active' => true]);
    $this->lundi = $this->lundi->modify('+1 day');
    DB::table('envoi_domaines')->update(['dmarc_verifie_le' => $this->lundi->format('c'), 'spf_verifie_le' => $this->lundi->format('c'), 'dkim_verifie_le' => $this->lundi->format('c')]);
    expect(($this->seq)()->executer($this->ws, $this->lundi))->toBe([Sequenceur::ENVOYE => 3])->and($blocage())->toBeNull()
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('derniere_erreur'))->toBeNull();
});

// ── 2e relecture de la #1333 : le doute né d'une fusion ou de son annulation retient ─────────────────────────────

/** Annule la dernière fusion en cours de l'espace. */
function rr5Defusionner(string $ws): void
{
    app(FusionFiches::class)->annuler($ws, (int) DB::table('fusions_fiches')->where('workspace_id', $ws)->whereNull('annulee_at')->max('id'));
}

test('JJ-G1 segment : une fusion sans aucun retrait mêle une ligne « entreprise seule » et une ligne nommée, personne n’est arrêté', function (bool $seuleEstGardee) {
    [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] = rr5Deux($this, 'jj25');
    // Inscrit grâce à la ligne « entreprise seule » de sa fiche ; l'autre fiche a sa personne nommée.
    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, ...($seuleEstGardee ? [[$gardee, null], [$absorbee, $cAbsorbe]] : [[$absorbee, null], [$gardee, $cGarde]])));
    [$seule, $nommee] = $seuleEstGardee ? [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] : [[$absorbee, $cAbsorbe], [$gardee, $cGarde]];
    expect(rr5Ou($this, ...$seule))->toBe(AppartenanceCible::DEDANS);
    rr5Fusionner($this->ws, $gardee, $absorbee);

    expect(rr5Ou($this, ...$seule))->toBe(AppartenanceCible::ILLISIBLE)->and(rr5Ou($this, ...$nommee))->toBe(AppartenanceCible::DEDANS);
})->with(['la gardée est seule' => true, 'l’absorbée est seule' => false]);

test('JJ-G2 segment : fiche fusionnée dont aucune fiche n’est plus dans le segment, le retrait est certain', function () {
    [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] = rr5Deux($this, 'jj26');
    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, [F::fiche($this->ws, 'ZZ Autre membre'), null]));
    rr5Fusionner($this->ws, $gardee, $absorbee);

    expect(rr5Ou($this, $gardee, $cGarde))->toBe(AppartenanceCible::RETIREE)->and(rr5Ou($this, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::RETIREE);
});

test('JJ-G3 fusion annulée après l’inscription : la personne rendue à sa fiche est retenue, ni arrêtée ni servie par la fiche gardée', function (string $type, bool $gardeeReste) {
    [[$gardee], [$absorbee, $cAbsorbe]] = rr5Deux($this, 'jj27');
    $liste = rr5Liste($this->ws);
    $tag = F::tag($this->ws, 'zz-jj-annulee');
    rr5Cible($this, $type, $type === 'liste' ? (string) $liste : 'zz-jj-annulee');
    foreach ([$gardee, $absorbee, F::fiche($this->ws, 'ZZ Autre membre')] as $e) {
        rr5Membre($this->ws, $liste, $e);
        F::lier($this->ws, $e, $tag);
    }
    rr5Fusionner($this->ws, $gardee, $absorbee);
    expect(rr5Ou($this, $gardee, $cAbsorbe))->toBe(AppartenanceCible::DEDANS); // inscrite sous la fiche gardée
    rr5Defusionner($this->ws);
    expect((int) DB::table('contacts')->where('id', $cAbsorbe)->value('company_id'))->toBe($absorbee);

    $retiree = $gardeeReste ? $absorbee : $gardee;
    DB::table('listes_manuelles_membres')->where('liste_id', $liste)->where('company_id', $retiree)->update(['retire_le' => now()]);
    DB::table('company_tag')->where('tag_id', $tag)->where('company_id', $retiree)->delete();

    expect(rr5Ou($this, $gardee, $cAbsorbe))->toBe(AppartenanceCible::ILLISIBLE);
})->with(['liste', 'etiquette'])->with(['sa fiche est retirée' => true, 'la gardée est retirée' => false]);

test('JJ-G4 deux fusions en chaîne annulées : retenue aussi ; un changement d’entreprise, ou une fusion d’un autre espace, n’y fait rien', function () {
    [[$b], [$a, $cA]] = rr5Deux($this, 'jj28');
    [[$c, $cC]] = rr5Deux($this, 'jj29');
    rr5Cible($this, 'tous', 'tous');
    rr5Fusionner($this->ws, $b, $a);
    rr5Fusionner($this->ws, $c, $b);
    expect(rr5Ou($this, $c, $cA))->toBe(AppartenanceCible::DEDANS);
    rr5Defusionner($this->ws);
    rr5Defusionner($this->ws);
    expect(rr5Ou($this, $c, $cA))->toBe(AppartenanceCible::ILLISIBLE);

    $ailleurs = F::fiche($this->ws, 'ZZ Nouvelle entreprise');
    DB::table('contacts')->where('id', $cC)->update(['company_id' => $ailleurs]);
    DB::table('fusions_fiches')->insert(['workspace_id' => F::espace(), 'garde_id' => $c, 'absorbee_id' => $ailleurs, 'motif' => Rapprochement::NOM_CP,
        'mode' => FusionFiches::MODE_MANUEL, 'absorbee_supprimee_le' => now(), 'annulee_at' => now()]);
    expect(rr5Ou($this, $c, $cC))->toBe(AppartenanceCible::DEDANS);
});

test('JJ-G5 une seule personne retenue par un doute : l’écran la compte sans dire la cible indisponible ; un départ depuis la retenue efface la raison', function () {
    $segment = rr5Segment($this->ws);
    rr5Cible($this, 'audience', (string) $segment);
    [[$gardee, , $douteuse], [$absorbee, $cAbsorbe, $nommee]] = rr5Deux($this, 'jj30');
    DB::table('audience_members')->insert([
        ['workspace_id' => $this->ws, 'audience_id' => $segment, 'company_id' => $gardee, 'contact_id' => null],
        ['workspace_id' => $this->ws, 'audience_id' => $segment, 'company_id' => $absorbee, 'contact_id' => $cAbsorbe],
    ]);
    DB::table('envoi_domaines')->update(['achete_le' => now()->subYear()]);
    rr5Fusionner($this->ws, $gardee, $absorbee);

    ($this->seq)()->executer($this->ws, $this->lundi);

    expect(rr5Statut($douteuse))->toBe(['active', null])->and(rr5Messages($douteuse))->toBe(0)->and(rr5Statut($nommee))->toBe(['terminee', null]);
    $campagne = (string) DB::table('envoi_sequences')->where('id', $this->sid)->value('campagne_id');
    $blocage = function (string $depart) use ($campagne, $nommee): ?array {
        DB::table('envoi_messages')->where('inscription_id', $nommee)->update(['maj_le' => $this->lundi->modify($depart)->format('c')]);

        return app(RaisonBlocage::class)->pour($this->ws, DB::table('envoi_campagnes')->where('id', $campagne)->get()->all())[$campagne];
    };
    $dit = $blocage('-1 hour');
    expect($dit['code'])->toBe('cible_indisponible')->and($dit['message'])->toContain('1 personne')->toContain('fusion de fiches')->toContain('Personne n’est arrêté')
        ->not->toContain('indisponible ou vide')->and(mb_strlen($dit['message']))->toBeLessThanOrEqual(300);
    expect($blocage('+0 hour'))->toBeNull()->and($blocage('+1 hour'))->toBeNull();
});

/** Recalcul du segment : ses lignes remplacées, puis sa date posée. */
function rr5Recalculer(string $ws, int $segment, DateTimeInterface $le, array ...$lignes): void
{
    DB::table('audience_members')->where('audience_id', $segment)->delete();
    foreach ($lignes as [$e, $c]) {
        DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $segment, 'company_id' => $e, 'contact_id' => $c]);
    }
    DB::table('email_audiences')->where('id', $segment)->update(['refreshed_at' => $le]);
}

/** Doublon fusionné, segment recalculé sans la ligne de l'absorbée, puis fusion annulée : [segment, fiche, contact, ligne gardée]. */
function rr5Annulee(object $t, string $cle): array
{
    [[$gardee, $cGarde], [$absorbee, $cAbsorbe]] = rr5Deux($t, $cle);
    rr5Homonymes($t->ws, $cGarde, $cAbsorbe);
    $segment = rr5Segment($t->ws, [$gardee, $cGarde], [$absorbee, $cAbsorbe]);
    rr5Cible($t, 'audience', (string) $segment);
    expect(rr5Ou($t, $absorbee, $cAbsorbe))->toBe(AppartenanceCible::DEDANS);
    rr5Fusionner($t->ws, $gardee, $absorbee);
    rr5Recalculer($t->ws, $segment, now(), [$gardee, $cGarde]);
    rr5Defusionner($t->ws);

    return [$segment, $absorbee, $cAbsorbe, [$gardee, $cGarde]];
}

test('JJ-G6 segment calculé pendant une fusion ensuite annulée : on retient, puis dedans après recalcul', function () {
    [$segment, $e, $c, $autre] = rr5Annulee($this, 'jj31');
    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::ILLISIBLE);

    rr5Recalculer($this->ws, $segment, now(), $autre, [$e, $c]);
    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::DEDANS);
});

test('JJ-G7 absent d’un segment recalculé bien après l’annulation, ou sans aucune fusion : le retrait est certain', function () {
    [$segment, $e, $c, $autre] = rr5Annulee($this, 'jj32');
    rr5Recalculer($this->ws, $segment, now()->addHours(SuiviCalcul::ABANDON_HEURES - 1), $autre); // le calcul a pu commencer avant l'annulation
    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::ILLISIBLE);
    rr5Recalculer($this->ws, $segment, now()->addHours(SuiviCalcul::ABANDON_HEURES + 1), $autre);
    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::RETIREE);

    [$e2, $c2] = rr5Inscrit($this, 'a@zz-jj33.example.test');
    expect(rr5Ou($this, $e2, $c2))->toBe(AppartenanceCible::RETIREE);
});

test('JJ-G8 la lecture du journal des fusions échoue : on retient, et la transaction reste utilisable', function () {
    [$e, $c] = rr5Inscrit($this, 'a@zz-jj34.example.test');
    rr5Cible($this, 'audience', (string) rr5Segment($this->ws, [F::fiche($this->ws, 'ZZ Autre membre'), null]));
    $touche = false;
    DB::beforeExecuting(function (string $sql) use (&$touche): void {
        if (! $touche && str_contains($sql, 'annulee_at >=')) {
            $touche = true;
            DB::getPdo()->exec('SELECT 1/0');
        }
    });

    expect(rr5Ou($this, $e, $c))->toBe(AppartenanceCible::ILLISIBLE)->and($touche)->toBeTrue()
        ->and(DB::selectOne('SELECT 1 AS x')->x)->toBe(1);
});

test('JJ-F7 une fusion validée pendant un contrôle qui conclut « dedans » retient aussi', function () {
    $liste = rr5Liste($this->ws);
    [[$gardee], [$absorbee, $c]] = rr5Deux($this, 'jj35');
    rr5Cible($this, 'liste', (string) $liste);
    rr5Membre($this->ws, $liste, $absorbee);
    expect(rr5Ou($this, $absorbee, $c))->toBe(AppartenanceCible::DEDANS);

    $lectures = 0;
    $fait = false;
    // La fusion est validée APRÈS la lecture de la liste : juste avant que la famille soit relue.
    DB::beforeExecuting(function (string $sql) use (&$lectures, &$fait, $gardee, $absorbee): void {
        if (str_contains($sql, 'famille(demandee') && ++$lectures === 2) {
            $fait = true;
            rr5Fusionner($this->ws, $gardee, $absorbee);
        }
    });
    expect(rr5Ou($this, $absorbee, $c))->toBe(AppartenanceCible::ILLISIBLE)->and($fait)->toBeTrue();
});

test('JJ-E erreur ou délai SQL au contrôle du départ : l’inscription reste active, aucun appel au serveur pour elle, les autres campagnes continuent', function (string $panne) {
    $enPanne = rr5Liste($this->ws);
    rr5Cible($this, 'liste', (string) $enPanne);
    [$e1, , $ins1] = rr5Inscrit($this, 'a@zz-jj23.example.test');
    rr5Membre($this->ws, $enPanne, $e1);
    $saine = rr5Liste($this->ws);
    rr5Cible($this, 'liste', (string) $saine);
    [$e2, , $ins2] = rr5Inscrit($this, 'b@zz-jj24.example.test');
    rr5Membre($this->ws, $saine, $e2);
    $touche = 0;
    DB::beforeExecuting(function (string $sql, array $liaisons) use ($enPanne, $panne, &$touche): void {
        if (str_contains($sql, 'listes_manuelles') && in_array($enPanne, $liaisons, true)) {
            $touche++;
            DB::getPdo()->exec($panne); // vraie erreur de la base, dans la transaction du départ
        }
    });

    $bilan = ($this->seq)()->executer($this->ws, $this->lundi);

    expect($touche)->toBe(1)->and($bilan)->toEqualCanonicalizing([Sequenceur::ERREUR => 1, Sequenceur::ENVOYE => 1])
        ->and(rr5Statut($ins1))->toBe(['active', null])->and(rr5Messages($ins1))->toBe(0)
        ->and(rr5Statut($ins2))->toBe(['terminee', null])->and($this->faux->appels)->toBe(1);
})->with(['erreur' => 'SELECT 1/0', 'délai dépassé' => "SET LOCAL statement_timeout = '20ms'; SELECT pg_sleep(1)"]);
