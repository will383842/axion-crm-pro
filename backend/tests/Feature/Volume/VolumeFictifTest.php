<?php

/**
 * L8-11 — générateur de fiches fictives : verrous anti-production et contenu fictif.
 * Volume réduit (2 000 fiches) ; aucune donnée réelle.
 */

use App\Crm\Volume\VerrousVolume;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const ESPACE_VOLUME = 'volume-fictif';

beforeEach(function (): void {
    putenv('VOLUME_FICTIF_AUTORISE=1');
    $_ENV['VOLUME_FICTIF_AUTORISE'] = '1';
    config(['envoi.reel_actif' => false]);
});

afterEach(function (): void {
    putenv('VOLUME_FICTIF_AUTORISE');
    unset($_ENV['VOLUME_FICTIF_AUTORISE']);
});

function generer(int $n = 2000): int
{
    return Artisan::call('crm:volume-fictif', ['--fiches' => $n, '--espace' => ESPACE_VOLUME]);
}

function idEspace(): ?string
{
    return DB::table('workspaces')->where('slug', ESPACE_VOLUME)->value('id');
}

it('génère les fiches dans l\'espace volume-fictif', function (): void {
    expect(generer())->toBe(0);
    expect(DB::table('contacts')->where('workspace_id', idEspace())->count())->toBe(2000);
    expect(DB::table('companies')->where('workspace_id', idEspace())->count())->toBeGreaterThan(100);
    expect(DB::table('activities')->where('workspace_id', idEspace())->count())->toBeGreaterThan(2000);
    expect(DB::table('business_events')->where('workspace_id', idEspace())->count())->toBe(2000);
});

it('refuse en production', function (): void {
    $r = VerrousVolume::refus('production', false, '127.0.0.1', '1', 0);
    expect($r)->toHaveCount(1)->and($r[0])->toContain('APP_ENV');
});

it('refuse si l\'envoi réel est actif', function (): void {
    $r = VerrousVolume::refus('testing', true, '127.0.0.1', '1', 0);
    expect($r)->toHaveCount(1)->and($r[0])->toContain('ENVOI_REEL_ACTIF');
});

it('refuse un hôte de base hors liste fermée', function (): void {
    $r = VerrousVolume::refus('testing', false, 'db.exemple.invalid', '1', 0);
    expect($r)->toHaveCount(1)->and($r[0])->toContain('hôte');
});

it('refuse sans VOLUME_FICTIF_AUTORISE=1', function (): void {
    expect(VerrousVolume::refus('testing', false, 'localhost', null, 0))->toHaveCount(1);
    expect(VerrousVolume::refus('testing', false, 'localhost', '0', 0))->toHaveCount(1);
});

it('refuse une base de plus de 1000 fiches hors espace', function (): void {
    expect(VerrousVolume::refus('testing', false, '127.0.0.1', '1', 1000))->toBe([]);
    expect(VerrousVolume::refus('testing', false, '127.0.0.1', '1', 1001))->toHaveCount(1);
});

it('la commande refuse sans autorisation et n\'écrit rien', function (): void {
    putenv('VOLUME_FICTIF_AUTORISE');
    unset($_ENV['VOLUME_FICTIF_AUTORISE']);
    expect(generer(50))->toBe(1);
    expect(idEspace())->toBeNull();
});

it('la commande refuse une base contenant 1001 fiches hors espace', function (): void {
    $ws = (string) DB::table('workspaces')->insertGetId(['slug' => 'autre', 'name' => 'Autre'], 'id');
    $co = DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '000000001', 'denomination' => 'X'], 'id');
    DB::statement(
        "insert into contacts (workspace_id, company_id, last_name) select ?, ?, 'N' || g from generate_series(1, 1001) g",
        [$ws, $co],
    );
    expect(generer(50))->toBe(1);
    expect(idEspace())->toBeNull();
});

it('toutes les adresses finissent en .invalid, sans téléphone', function (): void {
    generer();
    $ws = idEspace();
    expect(DB::table('contacts')->where('workspace_id', $ws)->where('email', 'not like', '%.invalid')->count())->toBe(0);
    expect(DB::table('contacts')->where('workspace_id', $ws)->whereNotNull('email')->count())->toBe(2000);
    expect(DB::table('contacts')->where('workspace_id', $ws)->whereNotNull('phone')->count())->toBe(0);
    expect(DB::table('companies')->where('workspace_id', $ws)->whereNotNull('phone')->count())->toBe(0);
    expect(DB::table('companies')->where('workspace_id', $ws)->whereNotNull('email_generic')->where('email_generic', 'not like', '%.invalid')->count())->toBe(0);
});

it('aucun SIREN généré ne passe la clé de Luhn', function (): void {
    generer();
    $valides = 0;
    foreach (DB::table('companies')->where('workspace_id', idEspace())->pluck('siren') as $siren) {
        $somme = 0;
        foreach (str_split(strrev((string) $siren)) as $i => $c) {
            $d = (int) $c * ($i % 2 === 1 ? 2 : 1);
            $somme += $d > 9 ? $d - 9 : $d;
        }
        $valides += $somme % 10 === 0 ? 1 : 0;
    }
    expect($valides)->toBe(0);
});

