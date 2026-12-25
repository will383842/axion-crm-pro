<?php

/*
 * V4-03 — deux TABLEAUX, pour ne plus découvrir les cas un par un. Données entièrement fictives.
 *  1. toutes les façons dont le CRM fabrique un nom de personne × dénomination, enseigne et site ;
 *  2. toutes les colonnes et tous les canaux qui portent une coordonnée × tous les registres d'opposition ;
 *  3. toutes les MARQUES d'opposition posées sur une ligne reliée à la fiche.
 * `InventaireOppositionsTest` rougit si une colonne de ce genre apparaît sans être classée.
 * Les cas sont dans `tests/Support/TableauxEspaceApporteur.php`.
 */

use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\EspaceApporteur\DemandeRecherche;
use App\Crm\EspaceApporteur\NomsConnusDansLEspace;
use App\Crm\EspaceApporteur\NomsDePersonnes;
use App\Crm\EspaceApporteur\OppositionsEntreprise;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CasNombreux;
use Tests\Support\SansDeclencheurDeScore;
use Tests\TestCase;

require_once __DIR__ . '/../../Support/TableauxEspaceApporteur.php';

uses(TestCase::class, CasNombreux::class);

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'V403T', 'slug' => 'v403t-' . substr($this->ws, 0, 8)]);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => hash('sha256', 'v403-telephone')]);
});

test('V4-03 — tableau des noms : aucune façon de fabriquer un nom ne le laisse sortir', function (string $fabrique, string $nom, string $denomination, string $enseigne, string $site) {
    $id = v403tFiche(['denomination' => $denomination, 'enseigne' => $enseigne, 'website' => $site]);
    v403tFabriques()[$fabrique]($id, 'Camille', $nom);
    $f = v403tLire();
    expect([$f['denomination'], $f['enseigne'], $f['site_web']])->toBe([NomsDePersonnes::LIBELLE, null, null]);
})->with(array_keys(v403tFabriques()))->with([
    'mots séparés' => ['Fictivon', 'SCI FICTIVON', 'Chez Fictivon', 'https://www.fictivon.example'],
    'nom collé' => ['Fictivon', 'SCIFICTIVON', 'Fictivonbat', 'https://www.garagefictivon.example/accueil'],
    'nom de deux lettres' => ['Xu', 'GARAGE XU', 'Chez Xu', 'https://www.garage-xu.example'],
]);

test('V4-03 — tableau des noms, témoin : une société sans rapport garde nom, enseigne et site', function (string $fabrique) {
    $id = v403tFiche(['enseigne' => 'Tôlerie du Quai', 'website' => 'https://www.tolerie.example']);
    v403tFabriques()[$fabrique]($id, 'Camille', 'Fictivon');
    $f = v403tLire();
    expect([$f['denomination'], $f['enseigne'], $f['site_web']])->toBe(['TOLERIE EXEMPLE', 'Tôlerie du Quai', 'https://www.tolerie.example']);
})->with(array_keys(v403tFabriques()));

test('V4-03 — boîte de service : seul un mot-clé ENTIER l’écarte des noms', function (string $local, string $denomination, bool $masque) {
    v403tMentions(v403tFiche(['denomination' => $denomination]), $local);
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
    // Le nom du contact suffit : même jugement une fois l'adresse retirée.
    DB::table('contacts')->update(['email' => null]);
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
})->with([
    'contact' => ['contact', 'CONTACT EXEMPLE', false],
    'service-client' => ['service-client', 'SERVICE CLIENT EXEMPLE', false],
    'rh' => ['rh', 'RH EXEMPLE', false],
    'jean.maillard' => ['jean.maillard', 'SCI MAILLARD', true],
    'maillard' => ['maillard', 'SCI MAILLARD', true],
    'jean.job : un nom qui est aussi un mot-clé' => ['jean.job', 'SCI JOB', true],
    'camilleroze : quatre lettres au bout du bloc, collées dans la société' => ['camilleroze', 'ROZEBAT', true],
    'rozecamille : quatre lettres en tête du bloc' => ['rozecamille', 'ROZEBAT', true],
    'forme juridique dans un bloc' => ['camillesci', 'SCI EXEMPLE', false],
    'mot-clé de service en tête d’un bloc' => ['contact.fictivon', 'CONTINENTAL EXEMPLE', false],
]);

test('V4-03 — boîte au nom de la société : ce n’est pas une personne ; au doute, masquer', function (string $adresse, string $denomination, string $forme, bool $masque, ?string $dirigeant = null) {
    [$local, $domaine] = explode('@', $adresse);
    $id = v403tFiche(['denomination' => $denomination, 'legal_form' => $forme]);
    v403tMentions($id, $local, [], $domaine);
    if ($dirigeant !== null) {
        v403tContact($id, ['first_name' => 'Camille', 'last_name' => $dirigeant]);
    }
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
})->with([
    'la société seule' => ['tolex@tolex.example', 'TOLEX SAS', '5710', false],
    'nom de société en deux mots' => ['tolexbat@tolex-bat.example', 'SARL TOLEX BAT', '5499', false],
    'domaine d’un autre' => ['tolex@libre.example', 'TOLEX SAS', '5710', true],
    'la société porte un mot de plus' => ['tolex@tolex.example', 'TOLEX CAMILLE SAS', '5710', true],
    'SCI : souvent un nom de famille' => ['fictivon@fictivon.example', 'SCI FICTIVON', '6540', true],
    'EURL sans le dire dans son nom' => ['fictivon@fictivon.example', 'FICTIVON', '5498', true],
    'SASU : un seul associé, comme l’EURL' => ['fictivon@fictivon.example', 'FICTIVON SASU', '5720', true],
    'SASU sans le dire dans son nom' => ['fictivon@fictivon.example', 'FICTIVON', '5720', true],
    'SASU dite par son nom seul' => ['fictivon@fictivon.example', 'SASU FICTIVON', '5710', true],
    'SELAFA' => ['fictivon@fictivon.example', 'FICTIVON', '5585', true],
    'SELAFA à directoire' => ['fictivon@fictivon.example', 'FICTIVON', '5685', true],
    'SELCA' => ['fictivon@fictivon.example', 'FICTIVON', '5385', true],
    'SELAFA dite par son nom seul' => ['fictivon@fictivon.example', 'SELAFA FICTIVON', '5710', true],
    'SELCA dite par son nom seul' => ['fictivon@fictivon.example', 'FICTIVON SELCA', '5710', true],
    'un contact connu porte ce nom' => ['fictivon@fictivon.example', 'FICTIVON SAS', '5710', true, 'Fictivon'],
    'prénom.nom' => ['camille.fictivon@camillefictivon.example', 'CAMILLE FICTIVON SAS', '5710', true],
]);

