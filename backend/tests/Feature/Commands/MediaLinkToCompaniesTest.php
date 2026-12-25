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
