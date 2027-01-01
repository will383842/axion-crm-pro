<?php

use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\EmpreinteTemoin;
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
use Illuminate\Support\Facades\Log;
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
        ->and(t2Point($this->ws)->detail)->toContain('Yahoo');
});

test('preuve d’hier : verte ; d’avant-hier : rouge ; datée du futur : rouge', function (int $recul, bool $vert) {
    AccordFeuVert::prouverLectures($this->ws, $recul);
    expect(t2Point($this->ws)->fait)->toBe($vert);
})->with([[1, true], [2, false], [-1, false]]);

test('nouveau mot de passe jamais essayé : rouge', function () {
    t2Relever($this->ws);
    app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', EspaceTemoins::adresse('gmail'), 'autre-mot-de-passe');
    expect(t2Point($this->ws)->fait)->toBeFalse()->and(t2Point($this->ws)->detail)->toContain('Gmail');
});

test('accès lu sur une AUTRE boîte du même fournisseur que le témoin inscrit : rouge', function () {
    $autre = EspaceTemoins::creer(lecturesProuvees: false, sansAcces: ['gmail']);
    app(DepotAccesTemoins::class)->poser($autre, 'gmail', 'autre-boite@boites.example.test', 'mdp-de-test');
    t2Relever($autre);
    expect(t2Point($autre)->fait)->toBeFalse()->and(t2Point($autre)->detail)->toContain('Gmail');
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
function t2Dossier(string $etat, string $nom): LecteurBoite&DossierVerifiable
{
    return new class($etat, $nom) implements DossierVerifiable, LecteurBoite
    {
        public function __construct(private string $etat, private string $nom) {}

        public function dossiersCorrespondants(): array
        {
            return $this->etat === 'absent' ? [] : [$this->nom];
        }

        public function dossiersMarquesIndesirables(): array
        {
            return [];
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
    $etats = ['Spam' => $premier, 'Junk' => 'ok', 'Courrier indésirable' => 'absent', 'Bulk' => 'ok', 'Bulk Mail' => 'absent', '[Gmail]/Spam' => 'ok', '[Gmail]/Courrier indésirable' => 'absent', '[Gmail]/Pourriel' => 'absent'];
    t2Relever($this->ws, new LecteurIndesirablesWebklex(fn (AccesTemoin $a, string $d): LecteurBoite => t2Dossier($etats[$d], $d)));
    expect(t2Preuves($this->ws))->toHaveCount($preuves);
})->with(['panne chez Orange' => ['panne', 3], 'absent chez Orange' => ['absent', 4]]);

test('sur le fil : LIST dit si le dossier existe, y compris un nom accentué codé ; un EXAMINE refusé est une panne', function () {
    FauxServeurImap::reinitialiser();
    FauxServeurImap::$dossiers = ['(\\HasNoChildren) "/" "INBOX"', '(\\HasNoChildren) "/" "Courrier ind&AOk-sirable"'];
    $lecteur = fn (string $d) => new LecteurBoiteWebklex(['host' => 'imap.example.test', 'username' => 'u', 'password' => 'p'], 'temoin', $d, fn () => new FauxProtocoleImap(Config::make()));
    $present = $lecteur('Courrier indésirable');
    expect($lecteur('Junk')->dossiersCorrespondants())->toBe([])
        ->and($present->dossiersCorrespondants())->toBe(['Courrier ind&AOk-sirable']);
    $lecteur('Courrier ind&AOk-sirable')->lire('temoin', 0);
    expect(implode("\n", FauxServeurImap::commandes()))->toContain('EXAMINE "Courrier ind&AOk-sirable"');
    FauxServeurImap::$refusExamen = 'NO dossier indisponible';
    expect(fn () => $lecteur('INBOX')->lire('temoin', 0))->toThrow(RuntimeException::class, 'non ouvert');
});

test('remplacement puis relève : l’ancienne boîte n’est jamais ouverte, aucune panne, rouge jusqu’au dépôt ET à la lecture', function (bool $illisible) {
    t2Relever($this->ws);
    $ancienne = EspaceTemoins::adresse('gmail');
    $nouvelle = 'nouvelle-gmail@boites.example.test';
    WorkspaceContext::run($this->ws, function () use ($illisible, $ancienne, $nouvelle) {
        if ($illisible) {
            DB::table('envoi_temoins_acces')->insert(['workspace_id' => $this->ws, 'empreinte_temoin' => EmpreinteTemoin::pourDecision($ancienne), 'fournisseur' => 'gmail', 'hote' => 'imap.gmail.com', 'identifiant_chiffre' => 'illisible']);
        }
        DB::table('envoi_temoins')->where('workspace_id', $this->ws)->where('fournisseur', 'gmail')->update(['empreinte' => EmpreinteTemoin::pourDecision($nouvelle)]);
    });
    $lecteur = new class implements LecteurIndesirables
    {
        /** @var list<string> */
        public array $ouvertes = [];

        public function messageIdsEnIndesirables(AccesTemoin $acces, DateTimeImmutable $depuis): array
        {
            $this->ouvertes[] = $acces->adresse;

            return [];
        }
    };
    expect(t2Relever($this->ws, $lecteur)['pannes'])->toBe(0)->and($lecteur->ouvertes)->not->toContain($ancienne)
        ->and(t2Point($this->ws)->fait)->toBeFalse()->and(t2Point($this->ws)->detail)->toContain('Gmail');
    app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', $nouvelle, 'mdp-de-test');
    expect(t2Point($this->ws)->fait)->toBeFalse();
    expect(t2Relever($this->ws, $lecteur)['pannes'])->toBe(0)->and($lecteur->ouvertes)->toContain($nouvelle)->not->toContain($ancienne)
        ->and(t2Point($this->ws)->fait)->toBeTrue();
})->with(['ancien accès lisible' => [false], 'ancien accès indéchiffrable' => [true]]);

/** Lecture réelle d'un témoin (Orange par défaut) sur le faux serveur. @param list<string> $dossiers */
function t2LireSurLeFil(array $dossiers, string $fournisseur = 'orange', string $hote = 'imap.orange.fr'): array
{
    FauxServeurImap::reinitialiser();
    FauxServeurImap::$dossiers = ['(\\HasNoChildren) "/" "INBOX"', ...$dossiers];
    $lecteur = new LecteurIndesirablesWebklex(fn (AccesTemoin $a, string $d): LecteurBoite => new LecteurBoiteWebklex(
        ['host' => 'imap.example.test', 'username' => 'u', 'password' => 'p'],
        'temoin',
        $d,
        fn () => new FauxProtocoleImap(Config::make()),
    ));
    $lecteur->messageIdsEnIndesirables(new AccesTemoin('ws', $fournisseur, $hote, 'temoin@boites.example.test', 'p', 'e'), new DateTimeImmutable('2026-12-01'));
    $ouverts = [];
    foreach (FauxServeurImap::commandes() as $c) {
        if (preg_match('/^EXAMINE "(.*)"$/', $c, $m) === 1) {
            $ouverts[] = $m[1];
        }
    }

    return $ouverts;
}

test('sur le fil : un message au Message-ID replié (domaine d’envoi long), tombé en indésirables, est reconnu', function (string $pli) {
    $mid = '0123456789abcdef0123456789abcdef@' . str_repeat('a', 47) . '.example.test';
    FauxServeurImap::reinitialiser();
    FauxServeurImap::$dossiers = ['(\\HasNoChildren) "/" "INBOX"', '(\\HasNoChildren) "/" "Junk"'];
    FauxServeurImap::deposer(1, str_replace('Message-ID: ', 'Message-ID:' . $pli, FauxServeurImap::brut($mid, 'Message d’essai du jour.')));
    expect(FauxServeurImap::$messages[1]['raw'])->toContain("Message-ID:{$pli}<{$mid}>\r\n");
    $lecteur = new LecteurIndesirablesWebklex(fn (AccesTemoin $a, string $d): LecteurBoite => new LecteurBoiteWebklex(
        ['host' => 'imap.example.test', 'username' => 'u', 'password' => 'p'],
        'temoin',
        $d,
        fn () => new FauxProtocoleImap(Config::make()),
    ));
    expect($lecteur->messageIdsEnIndesirables(new AccesTemoin('ws', 'orange', 'imap.orange.fr', 'temoin@boites.example.test', 'p', 'e'), new DateTimeImmutable('2026-12-01')))->toBe([$mid]);
})->with(['espace' => ["\r\n "], 'tabulation' => ["\r\n\t"]]);

function t2Ligne(string $nom, string $drapeaux = '\\HasNoChildren', string $separateur = '/'): string
{
    return "({$drapeaux}) \"{$separateur}\" \"{$nom}\"";
}

function t2Utf7(string $nom): string
{
    return (string) mb_convert_encoding($nom, 'UTF7-IMAP', 'UTF-8');
}

test('tous les dossiers d’indésirables qui correspondent sont lus, à côté d’un Junk vide', function (string $ligne, string $attendu) {
    expect(t2LireSurLeFil([t2Ligne('Junk'), $ligne]))->toEqualCanonicalizing(['Junk', $attendu]);
})->with([
    'casse différente' => [fn () => t2Ligne('SPAM'), 'SPAM'],
    'préfixe' => [fn () => t2Ligne('INBOX.Spam', separateur: '.'), 'INBOX.Spam'],
    'accent décomposé' => [fn () => t2Ligne(t2Utf7("Courrier inde\u{0301}sirable")), fn () => t2Utf7("Courrier inde\u{0301}sirable")],
    'majuscule dans le nom accentué' => [fn () => t2Ligne(t2Utf7('Courrier Indésirable')), fn () => t2Utf7('Courrier Indésirable')],
    'nom en littéral' => ["(\\HasNoChildren) \"/\" {4}\r\nSpam", 'Spam'],
    'sans guillemets ni séparateur' => ['(\\HasNoChildren) NIL Spam', 'Spam'],
]);

test('une ligne de dossier non lisible n’est pas ouverte', function (string $drapeau) {
    expect(t2LireSurLeFil([t2Ligne('Junk'), t2Ligne('Spam', $drapeau)]))->toBe(['Junk']);
})->with(['\\Noselect', '\\NonExistent']);

test('Gmail en français du Canada : le dossier « Pourriel » est lu', function (string $fournisseur) {
    $lus = t2LireSurLeFil([t2Ligne('[Gmail]/Pourriel', '\\HasNoChildren \\Junk')], $fournisseur, 'imap.gmail.com');
    expect($lus)->toBe(['[Gmail]/Pourriel']);
})->with(['gmail', 'google_workspace']);

test('doute sur la liste des dossiers : panne', function (array $dossiers, string $message) {
    expect(fn () => t2LireSurLeFil($dossiers))->toThrow(RuntimeException::class, $message);
})->with([
    'ligne LIST incomprise' => [['(\\HasNoChildren) "/" "Junk"', '(\\HasNoChildren) "/"'], 'incomprise'],
    'dossier marqué Junk non lu' => [['(\\HasNoChildren) "/" "Junk"', '(\\HasNoChildren \\Junk) "/" "Pourriel"'], 'marqué'],
    'dossier marqué Junk non lisible' => [['(\\HasNoChildren) "/" "Junk"', '(\\Noselect \\Junk) "/" "Pourriel"'], 'marqué'],
    'aucun dossier connu' => [['(\\HasNoChildren) "/" "Archives"'], 'Aucun dossier'],
]);

test('aucun dossier connu : panne, aucune preuve', function () {
    FauxServeurImap::reinitialiser();
    $lecteur = new LecteurIndesirablesWebklex(fn (AccesTemoin $a, string $d): LecteurBoite => new LecteurBoiteWebklex(
        ['host' => 'imap.example.test', 'username' => 'u', 'password' => 'p'],
        'temoin',
        $d,
        fn () => new FauxProtocoleImap(Config::make()),
    ));
    expect(t2Relever($this->ws, $lecteur)['pannes'])->toBe(4)->and(t2Preuves($this->ws))->toBeEmpty();
});

test('panne de plus de 7 jours : avertissement au journal', function (int $recul, int $fois) {
    t2Horloge('2026-12-20 12:00:00');
    AccordFeuVert::prouverLectures($this->ws, $recul);
    Log::spy();
    t2Relever($this->ws);
    $fois === 0 ? Log::shouldNotHaveReceived('warning') : Log::shouldHaveReceived('warning')->times($fois);
})->with(['7 jours' => [7, 0], '8 jours' => [8, 4]]);

test('panne de plus de 7 jours qui dure : rien pendant la panne, puis un seul avertissement par témoin à la reprise', function () {
    t2Horloge('2026-12-20 12:00:00');
    AccordFeuVert::prouverLectures($this->ws, 9);
    $panne = new LecteurIndesirablesMemoire;
    foreach (['gmail', 'google_workspace', 'yahoo', 'orange'] as $f) {
        $panne->mettreEnPanne($f);
    }
    Log::spy();
    foreach ([1, 2, 3] as $passage) {
        expect(t2Relever($this->ws, $panne)['pannes'])->toBe(4);
    }
    Log::shouldNotHaveReceived('warning');
    t2Relever($this->ws);
    t2Relever($this->ws);
    Log::shouldHaveReceived('warning')->times(4);
});