/** « TOLEX SAS » et sa boîte `tolex@tolex.example` : visible, sauf si TOLEX est aussi quelqu'un dans l'espace. */
function v403tTolex(string $denomination = 'TOLEX SAS', string $forme = '5710'): int
{
    $id = v403tFiche(['denomination' => $denomination, 'legal_form' => $forme, 'enseigne' => 'Tolex', 'website' => 'https://www.tolex.example']);
    v403tMentions($id, 'tolex', [], 'tolex.example');

    return $id;
}

test('V4-03 — SAS et SARL : le mot est aussi un nom ou un prénom connu dans l’espace, sur n’importe quelle fiche → masquée', function (Closure $connaitre, string $forme) {
    v403tTolex($forme === '5499' ? 'SARL TOLEX' : 'TOLEX SAS', $forme);
    expect(v403tLire()['denomination'])->not->toBe(NomsDePersonnes::LIBELLE);
    $connaitre(v403tAutreFiche());
    $f = v403tLire();
    expect([$f['denomination'], $f['enseigne'], $f['site_web']])->toBe([NomsDePersonnes::LIBELLE, null, null]);
})->with([
    'nom' => [fn (int $id) => v403tContact($id, ['last_name' => 'Tolex'])],
    'nom en capitales' => [fn (int $id) => v403tContact($id, ['last_name' => 'TOLEX'])],
    'prénom' => [fn (int $id) => v403tContact($id, ['first_name' => 'Tolex'])],
    'nom composé' => [fn (int $id) => v403tContact($id, ['last_name' => 'Fictivon-Tolex'])],
    'prénom composé' => [fn (int $id) => v403tContact($id, ['first_name' => 'Jeanne Tolex'])],
    'nom accentué' => [fn (int $id) => v403tContact($id, ['last_name' => 'Tôlex'])],
    'nom à deux accents' => [fn (int $id) => v403tContact($id, ['last_name' => 'TÔLÈX'])],
    'à la corbeille' => [fn (int $id) => v403tContact($id, ['last_name' => 'Tolex', 'deleted_at' => now()])],
    'nom collé dans une adresse' => [fn (int $id) => v403tMentions($id, 'camilletolex')],
    'même mot, boîte d’une autre adresse' => [fn (int $id) => v403tMentions($id, 'tolex')],
    'personne' => [fn (int $id) => DB::table('personnes')->insert(v403tPersonne($id) + ['last_name' => 'Tôlex'])],
    'prénom d’un journaliste' => [fn (int $id) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'first_name' => 'Tolex', 'last_name' => 'Zz'])],
    'professionnel de santé' => [fn (int $id) => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'nom' => 'TOLEX'])],
    'commercial collecté' => [fn (int $id) => v403tCommercial(['nom' => 'Camille TOLEX'], null)],
])->with(['5710', '5499']);

test('V4-03 — SAS et SARL, témoins : rien de connu dans l’espace, la société reste visible', function (Closure $autre) {
    v403tTolex();
    $autre(v403tAutreFiche());
    $f = v403tLire();
    expect([$f['denomination'], $f['enseigne'], $f['site_web']])->toBe(['TOLEX SAS', 'Tolex', 'https://www.tolex.example']);
})->with([
    'un nom qui contient seulement le mot' => [fn (int $id) => v403tContact($id, ['last_name' => 'Tolexon', 'first_name' => 'Stolex'])],
    'la même boîte, sur une fiche sœur' => [fn (int $id) => v403tMentions($id, 'tolex', [], 'tolex.example')],
    'un nom d’un autre espace' => [function () {
        $ailleurs = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $ailleurs, 'name' => 'Z', 'slug' => 'z-' . substr($ailleurs, 0, 8)]);
        $fiche = v403tFiche(['workspace_id' => $ailleurs]);
        v403tContact($fiche, ['workspace_id' => $ailleurs, 'last_name' => 'Tolex']);
        DB::table('journalists')->insert(['workspace_id' => $ailleurs, 'last_name' => 'Tolex']);
    }],
]);

/** « LEGALL SAS » et sa boîte, puis quelqu'un sur une AUTRE fiche ; rend la dénomination avant et après. */
function v403tNomAilleurs(string $mot, Closure $connaitre): array
{
    v403tMentions(v403tFiche(['denomination' => strtoupper($mot) . ' SAS']), $mot, [], "{$mot}.example");
    $avant = v403tLire()['denomination'];
    $connaitre(v403tAutreFiche());

    return [$avant, v403tLire()['denomination']];
}

