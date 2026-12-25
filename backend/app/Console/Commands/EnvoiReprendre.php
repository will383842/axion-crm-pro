<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Contrat\EtatReprise;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Reprise après « Tout arrêter » : commande LOCALE, journalisée, jamais exposée par l'API. Rejouable. Code 0 SEULEMENT si le serveur et
 * le registre de l'espace sont constatés repris ; sinon elle dit ce qui reste en pause (ou inconnu) et quoi faire.
 */
class EnvoiReprendre extends Command
{
    protected $signature = 'envoi:reprendre {workspace : identifiant du workspace} {--auteur= : qui reprend}';

    protected $description = 'Lève « Tout arrêter » pour un workspace (local, journalisé, jamais par API)';

    private const LIBELLES = [
        EtatReprise::REPRIS => 'REPRIS', EtatReprise::EN_PAUSE => 'RESTE EN PAUSE',
        EtatReprise::INCONNU => 'ÉTAT INCONNU', EtatReprise::HORS_SERVICE => 'HORS SERVICE',
    ];

    public function handle(ToutArreter $arret): int
    {
        $ws = (string) $this->argument('workspace');
        if (! Str::isUuid($ws)) {
            $this->error('Identifiant de workspace invalide.');

            return self::FAILURE;
        }
        $bilan = $arret->reprendre($ws, (string) ($this->option('auteur') ?: get_current_user()));
        if ($bilan->rienAReprendre()) {
            $this->error('« Tout arrêter » n’est pas armé pour ce workspace, et ni son serveur ni son registre ne sont en pause : rien à reprendre.');

            return self::FAILURE;
        }
        $this->line($bilan->arretLeve ? '« Tout arrêter » levé pour ce workspace (journalisé).' : '« Tout arrêter » n’était pas armé pour ce workspace.');
        foreach ($bilan->etats as $e) {
            $ligne = self::LIBELLES[$e->etat] . ' — ' . $e->cible . ($e->detail === '' ? '' : ' : ' . $e->detail);
            $e->bloque() ? $this->error($ligne) : $this->line($ligne);
        }
        if ($bilan->arretRearme) {
            $this->error('« Tout arrêter » a été de nouveau armé pendant la reprise : aucun nouveau message ne part ; l’état du serveur est celui dit ci-dessus. Relancer cette commande quand l’arrêt n’est plus voulu.');
        }
        if (! $bilan->complete()) {
            $this->error('Reprise INCOMPLÈTE. Suivre les indications ci-dessus, puis relancer la même commande (sans danger, autant de fois que nécessaire).');

            return self::FAILURE;
        }
        $this->warn('Reprise complète pour ce workspace seulement. Les freins, les quotas et le feu vert restent appliqués.');

        return self::SUCCESS;
    }
}
