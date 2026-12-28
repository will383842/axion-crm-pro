<?php

/**
 * MC-09 — le micro-CRM ne devient jamais un outil de mesure des apporteurs. Données fictives.
 *
 * Rougit sur : regroupement, filtre, tri, compteur ou statistique par apporteur dans la file et son journal ; fiche servie sans passer par
 * `MasqueProvenanceTiers`. Trois lectures : le CODE (toute classe de `app/` qui nomme la file), le SQL réellement joué par chaque route,
 * et les paramètres acceptés. Chaque lecture est essayée sur des exemples fautifs mis exprès : si elle les laissait passer, ce fichier rougirait.
 *
 * Quatrième lecture : une LISTE FERMÉE des fichiers de `app/` qui nomment `apporteur_ref`. Un fichier de plus rougit, même s'il ne nomme pas
 * la file (elle pourrait lui arriver par une variable, une vue ou une méthode d'un autre fichier).
 *
 * Ce que la garde ne voit pas : une lecture hors de `app/` (psql, migration, vue SQL) ; un nom de colonne ou de table assemblé par morceaux ;
 * une ligne lue avec `*` puis regroupée sous un autre nom ; dans un fichier de la liste, un usage nouveau de la référence hors de la file ;
 * une route ajoutée plus tard, tant qu'elle n'est pas jouée ici.
 */

use App\Models\Company;
use App\Models\Concerns\MasqueProvenanceTiers;
use App\Models\Contact;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Classes qui SERVENT la file ou son journal à l'écran. */
const MC09_SERVENT = ['app/Crm/Ingest/SituationEnrichissement.php', 'app/Http/Controllers/Api/Crm/ReseauAValiderController.php'];

/** Les SEULS fichiers de `app/` qui nomment la référence d'un apporteur, et pourquoi. En ajouter un se relit. */
const MC09_NOMMENT = [
    'app/Crm/Ingest/DeclarationApporteurIngest.php' => 'réception d\'une déclaration : référence externe',
    'app/Crm/Ingest/EtatDuTransmetteur.php' => 'état et lien de l\'apporteur d\'UNE transmission ouverte : ni filtre, ni tri, ni compte',
    'app/Crm/Ingest/ReseauAttributionIngest.php' => 'réception d\'une attribution',
    'app/Crm/Ingest/ReseauComplementIngest.php' => 'réception d\'un complément : référence externe',
    'app/Crm/Ingest/ReseauEnrichissementIngest.php' => 'réception d\'un contact transmis : écrit la file, plafond d\'envois',
    'app/Crm/Outbound/ReseauApporteurOutbound.php' => 'message de refus seulement',
    'app/Http/Controllers/Api/Crm/HistoriqueApporteursController.php' => 'historique des attributions d\'une entreprise, hors de la file',
    'app/Http/Controllers/Internal/ReseauApporteurDeclarationController.php' => 'contrôle du corps reçu',
    // Raccord avec `main` : le démenti d'une présentation est arrivé après cette liste. Il lit le corps reçu, jamais la file.
    'app/Http/Controllers/Internal/ReseauApporteurDementiController.php' => 'contrôle du corps reçu',
    'app/Http/Controllers/Internal/ReseauComplementEntrepriseController.php' => 'contrôle du corps reçu',
    'app/Http/Controllers/Internal/ReseauEnrichissementContactController.php' => 'contrôle du corps reçu',
];

