<?php

use App\Console\Commands\MediaLinkToCompanies;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function linkWorkspace(): Workspace
{
    return Workspace::create([
        'id' => (string) Str::uuid(),
        'slug' => 'lk-' . Str::random(6),
        'name' => 'WS Link',
    ]);
}

function insertCompany(string $ws, string $siren, string $denomination): int
{
    return DB::table('companies')->insertGetId([
        'workspace_id' => $ws,
        'siren' => $siren,
        'denomination' => $denomination,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function insertAutonomousMedia(string $ws, array $attrs): int
{
    return DB::table('media')->insertGetId(array_merge([
        'workspace_id' => $ws,
        'name' => 'Média',
        'media_type' => 'presse_quotidien',
        'created_at' => now(),
        'updated_at' => now(),
    ], $attrs));
}

it('rattache par SIREN exact', function () {
    $ws = linkWorkspace();
    $companyId = insertCompany($ws->id, '123456789', 'Société Éditrice Alpha');
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Journal Alpha', 'siren' => '123456789']);

    $this->artisan('media:link-to-companies')->assertExitCode(0);

    expect((int) DB::table('media')->where('id', $mediaId)->value('company_id'))->toBe($companyId);
});

it('rattache par nom exact UNIQUE (publisher)', function () {
    $ws = linkWorkspace();
    $companyId = insertCompany($ws->id, '222222222', 'Editions Beta');
    // publisher exact (accents/casse absorbés par normalize_name).
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Le Titre Beta', 'publisher' => 'Éditions Beta']);

    $this->artisan('media:link-to-companies')->assertExitCode(0);

    expect((int) DB::table('media')->where('id', $mediaId)->value('company_id'))->toBe($companyId);
});

it('NE rattache PAS un nom ambigu (2 companies même nom normalisé)', function () {
    $ws = linkWorkspace();
    insertCompany($ws->id, '333333333', 'Groupe Presse');
    insertCompany($ws->id, '444444444', 'Groupe Presse'); // homonyme → ambiguïté
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Mag Gamma', 'publisher' => 'Groupe Presse']);

    $this->artisan('media:link-to-companies')->assertExitCode(0);

    // Garde-fou HAVING count(*)=1 : aucun rattachement.
    expect(DB::table('media')->where('id', $mediaId)->value('company_id'))->toBeNull();
});

it('NE rattache PAS quand aucune company ne correspond', function () {
    $ws = linkWorkspace();
    insertCompany($ws->id, '555555555', 'Autre Chose');
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Média Inconnu', 'publisher' => 'Editeur Absent']);

    $this->artisan('media:link-to-companies')->assertExitCode(0);

    expect(DB::table('media')->where('id', $mediaId)->value('company_id'))->toBeNull();
});

it('est idempotent et --dry-run n\'écrit rien', function () {
    $ws = linkWorkspace();
    $companyId = insertCompany($ws->id, '666666666', 'Editeur Delta');
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Titre Delta', 'siren' => '666666666']);

    // dry-run : ne touche rien.
    $this->artisan('media:link-to-companies', ['--dry-run' => true])->assertExitCode(0);
    expect(DB::table('media')->where('id', $mediaId)->value('company_id'))->toBeNull();

    // run réel puis 2e run : company_id stable, ne retraite que company_id IS NULL.
    $this->artisan('media:link-to-companies')->assertExitCode(0);
    $this->artisan('media:link-to-companies')->assertExitCode(0);
    expect((int) DB::table('media')->where('id', $mediaId)->value('company_id'))->toBe($companyId);
});

/** @return list<array{methode: string, liens: list<array{media: int, entreprise: int}>}> */
function liensJournalises(string $ws): array
{
    return DB::table('business_events')->where('workspace_id', $ws)->where('action', MediaLinkToCompanies::EVENEMENT_RATTACHEMENT)
        ->orderBy('id')->pluck('context')->map(static fn ($c): array => json_decode((string) $c, true))->all();
}

it('journalise les liens par paquets bornés', function () {
    $ws = linkWorkspace();
    $companyId = insertCompany($ws->id, '777777777', 'Editeur Epsilon');
    $n = MediaLinkToCompanies::LIENS_PAR_LIGNE + 1;
    $ids = array_map(fn (int $i): int => insertAutonomousMedia($ws->id, ['name' => "Titre {$i}", 'siren' => '777777777']), range(1, $n));

    $this->artisan('media:link-to-companies')->assertExitCode(0);

    $lignes = liensJournalises($ws->id);
    $liens = array_merge(...array_column($lignes, 'liens'));
    expect(array_map(static fn (array $l): int => count($l['liens']), $lignes))->toBe([$n - 1, 1])
        ->and(collect($liens)->pluck('media')->sort()->values()->all())->toBe($ids)
        ->and(array_unique(array_column($liens, 'entreprise')))->toBe([$companyId]);
});

it('ne journalise rien à blanc, ni pour une ligne que la base n\'a pas écrite', function () {
    $ws = linkWorkspace();
    insertCompany($ws->id, '888888888', 'Editeur Zeta');
    $ecrit = insertAutonomousMedia($ws->id, ['name' => 'Titre écrit', 'siren' => '888888888']);
    $refuse = insertAutonomousMedia($ws->id, ['name' => 'Titre non écrit', 'siren' => '888888888']);

    $this->artisan('media:link-to-companies', ['--dry-run' => true])->assertExitCode(0);
    expect(liensJournalises($ws->id))->toBe([]);

    // Déclencheur d'essai (annulé avec la transaction du test) : l'écriture de ce média est ignorée par la base.
    DB::unprepared("CREATE FUNCTION zz_lien_ignore() RETURNS trigger AS \$f\$ BEGIN IF NEW.id = {$refuse} THEN RETURN NULL; END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_lien_ignore BEFORE UPDATE ON media FOR EACH ROW EXECUTE FUNCTION zz_lien_ignore();");
    $this->artisan('media:link-to-companies')->assertExitCode(0);

    expect(DB::table('media')->where('id', $refuse)->value('company_id'))->toBeNull()
        ->and(array_column(array_merge(...array_column(liensJournalises($ws->id), 'liens')), 'media'))->toBe([$ecrit]);
});

it('ne pose aucun lien si le journal est en panne', function () {
    $ws = linkWorkspace();
    insertCompany($ws->id, '999999999', 'Editeur Eta');
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Titre Eta', 'siren' => '999999999']);
    DB::unprepared("CREATE FUNCTION zz_journal_panne() RETURNS trigger AS \$f\$ BEGIN RAISE EXCEPTION 'panne simulée'; END \$f\$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_journal_panne BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_journal_panne();");

    $this->artisan('media:link-to-companies')->assertExitCode(1);

    expect(DB::table('media')->where('id', $mediaId)->value('company_id'))->toBeNull();
});

/** @return array<int, ?int> média => entreprise */
function entreprisesDesMedias(int ...$medias): array
{
    return array_map(static fn (int $m): ?int => ($v = DB::table('media')->where('id', $m)->value('company_id')) === null ? null : (int) $v, $medias);
}

it('ne compte comme porteuses d\'un nom que les entreprises vivantes du même espace', function () {
    [$ws, $autre] = [linkWorkspace(), linkWorkspace()];
    // Homonyme à la corbeille, homonyme d'un autre espace : le nom reste porté par UNE entreprise.
    $theta = insertCompany($ws->id, '100000001', 'Editeur Theta');
    DB::table('companies')->where('id', insertCompany($ws->id, '100000002', 'Editeur Theta'))->update(['deleted_at' => now()]);
    insertCompany($autre->id, '100000003', 'Editeur Theta');
    // Seule porteuse à la corbeille, ou dans l'autre espace : aucun lien. Nom vide une fois normalisé : jamais comparé.
    DB::table('companies')->where('id', insertCompany($ws->id, '100000004', 'Editeur Iota'))->update(['deleted_at' => now()]);
    insertCompany($autre->id, '100000005', 'Editeur Kappa');
    insertCompany($ws->id, '100000006', '');

    $medias = array_map(fn (string $nom): int => insertAutonomousMedia($ws->id, ['name' => $nom]), ['Éditeur  Theta', 'Editeur Iota', 'Editeur Kappa', '']);
    $efface = insertAutonomousMedia($ws->id, ['name' => 'Editeur Theta', 'deleted_at' => now()]);

    $this->artisan('media:link-to-companies')->assertExitCode(0);

    expect(entreprisesDesMedias(...[...$medias, $efface]))->toBe([$theta, null, null, null, null]);
});

it('donne la priorité au SIREN, même en attente derrière la limite', function () {
    $ws = linkWorkspace();
    $siren = insertCompany($ws->id, '100000011', 'Editeur Lambda');
    insertCompany($ws->id, '100000012', 'Editeur Mu');
    $medias = array_map(fn (string $nom): int => insertAutonomousMedia($ws->id, ['name' => $nom, 'siren' => '100000011']), ['Titre un', 'Editeur Mu']);

    $this->artisan('media:link-to-companies', ['--limit' => 1])->assertExitCode(0);
    expect(entreprisesDesMedias(...$medias))->toBe([$siren, null]); // le second attend son tour, jamais pris par son nom

    $this->artisan('media:link-to-companies', ['--limit' => 1])->assertExitCode(0);
    expect(entreprisesDesMedias(...$medias))->toBe([$siren, $siren]);
});

it('pose la même limite, dans l\'ordre des médias, à travers plusieurs lots de noms', function () {
    $ws = linkWorkspace();
    $nu = insertCompany($ws->id, '100000021', 'Editeur Nu');
    $debut = insertAutonomousMedia($ws->id, ['name' => 'Editeur Nu']);
    DB::insert("INSERT INTO media (workspace_id, name, media_type) SELECT ?, 'Sans éditeur ' || i, 'presse_revue' FROM generate_series(1, ?::int) i", [$ws->id, MediaLinkToCompanies::LOT_NOMS]);
    $suite = array_map(fn (int $i): int => insertAutonomousMedia($ws->id, ['name' => 'Editeur Nu']), range(1, 3));

    $this->artisan('media:link-to-companies', ['--limit' => 3])->assertExitCode(0);

    expect(entreprisesDesMedias($debut, ...$suite))->toBe([$nu, $nu, $nu, null])
        ->and(liensJournalises($ws->id))->toHaveCount(1)
        ->and(liensJournalises($ws->id)[0]['methode'])->toBe('nom');
});

it('s\'arrête au délai, le dit, sort en erreur et ne laisse aucun lien', function () {
    $ws = linkWorkspace();
    insertCompany($ws->id, '100000031', 'Editeur Xi');
    $mediaId = insertAutonomousMedia($ws->id, ['name' => 'Editeur Xi']);
    DB::unprepared('CREATE FUNCTION zz_journal_lent() RETURNS trigger AS $f$ BEGIN PERFORM pg_sleep(20); RETURN NEW; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_journal_lent BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_journal_lent();');
    $debut = microtime(true);

    $this->artisan('media:link-to-companies', ['--delai' => '0.5'])->expectsOutputToContain('ARRÊTÉE, délai de 0.5 s dépassé')->assertExitCode(1);

    expect(microtime(true) - $debut)->toBeLessThan(10.0)
        ->and(entreprisesDesMedias($mediaId))->toBe([null])
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');
});

it('borne aussi la durée TOTALE : plus aucun espace n\'est commencé au-delà, c\'est dit, et ce qui est fait reste', function () {
    $medias = array_map(function (string $siren): int {
        $ws = linkWorkspace();
        insertCompany($ws->id, $siren, 'Editeur Rho');

        return insertAutonomousMedia($ws->id, ['name' => 'Titre Rho', 'siren' => $siren]);
    }, ['100000061', '100000062']);
    // Le journal du premier espace prend plus que la durée totale : le second attend la semaine suivante.
    DB::unprepared('CREATE FUNCTION zz_journal_lent() RETURNS trigger AS $f$ BEGIN PERFORM pg_sleep(1.2); RETURN NEW; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_journal_lent BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_journal_lent();');

    $this->artisan('media:link-to-companies', ['--delai-total' => '1'])->expectsOutputToContain('durée totale de 1 s atteinte')->assertExitCode(1);

    expect(array_filter(entreprisesDesMedias(...$medias)))->toHaveCount(1);
});

it('repose le temps restant avant chaque ligne du journal : une étape ne dépasse pas son délai', function () {
    $ws = linkWorkspace();
    insertCompany($ws->id, '100000071', 'Editeur Sigma');
    DB::insert("INSERT INTO media (workspace_id, name, media_type, siren) SELECT ?, 'Titre ' || i, 'presse_revue', '100000071' FROM generate_series(1, ?::int) i", [$ws->id, 10 * MediaLinkToCompanies::LIENS_PAR_LIGNE]);
    DB::unprepared('CREATE FUNCTION zz_journal_lent() RETURNS trigger AS $f$ BEGIN PERFORM pg_sleep(0.4); RETURN NEW; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_journal_lent BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_journal_lent();');

    $this->artisan('media:link-to-companies', ['--delai' => '1'])->expectsOutputToContain('ARRÊTÉE, délai de 1 s dépassé')->assertExitCode(1);

    expect(DB::table('media')->where('workspace_id', $ws->id)->whereNotNull('company_id')->count())->toBe(0);
});

it('borne aussi les autres tâches « médias » qui lisent les entreprises, puis rend le délai', function (string $commande) {
    linkWorkspace();
    $delais = [];
    DB::listen(function ($requete) use (&$delais) {
        if (str_starts_with($requete->sql, 'SET statement_timeout')) {
            $delais[] = $requete->sql;
        }
    });

    $this->artisan($commande)->assertExitCode(0);

    expect(array_unique($delais))->toBe(['SET statement_timeout = 900000']) // une fois par espace actif
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');
})->with(['media:extract-from-companies', 'media:sync-from-companies', 'media:sync-emissions-from-parent']);

it('une autre tâche « médias » qui dépasse le délai le dit et sort en erreur', function () {
    $ws = linkWorkspace();
    DB::table('companies')->where('id', insertCompany($ws->id, '100000041', 'Editeur Omicron'))->update(['naf' => '58.13Z']);
    DB::unprepared('CREATE FUNCTION zz_media_lent() RETURNS trigger AS $f$ BEGIN PERFORM pg_sleep(20); RETURN NEW; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_media_lent BEFORE INSERT ON media FOR EACH ROW EXECUTE FUNCTION zz_media_lent();');

    $this->artisan('media:extract-from-companies', ['--delai' => '0.5'])->expectsOutputToContain('ARRÊTÉE, délai de 0.5 s dépassé')->assertExitCode(1);

    expect(DB::table('media')->where('workspace_id', $ws->id)->whereNull('deleted_at')->count())->toBe(0);
});

it('dit « délai dépassé » quand la coupure tombe sur la lecture des oppositions, sans rien écrire', function () {
    $ws = linkWorkspace();
    DB::table('companies')->where('id', insertCompany($ws->id, '100000051', 'Editeur Pi'))->update(['naf' => '58.13Z']);
    // Une AUTRE session tient le registre des oppositions : sa lecture attend le verrou, et le délai la coupe pour de vrai.
    $c = config('database.connections.pgsql_owner');
    $tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiers->beginTransaction();
    $tiers->exec('LOCK TABLE envoi_oppositions_registre IN ACCESS EXCLUSIVE MODE');
    DB::beginTransaction(); // la coupure annule la transaction en cours : le point de retour la rend utilisable pour la suite
    try {
        $this->artisan('media:extract-from-companies', ['--delai' => '0.5'])->expectsOutputToContain('ARRÊTÉE, délai de 0.5 s dépassé')->assertExitCode(1)->run();
    } finally {
        DB::rollBack();
        $tiers->rollBack();
    }

    expect(DB::table('media')->where('workspace_id', $ws->id)->whereNull('deleted_at')->count())->toBe(0);
});
