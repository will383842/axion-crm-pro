<?php

/**
 * PODCASTS, format final : le fichier fictif de 30 lignes
 * (`tests/fixtures/podcasts-fictif.jsonl`) et les protections des contacts
 * publiés. Fixtures FICTIVES uniquement (dépôt PUBLIC).
 */

use App\Crm\Campagnes\GardePresse;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use App\Support\ListeSuppression;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ResolveurDnsSimule;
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

/** Les oppositions posées AVANT l'import : une adresse, un profil, une personne. */
function pffOpposer(string $espace): void
{
    ListeSuppression::inscrire('paul@zz-17.example.invalid', ListeSuppression::PLAINTE, 'test');
    app(RegistreOppositionLinkedin::class)->inscrire($espace, 'https://www.linkedin.com/in/zz-profil-refuse', 'refus fictif', 'essai', 'manuel');
    DB::table('journalists')->insert(['workspace_id' => $espace, 'first_name' => 'Marc', 'last_name' => 'ZZREFUS', 'opt_out' => true,
        'media_id' => pffMedia($espace, 'ZZ Autre média', 'radio'), 'created_at' => now(), 'updated_at' => now()]);
}

function pffMedia(string $espace, string $nom, string $type): int
{
    return (int) DB::table('media')->insertGetId(['workspace_id' => $espace, 'name' => $nom, 'media_type' => $type,
        'source' => 'saisie', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array{code: int, sortie: string} */
function pffImporter(?string $chemin = null, array $options = []): array
{
    $code = Artisan::call('crm:presse:importer', ['file' => $chemin ?? base_path('tests/fixtures/podcasts-fictif.jsonl'), '--compteurs-seulement' => true] + $options);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

/** @param  list<array<string, mixed>>  $lignes */
function pffImporterLignes(array $lignes): array
{
    $chemin = (string) tempnam(sys_get_temp_dir(), 'zz-pff-');
    file_put_contents($chemin, implode('', array_map(static fn (array $l): string => json_encode($l, JSON_UNESCAPED_UNICODE) . "\n", $lignes)));
    try {
        return pffImporter($chemin);
    } finally {
        @unlink($chemin);
    }
}

function pffCompteur(string $sortie, string $nom): int
{
    return preg_match('/\|\s*' . $nom . '\s*\|\s*(\d+)\s*\|/', $sortie, $m) === 1 ? (int) $m[1] : -1;
}

/** Le relevé d'un podcast, retrouvé par le nom de son média. */
function pffReleve(string $nom): ?stdClass
{
    return DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')->where('m.name', $nom)->first(['p.*', 'm.email as media_email', 'm.company_id', 'm.id as mid']);
}

test('le fichier fictif passe tel quel : nombres créés, rejetés par motif, adresses jetées et grand public comptées', function () {
    pffOpposer($this->espace);
    pffMedia($this->espace, 'ZZ Deja En Base', 'radio');

    $r = pffImporter();

    foreach (['podcast_type_invalide : 1', 'podcast_releve_manquant : 1', 'siren_ou_identifiant_manquant : 1', 'cle_inconnue : 1',
        'podcast_nombre_invalide : 1', 'podcast_deja_connu_en_doute : 1', 'podcast_dates_incoherentes : 1'] as $motif) {
        expect($r['sortie'])->toContain($motif);
    }
    expect(pffCompteur($r['sortie'], 'lignes'))->toBe(30)
        ->and(pffCompteur($r['sortie'], 'rejetees'))->toBe(7)
        ->and(pffCompteur($r['sortie'], 'podcast_adresses_postales_jetees'))->toBe(1)
        ->and(pffCompteur($r['sortie'], 'emails_redaction_grand_public'))->toBe(1)
        ->and(pffCompteur($r['sortie'], 'podcast_valeurs_ignorees'))->toBeGreaterThanOrEqual(10)
        ->and(pffCompteur($r['sortie'], 'fiches_creees'))->toBe(22)
        ->and(pffCompteur($r['sortie'], 'fiches_rattachees'))->toBe(1)
        ->and($r['sortie'])->not->toContain('ZZ Tout')->not->toContain('example.invalid');
});

test('toutes les clés sont rangées ; les adresses postales ne sont écrites nulle part', function () {
    pffImporter();
    $p = pffReleve('ZZ Tout Rempli');

    expect([(int) $p->pi_id, $p->podcasteur, $p->genre, $p->radio, $p->premier_episode, $p->dernier_episode, $p->anciennete, (int) $p->nombre_episodes, (int) $p->note])
        ->toBe([900001, 'Zelie ZZTOUT', 'Indépendant ou entreprise', 'non', '2026-09-01', '2026-12-10', '3 mois', 12, 88]);
    expect([$p->format, $p->video, $p->nouveau, $p->nouveaute, $p->langue, $p->activite, $p->autres_activites, $p->region, $p->region_certitude, $p->pays, $p->pays_certitude])
        ->toBe(['les_deux', 'oui', 'oui', 'Premier épisode récent', 'Français', 'Intelligence artificielle', 'Technologie et numérique', 'Auvergne-Rhône-Alpes', 'probable', 'France', 'France probable']);
    expect([$p->email, $p->autres_emails, $p->linkedin, $p->linkedin_a_verifier, $p->chaine_youtube, $p->ville])->toBe(['zz.tout.fictif@gmail.com',
        'bonjour@zz-1.example.invalid presse@zz-1.example.invalid', 'https://www.linkedin.com/in/zz-tout-fictif', 'https://www.linkedin.com/in/zz-peut-etre', 'https://www.youtube.com/@zz-tout', 'ZZVILLE']);
    $tout = json_encode([DB::table('media_podcasts')->get(), DB::table('media')->get(), DB::table('companies')->get(), DB::table('contacts')->get()]);
    expect($tout)->not->toContain('Imaginaire')->not->toContain('mentions-adresse');
});

test('une adresse publiée reste dans la table du podcast : jamais dans media, fiche, contact', function () {
    pffImporter();
    $autres = json_encode([DB::table('media')->get(), DB::table('companies')->get(), DB::table('contacts')->get()]);

    expect($autres)->not->toContain('zz.tout.fictif')->not->toContain('zz.redac.fictif')->not->toContain('bonjour@zz-1')
        ->not->toContain('zelie@zz-1')->not->toContain('rene@zz-29');
    // Même l'adresse de rédaction PROFESSIONNELLE d'un podcast ne devient pas celle de la fiche.
    expect(pffReleve('ZZ Redaction Pro')->media_email)->toBe('contact@zz-29.example.invalid')
        ->and(DB::table('companies')->whereNotNull('email_generic')->count())->toBe(0);
});

test('les valeurs hors liste sont ignorées sans perdre la ligne ; booléens et tableaux sont admis', function () {
    pffImporter();
    $p = pffReleve('ZZ Hors Liste');
    expect([$p->genre, $p->format, $p->video, $p->nouveau, $p->activite, $p->region_certitude, $p->pays_certitude, $p->radio, $p->email, $p->linkedin])
        ->toBe(array_fill(0, 10, null));

    expect(pffReleve('ZZ Radio Vraie')->radio)->toBe('oui')
        ->and(pffReleve('ZZ Radio Vraie')->linkedin_a_verifier)->toBe('oui')
        ->and(pffReleve('ZZ Radio Non')->linkedin_a_verifier)->toBeNull()
        ->and(pffReleve('ZZ Radio Non')->flux_rss)->toBe('http://zz-6.example.invalid/flux.xml')
        ->and(pffReleve('ZZ Listes')->autres_activites)->toBe('Dirigeants et entrepreneurs ; Intelligence artificielle')
        ->and(pffReleve('ZZ Chaîne Seule')->video)->toBe('oui');
});

test('une adresse, un profil ou une personne opposée ne revient pas', function () {
    pffOpposer($this->espace);
    pffImporter();

    foreach (['ZZ Adresse Opposee', 'ZZ Profil Oppose', 'ZZ Personne Opposee'] as $nom) {
        $p = pffReleve($nom);
        expect([$p->podcasteur, $p->email, $p->autres_emails, $p->linkedin, $p->chaine_youtube])->toBe([null, null, null, null, null]);
    }
    expect(json_encode(DB::table('media_podcasts')->get()))->not->toContain('paul@zz-17')->not->toContain('autre@zz-17')->not->toContain('zz-profil-refuse')->not->toContain('marc@zz-19');
});

test('une opposition reçue APRÈS l import vide ce qui était gardé au rejeu, même sur un relevé plus ancien', function () {
    pffImporter();
    expect(pffReleve('ZZ Adresse Opposee')->email)->toBe('paul@zz-17.example.invalid');

    ListeSuppression::inscrire('paul@zz-17.example.invalid', ListeSuppression::PLAINTE, 'test');
    pffImporter();

    expect([pffReleve('ZZ Adresse Opposee')->email, pffReleve('ZZ Adresse Opposee')->linkedin])->toBe([null, null]);
});

test('l effacement d une personne vide ses contacts publiés, et un rejeu ne les remet pas', function () {
    pffImporter();

    app(GdprErasureService::class)->erase('presse@zz-1.example.invalid');

    $p = pffReleve('ZZ Tout Rempli');
    expect([$p->podcasteur, $p->email, $p->autres_emails, $p->linkedin, $p->linkedin_a_verifier, $p->chaine_youtube, $p->autres_reseaux])->toBe(array_fill(0, 7, null))
        ->and($p->contacts_effaces_le)->not->toBeNull()
        ->and((int) $p->note)->toBe(88)
        ->and(pffReleve('ZZ Radio Vraie')->linkedin)->not->toBeNull();

    pffImporter();
    expect([pffReleve('ZZ Tout Rempli')->email, pffReleve('ZZ Tout Rempli')->podcasteur])->toBe([null, null]);
});

test('le droit d accès rend les contacts publiés qui portent son adresse', function () {
    Storage::fake('local');
    pffImporter();

    $r = app(GdprPortabilityService::class)->export('presse@zz-1.example.invalid');
    $export = json_decode(Crypt::decryptString((string) Storage::disk('local')->get('gdpr-exports/' . hash('sha256', $r['token']) . '.enc')), true);

    expect($export['contacts_publies_podcasts'])->toHaveCount(1)
        ->and(json_encode($export['contacts_publies_podcasts']))->toContain('zz-tout-fictif');
});

test('deja_connu : un média déjà présent sous ce nom, ce site ou cette adresse met la ligne en doute, jamais de doublon', function () {
    DB::table('media')->insert(['workspace_id' => $this->espace, 'name' => 'ZZ Titre différent', 'media_type' => 'blog', 'website' => 'http://www.zz-site.example.invalid/',
        'source' => 'saisie', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    $ligne = ['identifiant' => 'presse:podcastindex:5', 'nom' => 'ZZ Nouveau Nom', 'type' => 'podcast', 'site' => 'https://zz-site.example.invalid',
        'podcast' => ['releve_le' => '2026-12-20', 'deja_connu' => 'CRM Pro (medias.json)']];

    expect(pffImporterLignes([$ligne])['sortie'])->toContain('podcast_deja_connu_en_doute : 1');
    expect(DB::table('media')->count())->toBe(1);

    // Sans le signalement, la même ligne entre.
    unset($ligne['podcast']['deja_connu']);
    pffImporterLignes([$ligne]);
    expect(DB::table('media')->count())->toBe(2);
});

test('🔴 un podcast n entre ni dans le segment presse ni dans l audience presse (témoin : une radio y entre)', function () {
    pffImporterLignes([
        ['identifiant' => 'presse:podcastindex:1', 'nom' => 'ZZ Podcast Sûr', 'type' => 'podcast', 'podcast' => ['releve_le' => '2026-12-20']],
        ['identifiant' => 'presse:zz:radio', 'nom' => 'ZZ Radio Témoin', 'type' => 'radio', 'email_redaction' => 'redaction@zz-radio.example.invalid'],
    ]);
    // Même avec une adresse posée à la main sur la fiche du podcast.
    DB::table('companies')->where('denomination', 'ZZ Podcast Sûr')->update(['email_generic' => 'saisie@zz-podcast.example.invalid']);

    ResolveurDnsSimule::toutVerifier();

    $sortie = sys_get_temp_dir() . '/zz-pff-' . Str::random(8) . '.jsonl';
    expect(Artisan::call('crm:campagne:destinataires', ['segment' => 'presse', 'sortie' => $sortie]))->toBe(0);
    $lignes = (string) file_get_contents($sortie);
    @unlink($sortie);
    expect($lignes)->toContain('redaction@zz-radio')->not->toContain('zz-podcast');

    $criteres = ['all' => [['field' => 'segment', 'op' => 'eq', 'value' => 'presse']]];
    $service = app(AudienceBuilderService::class);
    expect($service->preview($this->espace, $criteres)['companies'])->toBe(1);
    $audience = EmailAudience::create(['workspace_id' => $this->espace, 'name' => 'ZZ presse', 'criteria' => $criteres, 'is_active' => true, 'auto_refresh' => false]);
    $service->refresh($audience);
    $membres = DB::table('audience_members')->where('audience_id', $audience->id)->pluck('company_id')->all();
    expect($membres)->toHaveCount(1)
        ->and(DB::table('companies')->whereIn('id', $membres)->value('denomination'))->toBe('ZZ Radio Témoin');
    // Aucune audience ordinaire non plus.
    expect(GardePresse::admissible((int) DB::table('companies')->where('denomination', 'ZZ Podcast Sûr')->value('id')))->toBeFalse();
});
