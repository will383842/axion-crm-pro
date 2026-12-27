<?php

use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\LienCampagneSequence;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

/*
 * Une campagne part d'UN SEUL domaine, celui de ses boîtes. Vraies classes, sous le rôle applicatif (RLS) ; seul le serveur d'envoi est
 * simulé. Données fictives en `example.test`, aucun envoi réel.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const UD_A = 'zz-un-a.example.test';
const UD_B = 'zz-un-b.example.test';
const UD_R = 'zz-un-reseau.example.test';

beforeEach(function () {
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->maintenant = $this->lundi;
    config([
        'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('e', 40),
        'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.desinscription_par_domaine' => true, 'envoi.desinscription_prefixe' => 'lien',
        'envoi.liens.domaines_clients' => [],
    ]);
    $this->ws = udEspace($this->lundi);
    $this->recu = new ServeurEspion(fn (MessageAEnvoyer $m) => ResultatInjection::accepte('sim-' . $m->cleIdempotence));
});

afterEach(fn () => WorkspaceContext::clear());

/** Deux domaines de prospection (A d'abord) et un domaine du réseau, chacun avec sa boîte. */
function udEspace(DateTimeImmutable $lundi): string
{
    $ws = AuteurRegistre::espace('zz-un');
    FonctionsEspace::regler($ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($ws, 'test-un');
    WorkspaceContext::set($ws);
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
    foreach ([UD_A => 'prospection', UD_B => 'prospection', UD_R => 'reseau'] as $nom => $flux) {
        udDomaine($ws, $nom, $flux, $lundi);
    }

    return $ws;
}

function udDomaine(string $ws, string $nom, string $flux, DateTimeImmutable $jour): void
{
    $j = $jour->format('c');
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'dmarc_verifie_le' => $j, 'spf_verifie_le' => $j, 'dkim_verifie_le' => $j, 'flux' => $flux]);
    udBoite($ws, 'contact@' . $nom);
}

function udBoite(string $ws, string $adresse): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => $adresse, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);

    return $id;
}

function udBoiteDe(string $domaine, ?string $ws = null): string
{
    return (string) DB::table('envoi_boites')->where('workspace_id', $ws ?? test()->ws)->where('adresse', 'contact@' . $domaine)->value('id');
}

function udApp(Closure $f): mixed
{
    WorkspaceContext::set(test()->ws);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Campagne « programmee » reliée à sa séquence de deux messages, avec ces boîtes. */
function udSequence(array $boites): string
{
    $campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $campagne, 'workspace_id' => test()->ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous']),
        'boites' => '{' . implode(',', $boites) . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => $s, 'version' => ++$v]);
    }

    ['sequence' => $sequence, 'version' => $v] = LienCampagneSequence::poser(DB::connection(), test()->ws, $campagne, $v, 2);
    // Née en pause : la reprise exige une préparation terminée et une campagne en cours.
    DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $campagne, 'workspace_id' => test()->ws, 'sequence_id' => $sequence]);
    DB::table('envoi_campagnes_materialisations')->where('campagne_id', $campagne)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => json_encode(['inscrits' => 1, 'membres' => 1, 'retenus' => 1])]);
    DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => 'en_cours', 'version' => ++$v]);
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => test()->ws, 'sequence_id' => $sequence, 'geste' => 'reprise', 'auteur' => 'test', 'cree_le' => now()->addSecond()]);

    return $sequence;
}

/** @return array{0: string, 1: string} inscription, adresse */
function udInscrire(string $sequence, ?string $email = null): array
{
    $t = test();
    $email ??= 'p-' . Str::lower(Str::random(8)) . '@prospect.example.test';
    $avant = $t->lundi->modify('-3 days')->format('c');
    $e = F::fiche($t->ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $avant]);
    F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
    $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Fictif-' . Str::random(6), 'email' => $email,
        'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);

    return [(new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $sequence, $contact, $t->lundi), $email];
}

function udSequenceur(): Sequenceur
{
    $t = test();
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(['dmarc_verifie_le' => $t->maintenant->format('c'), 'spf_verifie_le' => $t->maintenant->format('c'), 'dkim_verifie_le' => $t->maintenant->format('c')]);
    $p = new PasserelleLocale($t->recu, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current());

    return app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $p, new LecteurFicheDb, 'prospection');
}

function udTraiter(string $ins): string
{
    return udApp(fn () => udSequenceur()->traiter(test()->ws, $ins, test()->maintenant));
}

