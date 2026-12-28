<?php

/**
 * Garde : toute table lue par la porte d'envoi est soit SUIVIE par le journal hors base, soit déclarée NON SUIVIE (donc un trou au rattrapage).
 * Une source ajoutée plus tard à la porte fait rougir ce test tant qu'elle n'est classée dans aucune des deux listes de `CaptureRefus`.
 * Deux lectures qui se complètent : les requêtes réellement jouées, et le texte des classes (branches non jouées comprises).
 */

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\ListesNoires\DepotControlesDb;
use App\Envoi\Restauration\CaptureRefus;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\RelationAvancee;
use App\Socle\Espace\FonctionsEspace;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Ni refus ni pause : le compteur, le journal des commandes, et l'arrêt général que le rattrapage arme lui-même. */
const SOURCES_SANS_REFUS = [
    'workspaces' => 'identité de l\'espace',
    'envoi_drapeaux' => 'arrêt général armé et mode témoins rallumé, par le rattrapage, dans chaque espace',
    'envoi_temoins' => 'liste blanche : la perdre ferme',
    'envoi_journal_commandes' => 'places du jour, rendues par les départs du journal',
    'envoi_compteur_global' => 'places du jour, rendues par les départs du journal',
];

/** @return list<string> tables citées par une requête, fonctions SQL ouvertes */
function sourcesDeRequete(string $sql): array
{
    preg_match_all('/\b(?:from|join)\s+(?:public\.)?"?([a-z_][a-z0-9_]*)"?/i', $sql, $m);
    $tables = $m[1];
    preg_match_all('/\b(ne_pas_demarcher_\w+)\s*\(/i', $sql, $f);
    foreach (array_unique($f[1]) as $fonction) {
        array_push($tables, ...sourcesDeRequete((string) DB::table('pg_proc')->where('proname', $fonction)->value('prosrc')));
    }

    return $tables;
}

/**
 * @param  list<string>  $tables
 * @return list<string> tables réelles de la base, sans celles qui sont classées
 */
function sourcesNonClassees(array $tables): array
{
    $reelles = DB::table('pg_tables')->where('schemaname', 'public')->whereIn('tablename', array_values(array_unique($tables)))->pluck('tablename')->all();

    return array_values(array_diff($reelles, array_keys(CaptureRefus::SUIVIES), array_keys(CaptureRefus::NON_SUIVIES), array_keys(SOURCES_SANS_REFUS)));
}

/** @return list<string> */
function sourcesDeLaClasse(string $classe): array
{
    $texte = (string) file_get_contents((string) (new ReflectionClass($classe))->getFileName());
    $code = implode('', array_map(static fn ($j): string => is_array($j) ? (in_array($j[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $j[1]) : $j, token_get_all($texte)));
    preg_match_all('/(?:table|from|join)\(\s*[\'"]([a-z_]+)/i', $code, $m);

    return array_merge($m[1], sourcesDeRequete($code));
}

test('requêtes jouées : la porte ne lit aucune table qui ne soit classée', function () {
    $ws = F::espace('zz-sources');
    $lues = [];
    DB::listen(function (QueryExecuted $q) use (&$lues): void {
        array_push($lues, ...sourcesDeRequete($q->sql));
    });
    $adresse = 'personne@client.example.test';
    $fiche = WorkspaceContext::run($ws, function () use ($ws, $adresse): int {
        $e = F::fiche($ws, 'ZZ', ['siren' => '100000009']);

        return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Fictif', 'email' => $adresse, 'linkedin_url' => 'https://www.linkedin.com/in/zz-fictif']);
    });
    $lues = [];
    WorkspaceContext::run($ws, function () use ($ws, $fiche, $adresse): void {
        (new LecteurFicheDb)->lire($ws, $fiche);
        EnvoiAutorise::oppositionSeule(new DemandeEnvoi($ws, $adresse, [['linkedin_url' => 'https://www.linkedin.com/in/zz-fictif']], 'FR', '100000009', 'zz.example.test', 'ZZ SAS', null, null, 'federations', true, false));
        app(StatutOpposition::class)->pourLignes($ws, [['email' => $adresse, 'siren' => '100000009'], ['empreinte' => ListeSuppression::empreinte($adresse), 'email' => null, 'siren' => null]]);
        (new DepotSocleDb)->adresseOpposee($ws, $adresse);
    });

    // L'instrument voit : chacune des sources de refus connues a bien été lue.
    expect(array_values(array_diff(['opt_out', 'email_suppressions', 'envoi_oppositions', 'envoi_oppositions_registre', 'envoi_oppositions_linkedin', 'rgpd_requests', 'personnes', 'envoi_inscriptions_evenements', 'contacts', 'companies'], $lues)))->toBe([])
        ->and(sourcesNonClassees($lues))->toBe([]);
});

test('texte des classes : aucune table lue par une branche de la porte ne reste sans classement', function (string $classe) {
    expect(sourcesDeLaClasse($classe))->not->toBe([])->and(sourcesNonClassees(sourcesDeLaClasse($classe)))->toBe([]);
})->with([
    EnvoiAutorise::class, StatutOpposition::class, DepotSocleDb::class, NePasDemarcher::class, RegistreOppositionManuel::class, RegistreOppositionLinkedin::class,
    EligibiliteCampagne::class, ListeSuppression::class, LecteurFicheDb::class, RelationAvancee::class, DepotControlesDb::class, FonctionsEspace::class, RepliGenerique::class, GardeApporteurs::class,
]);

test('témoin : une source nouvelle, lue en direct ou par une fonction SQL, est vue', function () {
    DB::statement('CREATE TABLE zz_refus_nouveau (id int)');
    expect(sourcesNonClassees(sourcesDeRequete('select * from "zz_refus_nouveau" where id = ?')))->toBe(['zz_refus_nouveau'])
        ->and(sourcesDeRequete('SELECT ne_pas_demarcher_exclues(?::text[], ?::date)'))->toContain('entreprises_ne_pas_demarcher');
});

test('chaque table suivie existe, avec les colonnes que la capture relit', function () {
    foreach (CaptureRefus::SUIVIES as $table => $regle) {
        $colonnes = DB::getSchemaBuilder()->getColumnListing($table);
        expect($colonnes)->not->toBe([], $table)
            ->and(array_diff([...($regle['cles'] ?? []), ...($regle['photo'] ?? []), ...array_filter([$regle['si'] ?? null, $regle['change'] ?? null])], $colonnes))->toBe([], $table);
    }
});