it('rejouer ne double pas', function (): void {
    generer();
    expect(generer())->toBe(0);
    expect(DB::table('contacts')->where('workspace_id', idEspace())->count())->toBe(2000);
    expect(DB::table('companies')->where('workspace_id', idEspace())->count())->toBeLessThan(2000);
});

it('refuse de rejouer si l\'espace contient une fiche non fictive', function (): void {
    generer(100);
    $ws = idEspace();
    $co = DB::table('companies')->where('workspace_id', $ws)->value('id');
    DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $co, 'last_name' => 'Réelle']);
    expect(generer(200))->toBe(1);
});

it('n\'écrit rien hors de l\'espace volume-fictif', function (): void {
    $tables = ['workspaces', 'users', 'envoi_inscriptions', 'envoi_messages', 'envoi_boites'];
    $avant = array_map(fn ($t) => DB::table($t)->count(), $tables);
    generer();
    $apres = array_map(fn ($t) => DB::table($t)->count(), $tables);
    expect($apres[0])->toBe($avant[0] + 1);
    expect(array_slice($apres, 1))->toBe(array_slice($avant, 1));
    expect(DB::table('contacts')->where('workspace_id', '!=', idEspace())->count())->toBe(0);
});

it('la commande refuse en production et n\'écrit rien', function (): void {
    config(['app.env' => 'production']);
    expect(generer(50))->toBe(1);
    expect(idEspace())->toBeNull();
});

it('la commande refuse si l\'envoi réel est actif et n\'écrit rien', function (): void {
    config(['envoi.reel_actif' => true]);
    expect(generer(50))->toBe(1);
    expect(idEspace())->toBeNull();
});

it('la commande refuse un hôte de base hors liste et n\'écrit rien', function (): void {
    $connexion = config('database.default');
    config(["database.connections.{$connexion}.host" => 'db.exemple.invalid']);
    expect(generer(50))->toBe(1);
    expect(idEspace())->toBeNull();
});

it('chaque verrou refuse seul : tous les autres sont au vert', function (): void {
    // Garde-fou du test : sans verrou actif, la commande passe (sinon les refus ci-dessus ne prouveraient rien).
    expect(generer(50))->toBe(0);
    expect(idEspace())->not->toBeNull();
});

it('un paquet qui échoue est annulé en bloc : pas de fiche sans activités ni événements', function (): void {
    DB::unprepared(<<<'SQL'
        create function zz_panne_volume() returns trigger language plpgsql as $$
        begin
            if new.resource_id = '1500' then raise exception 'panne simulée'; end if;
            return new;
        end $$;
        create trigger zz_panne_volume before insert on business_events
            for each row execute function zz_panne_volume();
        SQL);

    expect(fn () => Artisan::call('crm:volume-fictif', ['--fiches' => 2000, '--paquet' => 1000, '--espace' => ESPACE_VOLUME]))
        ->toThrow(QueryException::class);

    $ws = idEspace();
    expect(DB::table('contacts')->where('workspace_id', $ws)->count())->toBe(1000);
    expect(DB::table('business_events')->where('workspace_id', $ws)->count())->toBe(1000);
    expect(DB::table('activities')->where('workspace_id', $ws)->count())->toBe(4000);
});

it('l\'espace courant de la session est remis à vide même après une erreur', function (): void {
    DB::unprepared(<<<'SQL'
        create function zz_panne_volume() returns trigger language plpgsql as $$
        begin raise exception 'panne simulée'; end $$;
        create trigger zz_panne_volume before insert on business_events
            for each row execute function zz_panne_volume();
        SQL);

    expect(fn () => generer(50))->toThrow(QueryException::class);

    expect((string) DB::scalar("select current_setting('app.current_workspace_id', true)"))->toBe('');
});

it('aucune inscription d\'envoi active ni message réservé n\'est touché par la commande', function (): void {
    // Lignes témoins posées AVANT : la commande ne doit ni les modifier ni en ajouter.
    $ws = (string) DB::table('workspaces')->insertGetId(['slug' => 'autre', 'name' => 'Autre'], 'id');
    $co = DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '000000001', 'denomination' => 'X'], 'id');
    $ct = DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'last_name' => 'Témoin'], 'id');
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Témoin']);
    $inscription = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert([
        'id' => $inscription, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $ct, 'entreprise_id' => $co,
        'empreinte_adresse' => hash('sha256', 'temoin'), 'statut' => 'active', 'prochaine_echeance' => now(),
        'version_figee' => json_encode(['etapes' => [1]]),
    ]);
    DB::table('envoi_messages')->insert([
        'workspace_id' => $ws, 'inscription_id' => $inscription, 'etape' => 1, 'statut' => 'reserve',
        'message_id' => '<temoin@exemple.invalid>',
    ]);

    generer();

    expect(DB::table('envoi_inscriptions')->count())->toBe(1);
    expect(DB::table('envoi_inscriptions')->where('statut', 'active')->count())->toBe(1);
    expect(DB::table('envoi_messages')->count())->toBe(1);
    expect(DB::table('envoi_messages')->where('statut', 'reserve')->count())->toBe(1);
});