function udEtat(string $ins): object
{
    return DB::table('envoi_inscriptions')->where('id', $ins)->sole();
}

/** Plus tard : toutes les échéances actives sont rendues dues à `$this->maintenant`. */
function udRendreDue(string $ins): void
{
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => test()->maintenant->format('c')]);
}

/** Tout ce que porte un message parti doit nommer le domaine attendu, et lui seul. */
function udToutSurLeDomaine(MessageAEnvoyer $m, string $domaine): void
{
    $autres = array_values(array_diff([UD_A, UD_B, UD_R], [$domaine]));
    $texte = quoted_printable_decode($m->corps);
    expect($m->expediteur)->toBe('contact@' . $domaine)
        ->and($m->cheminRetour)->toEndWith('@bounce.' . $domaine)
        ->and($m->corps)->toMatch('/^Message-ID: <[^@>]+@' . preg_quote($domaine, '/') . '>/mi')
        ->and($m->corps)->toMatch('/^From: .*contact@' . preg_quote($domaine, '/') . '/mi')
        ->and($texte)->toContain('ZZ Expediteur SAS')
        ->and($texte)->toContain('https://lien.' . $domaine . '/desinscription/');
    foreach ($autres as $autre) {
        expect($texte)->not->toContain($autre);
    }
}

it('deux_campagnes_deux_domaines_tout_porte_le_bon_domaine', function () {
    [$a] = udInscrire(udSequence([udBoiteDe(UD_A)]));
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]));

    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE)->and(udTraiter($b))->toBe(Sequenceur::ENVOYE)
        ->and($this->recu->recus)->toHaveCount(2);
    udToutSurLeDomaine($this->recu->recus[0], UD_A);
    udToutSurLeDomaine($this->recu->recus[1], UD_B);
    expect(udEtat($b)->boite_id)->toBe(udBoiteDe(UD_B));
});

it('relance_part_du_meme_domaine_que_le_premier_message', function () {
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]));
    expect(udTraiter($b))->toBe(Sequenceur::ENVOYE);
    $this->maintenant = $this->lundi->modify('+3 days');
    udRendreDue($b);

    expect(udTraiter($b))->toBe(Sequenceur::ENVOYE)->and($this->recu->recus)->toHaveCount(2);
    udToutSurLeDomaine($this->recu->recus[1], UD_B);
});

it('reprise_apres_coupure_meme_identifiant_un_seul_depart', function () {
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]));
    expect(udTraiter($b))->toBe(Sequenceur::ENVOYE);
    $avant = DB::table('envoi_messages')->where('inscription_id', $b)->sole();
    // Coupure après le départ, avant la conclusion : la ligne est restée « reserve ».
    DB::table('envoi_messages')->where('inscription_id', $b)->update(['statut' => 'reserve', 'id_injection' => null, 'maj_le' => $this->lundi->modify('-3 hours')->format('c')]);
    DB::table('envoi_inscriptions')->where('id', $b)->update(['statut' => 'active', 'etape_courante' => 1, 'prochaine_echeance' => $this->lundi->format('c')]);

    expect(udTraiter($b))->toBe(Sequenceur::ENVOYE)->and($this->recu->appels)->toBe(1);
    $apres = DB::table('envoi_messages')->where('inscription_id', $b)->sole();
    expect($apres->statut)->toBe('envoye')->and($apres->message_id)->toBe($avant->message_id)->and($apres->message_id)->toContain('@' . UD_B)
        ->and($apres->id_injection)->toBe($avant->id_injection);
});

it('deux_ouvriers_en_meme_temps_un_seul_depart', function () {
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]));
    $second = null;
    $this->recu = new ServeurEspion(function () use (&$second, $b) {
        $second = udSequenceur()->traiter($this->ws, $b, $this->maintenant); // un autre ouvrier passe pendant le réseau

        return ResultatInjection::accepte('sim-1');
    });

    expect(udTraiter($b))->toBe(Sequenceur::ENVOYE)->and($second)->not->toBe(Sequenceur::ENVOYE)->and($this->recu->appels)->toBe(1);
    udToutSurLeDomaine($this->recu->recus[0], UD_B);
});

it('domaine_en_pause_report_sans_compteur_l_autre_campagne_continue', function () {
    [$a] = udInscrire(udSequence([udBoiteDe(UD_A)]));
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]));
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_B)->update(['liste_noire' => true]);

    udApp(fn () => udSequenceur()->executer($this->ws, $this->maintenant));
    for ($i = 1; $i < 15; $i++) {
        udRendreDue($b);
        udApp(fn () => udSequenceur()->executer($this->ws, $this->maintenant));
    }

    expect(udEtat($b)->statut)->toBe('active')->and((int) udEtat($b)->reports)->toBe(0)->and($this->recu->appels)->toBe(1);
    udToutSurLeDomaine($this->recu->recus[0], UD_A);
});