test('V4-03 — nom connu dans l’espace sous une autre écriture : particule, apostrophe, accent, ligature → masquée', function (string $mot, string $nom) {
    expect(v403tNomAilleurs($mot, fn (int $id) => v403tContact($id, ['last_name' => $nom])))->toBe([strtoupper($mot) . ' SAS', NomsDePersonnes::LIBELLE]);
})->with([
    ['legall', 'LE GALL'], ['legall', 'Le Gall'], ['legall', 'le Gall'], ['legall', 'Le-Gall'], ['legall', 'Le Gâll'], ['legall', 'LE GÂLL'],
    ['legall', 'Le Gall-Fictivon'], ['legall', 'Fictivon Le Gall'],
    ['dangelo', "D'Angelo"], ['dangelo', "D'ANGELO"], ['dangelo', "d'Angelo"], ['dangelo', 'D’Angelo'], ['dangelo', 'D ANGELO'], ['dangelo', 'D-Angelo'], ['dangelo', "D'Angélo"],
    ['lhermite', "L'Hermite"], ['ndiaye', "N'Diaye"], ['mbarek', "M'Barek"], ['obrien', "O'Brien"],
    ['delattre', 'De Lattre'], ['delattre', 'DE LATTRE'], ['delattre', 'de LATTRE'], ['delattre', 'De Lâttre'],
    ['laroche', 'La Roche'], ['dupre', 'Du Pré'], ['desmarais', 'Des Marais'], ['delrio', 'Del Río'], ['vanberg', 'Van Berg'], ['vonberg', 'von Berg'], ['bensaid', 'Ben Saïd'], ['elkhoury', 'El Khoury'],
    ['delatour', 'De La Tour'], ['delatour', 'de La Tour'], ['delisle', "De L'Isle"], ['vandermeer', 'VAN DER MEER'], ['saintmartin', 'Saint-Martin'],
    ['garcia', 'García'], ['garcia', 'GARCÍA'], ['lopez', 'López'], ['nunez', 'Núñez'], ['nunez', 'NÚÑEZ'], ['ibanez', 'Ibáñez'], ['simoes', 'Simões'], ['joao', 'João'], ['araujo', 'Araújo'], ['conceicao', 'Conceição'],
    ['gonzalez', 'González'], ['angstrom', 'Ångstrom'], ['nicolo', 'Nicolò'], ['zanni', 'Zannì'], ['sorensen', 'Sørensen'],
    ['lecoeur', 'Lecœur'], ['lecoeur', 'LECŒUR'], ['lecoeur', 'Le Cœur'], ['laetitia', 'Lætitia'],
]);

test('V4-03 — même chose en prénom, à la corbeille, et dans les quatre autres tables', function (string $mot, Closure $connaitre) {
    expect(v403tNomAilleurs($mot, $connaitre))->toBe([strtoupper($mot) . ' SAS', NomsDePersonnes::LIBELLE]);
})->with([
    'prénom' => ['legall', fn (int $id) => v403tContact($id, ['first_name' => 'Le Gall'])],
    'corbeille' => ['legall', fn (int $id) => v403tContact($id, ['last_name' => 'LE GALL', 'deleted_at' => now()])],
    'personne' => ['legall', fn (int $id) => DB::table('personnes')->insert(v403tPersonne($id) + ['first_name' => 'Camille', 'last_name' => 'Le Gall'])],
    'journaliste' => ['dangelo', fn () => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'first_name' => 'Camille', 'last_name' => "D'Angelo"])],
    'professionnel de santé' => ['delatour', fn () => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'nom' => 'DE LA TOUR'])],
    'commercial collecté' => ['lecoeur', fn () => v403tCommercial(['nom' => 'Camille Le Cœur'], null)],
]);

test('V4-03 — autres écritures, témoins : un nom seulement voisin ne masque pas', function (string $mot, Closure $autre) {
    expect(v403tNomAilleurs($mot, $autre))->toBe(array_fill(0, 2, strtoupper($mot) . ' SAS'));
})->with([
    'même particule, autre nom' => ['legall', fn (int $id) => v403tContact($id, ['last_name' => 'Le Gallo'])],
    'sans la particule' => ['legall', fn (int $id) => v403tContact($id, ['last_name' => 'Gall'])],
    'autre table, nom plus long' => ['legall', fn (int $id) => DB::table('personnes')->insert(v403tPersonne($id) + ['last_name' => 'Le Gallo'])],
    'autre table, deux noms à la suite' => ['legall', fn () => DB::insert("INSERT INTO health_practitioners (workspace_id, nom) VALUES (?, 'Le'), (?, 'Gall')", [test()->ws, test()->ws])],
]);

test('V4-03 — tableau des particules, côté société : le nom collé est cherché, quelle que soit son écriture et sa place', function (string $colle) {
    $manquants = [];
    foreach (v403tEcrituresDuNom($colle) as $ecriture => $nom) {
        foreach (v403tPlacesDansLaSociete() as $place => $modele) {
            $denomination = str_replace('#', mb_strtoupper($nom), $modele);
            $bloc = str_replace(' ', '', trim((string) preg_replace('/\b(sas|sarl)\b/', '', NomsDePersonnes::mots($denomination))));
            $boite = (object) ['prenom' => null, 'nom' => $bloc, 'email' => "{$bloc}@{$bloc}.example", 'origine' => NomsDePersonnes::ORIGINE_FABRIQUEE, 'nature' => 'service'];
            $mots = NomsDePersonnes::aVerifier([$boite], $denomination, '5710')['mots'];
            if (! in_array($colle, $mots, true) || count($mots) > NomsConnusDansLEspace::MOTS_MAX) {
                $manquants[] = "{$denomination} ({$ecriture}, {$place}) : " . implode(' ', $mots);
            }
        }
    }
    expect($manquants)->toBe([]);
})->with(array_keys(v403tNomsAParticule()));

