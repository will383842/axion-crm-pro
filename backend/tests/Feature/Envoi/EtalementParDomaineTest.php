<?php

use App\Console\Commands\EnvoiCampagnesMaterialiser;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\ReetalementStock;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * Étalement par domaine : une campagne avec boîtes n'inscrit par jour que ce que son domaine peut expédier, sans jamais dépasser le
 * plafond de l'espace. Le quota vient de la porte (chauffe). Sous le rôle applicatif (RLS). Données fictives, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const EPD_A = 'zz-epd-a.example.test';
const EPD_B = 'zz-epd-b.example.test';
const EPD_J1 = '2026-11-16';
const EPD_J2 = '2026-11-17';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 06:00:00', 'UTC'));
    config(['envoi.plafond_jour' => 200, 'envoi.liens.domaines_clients' => []]);
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Epd', 'slug' => 'epd-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
});

function epdMaintenant(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-11-16 07:00:00', new DateTimeZone('Europe/Paris'));
}

/**
 * Domaine de prospection et 3 boîtes. `$anciennete` jours de volume : 30 = boîte à 25, domaine à 75 ; 0 = boîte à 10, domaine à 30.
 *
 * @return list<string>
 */
function epdDomaine(string $nom, int $anciennete = 30): array
{
    $ws = test()->ws;
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    $ids = [];
    for ($b = 1; $b <= 3; $b++) {
        $ids[] = $id = (string) Str::uuid();
        DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => "boite{$b}@{$nom}", 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
        for ($j = 1; $j <= $anciennete; $j++) {
            WorkspaceContext::run($ws, fn () => app(DepotChauffe::class)->incrementer($ws, $id, epdMaintenant()->setTime(0, 0)->modify("-{$j} days"), 'autre', 'envoyes', 150));
        }
    }

    return $ids;
}

/** Campagne « programmee » sur $n entreprises, un seul message. */
function epdProgrammee(int $n, array $boites = []): string
{
    $ws = test()->ws;
    $messages = app(ServiceMessagesTypes::class);
    $m = $messages->creer($ws, 'Etape ' . Str::random(6), 'Objet ' . Str::random(8), 'Corps ' . Str::random(20), 'le fondateur');
    $messages->valider($ws, $m['id'], 1);
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    for ($i = 1; $i <= $n; $i++) {
        $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'discovery_source' => 'insee']));
        DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $i, 'email' => "p{$i}.{$e}@societe.example.test", 'email_status' => 'valid']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer(
        $ws,
        'Campagne fictive',
        ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Liste fictive'],
        $boites,
        1,
        ['contenu' => ['sequence' => [['etape' => 1, 'message_id' => $m['id'], 'delai_jours' => 0]]], 'etapes_faites' => []],
        'le fondateur',
    );
    $depot->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-epd-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return $id;
}

