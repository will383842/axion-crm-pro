<?php

use App\Crm\Campagnes\Segments;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Reglages\DepotReglages;
use App\Socle\Espace\FonctionsEspace;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * Lot B8-A (préfixe rbl) — champ `blocage` de la liste et de la fiche (« bloquée, pourquoi »). LECTURE SEULE.
 * Chaque test est joué SOUS LE RÔLE APPLICATIF (pgsql_app, RLS, WorkspaceContext) ET SOUS LE PROPRIÉTAIRE. Données fictives seulement.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const RBL_MODES = ['app', 'proprio'];

function rblEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Rbl', 'slug' => 'rbl-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/**
 * Campagne fictive par le chemin légal. $mat : null (aucune ligne) | 'en_cours' | 'terminee:N' | 'bloquee:motif'.
 * $statut : brouillon, programmee, en_cours, en_pause, terminee, arretee (les trois derniers exigent une préparation terminée).
 *
 * @return array{string, string} campagne, séquence ('' si brouillon)
 */
function rblCampagne(string $ws, string $statut = 'programmee', ?string $mat = null, bool $boites = false, bool $plafond = false, string $dernierGeste = 'pause'): array
{
    $id = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'liste', 'reference' => 'liste-fictive', 'libelle' => 'Liste fictive']),
        'boites' => $boites ? '{' . (string) Str::uuid() . '}' : '{}', 'nb_etapes' => 2,
        'saisie' => json_encode(['objet' => 'Bonjour', 'contenu' => $plafond ? ['plafond_jour' => 50] : []]), 'cree_par' => 'responsable']);
    if ($statut === 'brouillon') {
        return [$id, ''];
    }
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $s, 'version' => ++$v]);
    }
    $seq = LienCampagneSequence::poser(DB::connection(), $ws, $id, $v, 2);
    $v = $seq['version'];
    $suite = ['programmee' => [], 'en_cours' => ['en_cours'], 'en_pause' => ['en_cours', 'en_pause'], 'terminee' => ['en_cours', 'terminee'], 'arretee' => ['arretee']][$statut];
    if ($suite !== [] && $suite[0] === 'en_cours') {
        $mat ??= 'terminee:1';
    }
    if ($mat !== null) {
        DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq['sequence']]);
        [$etat, $arg] = array_pad(explode(':', $mat, 2), 2, null);
        if ($etat === 'terminee') {
            DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => json_encode(['inscrits' => (int) $arg, 'membres' => (int) $arg, 'retenus' => (int) $arg])]);
        } elseif ($etat === 'bloquee') {
            DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->update(['etat' => 'bloquee', 'motif' => $arg]);
        }
    }
    foreach ($suite as $s) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $s, 'version' => ++$v]);
    }
    if ($statut === 'en_cours') {   // une campagne en cours a, en règle générale, une séquence relancée (dernier geste « reprise »)
        DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $ws, 'sequence_id' => $seq['sequence'], 'geste' => 'reprise', 'auteur' => 'test']);
        if ($dernierGeste === 'pause') {
            DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $ws, 'sequence_id' => $seq['sequence'], 'geste' => 'pause', 'auteur' => 'test', 'cree_le' => now()->addSecond()]);
        }
    }

    return [$id, $seq['sequence']];
}