test('V4-03 — tableau des particules, côté base : le nom collé est trouvé, quelle que soit son écriture, sa place et sa table', function (string $colle, string $rangement) {
    $ws = $this->ws;
    $autre = v403tAutreFiche();
    $connu = static fn (): bool => isset(WorkspaceContext::run($ws, fn (): array => (new NomsConnusDansLEspace)->parmi($ws, [$colle => []]))[$colle]);
    $manquants = $essais = [];
    foreach (v403tEcrituresDuNom($colle) as $ecriture => $nom) {
        foreach (['seul' => '#', 'suivi' => '#-Fictivon', 'précédé' => 'Fictivon #'] as $place => $modele) {
            foreach (v403tHorsDePortee($rangement, $ecriture, $place) ? [] : array_unique([mb_convert_case($nom, MB_CASE_TITLE), mb_strtoupper($nom)]) as $graphie) {
                $essais[] = $graphie;
                DB::beginTransaction();
                v403tRangements()[$rangement]($autre, str_replace('#', $graphie, $modele));
                $connu() || $manquants[] = str_replace('#', $graphie, $modele) . " ({$ecriture}, {$place})";
                DB::rollBack();
            }
        }
    }
    // Témoins : personne, puis des noms seulement voisins.
    $voisins = $connu() ? ['personne'] : [];
    foreach (["{$colle}o", "x{$colle}", mb_strtoupper(v403tEcrituresDuNom($colle)['espace']) . 'O'] as $voisin) {
        DB::beginTransaction();
        v403tRangements()[$rangement]($autre, $voisin);
        $connu() && $voisins[] = $voisin;
        DB::rollBack();
    }
    expect($manquants)->toBe([])->and(count($essais))->toBeGreaterThan(5)->and($voisins)->toBe([]);
})->with(array_keys(v403tNomsAParticule()))->with(array_keys(v403tRangements()));

test('V4-03 — tableau des particules, de bout en bout : société séparée ou collée, seule ou entourée ; visible avant, masquée après', function (string $colle, string $ecriture, string $place) {
    $denomination = str_replace('#', mb_strtoupper(v403tEcrituresDuNom($colle)[$ecriture]), v403tPlacesDansLaSociete()[$place]);
    $bloc = str_replace(' ', '', trim((string) preg_replace('/\b(sas|sarl)\b/', '', NomsDePersonnes::mots($denomination))));
    v403tMentions(v403tFiche(['denomination' => $denomination]), $bloc, [], "{$bloc}.example");
    // Un nom seulement voisin ne masque pas.
    v403tContact(v403tAutreFiche(), ['last_name' => strtoupper($colle) . 'O']);
    $avant = v403tLire()['denomination'];
    v403tContact(v403tAutreFiche(), ['last_name' => strtoupper($colle)]);
    expect([$avant, v403tLire()['denomination']])->toBe([$denomination, NomsDePersonnes::LIBELLE]);
})->with(['legall', 'bensaid', 'dupre', 'ledu', 'vandermeer', 'dangelo', 'obrien'])->with(['collé', 'espace', 'tiret'])->with(['seul', 'suivi', 'précédé', 'entouré']);

test('V4-03 — nom à particule suivi d’un mot, sur une autre fiche : masquée ; un nom voisin ne masque pas', function (string $denomination, string $bloc, string $nom, ?string $voisin) {
    v403tMentions(v403tFiche(['denomination' => $denomination]), $bloc, [], "{$bloc}.example");
    if ($voisin !== null) {
        v403tContact(v403tAutreFiche(), ['last_name' => $voisin]);
        expect(v403tLire()['denomination'])->toBe($denomination);
    }
    v403tContact(v403tAutreFiche(), ['last_name' => $nom]);
    expect(v403tLire()['denomination'])->toBe(NomsDePersonnes::LIBELLE);
})->with([
    ['LE GALL TRANSPORT SAS', 'legalltransport', 'LEGALL', 'LEGALLO'],
    ['BEN SAID TRAVAUX', 'bensaidtravaux', 'BENSAID', 'BENSAIDI'],
    ['DE LA TOUR BTP', 'delatourbtp', 'DELATOUR', 'DELATOURNE'],
    ['MAISON D’ANGELO', 'maisondangelo', 'DANGELO', 'DANGELOT'],
    // Ces noms collés dépassent la borne d'écritures : masqués d'office, sans témoin visible.
    ["D'ANGELO BATIMENT", 'dangelobatiment', 'DANGELO', null],
    ['DE LA TOUR IMMO', 'delatourimmo', 'DELATOUR', null],
]);

test('V4-03 — formes collées d’une société : un ou deux débuts de nom, puis un mot ; jamais « DE LA » seul', function (string $societe, array $formes) {
    expect(NomsConnusDansLEspace::formesCollees(explode(' ', $societe)))->toBe($formes);
})->with([
    ['le gall transport', ['legall']], ['garage d angelo', ['dangelo']], ['de la tour immo', ['delatour', 'latour']], ['de l isle', ['delisle', 'lisle']], ['dela tour', ['delatour']],
    ['le du', ['ledu']], ['le du plomberie', ['ledu', 'leduplomberie', 'duplomberie']], ['garage de saint', ['desaint']],
    ['tolerie exemple', []], ['transport de', []], ['dupont d', []], ['d dupont', []], ['', []],
]);