function epdApp(Closure $f): mixed
{
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return array<string, int> jour (Paris) => inscriptions de la campagne (ou de l'espace) */
function epdParJour(?string $campagne = null): array
{
    $q = DB::table('envoi_inscriptions')->where('workspace_id', test()->ws);
    if ($campagne !== null) {
        $q->where('sequence_id', DB::table('envoi_campagnes')->where('id', $campagne)->value('sequence_id'));
    }
    $par = $q->selectRaw("to_char(prochaine_echeance AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD') AS j, count(*) AS n")->groupBy('j')->pluck('n', 'j')->all();
    ksort($par);

    return array_map(intval(...), $par);
}

function epdMaterialiser(int $n, array $boites = []): string
{
    $id = epdProgrammee($n, $boites);
    epdApp(fn () => app(MaterialisationCampagne::class)->materialiser(test()->ws, $id, epdMaintenant()));

    return $id;
}

test('campagne_sur_domaine_a_75_inscrit_75_par_jour', function () {
    $id = epdMaterialiser(100, epdDomaine(EPD_A));

    expect(epdParJour($id))->toBe([EPD_J1 => 75, EPD_J2 => 25]);
});

test('un domaine neuf n\'inscrit que 30 par jour', function () {
    $id = epdMaterialiser(40, epdDomaine(EPD_A, 0));

    expect(epdParJour($id))->toBe([EPD_J1 => 30, EPD_J2 => 10]);
});

test('deux_campagnes_meme_domaine_se_partagent_le_quota', function () {
    $boites = epdDomaine(EPD_A);
    $a = epdMaterialiser(50, $boites);
    $b = epdMaterialiser(50, [$boites[0], $boites[1], $boites[2]]);

    expect(epdParJour($a))->toBe([EPD_J1 => 50])
        ->and(epdParJour($b))->toBe([EPD_J1 => 25, EPD_J2 => 25]);
});

test('deux_campagnes_deux_domaines_ne_se_genent_pas', function () {
    $a = epdMaterialiser(80, epdDomaine(EPD_A));
    $b = epdMaterialiser(80, epdDomaine(EPD_B));

    expect(epdParJour($a))->toBe([EPD_J1 => 75, EPD_J2 => 5])
        ->and(epdParJour($b))->toBe([EPD_J1 => 75, EPD_J2 => 5]);
});

test('plafond_de_l_espace_toujours_respecte', function () {
    // Sous le quota du domaine : le plafond de l'espace seul joue.
    config(['envoi.plafond_jour' => 40]);
    $a = epdMaterialiser(50, epdDomaine(EPD_A));
    expect(epdParJour($a))->toBe([EPD_J1 => 40, EPD_J2 => 10]);

    // Autre domaine, encore libre : il ne prend que ce qui reste à l'espace.
    config(['envoi.plafond_jour' => 100]);
    $b = epdMaterialiser(75, epdDomaine(EPD_B));
    expect(epdParJour($b))->toBe([EPD_J1 => 60, EPD_J2 => 15]);
});

test('sans_boite_inchange', function () {
    epdDomaine(EPD_A);
    $id = epdMaterialiser(100);

    expect(epdParJour($id))->toBe([EPD_J1 => 100]);
});

test('une campagne sans boîte compte dans le quota du domaine qui l\'expédiera', function () {
    $boites = epdDomaine(EPD_A);
    epdMaterialiser(50);
    $b = epdMaterialiser(50, $boites);

    expect(epdParJour($b))->toBe([EPD_J1 => 25, EPD_J2 => 25]);
});

test('reetalement_respecte_le_domaine', function () {
    $a = epdMaterialiser(80, epdDomaine(EPD_A));
    $b = epdMaterialiser(80, epdDomaine(EPD_B));
    DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->update(['prochaine_echeance' => '2026-11-13 10:00:00+01']);

    expect(epdApp(fn () => app(ReetalementStock::class)->reetaler($this->ws, epdMaintenant())))->toBe(160)
        ->and(epdParJour($a))->toBe([EPD_J1 => 75, EPD_J2 => 5])
        ->and(epdParJour($b))->toBe([EPD_J1 => 75, EPD_J2 => 5]);
});

test('l\'assistant annonce le quota du domaine, pas la somme des limites des boîtes', function () {
    config(['envoi.plafond_global_jour' => 200]); // le nombre annoncé tient aussi compte du plafond de tous les espaces (20 par défaut)
    $id = epdProgrammee(3, epdDomaine(EPD_A));
    $c = DB::table('envoi_campagnes')->where('id', $id)->first();
    $controles = app(AssistantCreation::class)->controles($this->ws, $c)['controles'];
    $plafond = collect($controles)->firstWhere('code', 'plafond_respecte');

    expect($plafond['etat'])->toBe('attention')
        ->and($plafond['detail'])->toBe('Aucun plafond saisi. Ce domaine peut expédier 75 messages par jour aujourd\'hui.');
});

/** Fait échoir tout le stock, puis joue $passages re-étalements. Rend le nombre d'échéances déplacées. */
function epdReetaler(int $passages): int
{
    DB::table('envoi_inscriptions')->where('workspace_id', test()->ws)->update(['prochaine_echeance' => '2026-11-13 10:00:00+01']);
    $deplacees = 0;
    for ($i = 0; $i < $passages; $i++) {
        $deplacees += epdApp(fn () => app(ReetalementStock::class)->reetaler(test()->ws, epdMaintenant()));
    }

    return $deplacees;
}

test('le surplus du re-étalement continue jour après jour sous les deux bornes', function () {
    // 800 inscrits sans borne de domaine (comme avant le lot), puis la campagne a des boîtes : quota 30, espace 80.
    $boites = epdDomaine(EPD_A, 0);
    $id = epdMaterialiser(800);
    // La garde fige les boîtes d'une campagne reliée : on la suspend, le temps de fabriquer ce stock d'avant le lot.
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_campagnes')->where('id', $id)->update(['boites' => '{' . implode(',', $boites) . '}']);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    config(['envoi.plafond_jour' => 80]);

    $deplacees = epdReetaler(3);
    $par = epdParJour($id);

    expect($deplacees)->toBe(800)
        ->and(array_sum($par))->toBe(800)
        ->and(max($par))->toBe(30)
        ->and(count($par))->toBe(27);
});

test('le surplus du re-étalement voit ce qui est prévu au-delà de 60 jours', function () {
    $boites = epdDomaine(EPD_A);
    $loin = epdMaterialiser(1);
    $id = epdMaterialiser(50, $boites);
    DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->update(['prochaine_echeance' => '2026-11-13 10:00:00+01']);
    // Une place déjà prise le 25 janvier, à plus de 60 jours.
    DB::table('envoi_inscriptions')->where('sequence_id', DB::table('envoi_campagnes')->where('id', $loin)->value('sequence_id'))
        ->update(['prochaine_echeance' => '2027-01-25 10:00:00+01']);
    config(['envoi.plafond_jour' => 1]);

    epdApp(fn () => app(ReetalementStock::class)->reetaler($this->ws, epdMaintenant()));
    $par = epdParJour();

    expect(array_sum($par))->toBe(51)
        ->and(max($par))->toBe(1)
        ->and(array_key_last($par) > '2027-01-25')->toBeTrue();
});

test('des campagnes en attente sur un domaine plein ne bloquent pas un autre domaine', function () {
    $a = epdDomaine(EPD_A, 0);
    $b = epdDomaine(EPD_B, 0);
    epdMaterialiser(600, $a); // 20 jours à 30 : le domaine A est plein sur l'horizon
    $attente = [];
    for ($i = 0; $i <= EnvoiCampagnesMaterialiser::CAMPAGNES_PAR_TOUR; $i++) {
        $attente[] = epdProgrammee(1, $a);
    }
    sort($attente);
    $surB = $attente[EnvoiCampagnesMaterialiser::CAMPAGNES_PAR_TOUR]; // la dernière dans l'ordre de la commande
    DB::table('envoi_campagnes')->where('id', $surB)->update(['boites' => '{' . implode(',', $b) . '}', 'version' => DB::raw('version + 1')]);

    EnvoiCampagnesMaterialiser::$horloge = static fn (): DateTimeImmutable => epdMaintenant();
    try {
        epdApp(fn () => Artisan::call(EnvoiCampagnesMaterialiser::SIGNATURE_PLANIFIEE));
    } finally {
        EnvoiCampagnesMaterialiser::$horloge = null;
    }

    expect(epdParJour($surB))->toBe([EPD_J1 => 1]);
});
