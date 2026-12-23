<?php

use App\Crm\Taxonomy;
use Database\Seeders\GovernedTagsSeeder;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * ÉTIQUETTES GOUVERNÉES REJOUÉES SOUS LE RÔLE DE PRODUCTION (`axion_app`).
 *
 * Sous `axion` (SUPERUSER) la RLS ne mord pas : un seeder sans contexte
 * d'espace y passe, et meurt en production (42501). On sème donc par le
 * propriétaire, on joue sur `pgsql_app` DANS une transaction annulée à la fin
 * (le seeder écrit dans tous les espaces : rien ne doit rester en base).
 */
const ETIQ_ANCIEN = 'Rendez-vous — Diagnostic IA';
const ETIQ_NOUVEAU = 'Rendez-vous — Premier échange';

function etiqProprio(): Connection
{
    return DB::connection('pgsql_owner');
}

/** Un espace, une fiche, l'étiquette `rdv:diagnostic` et leur lien. */
function etiqSemer(string $nom = ETIQ_ANCIEN, ?string $couleur = null, bool $supprime = false): string
{
    $espace = (string) Str::uuid();
    $dates = ['created_at' => now(), 'updated_at' => now()];
    etiqProprio()->table('workspaces')->insert($dates + [
        'id' => $espace, 'slug' => 'zz-etiq-' . substr($espace, 0, 8), 'name' => 'ZZ etiquettes', 'settings' => '{}',
        'cost_cap_eur' => 100, 'is_active' => true, 'deleted_at' => $supprime ? now() : null,
    ]);
    $fiche = etiqProprio()->table('companies')->insertGetId($dates + [
        'workspace_id' => $espace, 'siren' => '9' . random_int(10000000, 99999999), 'denomination' => 'ZZ SAS',
        'signals' => '{}', 'metadata' => '{}', 'quality_score' => 0,
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
    ]);
    $tag = etiqProprio()->table('tags')->insertGetId($dates + [
        'workspace_id' => $espace, 'slug' => 'rdv:diagnostic', 'name' => $nom, 'color' => $couleur,
        'category' => 'intent', 'kind' => 'auto', 'rules' => '{}', 'is_locked' => true,
    ]);
    etiqProprio()->table('company_tag')->insert([
        'company_id' => $fiche, 'tag_id' => $tag, 'workspace_id' => $espace,
        'assigned_at' => now(), 'assigned_by' => 'auto-rule',
    ]);

    return $espace;
}

/** @return list<object> étiquettes de l'espace (`ctid` change à CHAQUE écriture de la ligne) */
function etiqLire(string $espace): array
{
    DB::select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $espace]);
    $lignes = DB::select('SELECT t.ctid::text AS version, t.id, t.slug, t.name, t.color,
        (SELECT count(*) FROM company_tag ct WHERE ct.tag_id = t.id) AS liens
        FROM tags t WHERE t.workspace_id = ? ORDER BY t.id', [$espace]);
    DB::select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', '']);

    return $lignes;
}

function etiqRdv(string $espace): object
{
    return collect(etiqLire($espace))->firstWhere('slug', 'rdv:diagnostic');
}

function etiqCommande(string $options = ''): string
{
    expect(Artisan::call(trim('crm:etiquettes:renommer ' . $options)))->toBe(0);

    return Artisan::output();
}

beforeEach(function () {
    $this->precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
    DB::disconnect('pgsql_app');
    DB::setDefaultConnection($this->precedente);
    $semes = etiqProprio()->table('workspaces')->where('name', 'ZZ etiquettes')->pluck('id');
    foreach (['company_tag', 'companies', 'tags'] as $table) {
        etiqProprio()->table($table)->whereIn('workspace_id', $semes)->delete();
    }
    etiqProprio()->table('workspaces')->whereIn('id', $semes)->delete();
    etiqProprio()->disconnect();
});