test('V4-03 — tableau des particules, sur la même fiche : le contact suffit, sans recherche dans l’espace', function (string $colle) {
    $manquants = [];
    foreach (v403tEcrituresDuNom($colle) as $societe) {
        foreach (v403tPlacesDansLaSociete() as $modele) {
            foreach (v403tEcrituresDuNom($colle) as $nom) {
                $denomination = str_replace('#', mb_strtoupper($societe), $modele);
                NomsDePersonnes::contient($denomination, [[$nom, false]]) || $manquants[] = "{$denomination} / {$nom}";
            }
        }
    }
    expect($manquants)->toBe([])->and(NomsDePersonnes::contient('GARAGE EXEMPLE', [[$colle, false]]))->toBeFalse();
})->with(array_keys(v403tNomsAParticule()));

test('V4-03 — accents turcs, slaves et décomposés dans contacts → masquée', function (string $mot, string $nom) {
    expect(v403tNomAilleurs($mot, fn (int $id) => v403tContact($id, ['last_name' => $nom])))->toBe([strtoupper($mot) . ' SAS', NomsDePersonnes::LIBELLE]);
})->with([
    ['sahin', 'Şahin'], ['sahin', 'ŞAHİN'], ['dogan', 'Doğan'], ['yilmaz', 'Yılmaz'], ['yildiz', 'Yıldız'], ['ozturk', 'Öztürk'], ['ozturk', 'ÖZTÜRK'], ['gulsoz', 'Gülsöz'],
    ['novac', 'Novač'], ['matic', 'Matić'], ['kovacevic', 'Kovačević'], ['simek', 'Šimek'], ['zizka', 'Žizka'], ['pawlowski', 'Pawłowski'], ['kaminski', 'Kamiński'],
    ['lefevre', (string) Normalizer::normalize('Lefèvre', Normalizer::FORM_D)], ['lefevre', (string) Normalizer::normalize('LEFÈVRE', Normalizer::FORM_D)], ['garcia', (string) Normalizer::normalize('García', Normalizer::FORM_D)],
]);

test('V4-03 — recherche d’un nom dans l’espace : nombre de lectures borné, par mot et par appel ; au-delà, connu', function () {
    foreach (['legall', 'dangelo', 'delattre', 'delatour', 'delisle', 'lecoeur', 'vandermeer', 'conceicao', 'menuiserie', 'electricite'] as $mot) {
        expect(count(NomsConnusDansLEspace::ecritures($mot) ?? []))->toBeGreaterThan(0)->toBeLessThanOrEqual(NomsConnusDansLEspace::ECRITURES_MAX);
    }
    expect(NomsConnusDansLEspace::ecritures('menuiseriegeneraleaquitaine'))->toBeNull()
        ->and(NomsConnusDansLEspace::ecritures(str_repeat('delaeo', 200)))->toBeNull();

    $ws = $this->ws;
    $lire = function (array $mots) use ($ws): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $connus = WorkspaceContext::run($ws, fn (): array => (new NomsConnusDansLEspace)->parmi($ws, array_fill_keys($mots, [])));
        DB::disableQueryLog();
        $requetes = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'contacts'));
        $ecritures = array_sum(array_map(static fn (array $q): int => str_contains($q['query'], 'e(nom)') ? substr_count((string) $q['bindings'][0], '","') + 1 : 0, $requetes));

        return [array_keys($connus), count($requetes), $ecritures];
    };
    // Trop long : rendu connu sans une seule lecture de `contacts`.
    expect($lire(['menuiseriegeneraleaquitaine']))->toBe([['menuiseriegeneraleaquitaine'], 0, 0]);
    // Douze mots coûteux : la somme s'arrête, le reste est rendu connu.
    [$connus, $requetes, $ecritures] = $lire(array_map(static fn (int $n): string => 'delatour' . chr(97 + $n), range(0, NomsConnusDansLEspace::MOTS_MAX - 1)));
    expect($connus)->not->toBe([])->and(count($connus))->toBeLessThan(NomsConnusDansLEspace::MOTS_MAX)
        ->and($ecritures)->toBeGreaterThan(0)->toBeLessThanOrEqual(NomsConnusDansLEspace::ECRITURES_PAR_APPEL_MAX)
        ->and($requetes)->toBeLessThanOrEqual(NomsConnusDansLEspace::RECHERCHES_PAR_APPEL_MAX);
});

test('V4-03 — noms à particule : les bornes de recherche n’ont pas bougé et tiennent pour chaque nom, seul ou suivi d’un mot', function () {
    expect([NomsConnusDansLEspace::MOTS_MAX, NomsConnusDansLEspace::ECRITURES_MAX, NomsConnusDansLEspace::ECRITURES_PAR_APPEL_MAX, NomsConnusDansLEspace::RECHERCHES_PAR_APPEL_MAX, NomsConnusDansLEspace::LIGNES_MAX])
        ->toBe([12, 1200, 3000, 100, 20000]);
    $ws = $this->ws;
    foreach (array_keys(v403tNomsAParticule()) as $colle) {
        expect(count(NomsConnusDansLEspace::ecritures($colle) ?? []))->toBeGreaterThan(0)->toBeLessThanOrEqual(1200);
        $mots = [...NomsConnusDansLEspace::formesCollees([...explode(' ', NomsDePersonnes::mots(v403tEcrituresDuNom($colle)['espace'])), 'transport']), 'transport', "{$colle}transport"];
        DB::flushQueryLog();
        DB::enableQueryLog();
        WorkspaceContext::run($ws, fn (): array => (new NomsConnusDansLEspace)->parmi($ws, array_fill_keys($mots, [])));
        DB::disableQueryLog();
        $contacts = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'contacts'));
        $exactes = array_filter($contacts, static fn (array $q): bool => str_contains($q['query'], 'e(nom)'));
        expect(count($contacts))->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
            ->and(array_sum(array_map(static fn (array $q): int => substr_count((string) $q['bindings'][0], '","') + 1, $exactes)))->toBeGreaterThan(0)->toBeLessThanOrEqual(3000);
    }
});