function rblSous(string $mode, string $ws, Closure $f): mixed
{
    if ($mode === 'proprio') {
        return $f();
    }
    WorkspaceContext::set($ws);
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Le blocage vu par la fiche ET par la liste (les deux doivent s'accorder). */
function rblVu(string $mode, string $ws, string $id): array
{
    return rblSous($mode, $ws, function () use ($ws, $id): array {
        $l = new LectureCampagnes;
        $c = $l->fiche($ws, $id)['campagne'];
        $fiche = array_key_exists('blocage', $c) ? $c['blocage'] : 'absent';
        $c = collect($l->liste($ws, null, null, 1, 100)['data'])->firstWhere('id', $id);
        $liste = array_key_exists('blocage', $c) ? $c['blocage'] : 'absent';

        return [$fiche, $liste];
    });
}

test('rbl 1 un cas par code : code et message exacts, fiche et liste accordées', function () {
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        $cas = [
            'reglage_non_applique' => rblCampagne($ws, 'programmee', null, false, true)[0],
            'preparation_bloquee' => rblCampagne($ws, 'programmee', 'bloquee:cible_introuvable')[0],
            'aucun_destinataire' => rblCampagne($ws, 'programmee', 'terminee:0')[0],
            'sequence_en_pause' => rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'pause')[0],
        ];
        $messages = [
            'reglage_non_applique' => 'Plafond par jour saisi : l’envoi ne sait pas encore l’appliquer. Renvoyez la campagne à valider et recréez-la sans lui.',
            'preparation_bloquee' => 'La cible de la campagne est introuvable : choisissez une autre cible.',
            'aucun_destinataire' => 'La préparation est terminée mais aucun destinataire n’est retenu : élargissez la cible.',
            'sequence_en_pause' => 'La séquence de la campagne est en pause : reprenez la campagne pour relancer les envois.',
        ];
        foreach ($cas as $code => $id) {
            expect(rblVu($mode, $ws, $id))->toBe([['code' => $code, 'message' => $messages[$code]], ['code' => $code, 'message' => $messages[$code]]], "$mode $code");
        }
        // Freins : une campagne propre (en cours, séquence relancée), puis arrêt général, puis pause automatique.
        [$propre] = rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'reprise');
        expect(rblVu($mode, $ws, $propre))->toBe([null, null], $mode);
        app(DepotSocle::class)->armerToutArreter($ws, 'test');
        expect(rblVu($mode, $ws, $propre)[0]['code'])->toBe('frein_arret_general')->and(rblVu($mode, $ws, $propre)[1]['code'])->toBe('frein_arret_general');
        app(DepotSocle::class)->leverToutArreter($ws, 'test');
        app(DepotChauffe::class)->ouvrirPause($ws, 'plaintes', null, new DateTimeImmutable('now'), 24);
        expect(rblVu($mode, $ws, $propre)[0]['code'])->toBe('frein_pause_automatique')->and(rblVu($mode, $ws, $propre)[1]['code'])->toBe('frein_pause_automatique');
    }
});

test('rbl 1b les motifs de la base ont un message sans code ; motif inconnu ou absent = phrase générique ; préparation en cours, ni bloquée ni vide', function () {
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        foreach (['jours_non_applicables', 'objet_b_non_applicable', 'etapes_invalides', 'sequence_incoherente', 'cible_introuvable', 'espace_non_emetteur'] as $motif) {
            [$f] = rblVu($mode, $ws, rblCampagne($ws, 'programmee', "bloquee:$motif")[0]);
            expect($f['code'])->toBe('preparation_bloquee')->and($f['message'])->not->toBe(RaisonBlocage::messagePreparation('inconnu'))
                ->and($f['message'])->not->toContain($motif)->and($f['message'])->not->toContain('_');
        }
        expect(rblVu($mode, $ws, rblCampagne($ws, 'programmee', 'en_cours')[0]))->toBe([null, null], $mode);
    }
    foreach (['cible_non_supportee', 'population_non_ouverte', 'filtre_origine_inactif'] as $motif) {
        expect(RaisonBlocage::messagePreparation($motif))->not->toBe(RaisonBlocage::messagePreparation('inconnu'))->and(RaisonBlocage::messagePreparation($motif))->not->toContain('_');
    }
    expect(RaisonBlocage::messagePreparation('motif_inconnu'))->toBe('La préparation de la campagne est bloquée.')->and(RaisonBlocage::messagePreparation(null))->toBe('La préparation de la campagne est bloquée.');
});

test('rbl 1c statuts hors programmee/en_cours/en_pause : null, même sous frein et avec boîtes', function () {
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        $ids = [rblCampagne($ws, 'brouillon', null, true)[0], rblCampagne($ws, 'terminee')[0], rblCampagne($ws, 'arretee', null, true)[0]];
        app(DepotSocle::class)->armerToutArreter($ws, 'test');
        foreach ($ids as $id) {
            expect(rblVu($mode, $ws, $id))->toBe([null, null], $mode);
        }
    }
});

test('rbl 2 SANS ligne de matérialisation, plafond saisi ⇒ reglage_non_applique, boîte introuvable ⇒ preparation_bloquee : présents dans la fiche ET la liste', function () {
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        foreach (['reglage_non_applique' => rblCampagne($ws, 'programmee', null, false, true)[0], 'preparation_bloquee' => rblCampagne($ws, 'programmee', null, true, false)[0]] as $code => $id) {
            expect(DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->exists())->toBeFalse();
            [$f, $l] = rblVu($mode, $ws, $id);
            expect($f['code'])->toBe($code)->and($l['code'])->toBe($code);
        }
    }
});