/** Source sans commentaires, une instruction par élément. */
function mc09Instructions(string $source): array
{
    $plat = '';
    foreach (token_get_all($source) as $j) {
        $plat .= is_array($j) ? (in_array($j[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $j[1]) : $j;
    }

    return explode(';', $plat);
}

/** Le texte entre la parenthèse ouverte juste avant `$debut` et sa fermeture. */
function mc09Arguments(string $code, int $debut): string
{
    $profondeur = 1;
    for ($i = $debut, $n = strlen($code); $i < $n && $profondeur > 0; $i++) {
        $profondeur += ['(' => 1, ')' => -1][$code[$i]] ?? 0;
    }

    return substr($code, $debut, $i - $debut);
}

/** @return list<string> fautes d'un fichier qui nomme la file */
function mc09FautesApporteur(string $source): array
{
    $fautes = [];
    $gestes = 'groupBy|groupByRaw|orderBy|orderByDesc|orderByRaw|reorder|latest|oldest|where\w*|orWhere\w*|having\w*|distinct|pluck|count|countBy|sum|avg|min|max|keyBy|mapToGroups|sortBy|sortByDesc|unique|partition|firstWhere|reject|contains';
    foreach (mc09Instructions($source) as $i) {
        preg_match_all('/->\s*(' . $gestes . ')\s*\(/i', $i, $trouves, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($trouves as $t) {
            if (str_contains(mc09Arguments($i, $t[0][1] + strlen($t[0][0])), 'apporteur_ref')) {
                $fautes[] = 'geste ' . $t[1][0];
            }
        }
        foreach (['GROUP\s+BY', 'ORDER\s+BY', 'PARTITION\s+BY', 'WHERE', 'HAVING', 'DISTINCT', 'COUNT\s*\(', 'ON'] as $mot) {
            if (preg_match('/\b' . $mot . '[^\'"]*apporteur_ref/', $i) === 1) {
                $fautes[] = 'SQL ' . str_replace(['\s+', '\s*\('], [' ', ''], $mot);
            }
        }
        // Colonne venue d'une variable : elle pourrait être celle de l'apporteur.
        if (str_contains($i, 'reseau_enrichissements') && preg_match('/->\s*(groupBy|orderBy|orderByDesc|where)\s*\(\s*\$/', $i, $m) === 1) {
            $fautes[] = 'colonne variable ' . $m[1];
        }
    }

    return $fautes;
}

/** @return list<string> fiches servies sans leur modèle, donc sans `MasqueProvenanceTiers` */
function mc09FautesMasque(string $source): array
{
    $fautes = [];
    foreach (mc09Instructions($source) as $i) {
        if (preg_match('/(DB::table|->from|->join\w*|leftJoin)\s*\(\s*[\'"](companies|contacts|contacts_provenances_tiers)\b/', $i, $m) === 1) {
            $fautes[] = 'table ' . $m[2];
        }
        if (preg_match('/->\s*(toBase|getQuery|getAttributes|getRawOriginal|getOriginal|attributesToArray)\s*\(/', $i, $m) === 1) {
            $fautes[] = 'contourne le modèle ' . $m[1];
        }
        if (preg_match('/\b(FROM|JOIN)\s+(companies|contacts)\b/i', $i, $m) === 1) {
            $fautes[] = 'SQL ' . $m[2];
        }
    }

    return $fautes;
}

/** Une requête jouée filtre-t-elle, trie-t-elle, regroupe-t-elle ou compte-t-elle par apporteur ? */
function mc09SqlFautif(string $sql): bool
{
    return preg_match('/(\b(where|group by|order by|partition by|having|distinct|on)\b|\bcount\s*\()(?:(?!\bfrom\b).)*apporteur_ref/is', $sql) === 1;
}

/** @return array<string, string> chemin => source, pour toute classe de `app/` qui nomme ceci (par défaut : la file ou son journal) */
function mc09Fichiers(string $nom = 'reseau_enrichissements'): array
{
    $trouves = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        $chemin = 'app' . str_replace('\\', '/', substr($f->getPathname(), strlen(app_path())));
        // MC-07 : une classe qui SERT la file reste lue, même si elle n'en nomme plus la table (le contrôleur passe par `SituationEnrichissement`).
        if (str_contains($source = (string) file_get_contents($f->getPathname()), $nom) || ($nom === 'reseau_enrichissements' && in_array($chemin, MC09_SERVENT, true))) {
            $trouves[$chemin] = $source;
        }
    }
    ksort($trouves);

    return $trouves;
}

test('MC-09 — aucun regroupement, filtre, tri, compteur ni statistique par apporteur dans le code de la file et du journal', function (): void {
    $fichiers = mc09Fichiers();
    expect(array_keys($fichiers))->toContain(...MC09_SERVENT)->toContain('app/Crm/Ingest/ReseauEnrichissementIngest.php', 'app/Crm/Ingest/AnnulerLotEnrichissement.php');
    expect(array_filter(array_map(mc09FautesApporteur(...), $fichiers)))->toBe([]);
});

test('MC-09 — liste fermée : aucun autre fichier de l\'application ne nomme la référence d\'un apporteur', function (): void {
    expect(array_keys(mc09Fichiers('apporteur_ref')))->toBe(array_keys(MC09_NOMMENT));
});

test('MC-09 — TÉMOIN : la lecture du code rougit sur chaque exemple fautif mis exprès', function (string $exemple, string $faute): void {
    expect(mc09FautesApporteur('<?php ' . $exemple))->toContain($faute);
})->with([
    ["DB::table('reseau_enrichissements')->groupBy('apporteur_ref')->get();", 'geste groupBy'],
    ["DB::table('reseau_enrichissements')->where('statut', 'validee')->where('apporteur_ref', \$ref)->count();", 'geste where'],
    ["DB::table('reseau_enrichissements')->where(fn (\$q) => \$q->orWhere('apporteur_ref', \$r))->get();", 'geste where'],
    ["\$q->orderByDesc('apporteur_ref');", 'geste orderByDesc'],
    ["\$q->distinct('apporteur_ref')->count();", 'geste distinct'],
    ["\$lignes->countBy('apporteur_ref');", 'geste countBy'],
    ['$lignes->countBy(fn ($l) => $l->apporteur_ref);', 'geste countBy'],
    ["DB::select('SELECT apporteur_ref, count(*) FROM reseau_enrichissements GROUP BY apporteur_ref');", 'SQL GROUP BY'],
    ["DB::select('SELECT 1 FROM reseau_enrichissements e JOIN reseau_enrichissements_journal j ON true WHERE e.apporteur_ref = ?', [\$r]);", 'SQL WHERE'],
    ["DB::select('SELECT row_number() OVER (PARTITION BY apporteur_ref) FROM reseau_enrichissements');", 'SQL PARTITION BY'],
    ["DB::table('reseau_enrichissements')->orderBy(\$request->query('tri'));", 'colonne variable orderBy'],
]);

test('MC-09 — la file et le journal servent les fiches par leurs modèles, qui masquent la provenance tiers', function (): void {
    foreach ([Company::class, Contact::class] as $modele) {
        expect(class_uses_recursive($modele))->toContain(MasqueProvenanceTiers::class);
    }
    // Toute autre classe d'écran qui lirait la file entre d'office dans la garde.
    $servent = array_filter(mc09Fichiers(), static fn (string $s, string $f): bool => in_array($f, MC09_SERVENT, true) || str_starts_with($f, 'app/Http/Controllers/Api/') || str_starts_with($f, 'app/Http/Resources/'), ARRAY_FILTER_USE_BOTH);
    expect(array_keys($servent))->toContain(...MC09_SERVENT)->and(array_filter(array_map(mc09FautesMasque(...), $servent)))->toBe([]);
});

test('MC-09 — TÉMOIN : la garde du masque rougit sur chaque exemple fautif mis exprès', function (string $exemple, string $faute): void {
    expect(mc09FautesMasque('<?php ' . $exemple))->toContain($faute);
})->with([
    ["return DB::table('companies')->where('id', \$id)->get();", 'table companies'],
    ["\$q->leftJoin('contacts', 'contacts.id', '=', 'e.cible_contact_id');", 'table contacts'],
    ["return DB::table('contacts_provenances_tiers')->get();", 'table contacts_provenances_tiers'],
    ['return $contact->getAttributes();', 'contourne le modèle getAttributes'],
    ['return Company::query()->toBase()->get();', 'contourne le modèle toBase'],
    ["DB::select('SELECT field_origins FROM companies');", 'SQL companies'],
]);

test('MC-09 — le SQL réellement joué par chaque route ne filtre, ne trie ni ne compte par apporteur', function (): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    B::apporteur();
    $ws = B::espace();
    $this->actingAs(B::compte($ws));
    $url = '/api/v1/crm/reseau/a-valider';
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    $enr = B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']);
    $refusee = B::file($ws);
    $jouees = [];
    DB::listen(function (QueryExecuted $q) use (&$jouees): void {
        $jouees[] = $q->sql;
    });

    $this->getJson($url . '?statut=a_valider&type=entreprise_interlocuteur')->assertOk();
    $empreinte = $this->getJson("{$url}/{$enr}")->assertOk()->json('data.empreinte');
    $lot = $this->postJson("{$url}/{$enr}/valider", ['action' => 'mettre_a_jour', 'empreinte' => $empreinte, 'champs_conflit_acceptes' => ['entreprise.denomination']])->assertOk()->json('lot_id');
    $this->postJson("{$url}/{$refusee}/refuser")->assertOk();
    $this->postJson("{$url}/lots/{$lot}/annuler", ['apercu' => true])->assertOk();
    $this->postJson("{$url}/lots/{$lot}/annuler", ['apercu' => false])->assertOk();
    $this->getJson("{$url}/journal")->assertOk();

    expect(count(array_filter($jouees, fn (string $s): bool => str_contains($s, 'reseau_enrichissements'))))->toBeGreaterThan(10) // témoin
        ->and(array_values(array_filter($jouees, mc09SqlFautif(...))))->toBe([]);

    // TÉMOIN : les mêmes requêtes, faites exprès par apporteur, seraient vues.
    $jouees = [];
    B::dans($ws, function (): void {
        DB::table('reseau_enrichissements')->groupBy('apporteur_ref')->selectRaw('apporteur_ref, count(*)')->get();
        DB::table('reseau_enrichissements')->where('apporteur_ref', B::APPORTEUR)->count();
        DB::table('reseau_enrichissements')->orderBy('apporteur_ref')->get(['id']);
        DB::table('reseau_enrichissements')->distinct()->pluck('apporteur_ref');
    });
    expect(array_filter($jouees, mc09SqlFautif(...)))->toHaveCount(4);
});

test('MC-09 — tout paramètre de filtre ou de tri par apporteur est refusé, sur la file, le détail et le journal', function (string $parametre): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    $ws = B::espace();
    $this->actingAs(B::compte($ws));
    $enr = B::file($ws);
    foreach (['', '/journal', "/{$enr}"] as $suite) {
        $this->getJson('/api/v1/crm/reseau/a-valider' . $suite)->assertOk(); // témoin
        $this->getJson('/api/v1/crm/reseau/a-valider' . $suite . '?' . $parametre)->assertStatus(422)->assertJsonPath('erreur', 'parametre_inconnu');
    }
})->with(['apporteur_ref=' . B::APPORTEUR, 'apporteur=x', 'filtre[apporteur_ref]=x', 'tri=apporteur_ref', 'sort=apporteur_ref', 'order_by=apporteur_ref', 'group_by=apporteur_ref', 'transmis_par=x']);

test('MC-09 — la base n\'a aucun index par apporteur sur la file : rien n\'y invite', function (): void {
    $index = fn (string $colonne): int => count(DB::select("SELECT 1 FROM pg_indexes WHERE tablename LIKE 'reseau_enrichissements%' AND indexdef LIKE ?", ["%{$colonne}%"]));
    expect($index('statut'))->toBeGreaterThan(0)->and($index('apporteur_ref'))->toBe(0);
});