test('V4-03 — avec_site_web : une page de réseau social compte comme un site connu, mais vaut null', function () {
    v403tFiche(['website' => 'https://wa.me/33199000001']);
    $ws = $this->ws;
    $lue = WorkspaceContext::run($ws, fn (): array => app(Annuaire::class)->rechercher($ws, DemandeRecherche::lire('{"filtres":{"naf":["62.01Z"],"avec_site_web":true}}')));
    expect(array_column($lue['entreprises'], 'site_web', 'siren'))->toBe(['100000009' => null]);
});

test('V4-03 — personne reliée sans nom saisi : son adresse e-mail suffit à masquer', function (Closure $relier, string $denomination, bool $masque) {
    $relier(v403tFiche(['denomination' => $denomination]));
    expect(v403tLire()['denomination'])->toBe($masque ? NomsDePersonnes::LIBELLE : $denomination);
})->with([
    'contact, tiret pour nom' => [fn (int $id) => v403tContact($id, ['last_name' => '-', 'email' => 'camille.fictivon@libre.example']), 'SCI FICTIVON', true],
    'contact, initiale pour nom' => [fn (int $id) => v403tContact($id, ['last_name' => 'F.', 'email' => 'cfictivon@libre.example']), 'SCI FICTIVON', true],
    'personne' => [fn (int $id) => DB::table('personnes')->insert(v403tPersonne($id) + ['email' => 'fictivon@libre.example']), 'SCI FICTIVON', true],
    'témoin : boîte de service' => [fn (int $id) => v403tContact($id, ['last_name' => '-', 'email' => 'contact@libre.example']), 'CONTACT EXEMPLE', false],
    'témoin : adresse sans rapport' => [fn (int $id) => v403tContact($id, ['last_name' => '-', 'email' => 'camille.zzautre@libre.example']), 'SCI FICTIVON', false],
    'témoin : nom saisi' => [fn (int $id) => v403tContact($id, ['last_name' => 'Zzautre', 'email' => 'fictivon@libre.example']), 'SCI FICTIVON', false],
    'témoin : boîte d’un média, pas une personne' => [fn (int $id) => v403tMedia($id, ['email' => 'fictivon@libre.example']), 'SAS FICTIVON', false],
]);

test('V4-03 — site : un profil personnel sur un réseau social vaut null, une page d’organisation reste', function (string $site, bool $visible) {
    v403tFiche(['website' => $site]);
    expect(v403tLire()['site_web'])->toBe($visible ? $site : null);
})->with([
    ['https://www.linkedin.com/in/camille-zz-1/', false], ['linkedin.com/in/camille-zz-1', false], ['//fr.linkedin.com/IN/camille-zz-1', false], ['https://www.linkedin.com/%69n/camille-zz-1', false],
    ['https://www.linkedin.com:443/pub/camille-zz/1/2/3', false], ['https://linkedin.com./in/camille-zz-1', false], ['https://www.linkedin.com/company/../in/camille-zz-1', false],
    ['https://www.facebook.com/camille.zz', false], ['https://m.facebook.com/people/Camille-Zz/1000', false], ['https://x.com/camillezz', false], ['https://www.instagram.com/camillezz/', false],
    ['https://wa.me/33199000001', false], ['wa.me/33199000001', false], ['https://api.whatsapp.com/send/33199000001', false], ['https://t.me/camillezz', false], ['https://telegram.me/camillezz', false],
    ['https://bsky.app/profile/camillezz.example', false], ['https://camillezz.bsky.social', false], ['https://www.snapchat.com/add/camillezz', false], ['https://m.me/camillezz', false], ['https://signal.me/eu/zz', false],
    ['https://www.panorama.me/accueil', true], ['https://www.format.me/accueil', true],
    ['https://www.linkedin.com/company/exemple', true], ['https://fr.linkedin.com/school/exemple/', true], ['https://www.facebook.com/pages/exemple/1000', true],
    ['https://www.monlinkedin.com.example/in/accueil', true], ['https://www.tolerie.example/in/accueil', true],
]);

test('V4-03 — SAS et SARL, doute : ce qui ne se vérifie pas dans la borne masque', function (string $boite, string $denomination, ?Closure $remplir) {
    $id = v403tFiche(['denomination' => $denomination]);
    v403tMentions($id, $boite, [], "{$boite}.example");
    $remplir !== null && expect(v403tLire()['denomination'])->toBe($denomination);
    $remplir !== null && $remplir(v403tAutreFiche());
    expect(v403tLire()['denomination'])->toBe(NomsDePersonnes::LIBELLE);
})->with([
    'deux lettres : aucun index ne sert' => ['xu', 'XU SAS', null],
    'trop de noms qui contiennent le mot' => ['tolex', 'TOLEX SAS', fn (int $id) => DB::insert("INSERT INTO contacts (workspace_id, company_id, last_name) SELECT ?, ?, 'Tolexon' || n FROM generate_series(1, 50) n", [test()->ws, $id])],
    'trop de professionnels de santé pour être tous lus' => ['tolex', 'TOLEX SAS', fn () => DB::insert("INSERT INTO health_practitioners (workspace_id, nom) SELECT ?, 'Zz' FROM generate_series(1, ?) n", [test()->ws, NomsConnusDansLEspace::LIGNES_MAX + 1])],
]);

