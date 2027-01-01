<?php

namespace App\Console\Commands;

use App\Socle\Alertes\CanalConsole;
use App\Socle\Alertes\CanalEmail;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;

/**
 * Une alerte d'essai, clairement marquée, vers le seul destinataire des alertes : la preuve que le courriel PART et que la
 * cloche sonne. Ce n'est pas un envoi de prospection : ni boîte d'envoi, ni serveur d'envoi, ni adresse d'une fiche.
 * Code 1 dès qu'un des deux canaux manque (alerte restée au journal comprise).
 */
class EnvoiAlerteEssai extends Command
{
    protected $signature = 'envoi:alerte-essai';

    protected $description = 'Envoie une alerte d’essai au destinataire des alertes (courriel et cloche)';

    public function handle(CanalEmail $email, CanalConsole $console): int
    {
        if (! filter_var(config('alertes.actif', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->error('Alertes éteintes : posez ALERTES_CONSOLE_EMAIL_ACTIVES=true, puis recréez les services.');

            return self::FAILURE;
        }
        if (CanalEmail::adresses() === []) {
            $this->error('Aucun destinataire : posez ALERTES_EMAIL_DESTINATAIRE, puis recréez les services.');

            return self::FAILURE;
        }
        $titre = 'ESSAI : alerte d’essai, rien à faire';
        $corps = 'Ceci est un essai demandé à la main. Aucune panne. Si vous lisez ce message, les alertes par courriel arrivent.';

        $avant = WorkspaceContext::current();
        try {
            $cloche = $console->ecrire($titre, $corps, 'envoi', 'info', null, []);
        } finally {
            WorkspaceContext::set($avant);
        }
        $courriel = $email->envoyer($titre, $corps, null);

        $this->line($cloche ? 'Cloche : écrite.' : 'Cloche : RIEN d’écrit (aucun compte du CRM à l’adresse ALERTES_EMAIL_DESTINATAIRE).');
        $this->line($courriel
            ? 'Courriel : remis au serveur de courriel. Vérifiez qu’il arrive dans la boîte.'
            : 'Courriel : NON PARTI, il est resté au journal ou a échoué. Vérifiez MAIL_MAILER et les réglages MAIL_*.');

        return $cloche && $courriel ? self::SUCCESS : self::FAILURE;
    }
}
