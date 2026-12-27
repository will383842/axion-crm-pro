<?php

use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\FeuVert\PointFeuVert;
use App\Envoi\Imap\LecteurBoite;
use App\Envoi\Imap\LecteurBoiteWebklex;
use App\Envoi\Imap\LotBoite;
use App\Envoi\Temoins\AccesTemoin;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\DossierVerifiable;
use App\Envoi\Temoins\LecteurIndesirables;
use App\Envoi\Temoins\LecteurIndesirablesMemoire;
use App\Envoi\Temoins\LecteurIndesirablesWebklex;
use App\Envoi\Temoins\ReleveTemoins;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceTemoins;
use Tests\Support\FauxProtocoleImap;
use Tests\Support\FauxServeurImap;
use Tests\TestCase;
use Webklex\PHPIMAP\Config;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->pki = tempnam(sys_get_temp_dir(), 'pki');
    EspaceTemoins::reglages($this->pki);
    $this->ws = EspaceTemoins::creer(lecturesProuvees: false);
});

afterEach(function () {
    Carbon::setTestNow();
    @unlink($this->pki);
});

function t2Point(string $ws): PointFeuVert
{
    return collect(app(ListeFeuVert::class)->points($ws))->firstWhere('code', 'auto.frein_temoins_branche');
}

function t2Relever(string $ws, ?LecteurIndesirables $lecteur = null, ?string $instant = null): array
{
    $releve = new ReleveTemoins(app(DepotAccesTemoins::class), $lecteur ?? new LecteurIndesirablesMemoire, app(GardeChauffe::class));

    return $releve->relever($ws, $instant === null ? now()->toDateTimeImmutable() : new DateTimeImmutable($instant));
}

/** @return list<object> */
function t2Preuves(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'temoins_lecture')->orderBy('id')->get()->all());
}

function t2Horloge(string $instant): void
{
    Carbon::setTestNow(CarbonImmutable::parse($instant, 'Europe/Paris'));
}

/** Lecteur qui note la borne demandée et ne rend le message que s'il est dans la fenêtre. */
function t2Lecteur(string $messageId, DateTimeImmutable $recuLe): LecteurIndesirables
{
    return new class($messageId, $recuLe) implements LecteurIndesirables
    {
        /** @var list<string> */
        public array $depuis = [];

        public bool $trouve = false;

        public function __construct(private string $id, private DateTimeImmutable $recuLe) {}

        public function messageIdsEnIndesirables(AccesTemoin $acces, DateTimeImmutable $depuis): array
        {
            $this->depuis[$acces->fournisseur] = JourT2::iso($depuis);
            $this->trouve = $this->trouve || $depuis <= $this->recuLe;

            return [];
        }
    };
}

final class JourT2
{
    public static function iso(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d H:i');
    }
}

test('accès déposés sans lecture : rouge ; lecture vide mais réussie : vert, une ligne par accès et par jour', function () {
    expect(t2Point($this->ws)->fait)->toBeFalse()->and(t2Preuves($this->ws))->toBeEmpty();
    t2Relever($this->ws);
    t2Relever($this->ws);
    expect(t2Point($this->ws)->fait)->toBeTrue()->and(t2Preuves($this->ws))->toHaveCount(4);
    $details = json_decode(t2Preuves($this->ws)[0]->details, true);
    expect(array_keys($details))->toEqualCanonicalizing(['acces', 'fournisseur'])
        ->and(t2Point($this->ws)->detail)->not->toContain('prouvable seulement après ouverture');
});

test('un seul des quatre en panne : rouge et nommé, aucune preuve pour lui', function () {
    $lecteur = new LecteurIndesirablesMemoire;
    $lecteur->mettreEnPanne('yahoo');
    t2Relever($this->ws, $lecteur);
    expect(t2Preuves($this->ws))->toHaveCount(3)->and(t2Point($this->ws)->fait)->toBeFalse()
        ->and(t2Point($this->ws)->detail)->toContain('yahoo');
});

test('preuve d’hier : verte ; d’avant-hier : rouge ; datée du futur : rouge', function (int $recul, bool $vert) {
    AccordFeuVert::prouverLectures($this->ws, $recul);
    expect(t2Point($this->ws)->fait)->toBe($vert);
})->with([[1, true], [2, false], [-1, false]]);

test('nouveau mot de passe jamais essayé : rouge', function () {
    t2Relever($this->ws);
    app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', EspaceTemoins::adresse('gmail'), 'autre-mot-de-passe');
    expect(t2Point($this->ws)->fait)->toBeFalse()->and(t2Point($this->ws)->detail)->toContain('gmail');
});