test('V4-03 — SAS et SARL : au-delà du nombre de mots vérifiables par recherche, la société est masquée', function () {
    $mots = array_map(static fn (int $n): string => 'tolex' . chr(97 + intdiv($n, 26)) . chr(97 + $n % 26), range(0, NomsConnusDansLEspace::MOTS_MAX));
    foreach ($mots as $n => $mot) {
        v403tMentions(v403tFiche(['siren' => (string) (400000000 + $n), 'siret' => null, 'denomination' => strtoupper($mot) . ' SAS']), $mot, [], "{$mot}.example");
    }
    $ws = $this->ws;
    $noms = array_column(WorkspaceContext::run($ws, fn (): array => app(Annuaire::class)->rechercher($ws, DemandeRecherche::lire('{"filtres":{"naf":["62.01Z"]}}')))['entreprises'], 'denomination');
    expect(array_count_values($noms)[NomsDePersonnes::LIBELLE] ?? 0)->toBe(1);
});

test('V4-03 — la recherche d’un nom dans l’espace passe par un index, sous le rôle de production', function () {
    $id = v403tFiche();
    v403tContact($id, ['last_name' => 'Tôlex']);
    $ws = $this->ws;
    // Table d'essai petite : statistiques et index mis à jour, parcours interdits ; l'index des noms doit l'emporter sur celui de l'espace.
    // 5 000 contacts sur une seule fiche : le déclencheur de score les recompterait tous à chaque ligne (8 s) ; il ne touche pas aux noms.
    SansDeclencheurDeScore::pendant(fn () => DB::insert("INSERT INTO contacts (workspace_id, company_id, last_name, first_name) SELECT ?, ?, 'Zz' || md5(n::text), md5((-n)::text) FROM generate_series(1, 5000) n", [$ws, $id]));
    DB::select("SELECT gin_clean_pending_list('idx_contacts_last_name_trgm'), gin_clean_pending_list('idx_contacts_first_name_trgm')");
    DB::statement('ANALYZE contacts');
    WorkspaceContext::run($ws, function () use ($ws) {
        DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
        DB::statement('SET LOCAL enable_seqscan = off');
        DB::statement('SET LOCAL enable_indexscan = off');
        [$sql, $valeurs] = NomsConnusDansLEspace::requeteExacte($ws, NomsConnusDansLEspace::ecritures('tolex') ?? [], []);
        $plan = implode("\n", array_map(static fn (stdClass $l): string => (string) $l->{'QUERY PLAN'}, DB::select("EXPLAIN {$sql}", $valeurs)));
        $connus = (new NomsConnusDansLEspace)->parmi($ws, ['tolex' => [], 'fictivon' => []]);
        DB::statement('RESET ROLE');
        expect($plan)->toContain('idx_contacts_last_name_trgm')->toContain('idx_contacts_first_name_trgm')->and($connus)->toBe(['tolex' => true]);
    });
});

test('V4-03 — société dont une personne a été retirée (contacts_retires) : seule une empreinte reste, le nom est masqué', function () {
    $id = v403tFiche(['denomination' => 'FICTIVON SAS', 'enseigne' => 'Chez Fictivon', 'website' => 'https://www.fictivon.example']);
    $contact = v403tContact($id, ['last_name' => 'Fictivon', 'sources' => '["federations-2026"]']);
    DB::table('contacts_retires')->insert(['workspace_id' => $this->ws, 'siren' => '200000008', 'cle_nom' => 'autre société']);
    DB::table('contacts')->where('id', $contact)->update(['last_name' => 'Zzsansrapport']);
    expect(v403tLire()['denomination'])->toBe('FICTIVON SAS');
    // Le déclencheur de la base inscrit la personne retirée.
    DB::table('contacts')->where('id', $contact)->delete();
    expect(DB::table('contacts_retires')->where('siren', '100000009')->count())->toBe(1);
    $f = v403tLire();
    expect([$f['siren'], $f['denomination'], $f['enseigne'], $f['site_web']])->toBe(['100000009', NomsDePersonnes::LIBELLE, null, null]);
});

test('V4-03 — tableau des oppositions : vue où que la coordonnée soit rangée ; sans opposition, la fiche reste visible', function (string $canal, string $registre) {
    [$nature, $ranger] = v403tCanaux()[$canal];
    $ranger(v403tFiche(), ['email' => V403T_EMAIL, 'telephone' => V403T_TELEPHONE, 'site' => V403T_SITE, 'linkedin' => V403T_LINKEDIN][$nature]);
    expect(v403tLire())->not->toBeNull();
    v403tRegistres()[$registre][1]();
    expect(v403tLire())->toBeNull();
})->with(v403tCroisements());

test('V4-03 — texte libre : un site ou un profil sans « https:// » est jugé, un texte quelconque n’écarte rien', function (string $texte, bool $visible) {
    v403tFiche(['signals' => json_encode(['autre' => $texte])]);
    v403tRegistres()['registre, domaine'][1]();
    v403tRegistres()['registre LinkedIn'][1]();
    expect(v403tLire() !== null)->toBe($visible);
})->with([
    ['site : www.oppose.example, ouvert', false],
    ['fr.linkedin.com/in/camille-fictivon-1', false],
    ['linkedin.com/in/camille-fictivon-1/', false],
    ['www.libre.example, 2026-01-01 10:00, voir accueil, a@b, 12 34, www.', true],
]);

