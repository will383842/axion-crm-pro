<?php

/**
 * PODCASTS, gardes de la relecture : le fichier aux types réels passe tel quel,
 * un contact publié ne sort pas de sa table, un droit exercé vaut partout.
 * Données FICTIVES uniquement (dépôt PUBLIC).
 */

use App\Console\Commands\MediaEnrich;
use App\Crm\Medias\MediasRegion;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Rgpd\SiteGdprService;
use App\Services\Email\MxEmailValidator;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

/**
 * Une ligne au format réel : types, longueurs et valeurs mesurés sur le fichier.
 *
 * @param  array<string, mixed>  $podcast
 * @param  array<string, mixed>  $tete
 * @return array<string, mixed>
 */
function pgaLigne(int $i, array $podcast = [], array $tete = []): array
{
    $site = "https://zz-g{$i}.example.invalid";
    $long = static fn (string $debut, int $n): string => mb_substr($debut . str_repeat(' texte fictif', 50), 0, $n);

    return array_replace([
        'identifiant' => 'presse:podcastindex:' . (7000000 + $i), 'nom' => "ZZ Émission n°{$i} 🎙️ « L’écho »", 'type' => 'podcast', 'zone' => 'national',
        'departement' => '13', 'ville' => 'ZZVILLE', 'code_postal' => '13001', 'site' => $site, 'email_redaction' => "contact@zz-g{$i}.example.invalid",
        'telephone' => sprintf('04 00 00 %02d %02d', intdiv($i, 100), $i % 100), 'theme' => 'Marketing, vente et finance',
        'journaliste' => ['prenom' => 'Zoé', 'nom' => "ZZHOTE{$i}", 'fonction' => 'Animateur de podcast', 'linkedin' => "https://www.linkedin.com/in/zz-g{$i}", 'email' => "zoe@zz-g{$i}.example.invalid"],
        'podcast' => array_replace([
            'premier_episode' => '2020-03-01', 'dernier_episode' => '2026-12-10', 'nombre_episodes' => 1 + $i * 17, 'note' => $i % 100, 'releve_le' => '2026-12-31',
            'source_url' => 'https://podcastindex.org/podcast/' . (7000000 + $i), 'flux_rss' => str_pad("{$site}/flux/", 163, 'x'), 'podcasteur' => "Zoé ZZHOTE{$i}",
            'genre' => ['Radio', 'Indépendant ou entreprise', 'Institution ou association', 'Média', 'Radio à vérifier'][$i % 5],
            'radio' => ['Oui', 'Non', 'À vérifier'][$i % 3], 'format_preuve' => $long('Balise', 150), 'langue' => 'Français (déclaré)',
            'activite' => 'Entreprises, PME et management', 'rubrique' => 'Business', 'presentation' => $long('Émission', 474), 'region' => "Provence-Alpes-Côte d'Azur",
            'region_certitude' => ['probable', 'sûre', 'à vérifier', 'national'][$i % 4], 'email' => "zz.publie{$i}@gmail.com", 'email_source' => str_pad("{$site}/c/", 163, 'y'),
            'apple' => "https://podcasts.apple.com/fr/podcast/id{$i}", 'anciennete' => '6 ans et 9 mois', 'pays' => 'France', 'pays_certitude' => 'France prouvée',
            'pays_preuve' => $long('Mentions', 274), 'pi_id' => 7000000 + $i, 'format' => ['audio', 'les_deux', 'video'][$i % 3], 'nouveau' => ['oui', 'non', 'a_verifier'][$i % 3],
            'nouveaute' => 'Premier épisode il y a moins de 6 mois', 'video' => ['non_trouvee', 'a_verifier', 'oui', 'probable'][$i % 4],
            'chaine_youtube' => "https://www.youtube.com/channel/UCzz_-{$i}", 'adresse' => "{$i} rue ZZImaginaire", 'code_postal' => '13001', 'ville_adresse' => 'ZZVILLE',
            'adresse_source' => "{$site}/mentions-postales", 'telephone_source' => "{$site}/tel", 'autres_reseaux' => "https://x.com/zz{$i} ; https://www.instagram.com/zz{$i}",
            'autres_emails' => "a@zz-g{$i}.example.invalid ; b@zz-g{$i}.example.invalid", 'linkedin' => "https://www.linkedin.com/in/zz-g{$i}", 'linkedin_source' => $site,
            'autres_activites' => 'Intelligence artificielle ; Technologie et numérique', 'linkedin_a_verifier' => "https://www.linkedin.com/in/zz-peut-etre-{$i}",
            'societe_ou_proprietaire' => "ZZ Société {$i}", 'deja_connu' => ['', 'CRM Pro (medias.json)', 'Liste marque personnelle 04/12/2026'][$i % 3],
        ], $podcast),
    ], $tete);
}