test('rbl 3 priorité : plafond + préparation bloquée ⇒ reglage_non_applique ; plafond + frein ⇒ reglage_non_applique', function () {
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        $id = rblCampagne($ws, 'programmee', 'bloquee:etapes_invalides', false, true)[0];
        app(DepotSocle::class)->armerToutArreter($ws, 'test');
        expect(rblVu($mode, $ws, $id)[0]['code'])->toBe('reglage_non_applique')->and(rblVu($mode, $ws, $id)[1]['code'])->toBe('reglage_non_applique');
        $sans = rblCampagne($ws, 'programmee', 'bloquee:etapes_invalides')[0];   // préparation bloquée avant le frein
        expect(rblVu($mode, $ws, $sans)[0]['code'])->toBe('preparation_bloquee');
    }
});

test('rbl 4 liste : nombre de requêtes constant (5 ou 25 campagnes), blocage ≤ 5 requêtes', function () {
    $journal = new ArrayObject;   // un seul écouteur pour tout le test (un écouteur ne se retire pas)
    DB::listen(function ($q) use ($journal): void {
        if (! preg_match('/^(SELECT set_config|SET LOCAL ROLE|RESET ROLE)/', $q->sql)) {   // seules les lectures de données comptent
            $journal[] = substr($q->sql, 0, 70);
        }
    });
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        $compter = function (int $n) use ($mode, $ws, $journal): int {
            while (DB::table('envoi_campagnes')->where('workspace_id', $ws)->count() < $n) {
                $i = DB::table('envoi_campagnes')->where('workspace_id', $ws)->count();
                $mats = [null, 'bloquee:cible_introuvable', 'terminee:0', 'en_cours'];
                match ($i % 5) {
                    0 => rblCampagne($ws, 'programmee', $mats[$i % 4], $i % 2 === 0),
                    1 => rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'pause'),
                    2 => rblCampagne($ws, 'en_pause', 'terminee:1'),
                    3 => rblCampagne($ws, 'terminee'),
                    default => rblCampagne($ws, 'brouillon'),
                };
            }
            $avant = count($journal);
            rblSous($mode, $ws, fn () => (new LectureCampagnes)->liste($ws, null, null, 1, 100));

            return count($journal) - $avant;
        };
        $petit = $compter(5);
        $grand = $compter(25);
        expect($grand)->toBe($petit, "$mode : requêtes indépendantes de la taille de page");
        $lignes = DB::table('envoi_campagnes')->where('workspace_id', $ws)->get()->all();
        $avant = count($journal);
        rblSous($mode, $ws, fn () => WorkspaceContext::run($ws, fn () => (new RaisonBlocage)->pour($ws, $lignes)));
        $vus = array_slice($journal->getArrayCopy(), $avant);
        $requetes = count($vus);
        expect($requetes)->toBeLessThanOrEqual(5, implode(' ## ', $vus));
    }
});

test('rbl 5 cloisonnement : frein armé dans l\'espace B ⇒ aucune campagne de A marquée ; une pause de B non plus', function () {
    foreach (RBL_MODES as $mode) {
        $a = rblEspace();
        $b = rblEspace();
        [$ca] = rblCampagne($a, 'en_cours', 'terminee:1', false, false, 'reprise');
        [$cb] = rblCampagne($b, 'en_cours', 'terminee:1', false, false, 'reprise');
        app(DepotSocle::class)->armerToutArreter($b, 'test');
        app(DepotChauffe::class)->ouvrirPause($b, 'plaintes', null, new DateTimeImmutable('now'), 24);
        expect(rblVu($mode, $a, $ca))->toBe([null, null], $mode)->and(rblVu($mode, $b, $cb)[0]['code'])->toBe('frein_arret_general');
        // IDOR : la fiche d'une campagne d'un autre espace reste introuvable, la liste de A ne montre rien de B.
        expect(fn () => rblSous($mode, $a, fn () => (new LectureCampagnes)->fiche($a, $cb)))->toThrow(CampagneRefusee::class);
        $ids = rblSous($mode, $a, fn () => array_column((new LectureCampagnes)->liste($a, null, null, 1, 100)['data'], 'id'));
        expect($ids)->toBe([$ca]);
    }
});