test('TÉMOIN — la connexion est bien axion_app, soumis à la RLS', function () {
    $role = DB::selectOne('SELECT rolname, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
    expect([$role->rolname, $role->rolsuper, $role->rolbypassrls])->toBe(['axion_app', false, false]);
});

test('le seeder renomme par la clé stable dans chaque espace, garde identifiant, couleur et rattachements', function () {
    $espaces = [etiqSemer(couleur: 'rose'), etiqSemer()];
    $avant = array_map(etiqRdv(...), $espaces);

    (new GovernedTagsSeeder)->run();

    foreach ($espaces as $i => $espace) {
        $apres = etiqRdv($espace);
        expect($apres->name)->toBe(ETIQ_NOUVEAU)
            ->and([$apres->id, $apres->color, $apres->liens])->toBe([$avant[$i]->id, $avant[$i]->color, 1]);
    }

    $vivier = (string) DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id');
    expect(array_column(etiqLire($vivier), 'slug'))->toContain('cand-ia:oui')->not->toContain('rdv:diagnostic');
});

test('rejoué, le seeder ne réécrit aucune ligne', function () {
    $espace = etiqSemer();
    (new GovernedTagsSeeder)->run();
    $premier = etiqLire($espace);
    (new GovernedTagsSeeder)->run();

    expect(count($premier))->toBeGreaterThan(30)
        ->and(etiqLire($espace))->toEqual($premier);
});

test('ni le seeder ni la commande n\'écrasent un nom ou une couleur choisis par une personne', function () {
    $espace = etiqSemer('Mon libellé à moi', 'violet');
    (new GovernedTagsSeeder)->run();
    $sortie = etiqCommande('--appliquer');

    expect([etiqRdv($espace)->name, etiqRdv($espace)->color])->toBe(['Mon libellé à moi', 'violet'])
        ->and($sortie)->toContain('Noms personnalisés conservés : 1')
        ->and($sortie)->not->toContain('Mon libellé');
});

test('la commande est un essai par défaut : elle annonce ancien, nouveau et nombre, sans rien écrire', function () {
    $espaces = [etiqSemer(), etiqSemer()];
    $avant = array_map(etiqLire(...), $espaces);
    $sortie = etiqCommande();

    expect($sortie)->toContain('ESSAI — rien n\'a été écrit')
        ->and($sortie)->toContain('  rdv:diagnostic : ' . ETIQ_ANCIEN . ' → ' . ETIQ_NOUVEAU . ' : 2')
        ->and($sortie)->toContain('Étiquettes à renommer : 2')
        ->and(array_map(etiqLire(...), $espaces))->toEqual($avant);
});

test('--appliquer renomme ce que l\'essai annonce, ne crée rien, ignore un espace supprimé, puis n\'a plus rien à faire', function () {
    $espaces = [etiqSemer(), etiqSemer()];
    $supprime = etiqSemer(supprime: true);

    expect(etiqCommande('--appliquer'))->toContain('APPLIQUÉ')->toContain('Étiquettes renommées : 2');
    foreach ($espaces as $espace) {
        expect(etiqLire($espace))->toHaveCount(1)
            ->and([etiqRdv($espace)->name, etiqRdv($espace)->liens])->toBe([ETIQ_NOUVEAU, 1]);
    }
    expect(etiqRdv($supprime)->name)->toBe(ETIQ_ANCIEN)
        ->and(etiqCommande('--appliquer'))->toContain('Étiquettes renommées : 0');
});

test('--essai et --appliquer ensemble sont refusés', function () {
    expect(Artisan::call('crm:etiquettes:renommer --essai --appliquer'))->toBe(1);
});

test('chaque ancien nom vise une étiquette du référentiel et diffère du nom actuel', function () {
    foreach (GovernedTagsSeeder::ANCIENS_NOMS as $slug => $anciens) {
        expect(array_key_exists($slug, GovernedTagsSeeder::referential()))->toBeTrue()
            ->and($anciens)->not->toContain(GovernedTagsSeeder::referential()[$slug]['name']);
    }
});