test('accès lu sur une AUTRE boîte du même fournisseur que le témoin inscrit : rouge', function () {
    $autre = EspaceTemoins::creer(lecturesProuvees: false, sansAcces: ['gmail']);
    app(DepotAccesTemoins::class)->poser($autre, 'gmail', 'autre-boite@boites.example.test', 'mdp-de-test');
    t2Relever($autre);
    expect(t2Point($autre)->fait)->toBeFalse()->and(t2Point($autre)->detail)->toContain('gmail');
});

test('preuve d’un autre espace : sans effet ici', function () {
    t2Relever(EspaceTemoins::creer(lecturesProuvees: false));
    expect(t2Point($this->ws)->fait)->toBeFalse();
});

test('verrou de l’espace occupé : aucune preuve écrite', function () {
    $ws = (string) Str::uuid(); // sans témoin inscrit : l'inscription prend ce verrou jusqu'à la fin de la transaction du test
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'T2', 'slug' => 't2-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    app(DepotAccesTemoins::class)->poser($ws, 'gmail', EspaceTemoins::adresse('gmail'), 'mdp-de-test');
    $autre = DB::connection('pgsql_owner');
    $autre->select('SELECT pg_advisory_lock(hashtext(?))', ['envoi_temoins:' . $ws]);
    try {
        expect(t2Relever($ws)['pannes'])->toBe(1)->and(t2Preuves($ws))->toBeEmpty();
    } finally {
        $autre->select('SELECT pg_advisory_unlock(hashtext(?))', ['envoi_temoins:' . $ws]);
    }
});

test('journée ou pause en échec : aucune preuve pour ce témoin', function (string $cas) {
    $ids = new class implements LecteurIndesirables
    {
        public function messageIdsEnIndesirables(AccesTemoin $acces, DateTimeImmutable $depuis): array
        {
            return $acces->fournisseur === 'gmail' ? ['notre@envoi.example.invalid'] : [];
        }
    };
    WorkspaceContext::run($this->ws, function () {
        $injection = (string) Str::uuid();
        DB::table('envoi_injections_smtp')->insert(['workspace_id' => $this->ws, 'boite_id' => DB::table('envoi_boites')->where('workspace_id', $this->ws)->value('id'), 'id_injection' => $injection, 'cle_idempotence' => 't2-' . $injection]);
        DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $this->ws, 'message_id_empreinte' => hash('sha256', 'mid:notre@envoi.example.invalid'), 'id_injection' => $injection,
            'empreinte_destinataire' => ListeSuppression::empreinte(EspaceTemoins::adresse('gmail'))]);
    });
    if ($cas === 'pause') {
        app()->bind(ResolveurFournisseur::class, fn () => new class implements ResolveurFournisseur
        {
            public function fournisseurDe(string $adresse, ?string $workspaceId = null): string
            {
                throw new RuntimeException('résolveur en panne');
            }
        });
        app()->forgetInstance(GardeChauffe::class);
    } else {
        AccordFeuVert::journee($this->ws, 'gmail', 0, ['auteur' => ReleveTemoins::AUTEUR]); // place prise : la journée rouge échoue
    }
    $bilan = t2Relever($this->ws, $ids);
    expect($bilan['pannes'])->toBe(1)->and(collect(t2Preuves($this->ws))->map(fn ($p) => json_decode($p->details, true)['fournisseur']))->not->toContain('gmail')
        ->toHaveCount(3);
})->with(['journee', 'pause']);

test('relève commencée à 23 h 59 : preuve datée de la veille', function () {
    t2Horloge('2026-12-10 23:59:00');
    t2Relever($this->ws);
    expect(t2Preuves($this->ws)[0]->jour)->toBe('2026-12-10');
    t2Horloge('2026-12-11 00:01:00');
    expect(t2Point($this->ws)->fait)->toBeTrue();
    t2Horloge('2026-12-12 00:01:00');
    expect(t2Point($this->ws)->fait)->toBeFalse();
});

test('nuits des changements d’heure : le jour de Paris décide', function (string $instant, string $jour, string $encore, string $trop) {
    Carbon::setTestNow(CarbonImmutable::parse($instant));
    t2Relever($this->ws);
    expect(t2Preuves($this->ws)[0]->jour)->toBe($jour);
    t2Horloge($encore);
    expect(t2Point($this->ws)->fait)->toBeTrue();
    t2Horloge($trop);
    expect(t2Point($this->ws)->fait)->toBeFalse();
})->with([
    'printemps' => ['2027-03-27T23:30:00Z', '2027-03-28', '2027-03-29 23:59:00', '2027-03-30 00:01:00'],
    'automne' => ['2027-10-30T22:30:00Z', '2027-10-31', '2027-11-01 23:59:00', '2027-11-02 00:01:00'],
]);