test('rbl 6 contrat : fiche et liste conformes à CampagneSuivi (blocage nul ou {code, message})', function () {
    foreach (RBL_MODES as $mode) {
        $ws = rblEspace();
        rblCampagne($ws, 'programmee', null, true);
        rblCampagne($ws, 'brouillon');
        $r = rblSous($mode, $ws, fn () => (new LectureCampagnes)->liste($ws, null, null, 1, 100)['data']);
        expect($r)->toHaveCount(2);
        foreach ($r as $c) {
            expect(array_key_exists('blocage', $c))->toBeTrue()->and(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $c))->toBe([]);
        }
        $fiche = rblSous($mode, $ws, fn () => (new LectureCampagnes)->fiche($ws, $r[0]['id'])['campagne']);
        expect(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $fiche))->toBe([]);
        // Le contrat REFUSE un blocage mal formé (le champ est bien décrit).
        expect(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', ['blocage' => ['code' => 3]] + $fiche))->not->toBe([]);
    }
});

test('rbl 7 prédicat partagé : MaterialisationCampagne appelle RaisonBlocage::reglageNonApplique et n\'en recopie pas le test', function () {
    $src = (string) file_get_contents(base_path('app/Envoi/Campagnes/MaterialisationCampagne.php'));
    expect($src)->toContain('RaisonBlocage::reglageNonApplique')->and($src)->not->toContain("['plafond_jour']");
});

test('rbl 8 lecture seule : lire ne change aucune ligne (campagnes, matérialisations, gestes, pauses)', function () {
    $ws = rblEspace();
    rblCampagne($ws, 'en_cours', 'terminee:1', true);
    $avant = fn () => [DB::table('envoi_campagnes')->count(), DB::table('envoi_campagnes')->max('maj_le'), DB::table('envoi_campagnes_materialisations')->count(), DB::table('envoi_sequences_gestes')->count(), DB::table('envoi_pauses')->count()];
    $etat = $avant();
    (new LectureCampagnes)->liste($ws, null, null, 1, 100);
    expect($avant())->toBe($etat);
});

/* ───────── Recette D4 : domaine trop récent, reports de la passerelle, autre raison ───────── */

function rblDomaine(string $ws, string $acheteLe): void
{
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'rbl.example.test', 'achete_le' => $acheteLe, 'flux' => 'prospection']);
    DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'boite@rbl.example.test', 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => 'rbl.example.test', 'controle_le' => now()->format('c'), 'pret' => true, 'pause' => false]);
    rblIdentite($ws); // sans identité complète, aucun message n'atteint la porte : il ne pourrait pas être reporté
}

/** Une inscription active de la séquence dont le message courant est reporté (ou parti) pour ce motif. */
function rblMessage(string $ws, string $seq, string $statut, ?string $motif, string $le): void
{
    $id = (string) Str::uuid();
    DB::statement('SET session_replication_role = replica');
    DB::table('envoi_inscriptions')->insert(['id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => random_int(1, 999999), 'entreprise_id' => 1,
        'empreinte_adresse' => hash('sha256', $id), 'prochaine_echeance' => now()->addDay(), 'version_figee' => json_encode(['etapes' => [[]]])]);
    DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'etape' => 1, 'statut' => $statut, 'refus' => $motif, 'message_id' => "<{$id}@rbl.example.test>", 'maj_le' => $le]);
    DB::statement('SET session_replication_role = origin');
}

test('rbl D4 : un domaine trop récent est dit, avec la date à laquelle il sera prêt (fiche et liste)', function (string $mode) {
    $ws = rblEspace();
    $achat = CarbonImmutable::now('Europe/Paris')->subDays(3);
    rblDomaine($ws, $achat->format('Y-m-d'));
    [$id] = rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'reprise');

    [$fiche, $liste] = rblVu($mode, $ws, $id);
    expect($fiche['code'])->toBe('domaine_trop_recent')
        ->and($fiche['message'])->toContain($achat->addDays(21)->format('d/m/Y'))->toContain('rbl.example.test')
        ->and($liste)->toBe($fiche);
})->with(RBL_MODES);

test('rbl D4 : derniers messages reportés par la passerelle, sans aucun départ ce jour-là : la campagne le dit ; un départ le même jour : rien', function (string $mode) {
    config(['envoi.reel_actif' => true]); // en mémoire : rien ne part, cette lecture n'envoie rien
    $ws = rblEspace();
    rblDomaine($ws, '2026-01-01');
    [$id, $seq] = rblCampagne($ws, 'en_cours', 'terminee:3', false, false, 'reprise');
    rblMessage($ws, $seq, 'reporte', 'reporte_par_la_passerelle', now()->toIso8601String());

    [$fiche, $liste] = rblVu($mode, $ws, $id);
    expect($fiche['code'])->toBe('reports_passerelle')->and($fiche['message'])->toContain('serveur d’envoi')->and($liste)->toBe($fiche);

    rblMessage($ws, $seq, 'envoye', null, now()->toIso8601String());
    expect(rblVu($mode, $ws, $id))->toBe([null, null]);
})->with(RBL_MODES);