/** @param  list<array<string, mixed>>  $lignes */
function pgaImporter(array $lignes): string
{
    $chemin = (string) tempnam(sys_get_temp_dir(), 'zz-pga-');
    file_put_contents($chemin, implode('', array_map(static fn (array $l): string => json_encode($l, JSON_UNESCAPED_UNICODE) . "\n", $lignes)));
    try {
        Artisan::call('crm:presse:importer', ['file' => $chemin, '--compteurs-seulement' => true]);

        return Artisan::output();
    } finally {
        @unlink($chemin);
    }
}

function pgaCompteur(string $sortie, string $nom): int
{
    return preg_match('/\|\s*' . $nom . '\s*\|\s*(\d+)\s*\|/', $sortie, $m) === 1 ? (int) $m[1] : -1;
}

/** Tout ce que la base garde, hors journaux de passage. */
function pgaEtat(): string
{
    return (string) json_encode(array_map(
        static fn (string $t): array => DB::table($t)->orderBy('id')->get()->all(),
        ['companies' => 'companies', 'media' => 'media', 'contacts' => 'contacts', 'media_podcasts' => 'media_podcasts', 'scraper_runs' => 'scraper_runs', 'activities' => 'activities', 'business_events' => 'business_events'],
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

test('🔴 200 lignes aux types réels passent sans un rejet, sans adresse postale, et un second import ne change rien', function () {
    $lignes = array_map(static fn (int $i): array => pgaLigne($i), range(1, 200));
    foreach ($lignes as $n => &$l) {
        if ($n % 5 === 0) {
            $l['journaliste'] = ['prenom' => 'Zoé', 'nom' => '', 'fonction' => 'Animateur de podcast', 'linkedin' => '', 'email' => ''];
        }
        if ($n % 9 === 0) {
            unset($l['zone'], $l['departement'], $l['ville']);
        }
    }
    unset($l);

    $sortie = pgaImporter($lignes);

    expect(pgaCompteur($sortie, 'lignes'))->toBe(200)
        ->and(pgaCompteur($sortie, 'rejetees'))->toBe(0)
        ->and(pgaCompteur($sortie, 'podcasts_ajoutes'))->toBe(200)
        ->and(pgaCompteur($sortie, 'podcast_valeurs_ignorees'))->toBe(0)
        ->and(pgaCompteur($sortie, 'podcast_animateurs_sans_nom'))->toBe(40)
        ->and(pgaCompteur($sortie, 'podcast_adresses_postales_jetees'))->toBe(200);
    $etat = pgaEtat();
    expect($etat)->not->toContain('ZZImaginaire')->not->toContain('mentions-postales');

    pgaImporter($lignes);
    expect(pgaEtat() === $etat)->toBeTrue();
});

test('un texte libre ne garde ni adresse postale, ni adresse e-mail, ni numéro', function () {
    pgaImporter([pgaLigne(1, [
        'pays_preuve' => 'Mentions légales : 1 RUE  ZZImaginaire, 13001 ZZVILLE',
        'format_preuve' => 'Éditeur au 12 bis avenue ZZAutre à ZZVILLE. Balise vidéo présente.',
        'presentation' => 'Une émission. Écrivez à zoe.zz@gmail.com ou au 06 00 00 00 01. Il y a 12 rues à voir.',
        'societe_ou_proprietaire' => 'ZZ Société, 1 rue ZZImaginaire',
    ])]);

    $p = DB::table('media_podcasts')->first();
    expect(json_encode($p))->not->toContain('ZZImaginaire')->not->toContain('ZZAutre')->not->toContain('zoe.zz')->not->toContain('06 00 00 00 01');
    expect($p->presentation)->toContain('Une émission.')->toContain('Il y a 12 rues à voir.')
        ->and($p->societe_ou_proprietaire)->toContain('ZZ Société');
});

test('🔴 une adresse publiée du podcast ne devient jamais celle du média, même donnée aussi comme rédaction', function () {
    pgaImporter([
        pgaLigne(1, ['email' => 'Contact@zz-g1.example.invalid']),
        pgaLigne(2, ['autres_emails' => 'contact@zz-g2.example.invalid']),
        pgaLigne(3),
    ]);

    expect(DB::table('media')->orderBy('id')->pluck('email')->all())->toBe([null, null, 'contact@zz-g3.example.invalid']);
});

test('🔴 la lecture automatique des sites ne remplit pas l adresse d un podcast relevé (témoin : une radio)', function () {
    // Artisan garde les commandes déjà construites : celle-ci est refaite avec les faux lecteurs.
    $this->mock(MentionsLegalesScraperService::class)->shouldReceive('harvestFromWebsite')->andReturn(['emails' => ['zz.publie1@gmail.com'], 'phones' => []]);
    $this->mock(MxEmailValidator::class)->shouldReceive('validate')->andReturn(['status' => 'valid']);
    Artisan::registerCommand(app(MediaEnrich::class));
    pgaImporter([pgaLigne(1, [], ['email_redaction' => ''])]);
    $radio = (int) DB::table('media')->insertGetId(['workspace_id' => $this->espace, 'name' => 'ZZ Radio', 'media_type' => 'radio', 'website' => 'https://zz-radio.example.invalid',
        'source' => 'saisie', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

    Artisan::call('media:enrich', ['--batch' => 50]);
    DB::table('companies')->update(['email_generic' => 'zz.publie1@gmail.com']);
    Artisan::call('media:sync-from-companies');

    expect(DB::table('media')->where('id', $radio)->value('email'))->toBe('zz.publie1@gmail.com');
    $podcast = DB::table('media')->where('media_type', 'podcast')->first();
    expect($podcast->email)->toBeNull()->and((string) $podcast->socials)->not->toContain('zz.publie1');

    // La recherche par région non plus ne le lit pas.
    DB::table('media')->update(['website' => null, 'email' => null, 'region_code' => '93', 'media_family' => 'editorial']);
    $vus = array_map(static fn (stdClass $m): int => (int) $m->id, DB::select(...MediasRegion::selectionSql($this->espace, '93', null, 0, 50)));
    expect($vus)->toBe([$radio]);
});

test('sans flux, deux numéros de podcast différents sous le même nom ne se confondent pas', function () {
    $sortie = pgaImporter([
        pgaLigne(1, ['flux_rss' => '', 'deja_connu' => ''], ['nom' => 'ZZ Homonyme']),
        pgaLigne(2, ['flux_rss' => '', 'deja_connu' => ''], ['nom' => 'ZZ Homonyme']),
    ]);

    expect($sortie)->toContain('podcast_flux_different : 1')
        ->and((int) DB::table('media_podcasts')->value('pi_id'))->toBe(7000001);
});

test('un podcast mis à la corbeille à la main, sans fiche à lui, ne revient pas', function () {
    DB::table('media')->insert(['workspace_id' => $this->espace, 'name' => 'ZZ Jeté', 'media_type' => 'podcast', 'source' => 'saisie', 'enrich_status' => 'pending',
        'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    expect(pgaImporter([pgaLigne(1, ['deja_connu' => ''], ['nom' => 'ZZ Jeté'])]))->toContain('media_a_la_corbeille : 1');
    expect(DB::table('media')->whereNull('deleted_at')->count())->toBe(0);
});

test('🔴 l effacement demandé depuis l adresse publiée atteint aussi la personne de la fiche ; rien ne revient', function () {
    pgaImporter([pgaLigne(1), pgaLigne(2)]);
    expect(DB::table('contacts')->whereNull('deleted_at')->count())->toBe(2);

    app(GdprErasureService::class)->erase('zz.publie1@gmail.com');

    expect(DB::table('contacts')->whereNull('deleted_at')->pluck('last_name')->all())->toBe(['ZZHOTE2']);
    pgaImporter([pgaLigne(1), pgaLigne(2)]);
    $p = DB::table('media_podcasts')->where('pi_id', 7000001)->first();
    expect([$p->podcasteur, $p->email, $p->linkedin, $p->presentation])->toBe([null, null, null, null])
        ->and(DB::table('contacts')->whereNull('deleted_at')->pluck('last_name')->all())->toBe(['ZZHOTE2'])
        ->and(DB::table('media_podcasts')->where('pi_id', 7000002)->value('email'))->toBe('zz.publie2@gmail.com');
});

test('🔴 la personne retirée de la fiche n est plus montrée par le podcast, et son effacement vide le relevé', function () {
    Storage::fake('local');
    pgaImporter([pgaLigne(1)]);
    $p = (array) DB::table('media_podcasts')->first();
    expect(ContactsPodcast::pourLaFiche($this->espace, $p))->not->toBeNull();

    // Une adresse saisie à la main sur la personne : le dossier rend le relevé, l'effacement l'atteint.
    DB::table('contacts')->update(['email' => 'zoe.main@zz-main.example.invalid']);
    $r = app(GdprPortabilityService::class)->export('zoe.main@zz-main.example.invalid');
    $export = json_decode(Crypt::decryptString((string) Storage::disk('local')->get('gdpr-exports/' . hash('sha256', $r['token']) . '.enc')), true);
    expect($export['contacts_publies_podcasts'])->toHaveCount(1);

    DB::table('contacts')->update(['deleted_at' => now()]);
    expect(ContactsPodcast::pourLaFiche($this->espace, $p))->toBeNull();

    DB::table('contacts')->update(['deleted_at' => null]);
    app(GdprErasureService::class)->erase('zoe.main@zz-main.example.invalid');
    expect(DB::table('media_podcasts')->value('linkedin'))->toBeNull()
        ->and(DB::table('media_podcasts')->value('contacts_effaces_le'))->not->toBeNull();
});

test('🔴 la demande d effacement reçue du site atteint elle aussi le podcast et sa personne', function () {
    pgaImporter([pgaLigne(1), pgaLigne(2)]);

    $bilan = app(SiteGdprService::class)->erase(hash('sha256', 'zz-cle-fictive'), 'zz.publie1@gmail.com', 'business');

    expect(json_encode($bilan))->toContain('"contacts":1')
        ->and(DB::table('media_podcasts')->where('pi_id', 7000001)->value('email'))->toBeNull()
        ->and(DB::table('media_podcasts')->where('pi_id', 7000002)->value('email'))->not->toBeNull()
        ->and(DB::table('contacts')->whereNull('deleted_at')->pluck('last_name')->all())->toBe(['ZZHOTE2']);
});

test('un relevé à deux noms ne fait pas effacer l autre personne', function () {
    pgaImporter([pgaLigne(1, ['podcasteur' => 'Zoé ZZHOTE1 et Ali ZZAUTRE', 'linkedin' => '', 'autres_emails' => 'ali.zzautre@zz-g1.example.invalid'])]);

    app(GdprErasureService::class)->erase('ali.zzautre@zz-g1.example.invalid');

    expect(DB::table('contacts')->whereNull('deleted_at')->pluck('last_name')->all())->toBe(['ZZHOTE1'])
        ->and(DB::table('media_podcasts')->value('autres_emails'))->toBeNull();
});
