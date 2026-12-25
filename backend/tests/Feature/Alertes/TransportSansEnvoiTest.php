<?php

/**
 * Un transport qui ne fait PARTIR aucun courriel (`log`, ou `array` hors tests) rend `true` sans erreur : le canal e-mail doit
 * dire `false`, sinon une alerte serait acquittée sans que personne ne l'ait reçue. Aucun envoi réel (port fermé, transport simulé).
 */

use App\Socle\Alertes\CanalEmail;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

uses(TestCase::class);

test('le canal e-mail ne dit « parti » que si le transport envoie vraiment', function (string $mailer, string $environnement, bool $parti) {
    config(['alertes.email.destinataire' => 'resp@example.test', 'alertes.email.seconde_adresse' => '', 'mail.default' => $mailer, 'mail.mailers.panne' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2],
        'mail.mailers.reel' => ['transport' => 'reel-simule'],
        'mail.mailers.secours_apres_panne' => ['transport' => 'failover', 'mailers' => ['panne', 'log']],
        'mail.mailers.secours_inutile' => ['transport' => 'failover', 'mailers' => ['reel', 'log']]]);
    // Comme SMTP : un message remis porte l'échange avec le serveur (`SentMessage::getDebug()`).
    Mail::extend('reel-simule', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            $message->appendDebug('< 250 accepté');
        }

        public function __toString(): string
        {
            return 'reel-simule';
        }
    });
    $this->app['env'] = $environnement;
    try {
        expect(app(CanalEmail::class)->envoyer('Essai', 'Corps', null))->toBe($parti);
    } finally {
        $this->app['env'] = 'testing';
    }
})->with([
    'log' => ['log', 'production', false],
    'log, même en test' => ['log', 'testing', false],
    'array en production' => ['array', 'production', false],
    'array en test' => ['array', 'testing', true],
    'vrai transport' => ['reel', 'production', true],
    'secours tombé sur log' => ['secours_apres_panne', 'production', false],
    'secours non utilisé' => ['secours_inutile', 'production', true],
    'mailer inconnu' => ['inexistant', 'production', false],
]);