test('rbl D4 : une autre raison de report est dite en clair', function () {
    config(['envoi.reel_actif' => true]); // en mémoire : rien ne part, cette lecture n'envoie rien
    $ws = rblEspace();
    rblDomaine($ws, '2026-01-01');
    [$id, $seq] = rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'reprise');
    rblMessage($ws, $seq, 'reporte', EnvoiAutorise::DOMAINE_DNS_NON_VERIFIE, now()->toIso8601String());

    [$fiche] = rblVu('proprio', $ws, $id);
    expect($fiche['code'])->toBe('envois_reportes')->and($fiche['message'])->toContain('DNS')->not->toContain('_');
});

test('rbl : une retenue qui ne se lèvera pas seule le dit ; les autres non', function (string $motif, bool $seule) {
    config(['envoi.reel_actif' => true]); // en mémoire : rien ne part, cette lecture n'envoie rien
    $ws = rblEspace();
    rblDomaine($ws, '2026-01-01');
    [$id, $seq] = rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'reprise');
    rblMessage($ws, $seq, 'reporte', $motif, now()->toIso8601String());

    [$fiche] = rblVu('proprio', $ws, $id);
    expect(str_contains($fiche['message'], 'ne se lèvera pas seule'))->toBe(! $seule);
})->with([
    'liste noire du domaine' => [EnvoiAutorise::DOMAINE_LISTE_NOIRE, false],
    'liste noire d’IP' => [EnvoiAutorise::IP_LISTE_NOIRE, false],
    'entité légale absente' => [EnvoiAutorise::ENTITE_ABSENTE, false],
    'contrôle DNS (s’il n’est pas vert)' => [EnvoiAutorise::DOMAINE_DNS_NON_VERIFIE, false],
    'boîte à remettre' => ['Aucune boîte active pour ce domaine : report.', false],
    'adresses pas encore vérifiées' => [EnvoiAutorise::VERDICT_ABSENT, true],
    'report de la passerelle' => ['reporte_par_la_passerelle', true],
]);

/* ───────── Liste d'exclusion incomplète ───────── */

test('rbl : liste incomplète, la retenue est dite en clair ; les apporteurs ne sont nommés qu’à l’espace principal', function (bool $principal) {
    config(['envoi.reel_actif' => true]); // en mémoire : rien ne part, cette lecture n'envoie rien
    $ws = rblEspace();
    config(['crm.ingest.business_workspace' => $principal ? (string) DB::table('workspaces')->where('id', $ws)->value('slug') : 'rbl-ailleurs']);
    rblDomaine($ws, '2026-01-01');
    [$id, $seq] = rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'reprise');
    rblMessage($ws, $seq, 'reporte', EnvoiAutorise::EXCLUSIONS_INCOMPLETES, now()->toIso8601String());

    [$fiche, $liste] = rblVu('proprio', $ws, $id);

    expect($fiche['code'])->toBe('envois_reportes')->and($liste)->toBe($fiche)
        ->and($fiche['message'])->toContain($principal ? 'la liste des apporteurs est incomplète' : 'une liste d’exclusion est incomplète')
        ->toContain('reprendra seule')->not->toContain('une protection de l’envoi')->not->toContain('_');
    if (! $principal) {
        expect($fiche['message'])->not->toContain('apporteur');
    }
})->with(['principal' => [true], 'autre espace' => [false]]);

test('rbl : liste incomplète, la phrase de l’aperçu dit ce qui débloque', function () {
    expect(SelectionRefusee::exclusionsIncompletes(true)->getMessage())
        ->toBe('La liste des apporteurs est incomplète : aucune prospection ne part tant que le site n’a pas transmis leur empreinte.')
        ->and(SelectionRefusee::exclusionsIncompletes(false)->getMessage())
        ->toBe('Une liste d’exclusion est incomplète : aucun destinataire n’est retenu tant qu’elle n’est pas complétée.');
});

/* ───────── Type « entreprises » fermé, identité incomplète, délai d'annulation ───────── */

