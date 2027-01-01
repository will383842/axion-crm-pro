<?php

/**
 * PODCASTS sous le rôle applicatif (`axion_app`, isolement par espace forcé) : sans espace courant, `media_podcasts` ne rend rien. Chaque
 * lecture doit donc avoir lieu dans l'espace, sinon les gardes `NOT EXISTS (… media_podcasts …)` laisseraient passer un podcast relevé.
 * Données FICTIVES uniquement (dépôt PUBLIC).
 */

use App\Console\Commands\MediaEnrich;
use App\Crm\Medias\MediasRegion;
use App\Crm\Rgpd\SiteGdprService;
use App\Services\Email\MxEmailValidator;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const PRA_PUBLIEE = 'zz.publiee@podcast.example';

beforeEach(function () {
    $this->ws = B::espace();
    $this->autre = B::espace();
    config(['crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $this->ws)->value('slug')]);
    $this->podcast = praMedia($this->ws, 'podcast', 'ZZ Podcast');
    $this->radio = praMedia($this->ws, 'radio', 'ZZ Radio');
    DB::table('media_podcasts')->insert(['workspace_id' => $this->ws, 'media_id' => $this->podcast, 'releve_le' => '2026-12-31', 'podcasteur' => 'Zoe ZZANIMATRICE', 'email' => PRA_PUBLIEE]);
});

/** Un média et sa fiche entreprise, qui porte l'adresse publiée. */
function praMedia(string $ws, string $type, string $nom): int
{
    $fiche = DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => (string) random_int(100000000, 899999999), 'denomination' => $nom,
        'email_generic' => PRA_PUBLIEE, 'created_at' => now(), 'updated_at' => now()]);

    return (int) DB::table('media')->insertGetId(['workspace_id' => $ws, 'company_id' => $fiche, 'name' => $nom, 'media_type' => $type, 'media_family' => 'editorial',
        'region_code' => '93', 'source' => 'saisie', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
}

function praAdresse(int $media): ?string
{
    return DB::table('media')->where('id', $media)->value('email');
}

test('le relevé ne se lit que dans son espace, et le rôle applicatif ne peut pas le supprimer', function () {
    $nombre = fn (): int => DB::table('media_podcasts')->count();
    expect(B::sousRls(fn (): array => [$nombre(), B::dans($this->ws, $nombre), B::dans($this->autre, $nombre)]))->toBe([0, 1, 0]);
    expect(fn () => DB::transaction(fn () => B::sousRls(fn () => B::dans($this->ws, fn () => DB::table('media_podcasts')->delete()))))->toThrow(QueryException::class);
});

test('media:sync-from-companies : la radio hérite de l’adresse, le podcast relevé jamais', function () {
    expect(B::sousRls(fn (): int => Artisan::call('media:sync-from-companies')))->toBe(0)
        ->and(praAdresse($this->radio))->toBe(PRA_PUBLIEE)->and(praAdresse($this->podcast))->toBeNull();
});

test('media:enrich : le podcast relevé n’est pas visité ; sans espace courant, aucun média ne l’est', function (bool $dansLEspace) {
    $lus = [];
    $this->mock(MentionsLegalesScraperService::class)->shouldReceive('harvestFromWebsite')->andReturnUsing(function (string $site) use (&$lus): array {
        $lus[] = $site;

        return ['emails' => [PRA_PUBLIEE], 'phones' => []];
    });
    $this->mock(MxEmailValidator::class)->shouldReceive('validate')->andReturn(['status' => 'valid']);
    Artisan::registerCommand(app(MediaEnrich::class));
    DB::table('media')->where('id', $this->podcast)->update(['website' => 'https://zz-podcast.example']);
    DB::table('media')->where('id', $this->radio)->update(['website' => 'https://zz-radio.example']);

    $jouer = fn (): int => Artisan::call('media:enrich');
    expect(B::sousRls(fn (): int => $dansLEspace ? B::dans($this->ws, $jouer) : $jouer()))->toBe(0)
        ->and($lus)->toBe($dansLEspace ? ['https://zz-radio.example'] : [])
        ->and(praAdresse($this->radio))->toBe($dansLEspace ? PRA_PUBLIEE : null)->and(praAdresse($this->podcast))->toBeNull();
})->with(['dans l’espace' => true, 'sans espace' => false]);

test('crm:medias:enrichir-region : la sélection de l’espace laisse le podcast relevé de côté', function () {
    $choisis = fn (): array => array_map(static fn (stdClass $m): int => (int) $m->id, DB::select(...MediasRegion::selectionSql($this->ws, '93', null, 0, 50)));
    expect(B::sousRls(fn (): array => [B::dans($this->ws, $choisis), $choisis()]))->toBe([[$this->radio], []]);
});

test('la copie et l’effacement d’une personne atteignent le relevé, par les deux portes, et le rejeu ne change rien', function (string $porte) {
    Storage::fake('local');
    $zoe = DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => DB::table('media')->where('id', $this->podcast)->value('company_id'),
        'first_name' => 'Zoe', 'last_name' => 'ZZANIMATRICE', 'created_at' => now(), 'updated_at' => now()]);
    $jeton = B::sousRls(fn (): array => app(GdprPortabilityService::class)->export(PRA_PUBLIEE))['token'];
    $copie = json_decode(Crypt::decryptString((string) Storage::disk('local')->get('gdpr-exports/' . hash('sha256', $jeton) . '.enc')), true);
    expect($copie['contacts_publies_podcasts'])->toHaveCount(1);

    $effacer = fn (): array => B::sousRls(fn (): array => $porte === 'console'
        ? app(GdprErasureService::class)->erase(PRA_PUBLIEE)['deleted']
        : app(SiteGdprService::class)->erase(hash('sha256', 'zz-cle-fictive'), PRA_PUBLIEE, 'business')['mis_a_l_ecart']['business']);
    expect($effacer()['contacts'])->toBe(1);
    $releve = DB::table('media_podcasts')->where('media_id', $this->podcast)->first();
    expect([$releve->email, $releve->podcasteur])->toBe([null, null])->and($releve->contacts_effaces_le)->not->toBeNull()
        ->and(DB::table('contacts')->where('id', $zoe)->value('deleted_at'))->not->toBeNull()
        ->and($effacer()['contacts'])->toBe(0);
})->with(['console', 'site']);

test('l’effacement ne rouvre pas un espace sans relevé concerné, et reconnaît celui de son média de journaliste', function () {
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $this->podcast, 'first_name' => 'Lea', 'last_name' => 'ZZREDACTRICE', 'email' => 'lea@zz.example', 'created_at' => now(), 'updated_at' => now()]);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures): void {
        $lectures += (int) str_starts_with($q->sql, 'select * from "media_podcasts"');
    });
    app(GdprErasureService::class)->erase('inconnue@zz.example');
    expect($lectures)->toBe(0)->and(DB::table('media_podcasts')->value('email'))->toBe(PRA_PUBLIEE);
    app(GdprErasureService::class)->erase('lea@zz.example');
    expect($lectures)->toBe(1)->and(DB::table('media_podcasts')->value('email'))->toBeNull();
});