test('fenêtre : 48 h, ou le début du jour de la dernière preuve du témoin (tous accès), 7 jours au plus', function (?int $recul, string $depuis) {
    t2Horloge('2026-12-20 12:00:00');
    if ($recul !== null) {
        AccordFeuVert::prouverLectures($this->ws, $recul);
    }
    app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', EspaceTemoins::adresse('gmail'), 'nouveau-mot-de-passe'); // la preuve de l'ancien accès compte
    $lecteur = t2Lecteur('m', new DateTimeImmutable('2026-12-17 09:00 Europe/Paris'));
    t2Relever($this->ws, $lecteur);
    expect($lecteur->depuis['gmail'])->toBe($depuis);
})->with([
    'aucune preuve' => [null, '2026-12-18 12:00'],
    'preuve du jour' => [0, '2026-12-18 12:00'],
    'panne de 3 jours' => [3, '2026-12-17 00:00'],
    'panne de 30 jours' => [30, '2026-12-13 12:00'],
]);

test('panne de 3 jours puis reprise : le message tombé en indésirables avant la panne est relu', function () {
    t2Horloge('2026-12-20 12:00:00');
    AccordFeuVert::prouverLectures($this->ws, 3);
    $lecteur = t2Lecteur('m', new DateTimeImmutable('2026-12-17 09:00 Europe/Paris'));
    t2Relever($this->ws, $lecteur);
    expect($lecteur->trouve)->toBeTrue();
});

/** Lecteur d'un dossier : `$etat` = 'ok', 'absent' (la liste du serveur ne le nomme pas) ou 'panne'. */
function t2Dossier(string $etat): LecteurBoite&DossierVerifiable
{
    return new class($etat) implements DossierVerifiable, LecteurBoite
    {
        public function __construct(private string $etat) {}

        public function dossierExiste(): bool
        {
            return $this->etat !== 'absent';
        }

        public function uidValidity(string $boite): int
        {
            return 1;
        }

        public function lire(string $boite, int $uidApres, ?DateTimeImmutable $depuis = null, int $limite = 100): LotBoite
        {
            return $this->etat === 'ok' ? new LotBoite([], $uidApres, false) : throw new RuntimeException('Panne.');
        }
    };
}

test('un dossier en panne et un autre lisible : panne, aucune preuve ; un dossier ABSENT passe au suivant', function (string $premier, int $preuves) {
    $etats = ['Spam' => $premier, 'Junk' => 'ok', 'Courrier indésirable' => 'absent', 'Bulk' => 'ok', 'Bulk Mail' => 'absent', '[Gmail]/Spam' => 'ok', '[Gmail]/Courrier indésirable' => 'absent'];
    t2Relever($this->ws, new LecteurIndesirablesWebklex(fn (AccesTemoin $a, string $d): LecteurBoite => t2Dossier($etats[$d])));
    expect(t2Preuves($this->ws))->toHaveCount($preuves);
})->with(['panne chez Orange' => ['panne', 3], 'absent chez Orange' => ['absent', 4]]);

test('sur le fil : LIST dit si le dossier existe, y compris un nom accentué codé ; un EXAMINE refusé est une panne', function () {
    FauxServeurImap::reinitialiser();
    FauxServeurImap::$dossiers = ['(\\HasNoChildren) "/" "INBOX"', '(\\HasNoChildren) "/" "Courrier ind&AOk-sirable"'];
    $lecteur = fn (string $d) => new LecteurBoiteWebklex(['host' => 'imap.example.test', 'username' => 'u', 'password' => 'p'], 'temoin', $d, fn () => new FauxProtocoleImap(Config::make()));
    $present = $lecteur('Courrier indésirable');
    expect($lecteur('Junk')->dossierExiste())->toBeFalse()->and($present->dossierExiste())->toBeTrue();
    $present->lire('temoin', 0);
    expect(implode("\n", FauxServeurImap::commandes()))->toContain('EXAMINE "Courrier ind&AOk-sirable"');
    FauxServeurImap::$refusExamen = 'NO dossier indisponible';
    expect(fn () => $lecteur('INBOX')->lire('temoin', 0))->toThrow(RuntimeException::class, 'non ouvert');
});
