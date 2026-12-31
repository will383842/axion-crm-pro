<?php

namespace App\Envoi;

use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Les alertes graves de l'envoi que le journal du serveur ne suffit pas à faire voir : cloche de l'écran ET courriel.
 *
 * L'appelant garde sa propre ligne de journal ; alertes éteintes, rien de plus n'est écrit. La cloche se pose sous l'espace du
 * destinataire : le contexte d'espace de l'appelant est rétabli. Aucune donnée de personne dans le titre ni dans le texte.
 */
final class AlerteGrave
{
    public static function issueInconnue(): void
    {
        self::sonner(
            'Envoi : un message à l’issue inconnue',
            'On ne sait pas si un message est parti. Il ne sera pas renvoyé tout seul. Ouvrez « Santé des envois » et le journal du serveur pour le vérifier.',
            '/envoi/sante',
        );
    }

    public static function contenuRefuse(): void
    {
        self::sonner(
            'Envoi : des messages sont retenus par leur contenu',
            'Le contenu d’une campagne est refusé : ses messages attendent. Ouvrez la campagne, puis corrigez le texte ou les liens.',
            '/envoi/campagnes',
        );
    }

    public static function cycleEnErreur(): void
    {
        self::sonner(
            'Envoi : le cycle d’envoi est en erreur',
            'Le dernier cycle d’envoi a échoué pour au moins un espace. Ouvrez « Santé des envois » et le journal du serveur.',
            '/envoi/sante',
        );
    }

    private static function sonner(string $titre, string $corps, string $lien): void
    {
        if (! filter_var(config('alertes.actif', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        // Ne casse jamais l'envoi qui l'appelle : l'appelant a déjà écrit sa ligne de journal.
        try {
            $avant = WorkspaceContext::current();
            try {
                app(Alerte::class)->envoyer($titre, $corps, 'envoi', 'critique', $lien);
            } finally {
                WorkspaceContext::set($avant);
            }
        } catch (Throwable $e) {
            Log::error('Alerte grave impossible à donner.', ['exception' => $e::class]);
        }
    }
}
