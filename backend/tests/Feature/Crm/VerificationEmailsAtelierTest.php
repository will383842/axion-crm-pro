<?php

/**
 * `crm:emails:verifier` tel que l'atelier le lance : borné en durée, repris en relançant, bilan en nombres, et AUCUN courriel.
 * DNS simulé, fixtures fictives.
 */

use App\Crm\Emails\Dns\ResolveurDns;
use App\Crm\Emails\Dns\ResultatDns;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\ResolveurDnsSimule;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->espace = (string) Str::uuid();
    $slug = 'zz-vat-' . Str::random(6);
    Workspace::create(['id' => $this->espace, 'slug' => $slug, 'name' => 'ZZ atelier adresses']);
    config(['crm.ingest.business_workspace' => $slug]);
    app()->instance(ResolveurDns::class, new ResolveurDnsSimule(['zz-recoit.example' => ResultatDns::MX, 'gmail.com' => ResultatDns::MX], ResultatDns::INEXISTANT));
    foreach (range(1, 5) as $i) {
        DB::table('companies')->insert([
            'workspace_id' => $this->espace, 'siren' => (string) (900000100 + $i), 'denomination' => "ZZ {$i}",
            'email_generic' => "contact{$i}@zz-recoit.example", 'signals' => '{}',
        ]);
    }
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array<string, int> les lignes « | libellé | nombre | » du bilan */
function vatLancer(array $options = []): array
{
    expect(Artisan::call('crm:emails:verifier', ['--source' => 'entreprises', '--seulement-jamais-verifies' => true] + $options))->toBe(0);
    preg_match_all('/^\| *([a-z_]+) *\| *([0-9]+) *\|$/m', Artisan::output(), $m);

    return array_map('intval', array_combine($m[1], $m[2]));
}

it('s’arrête après la durée demandée, à la fin d’un lot, et reprend en relançant', function () {
    Carbon::setTestNow('2026-03-10 10:00:00');
    Sleep::fake();
    Sleep::whenFakingSleep(fn ($duree) => Carbon::setTestNow(now()->addMicroseconds((int) $duree->totalMicroseconds)));

    $premier = vatLancer(['--lot' => 1, '--pause-ms' => 60000, '--duree-max' => 90]);
    expect($premier['adresses_verifiees'])->toBe(3)->and($premier['termine'])->toBe(0)->and($premier['a_blanc'])->toBe(0);

    $second = vatLancer();
    expect($second['adresses_verifiees'])->toBe(2)->and($second['deja_verifiees_ignorees'])->toBe(3)->and($second['termine'])->toBe(1);
});

it('à la reprise, ne s’attarde pas sur les lots déjà vérifiés : la pause ne suit qu’un lot qui a travaillé', function () {
    Sleep::fake();
    vatLancer(['--lot' => 1, '--pause-ms' => 1000]);
    Sleep::assertSleptTimes(5);

    expect(vatLancer(['--lot' => 1, '--pause-ms' => 1000])['deja_verifiees_ignorees'])->toBe(5);
    Sleep::assertSleptTimes(5);
});

it('ne ferme pas une entreprise pour toujours : une adresse dite invalide par le DNS est redemandée après 30 jours', function () {
    Carbon::setTestNow('2026-03-10 10:00:00');
    DB::table('companies')->where('workspace_id', $this->espace)->where('siren', '900000105')->update(['email_generic' => 'sans-domaine']);
    $etats = fn (): array => DB::table('companies')->where('workspace_id', $this->espace)->orderBy('id')
        ->get([DB::raw("signals -> 'email_generic_verification' ->> 'statut' AS s"), 'joignabilite'])->map(fn ($l): string => $l->s . '/' . $l->joignabilite)->all();
    $dns = fn (string $verdict) => app()->instance(ResolveurDns::class, new ResolveurDnsSimule(['zz-recoit.example' => $verdict]));

    $dns(ResultatDns::INEXISTANT);
    vatLancer(['--revoir-invalides' => true]);
    expect($etats())->toBe(array_fill(0, 5, 'invalide/email_invalide'));

    // Le domaine revient. Trop tôt, ou sans l'option : rien n'est redemandé. (Le cache est daté par la base, pas par l'horloge de l'essai.)
    $dns(ResultatDns::MX);
    DB::table('email_domaines')->update(['resolu_le' => now()->subYear()]);
    Carbon::setTestNow('2026-04-09 10:00:00');
    expect(vatLancer(['--revoir-invalides' => true])['deja_verifiees_ignorees'])->toBe(5);
    Carbon::setTestNow('2026-04-10 10:00:00');
    expect(vatLancer()['deja_verifiees_ignorees'])->toBe(5);

    // Une faute d'écriture ne se redemande pas : le DNS n'y change rien.
    $r = vatLancer(['--revoir-invalides' => true]);
    expect($r['invalides_revues'])->toBe(4)->and($r['valides'])->toBe(4)->and($r['deja_verifiees_ignorees'])->toBe(1)
        ->and($etats())->toBe([...array_fill(0, 4, 'valide/email_valide'), 'invalide/email_invalide']);
});

