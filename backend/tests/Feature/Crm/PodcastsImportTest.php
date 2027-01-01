<?php

/**
 * PODCASTS — l'objet `podcast` de `crm:presse:importer` (table `media_podcasts`).
 *
 * Fixtures FICTIVES uniquement (dépôt PUBLIC) : identifiants
 * `presse:podcast:zz-…`, noms « ZZ », domaines `.example.invalid`.
 */

use App\Crm\Campagnes\GardePresse;
use App\Crm\Relations\RelationsProspection;
use App\Support\ListeSuppression;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.scrape_funnel.validate_mx' => false, 'crm.ingest.business_workspace' => 'axion-ia']);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $this->seed(ScrapingSourcesSeeder::class);
});

afterEach(function () {
    foreach ($GLOBALS['zz_pod_fichiers'] ?? [] as $f) {
        @unlink($f);
    }
    $GLOBALS['zz_pod_fichiers'] = [];
});

/**
 * @param  array<string, mixed>  $surcharge  clés de la ligne
 * @param  array<string, mixed>  $podcast  clés de l'objet podcast
 * @return array<string, mixed>
 */
function podLigne(array $surcharge = [], array $podcast = []): array
{
    return array_replace([
        'identifiant' => 'presse:podcast:zz-atelier',
        'nom' => 'ZZ Atelier des ondes',
        'type' => 'podcast',
        'departement' => '69',
        'ville' => 'ZZVILLE',
        'site' => 'https://zz-atelier.example.invalid',
        'email_redaction' => 'contact@zz-atelier.example.invalid',
        'theme' => 'Économie',
        'journaliste' => [
            'prenom' => 'Zoe', 'nom' => 'ZZANIMATRICE', 'fonction' => 'Animateur de podcast',
            'email' => 'zoe@zz-atelier.example.invalid', 'acces' => 'email_redaction',
        ],
        'podcast' => array_replace([
            'premier_episode' => '2021-03-01',
            'dernier_episode' => '2026-11-15',
            'nombre_episodes' => 42,
            'flux_rss' => 'https://zz-atelier.example.invalid/flux.xml',
            'note' => 71,
            'note_detail' => ['anciennete' => 80, 'regularite' => 60],
            'source_url' => 'https://zz-atelier.example.invalid/contact',
            'releve_le' => '2026-12-01',
        ], $podcast),
    ], $surcharge);
}

/**
 * @param  list<array<string, mixed>>  $lignes
 * @return array{code: int, sortie: string}
 */