it('domaine_de_la_campagne_retire_du_flux_attend_sans_compteur', function (string $cas) {
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]));
    match ($cas) {
        'reserve' => config(['envoi.liens.domaines_clients' => [UD_B]]),
        'reseau' => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_B)->update(['flux' => 'reseau']),
        'sans flux' => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_B)->update(['flux' => null]),
        'boite suspendue' => DB::table('envoi_boites')->where('id', udBoiteDe(UD_B))->update(['etat' => 'en_pause', 'pause_motif' => 'suspension_manuelle', 'pause_le' => now()]),
    };

    for ($i = 0; $i < 12; $i++) {
        udRendreDue($b);
        udTraiter($b);
    }

    expect(udEtat($b)->statut)->toBe('active')->and((int) udEtat($b)->reports)->toBe(0)->and($this->recu->appels)->toBe(0);
})->with(['reserve', 'reseau', 'sans flux', 'boite suspendue']);

it('premier_domaine_change_le_fil_garde_le_sien', function () {
    // A n'a pas de boîte active au premier départ : le premier domaine prêt est B.
    $boiteA = udBoiteDe(UD_A);
    DB::table('envoi_boites')->where('id', $boiteA)->update(['etat' => 'en_pause', 'pause_motif' => 'suspension_manuelle', 'pause_le' => now()]);
    [$a] = udInscrire(udSequence([])); // aucune boîte choisie
    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE);
    udToutSurLeDomaine($this->recu->recus[0], UD_B);
    DB::table('envoi_boites')->where('id', $boiteA)->update(['etat' => 'active', 'pause_motif' => null, 'pause_le' => null]); // le premier prêt redevient A
    $this->maintenant = $this->lundi->modify('+3 days');
    udRendreDue($a);

    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE)->and($this->recu->recus)->toHaveCount(2);
    udToutSurLeDomaine($this->recu->recus[1], UD_B);
});

it('fil_fige_sur_un_domaine_sorti_de_la_prospection_attend', function () {
    [$a] = udInscrire(udSequence([]));
    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_A)->update(['flux' => 'lettre']); // le premier prêt devient B
    $this->maintenant = $this->lundi->modify('+3 days');
    udRendreDue($a);

    expect(udTraiter($a))->toBe(Sequenceur::REPORTE)->and($this->recu->appels)->toBe(1)->and((int) udEtat($a)->reports)->toBe(0);
});

it('stop_recu_sur_un_domaine_rien_ne_part_d_un_autre', function () {
    $email = 'stop@prospect.example.test';
    [$a] = udInscrire(udSequence([udBoiteDe(UD_A)]), $email);
    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE);
    DB::table('envoi_inscriptions')->where('id', $a)->update(['statut' => 'terminee']);
    ListeSuppression::inscrire($email, ListeSuppression::MANUEL, 'test');
    $b = (string) Str::uuid();
    $copie = (array) udEtat($a);
    DB::table('envoi_inscriptions')->insert(['id' => $b, 'sequence_id' => udSequence([udBoiteDe(UD_B)]), 'statut' => 'active', 'boite_id' => null, 'fil_references' => null,
        'etape_courante' => 1, 'prochaine_echeance' => $this->lundi->format('c')] + $copie);

    udTraiter($b);
    expect($this->recu->appels)->toBe(1)->and(udEtat($b)->statut)->toBe('arretee');
});

it('opposition_prime_sur_un_domaine_de_campagne_indisponible', function () {
    $email = 'stop2@prospect.example.test';
    [$b] = udInscrire(udSequence([udBoiteDe(UD_B)]), $email);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_B)->update(['liste_noire' => true]);
    ListeSuppression::inscrire($email, ListeSuppression::MANUEL, 'test');

    udTraiter($b);
    expect(udEtat($b)->statut)->toBe('arretee')->and($this->recu->appels)->toBe(0);
});

it('sans_boite_choisie_comportement_inchange', function () {
    [$a] = udInscrire(udSequence([]));
    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE);
    udToutSurLeDomaine($this->recu->recus[0], UD_A);

    // Domaine listé : sans boîte choisie, le report reste compté, comme avant ce lot.
    [$c] = udInscrire(udSequence([]));
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_A)->update(['liste_noire' => true]);
    udTraiter($c);
    expect((int) udEtat($c)->reports)->toBe(1);
});