test('V4-03 — coordonnée renseignée mais illisible : la fiche est écartée, dans chaque colonne', function (string $canal) {
    [$nature, $ranger] = v403tCanaux()[$canal];
    $ranger(v403tFiche(), $nature === 'linkedin' ? 'https://libre.example/in/camille' : 'voir accueil');
    expect(v403tLire())->toBeNull();
})->with(['email : contact', 'email : média', 'telephone : contact', 'telephone : personne', 'site : média', 'site : legal.siteweb', 'linkedin : linkedin_url', 'linkedin : contact']);

test('V4-03 — tableau des marques : une ligne reliée marquée opposée écarte la fiche, la même sans marque non', function (string $marque) {
    $id = v403tFiche();
    expect(v403tLire())->not->toBeNull();
    DB::beginTransaction();
    v403tMarques()[$marque]($id, false);
    expect(v403tLire())->not->toBeNull();
    DB::rollBack();
    v403tMarques()[$marque]($id, true);
    expect(v403tLire())->toBeNull();
})->with(array_keys(v403tMarques()));

test('V4-03 — page opposée : retrouvée sous une autre écriture, jamais une autre page', function (string $page, string $opposee, bool $ecartee) {
    v403tFiche(['linkedin_url' => $page]);
    DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $this->ws, 'nature' => 'url', 'empreinte' => hash('sha256', $opposee)]);
    expect(v403tLire() === null)->toBe($ecartee);
})->with([
    'autre langue' => ['https://be.linkedin.com/company/exemple', 'https://fr.linkedin.com/company/exemple', true],
    'sans www, barre finale' => ['https://www.linkedin.com/company/exemple', 'https://linkedin.com/company/exemple/', true],
    'paramètres' => ['linkedin.com/in/camille-1?trk=x', 'http://www.linkedin.com/in/camille-1', true],
    'autre page' => ['https://www.linkedin.com/company/exemple', 'https://www.linkedin.com/company/exemple-2', false],
]);

test('V4-03 — ancien numéro d’un commercial dont le numéro actuel est refusé dans une liste : la fiche est écartée', function () {
    v403tFiche(['phone' => V403T_TELEPHONE]);
    $commercial = v403tCommercial(['telephone' => '+33199000002'], null);
    DB::table('commerciaux_collectes_historique')->insert(['workspace_id' => $this->ws, 'commercial_id' => $commercial, 'champ' => 'telephone', 'valeur' => '+33199000001']);
    expect(v403tLire())->not->toBeNull();
    DB::table('opt_out')->insert(['phone' => '+33199000002', 'scope' => 'business', 'source' => 'test']);
    expect(v403tLire())->toBeNull();
});

test('V4-03 — trop de lignes ou de coordonnées reliées : la fiche est écartée, la recherche répond pour les autres', function (Closure $charger) {
    $id = v403tFiche();
    $autre = v403tFiche(['siren' => '200000008', 'siret' => null, 'denomination' => 'AUTRE EXEMPLE']);
    v403tContact($autre, []);
    $charger($id);
    $ws = $this->ws;
    $lue = WorkspaceContext::run($ws, fn (): array => app(Annuaire::class)->rechercher($ws, DemandeRecherche::lire('{"filtres":{"naf":["62.01Z"]}}')));
    expect(array_column($lue['entreprises'], 'siren'))->toBe(['200000008'])->and(v403tLire())->toBeNull();
})->with([
    'contacts' => [fn (int $id) => DB::insert("INSERT INTO contacts (workspace_id, company_id, last_name) SELECT ?, ?, 'Zz' || n FROM generate_series(1, 301) n", [test()->ws, $id])],
    'journalistes d’un média relié par le SIREN' => [fn (int $id) => DB::insert("INSERT INTO journalists (workspace_id, media_id, last_name) SELECT ?, ?, 'Zz' || n FROM generate_series(1, 301) n", [test()->ws, v403tMedia($id, ['company_id' => null, 'siren' => '100000009'])])],
    'numéros' => [fn (int $id) => DB::table('companies')->where('id', $id)->update(['signals' => json_encode(['contact_channels' => ['phones' => array_map(static fn (int $n): string => sprintf('+3319900%04d', $n), range(1, 1001))]])])],
]);

test('V4-03 — la règle reste appelable par la file de contact : sans personnes, avec `canaux` seul', function (array $canaux, bool $ecartee) {
    v403tRegistres()['opt_out business'][1]();
    $fiche = (object) ['id' => 7, 'siren' => null, 'email_generic' => null, 'phone' => null, 'website' => null, 'linkedin_url' => null, 'canaux' => json_encode($canaux)];
    $ws = $this->ws;
    expect(WorkspaceContext::run($ws, fn (): array => app(OppositionsEntreprise::class)->ecartees($ws, [$fiche])))->toBe($ecartee ? [7 => true] : []);
})->with([
    'adresse opposée' => [['emails' => [V403T_EMAIL]], true],
    'numéro illisible' => [['phones' => ['voir accueil']], true],
    'forme inattendue' => [[V403T_EMAIL], true],
    'rien d’opposé' => [['emails' => ['libre@libre.example'], 'phones' => [V403T_TELEPHONE], 'sites' => [V403T_SITE], 'linkedin' => [V403T_LINKEDIN]], false],
]);