it('arrêté par un signal, finit son lot et se dit « arrêté », jamais « réussi »', function () {
    $dns = new ResolveurDnsSimule(['zz-recoit.example' => ResultatDns::MX]);
    $dns->pendant = fn () => posix_kill(posix_getpid(), SIGTERM);
    app()->instance(ResolveurDns::class, $dns);

    $r = vatLancer(['--lot' => 2]);

    expect($r['adresses_verifiees'])->toBe(2)->and($r['fiches_modifiees'])->toBe(2)->and($r['termine'])->toBe(0)
        ->and(DB::table('collecte_passages')->pluck('issue')->all())->toBe(['arrete_manuel']);
});

it('dit dans le bilan qu’un passage était à blanc, et n’a rien écrit', function () {
    $r = vatLancer(['--dry-run' => true]);

    expect($r['a_blanc'])->toBe(1)->and($r['termine'])->toBe(1)->and($r['adresses_verifiees'])->toBe(5)
        ->and(DB::table('companies')->where('workspace_id', $this->espace)->whereRaw("signals <> '{}'::jsonb")->count())->toBe(0);
});

it('refuse une durée illisible sans rien vérifier', function (string $duree) {
    expect(Artisan::call('crm:emails:verifier', ['--duree-max' => $duree]))->toBe(1)
        ->and(Artisan::output())->toContain('--duree-max')
        ->and(DB::table('companies')->where('workspace_id', $this->espace)->whereRaw("signals <> '{}'::jsonb")->count())->toBe(0);
})->with(['-1', '1h', '1.5']);

it('n’envoie aucun message : aucun transport de courriel n’est appelé, aucun appel HTTP', function () {
    $transport = new class extends AbstractTransport
    {
        public int $appels = 0;

        protected function doSend(SentMessage $message): void
        {
            $this->appels++;
        }

        public function __toString(): string
        {
            return 'temoin://';
        }
    };
    Mail::extend('temoin', fn () => $transport);
    foreach (array_keys((array) config('mail.mailers')) as $nom) {
        config(["mail.mailers.{$nom}" => ['transport' => 'temoin']]);
    }
    config(['mail.mailers.temoin' => ['transport' => 'temoin'], 'mail.default' => 'temoin']);
    Mail::purge();
    Http::fake();

    expect(vatLancer()['adresses_verifiees'])->toBe(5)->and($transport->appels)->toBe(0);
    Http::assertNothingSent();
    // Témoin : le piège voit bien un message quand il y en a un.
    Mail::raw('essai', fn ($m) => $m->to('zz@zz-recoit.example')->from('zz@zz-recoit.example'));
    expect($transport->appels)->toBe(1);

    // La commande et ce qu'elle appelle ne connaissent ni courriel, ni notification, ni serveur d'envoi.
    foreach (['Console/Commands/CrmEmailsVerifier.php', 'Crm/Emails/VerificationEmail.php', 'Crm/Emails/CacheDomaines.php', 'Crm/Joignabilite/Joignabilite.php'] as $fichier) {
        expect((string) file_get_contents(app_path($fichier)))->not->toMatch('/Mail::|Notification|Symfony\\\\Component\\\\Mailer|Envoi\\\\(Smtp|Serveur)|fsockopen|stream_socket_client/');
    }
});