it('campagne_sans_boite_les_suivants_gardent_le_domaine_du_premier_et_attendent_sans_compteur', function (string $cas) {
    $sequence = udSequence([]); // aucune boîte choisie
    [$a] = udInscrire($sequence);
    [$b] = udInscrire($sequence);
    expect(udTraiter($a))->toBe(Sequenceur::ENVOYE);
    udToutSurLeDomaine($this->recu->recus[0], UD_A);
    match ($cas) {
        'boite suspendue' => DB::table('envoi_boites')->where('id', udBoiteDe(UD_A))->update(['etat' => 'en_pause', 'pause_motif' => 'suspension_manuelle', 'pause_le' => now()]),
        'liste noire' => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_A)->update(['liste_noire' => true]),
        'sans flux' => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', UD_A)->update(['flux' => null]),
    };

    for ($i = 0; $i < 12; $i++) {
        udRendreDue($b);
        udTraiter($b);
    }

    expect(udEtat($b)->statut)->toBe('active')->and((int) udEtat($b)->reports)->toBe(0)->and($this->recu->appels)->toBe(1);
})->with(['boite suspendue', 'liste noire', 'sans flux']);

// ── à la validation et à la préparation ─────────────────────────────────────

/** @return array{0: string, 1: object} campagne « programmee » sans lien, avec ces boîtes */
function udProgrammee(array $boites, array $contenu = []): array
{
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer(test()->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => '1', 'libelle' => 'L'], $boites, 1, ['contenu' => $contenu, 'etapes_faites' => []], 'le fondateur');
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'a_valider', 'version' => 2]);
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);

    return [$id, $depot->lire(test()->ws, $id)];
}

function udPreparer(string $id): string
{
    MaterialisationCampagne::$niveauTolere = 1;
    try {
        (new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class)))->materialiser(test()->ws, $id, test()->lundi);
    } catch (MaterialisationRefusee $e) {
        return $e->motif;
    } finally {
        MaterialisationCampagne::$niveauTolere = 0;
    }

    return 'preparee';
}

function udControleBoites(object $campagne): array
{
    return array_column(app(AssistantCreation::class)->controles(test()->ws, $campagne)['controles'], null, 'code')['boites_pretes'];
}

function udRefusee(array $boites, string $motif): void
{
    [$id, $c] = udProgrammee($boites);
    expect(udControleBoites($c)['etat'])->toBe('bloquant')->and(udControleBoites($c)['detail'])->toBe(RaisonBlocage::messagePreparation($motif))
        ->and(udPreparer($id))->toBe($motif)
        ->and(app(RaisonBlocage::class)->pour(test()->ws, [$c])[$id])->toBe(['code' => 'preparation_bloquee', 'message' => RaisonBlocage::messagePreparation($motif)])
        ->and(DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->exists())->toBeFalse();
}

it('boites_de_deux_domaines_refusees_a_la_validation_et_a_la_preparation', function () {
    udRefusee([udBoiteDe(UD_A), udBoiteDe(UD_B)], 'boites_plusieurs_domaines');
    udRefusee([udBoiteDe(UD_A), (string) Str::uuid()], 'boites_introuvables');
});

it('boite_d_un_domaine_reseau_ou_reserve_refusee', function () {
    udRefusee([udBoiteDe(UD_R)], 'boites_domaine_non_prospection');
    udRefusee([udBoite($this->ws, 'x@zz-inconnu.example.test')], 'boites_domaine_non_prospection');
    config(['envoi.liens.domaines_clients' => [UD_B]]);
    udRefusee([udBoiteDe(UD_B)], 'boites_domaine_reserve');
});

it('boites_d_un_seul_domaine_de_prospection_acceptees', function () {
    [, $c] = udProgrammee([udBoiteDe(UD_B), udBoite($this->ws, 'second@' . UD_B)]);
    expect(udControleBoites($c)['etat'])->toBe('ok')->and(RaisonBlocage::reglageNonApplique($c))->toBeFalse();
});

it('plafond_saisi_toujours_refuse', function () {
    [$id, $c] = udProgrammee([udBoiteDe(UD_A)], ['plafond_jour' => 10]);
    expect(RaisonBlocage::reglageNonApplique($c))->toBeTrue()->and(udPreparer($id))->toBe('reglage_non_applique');
});
