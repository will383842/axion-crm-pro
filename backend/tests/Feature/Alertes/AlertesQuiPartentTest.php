<?php

/**
 * Les alertes partent vraiment : script de réglage, procédure du jour J, commande d'alerte d'essai et cycle d'envoi en erreur.
 * Aucun courriel réel (`Mail::fake()` ou transport `array`), aucun serveur touché.
 */

use App\Envoi\AlerteGrave;
use App\Socle\Alertes\Alerte;
use App\Socle\Alertes\AlerteMail;
use App\Socle\Demarrage\GardesDemarrage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AlertesE5;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Joue la SEULE partie « courriel » du script de réglage (avec sa fonction `set_env`) sur un `.env` jetable.
 *
 * @param  array<string, string>  $environnement
 * @return array{int, string} code de sortie et `.env` obtenu
 */
function e5ReglerCourriel(string $env, array $environnement = []): array
{
    $script = (string) file_get_contents(dirname(base_path()) . '/infra/scripts/configure-prod-env.sh');
    expect(preg_match('/^set_env\(\) \{.*?^\}$/ms', $script, $fonction))->toBe(1)
        ->and(preg_match('/^# >>> courriel$.*?^# <<< courriel$/ms', $script, $bloc))->toBe(1);
    $fichier = (string) tempnam(sys_get_temp_dir(), 'e5env');
    file_put_contents($fichier, $env);
    $p = new Process(
        ['bash', '-c', "set -euo pipefail\nENV_FILE=\"\$1\"\n{$fonction[0]}\n{$bloc[0]}\n", 'essai', $fichier],
        env: $environnement + ['MAIL_MAILER' => false, 'MAIL_MAILER_AUTH' => false],
    );
    $p->run();
    $obtenu = (string) file_get_contents($fichier);
    unlink($fichier);

    return [(int) $p->getExitCode(), $obtenu];
}

it('le script de réglage écrit le transport du courriel et ne remplace jamais celui déjà posé', function () {
    [$code, $env] = e5ReglerCourriel("APP_ENV=production\n");
    expect($code)->toBe(0)->and($env)->toContain("MAIL_MAILER=log\n")->toContain("MAIL_MAILER_AUTH=log\n");

    [$code, $env] = e5ReglerCourriel("MAIL_MAILER=smtp\nMAIL_MAILER_AUTH=smtp\n");
    expect($code)->toBe(0)->and($env)->toBe("MAIL_MAILER=smtp\nMAIL_MAILER_AUTH=smtp\n");

    [$code, $env] = e5ReglerCourriel("MAIL_MAILER=log\nMAIL_MAILER_AUTH=log\n", ['MAIL_MAILER' => 'smtp']);
    expect($code)->toBe(0)->and($env)->toBe("MAIL_MAILER=smtp\nMAIL_MAILER_AUTH=log\n");
});

it('le script refuse une valeur inconnue et un réglage que le démarrage refuserait, sans rien écrire', function (string $env, array $demande) {
    [$code, $obtenu] = e5ReglerCourriel($env, $demande);
    expect($code)->not->toBe(0)->and($obtenu)->toBe($env);
})->with([
    'valeur inconnue' => ["MAIL_MAILER=log\n", ['MAIL_MAILER' => 'smpt']],
    'garde de démarrage allumée, deux fois smtp' => ["MAIL_MAILER=log\nMAIL_MAILER_AUTH=smtp\nGARDES_DEMARRAGE_AUTH=true\n", ['MAIL_MAILER' => 'smtp']],
]);

it('avec la garde de démarrage allumée, le transport de secours demandé par la procédure laisse démarrer', function () {
    config(['mail.gardes_demarrage' => true, 'mail.default' => 'failover', 'mail.auth_mailer' => 'smtp', 'crm.mock_mode' => false, 'crm.mock_mail' => false]);
    $this->app['env'] = 'production';
    try {
        GardesDemarrage::verifier($this->app);
    } finally {
        $this->app['env'] = 'testing';
    }
    expect(config('mail.mailers.failover.mailers'))->toBe(['smtp', 'log']);
});

it('la procédure du jour J fait poser un transport qui envoie vraiment, et le prouve par l’alerte d’essai', function () {
    $jourj = (string) file_get_contents(dirname(base_path()) . '/docs/envoi/JOUR-J.md');
    $section = (string) strstr((string) strstr($jourj, '## J-20 — alertes'), "\n## J-2");

    expect(preg_match('/`MAIL_MAILER=(smtp)`/', $jourj, $m))->toBe(1)
        ->and($jourj)->toContain('MAIL_HOST')->toContain('MAIL_FROM_ADDRESS')->toContain('php artisan envoi:alerte-essai')
        ->and($section)->not->toBe('');
});

it('envoi:alerte-essai envoie une alerte clairement marquée au destinataire et la pose dans la cloche', function () {
    AlertesE5::allumer(F::espace('zz-e5'));
    config(['mail.default' => 'array']);

    expect(Artisan::call('envoi:alerte-essai'))->toBe(0);
    Mail::assertSent(AlerteMail::class, fn (AlerteMail $m): bool => $m->hasTo(AlertesE5::ADRESSE) && str_starts_with($m->titre, 'ESSAI'));
    expect(AlertesE5::cloche())->toHaveCount(1)->and(AlertesE5::cloche()[0])->toStartWith('ESSAI');

    // Rejouable tout de suite : un essai n'est jamais absorbé par le regroupement.
    expect(Artisan::call('envoi:alerte-essai'))->toBe(0)->and(AlertesE5::courriels())->toBe(2);
});

it('envoi:alerte-essai échoue quand l’alerte reste au journal au lieu de partir', function (array $reglage, string $dit) {
    AlertesE5::allumer(F::espace('zz-e5'));
    config(['mail.default' => 'array']);
    config($reglage);

    expect(Artisan::call('envoi:alerte-essai'))->toBe(1)->and(Artisan::output())->toContain($dit);
})->with([
    'transport journal' => [['mail.default' => 'log'], 'MAIL_MAILER'],
    'alertes éteintes' => [['alertes.actif' => false], 'ALERTES_CONSOLE_EMAIL_ACTIVES'],
    'aucun destinataire' => [['alertes.email.destinataire' => ''], 'ALERTES_EMAIL_DESTINATAIRE'],
]);

it('un cycle d’envoi en erreur sonne dans la cloche et part par courriel', function () {
    AlertesE5::allumer(F::espace('zz-e5-' . Str::random(4)));
    $cycle = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'envoi:cycle'));
    expect($cycle)->not->toBeNull();

    $cycle->finish(app(), 1);
    expect(AlertesE5::cloche())->toBe(['Envoi : le cycle d’envoi est en erreur'])->and(AlertesE5::courriels())->toBe(1);
});

it('une alerte grave qui ne peut pas être donnée ne casse jamais son appelant', function () {
    AlertesE5::allumer(F::espace('zz-e5'));
    app()->bind(Alerte::class, fn () => throw new RuntimeException('alerte indisponible'));

    AlerteGrave::issueInconnue();

    expect(AlertesE5::courriels())->toBe(0);
});