function podImporter(array $lignes, array $options = []): array
{
    $chemin = (string) tempnam(sys_get_temp_dir(), 'zz-pod-');
    $GLOBALS['zz_pod_fichiers'][] = $chemin;
    file_put_contents($chemin, implode("\n", array_map(
        static fn (array $l): string => (string) json_encode($l, JSON_UNESCAPED_UNICODE),
        $lignes,
    )) . "\n");
    $code = Artisan::call('crm:presse:importer', ['file' => $chemin, '--compteurs-seulement' => true] + $options);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

function podRangee(): ?stdClass
{
    return DB::table('media_podcasts')->first();
}

test('une ligne complete cree la fiche, le media, le podcast et l animateur', function () {
    $r = podImporter([podLigne()]);

    expect($r['code'])->toBe(0);
    $media = DB::table('media')->where('workspace_id', $this->espace)->first();
    expect($media->media_type)->toBe('podcast');
    $p = podRangee();
    expect((int) $p->media_id)->toBe((int) $media->id)
        ->and($p->workspace_id)->toBe($this->espace)
        ->and($p->premier_episode)->toBe('2021-03-01')
        ->and($p->dernier_episode)->toBe('2026-11-15')
        ->and((int) $p->nombre_episodes)->toBe(42)
        ->and((int) $p->note)->toBe(71)
        ->and(json_decode($p->note_detail, true))->toBe(['anciennete' => 80, 'regularite' => 60])
        ->and($p->flux_rss)->toBe('https://zz-atelier.example.invalid/flux.xml')
        ->and($p->source_url)->toBe('https://zz-atelier.example.invalid/contact')
        ->and($p->releve_le)->toBe('2026-12-01');
    expect(DB::table('contacts')->where('role', 'Animateur de podcast')->count())->toBe(1);
});

test('chaque rejet de l objet podcast est compte par son motif, sans rien ecrire ni citer de valeur', function (array $ligne, string $motif) {
    $r = podImporter([$ligne]);

    expect($r['sortie'])->toContain($motif . ' : 1')->not->toContain('ZZ Atelier')->not->toContain('example.invalid');
    expect(DB::table('media_podcasts')->count())->toBe(0)
        ->and(DB::table('media')->count())->toBe(0);
})->with([
    'objet qui n en est pas un' => [podLigne(['podcast' => 'oui']), 'podcast_invalide'],
    'cle inconnue' => [podLigne([], ['telephone_animateur' => '06 00 00 00 00']), 'cle_inconnue'],
    'telephone de l animateur' => [podLigne(['journaliste' => ['nom' => 'ZZA', 'telephone' => '06 00 00 00 00']]), 'journaliste_invalide'],
    'type autre que podcast' => [podLigne(['type' => 'radio']), 'podcast_hors_type'],
    'identifiant hors podcast' => [podLigne(['identifiant' => 'presse:zz:atelier']), 'podcast_identifiant_invalide'],
    'releve absent' => [podLigne([], ['releve_le' => null]), 'podcast_releve_manquant'],
    'releve futur' => [podLigne([], ['releve_le' => '2099-01-01']), 'podcast_date_invalide'],
    'date impossible' => [podLigne([], ['premier_episode' => '2021-02-30']), 'podcast_date_invalide'],
    'date mal formee' => [podLigne([], ['dernier_episode' => '15/11/2026']), 'podcast_date_invalide'],
    'dates inversees' => [podLigne([], ['premier_episode' => '2026-11-20']), 'podcast_dates_incoherentes'],
    'nombre negatif' => [podLigne([], ['nombre_episodes' => -1]), 'podcast_nombre_invalide'],
    'nombre en texte' => [podLigne([], ['nombre_episodes' => '42']), 'podcast_nombre_invalide'],
    'flux non https' => [podLigne([], ['flux_rss' => 'http://zz.example.invalid/f.xml']), 'podcast_flux_invalide'],
    'flux avec identifiants' => [podLigne([], ['flux_rss' => 'https://a:b@zz.example.invalid/f.xml']), 'podcast_flux_invalide'],
    'note hors bornes' => [podLigne([], ['note' => 101]), 'podcast_note_invalide'],
    'note decimale' => [podLigne([], ['note' => 12.5]), 'podcast_note_invalide'],
    'critere inconnu' => [podLigne([], ['note_detail' => ['charisme' => 3]]), 'podcast_note_detail_invalide'],
    'critere en texte' => [podLigne([], ['note_detail' => ['anciennete' => 'haute']]), 'podcast_note_detail_invalide'],
    'source qui n est pas une page' => [podLigne([], ['source_url' => 'mailto:zz@example.invalid']), 'podcast_source_invalide'],
]);

test('rejouer le meme fichier ne change rien', function () {
    podImporter([podLigne()]);
    $avant = [(array) podRangee(), DB::table('media')->count(), DB::table('companies')->count(), DB::table('contacts')->count()];

    $r = podImporter([podLigne()]);

    expect([(array) podRangee(), DB::table('media')->count(), DB::table('companies')->count(), DB::table('contacts')->count()])->toBe($avant);
    expect($r['sortie'])->toMatch('/podcasts_inchanges\s*\|\s*1/');
});

test('un releve plus recent met a jour dates, nombre et note, sans toucher coordonnees ni saisie humaine', function () {
    podImporter([podLigne()]);
    DB::table('media')->update(['email' => 'saisi@zz-atelier.example.invalid', 'name' => 'ZZ Atelier des ondes', 'editorial_theme' => 'Saisie humaine']);

    podImporter([podLigne(
        ['email_redaction' => 'autre@zz-atelier.example.invalid', 'theme' => 'Autre', 'site' => 'https://autre.example.invalid'],
        ['releve_le' => '2026-12-20', 'dernier_episode' => '2026-12-18', 'nombre_episodes' => 45, 'note' => 80],
    )]);

    $p = podRangee();
    expect([$p->dernier_episode, (int) $p->nombre_episodes, (int) $p->note, $p->releve_le])->toBe(['2026-12-18', 45, 80, '2026-12-20']);
    $m = DB::table('media')->first();
    expect([$m->email, $m->editorial_theme, $m->website])->toBe(['saisi@zz-atelier.example.invalid', 'Saisie humaine', 'https://zz-atelier.example.invalid']);
});

test('un releve plus ancien ne recule rien ; une valeur absente n efface rien', function () {
    podImporter([podLigne()]);

    $r = podImporter([podLigne([], ['releve_le' => '2026-10-01', 'dernier_episode' => '2026-09-01', 'nombre_episodes' => 3, 'note' => 1])]);
    expect([(int) podRangee()->nombre_episodes, (int) podRangee()->note, podRangee()->releve_le])->toBe([42, 71, '2026-12-01']);
    expect($r['sortie'])->toMatch('/podcasts_releves_anciens\s*\|\s*1/');

    podImporter([podLigne(['podcast' => ['releve_le' => '2026-12-25']])]);
    $p = podRangee();
    expect([$p->premier_episode, (int) $p->nombre_episodes, (int) $p->note, $p->flux_rss, $p->releve_le])
        ->toBe(['2021-03-01', 42, 71, 'https://zz-atelier.example.invalid/flux.xml', '2026-12-25']);
});

test('le meme flux sous un autre nom et un autre identifiant rejoint le meme podcast', function () {
    podImporter([podLigne()]);

    $r = podImporter([podLigne(
        ['identifiant' => 'presse:podcast:zz-autre', 'nom' => 'ZZ Nouveau titre', 'journaliste' => null],
        ['flux_rss' => 'HTTPS://ZZ-Atelier.example.invalid/flux.xml', 'releve_le' => '2026-12-10', 'note' => 75],
    )]);

    expect($r['code'])->toBe(0);
    expect(DB::table('media')->count())->toBe(1)
        ->and(DB::table('companies')->count())->toBe(1)
        ->and(DB::table('media_podcasts')->count())->toBe(1)
        ->and((int) podRangee()->note)->toBe(75);
});

test('deux doutes sur le flux rejettent la ligne : meme nom avec un autre flux, ou flux porte par une autre fiche', function () {
    podImporter([podLigne()]);
    podImporter([podLigne(
        ['identifiant' => 'presse:podcast:zz-second', 'nom' => 'ZZ Second', 'journaliste' => null],
        ['flux_rss' => 'https://zz-second.example.invalid/flux.xml'],
    )]);

    $r = podImporter([
        podLigne(['identifiant' => 'presse:podcast:zz-homonyme'], ['flux_rss' => 'https://zz-homonyme.example.invalid/flux.xml']),
        podLigne([], ['flux_rss' => 'https://zz-second.example.invalid/flux.xml']),
    ]);

    expect($r['sortie'])->toContain('podcast_flux_different : 1')->toContain('podcast_flux_en_conflit : 1');
    expect(DB::table('media_podcasts')->count())->toBe(2);
});

test('un animateur oppose et une adresse opposee ne reviennent jamais', function () {
    ListeSuppression::inscrire('contact@zz-atelier.example.invalid', ListeSuppression::PLAINTE, 'test');
    podImporter([podLigne(['journaliste' => null])]);
    expect(DB::table('media')->value('email'))->toBeNull()
        ->and(DB::table('companies')->value('email_generic'))->toBeNull();

    DB::table('journalists')->insert([
        'workspace_id' => $this->espace, 'media_id' => DB::table('media')->value('id'),
        'first_name' => 'Zoe', 'last_name' => 'ZZANIMATRICE', 'opt_out' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $r = podImporter([podLigne()]);

    expect($r['sortie'])->toMatch('/journalistes_opposes\s*\|\s*1/');
    expect(DB::table('contacts')->where('last_name', 'ZZANIMATRICE')->count())->toBe(0);
});

test('un podcast mis a la corbeille ne revient pas', function () {
    podImporter([podLigne()]);
    DB::table('media')->update(['deleted_at' => now()]);

    $r = podImporter([
        podLigne(),
        podLigne(['identifiant' => 'presse:podcast:zz-retour', 'nom' => 'ZZ Retour'], ['releve_le' => '2026-12-20']),
    ]);

    expect($r['sortie'])->toContain('media_a_la_corbeille : 2');
    expect(DB::table('media')->whereNull('deleted_at')->count())->toBe(0);
});

test('l essai a blanc n ecrit rien', function () {
    podImporter([podLigne()], ['--dry-run' => true]);

    expect(DB::table('media_podcasts')->count())->toBe(0)->and(DB::table('media')->count())->toBe(0);
});

test('un espace voisin qui porte le meme flux n est ni lu ni modifie', function () {
    $voisin = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $voisin, 'slug' => 'zz-voisin', 'name' => 'ZZ voisin', 'settings' => '{}',
        'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $media = (int) DB::table('media')->insertGetId([
        'workspace_id' => $voisin, 'name' => 'ZZ Voisin', 'media_type' => 'podcast', 'source' => 'saisie',
        'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('media_podcasts')->insert([
        'workspace_id' => $voisin, 'media_id' => $media, 'flux_rss' => 'https://zz-atelier.example.invalid/flux.xml',
        'note' => 5, 'releve_le' => '2026-01-01',
    ]);

    $r = podImporter([podLigne()]);

    expect($r['code'])->toBe(0);
    expect((int) DB::table('media_podcasts')->where('workspace_id', $voisin)->value('note'))->toBe(5)
        ->and(DB::table('media_podcasts')->where('workspace_id', $this->espace)->count())->toBe(1);
});

test('un podcast importe n entre dans aucune prospection : relation presse et garde des audiences', function () {
    podImporter([podLigne()]);
    $fiche = DB::table('companies')->first();

    expect($fiche->relation_type)->toBeIn(RelationsProspection::HORS_PROSPECTION)
        ->and(GardePresse::admissible((int) $fiche->id))->toBeFalse();
});