function rblIdentite(string $ws, string $bloc = 'Source publique (article 14 du RGPD).'): void
{
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l’Exemple', 'signature' => '',
        'lien_rendez_vous' => null, 'bloc_information' => $bloc], 'test');
}

test('rbl : type « entreprises » fermé, la campagne en cours le dit, même si un message est parti le même jour ; rouvert, plus rien', function (string $mode) {
    config(['envoi.reel_actif' => true]); // en mémoire : rien ne part, cette lecture n'envoie rien
    $ws = rblEspace();
    rblDomaine($ws, '2026-01-01');
    [$id, $seq] = rblCampagne($ws, 'en_cours', 'terminee:3', false, false, 'reprise');
    rblMessage($ws, $seq, 'envoye', null, now()->toIso8601String()); // parti le matin, avant la fermeture
    rblMessage($ws, $seq, 'reporte', EnvoiAutorise::SEGMENT_FERME, now()->toIso8601String());
    rblMessage($ws, $seq, 'reporte', EnvoiAutorise::SEGMENT_FERME, now()->toIso8601String());

    [$fiche, $liste] = rblVu($mode, $ws, $id);
    expect($fiche['code'] ?? null)->toBe('type_entreprises_ferme')->and($liste)->toBe($fiche)
        ->and($fiche['message'])->toContain('Le type « entreprises » est fermé')->toContain('2 personnes attendent')->toContain('reprendra seule')->not->toContain('_');

    FonctionsEspace::regler($ws, Segments::ENTREPRISES, true);
    expect(rblVu($mode, $ws, $id))->toBe([null, null]);
})->with(RBL_MODES);

test('rbl : identité de l’expéditeur incomplète, une campagne déjà validée dit pourquoi elle ne part pas', function (string $mode, string $statut) {
    config(['envoi.reel_actif' => true]); // en mémoire : rien ne part, cette lecture n'envoie rien
    $ws = rblEspace();
    rblDomaine($ws, '2026-01-01');
    rblIdentite($ws, '');
    [$id] = rblCampagne($ws, $statut, 'terminee:1', false, false, 'reprise');

    [$fiche, $liste] = rblVu($mode, $ws, $id);
    expect($fiche['code'] ?? null)->toBe('identite_incomplete')->and($liste)->toBe($fiche)
        ->and($fiche['message'])->toContain('le bloc d’information')->toContain('Identité de l’expéditeur')->not->toContain('la raison sociale')->not->toContain('_');

    rblIdentite($ws);
    expect(rblVu($mode, $ws, $id))->toBe([null, null]);
})->with(RBL_MODES)->with(['programmee', 'en_cours', 'en_pause']);

test('rbl : pendant le délai d’annulation, la campagne programmée dit jusqu’à quand (fiche et liste) ; les autres statuts, rien', function (string $mode) {
    $ws = rblEspace();
    [$id] = rblCampagne($ws);
    [$autre] = rblCampagne($ws, 'en_cours', 'terminee:1', false, false, 'reprise');
    $le = CarbonImmutable::parse('2027-01-12T09:00:00Z');
    DB::statement('SET session_replication_role = replica');
    foreach ([$id, $autre] as $c) {
        foreach ([$le->subDay(), $le] as $n => $quand) {   // validée deux fois : la dernière compte
            DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $c, 'transition' => 'a_valider>programmee', 'auteur' => 'test', 'motif' => 'Validée',
                'cle_idempotence' => "rbl-{$n}-{$c}", 'cree_le' => $quand->format('c')]);
        }
    }
    DB::statement('SET session_replication_role = origin');
    [$fiche, $liste] = rblSous($mode, $ws, fn (): array => [(new LectureCampagnes)->fiche($ws, $id)['campagne'], collect((new LectureCampagnes)->liste($ws, null, null, 1, 100)['data'])->firstWhere('id', $id)]);
    expect($fiche['annulable_jusqua'] ?? null)->toBe('2027-01-12T09:05:00Z')->and($liste['annulable_jusqua'] ?? null)->toBe('2027-01-12T09:05:00Z')
        ->and(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $fiche))->toBe([])
        ->and(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', ['annulable_jusqua' => 3] + $fiche))->not->toBe([]);
    $encours = rblSous($mode, $ws, fn (): array => (new LectureCampagnes)->fiche($ws, $autre)['campagne']);
    expect($encours['annulable_jusqua'])->toBeNull();
})->with(RBL_MODES);
