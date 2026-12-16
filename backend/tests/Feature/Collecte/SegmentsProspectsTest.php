<?php

use App\Crm\Segments\CanalDisponible;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* V2-13 / V2-49 — segments de prospects par canal. Données fictives (exemple.test, numéros fictifs). */
uses(TestCase::class, RefreshDatabase::class);

function spEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Sp', 'slug' => 'sp-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'site-' . substr($site, 0, 8) . '.exemple.test']);
    WorkspaceContext::set($ws);

    return [$ws, $site];
}

function spProspect(string $ws, string $site, ?string $tel, ?string $fusion = null): string
{
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/' . $id, 'telephone' => $tel, 'moteur' => 'http', 'fusionnee_dans' => $fusion]);

    return $id;
}

it('V2-13 : refuse un canal inconnu et des critères qui ne sont pas un objet', function () {
    [$ws] = spEspace();
    $ligne = ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'nom' => 'A', 'canal' => 'fax'];
    expect(fn () => DB::transaction(fn () => DB::table('segments_prospects')->insert($ligne)))->toThrow(QueryException::class);
    $ligne = ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'nom' => 'A', 'canal' => 'sms', 'criteres' => '[1]'];
    expect(fn () => DB::transaction(fn () => DB::table('segments_prospects')->insert($ligne)))->toThrow(QueryException::class);
});

it('V2-13 : un segment ne se supprime jamais, il se range', function () {
    [$ws] = spEspace();
    $id = (string) Str::uuid();
    DB::table('segments_prospects')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Sud', 'canal' => 'sms']);
    expect(fn () => DB::transaction(fn () => DB::table('segments_prospects')->where('id', $id)->delete()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::statement('TRUNCATE segments_prospects')))->toThrow(QueryException::class);
    DB::table('segments_prospects')->where('id', $id)->update(['archive_le' => now()]);
    expect(DB::table('segments_prospects')->where('id', $id)->whereNotNull('archive_le')->count())->toBe(1);
});

it('V2-13 : un nom est unique par espace', function () {
    [$ws] = spEspace();
    DB::table('segments_prospects')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'nom' => 'Sud', 'canal' => 'telephone']);
    expect(fn () => DB::transaction(fn () => DB::table('segments_prospects')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'nom' => 'Sud', 'canal' => 'sms'])))->toThrow(QueryException::class);
});

it('V2-49 : canal disponible — téléphone, sms (mobile seulement), e-mail jamais deviné, doublons écartés', function () {
    [$ws, $site] = spEspace();
    $fixe = spProspect($ws, $site, '+33140000001');
    $mobile = spProspect($ws, $site, '+33612345678');
    $sans = spProspect($ws, $site, null);
    spProspect($ws, $site, '+33712345679', $mobile);

    $ids = fn (string $canal) => CanalDisponible::appliquer(DB::table('commerciaux_collectes'), $canal)->pluck('id')->sort()->values()->all();
    $att = fn (array $a) => collect($a)->sort()->values()->all();

    expect($ids('telephone'))->toBe($att([$fixe, $mobile]));
    expect($ids('sms'))->toBe([$mobile]);
    expect($ids('email'))->toBe([]);
    expect($sans)->not->toBeIn($ids('telephone'));
    expect(fn () => CanalDisponible::appliquer(DB::table('commerciaux_collectes'), 'fax'))->toThrow(InvalidArgumentException::class);
});

it('V2-49 : canal disponible — écarte les fiches opposées ou effacées, accepte les mobiles d outre-mer, sous le rôle applicatif et sans voir un autre espace', function () {
    [$ws, $site] = spEspace();
    [$autreWs, $autreSite] = spEspace();
    $mobile = spProspect($ws, $site, '+33612345678');
    $opposee = spProspect($ws, $site, '+33612345679');
    $effacee = spProspect($ws, $site, '+33612345680');
    $outreMer = [];
    foreach (['+262692123456', '+590690123456', '+594694123456', '+596696123456', '+262639123456', '+590691123456', '+596697123456'] as $tel) {
        $outreMer[] = spProspect($ws, $site, $tel);
    }
    $fixeOutreMer = spProspect($ws, $site, '+262262123456');
    $autreEspace = spProspect($autreWs, $autreSite, '+33612345681');
    $autreOutreMer = spProspect($autreWs, $autreSite, '+262692999999');
    DB::table('commerciaux_collectes')->where('id', $opposee)->update(['oppose_le' => now()]);
    DB::table('commerciaux_collectes')->where('id', $effacee)->update(['oppose_le' => now()]);
    DB::table('commerciaux_collectes')->where('id', $effacee)->update(['efface_le' => now(), 'telephone' => null, 'url' => 'https://efface.invalid/' . $effacee]);
    $enRegistre = spProspect($ws, $site, '+33612345683'); // numéro au registre d'opposition sans que la fiche porte oppose_le
    DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $ws, 'nature' => 'telephone', 'empreinte' => hash('sha256', '+33612345683')]);
    $effaceeAvecNumero = spProspect($ws, $site, '+33612345682');
    DB::table('commerciaux_collectes')->where('id', $effaceeAvecNumero)->update(['efface_le' => now()]);

    $role = '"' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"';
    $lire = function (string $canal) use ($ws, $role) {
        return DB::transaction(function () use ($ws, $role, $canal) {
            WorkspaceContext::set($ws);
            DB::statement("SET LOCAL ROLE {$role}");

            return CanalDisponible::appliquer(DB::table('commerciaux_collectes'), $canal)->pluck('id')->sort()->values()->all();
        });
    };
    $att = fn (array $a) => collect($a)->sort()->values()->all();

    expect($lire('sms'))->toBe($att([$mobile, ...$outreMer]));
    expect($lire('telephone'))->toBe($att([$mobile, ...$outreMer, $fixeOutreMer]));
    expect($lire('email'))->toBe([]);
    expect($lire('sms'))->not->toContain($opposee, $effacee, $effaceeAvecNumero, $enRegistre, $fixeOutreMer, $autreEspace, $autreOutreMer);
    expect($lire('telephone'))->not->toContain($opposee, $effaceeAvecNumero, $enRegistre, $autreEspace, $autreOutreMer);
});

it('V2-49 : le critère SMS refuse les numéros qui ressemblent à de l outre-mer sans en être', function () {
    [$ws, $site] = spEspace();
    $faux = [];
    foreach (['+262793123456', '+26269123456', '+590692123456', '+594695123456', '+596698123456', '+269639123456', '+262638123456', '+2626391234567'] as $tel) {
        $faux[] = spProspect($ws, $site, $tel);
    }
    expect(CanalDisponible::appliquer(DB::table('commerciaux_collectes'), 'sms')->pluck('id')->all())->toBe([]);
});
