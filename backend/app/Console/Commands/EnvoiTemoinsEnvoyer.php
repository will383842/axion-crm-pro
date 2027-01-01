<?php

namespace App\Console\Commands;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\FeuVert\RaisonsDeRetenue;
use App\Envoi\Temoins\EssaiTemoins;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Message d'essai du jour aux témoins, avant comme après l'ouverture. Geste humain local, journalisé, rejouable. Jamais planifié, jamais une route. */
class EnvoiTemoinsEnvoyer extends Command
{
    protected $signature = 'envoi:temoins-envoyer {workspace : identifiant du workspace} {--auteur= : qui demande (obligatoire)} {--domaine=tous : un domaine d\'envoi, ou « tous »}';

    protected $description = 'Envoie le message d\'essai du jour à chaque témoin actif, et à eux seuls (un par domaine, par témoin et par jour ; local, journalisé, jamais par API)';

    public function handle(EssaiTemoins $essai, DepotSocle $depot, RaisonsDeRetenue $raisons): int
    {
        $ws = strtolower((string) $this->argument('workspace')); // la RLS compare du texte
        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            $this->error('Workspace inconnu ou identifiant invalide. Rien n’est envoyé.');

            return self::FAILURE;
        }
        $auteur = trim((string) $this->option('auteur'));
        if ($auteur === '' || mb_strlen($auteur) > 100 || DepotPreuves::ressembleAUneAdresse($auteur)) {
            $this->error('--auteur est obligatoire : un nom, jamais une adresse. Rien n’est envoyé.');

            return self::FAILURE;
        }
        $domaine = mb_strtolower(trim((string) $this->option('domaine')));
        $seul = null;
        if ($domaine !== '' && $domaine !== 'tous') {
            $connus = array_combine(array_map(mb_strtolower(...), $essai->domainesPrets($ws)), $essai->domainesPrets($ws));
            $seul = $connus[$domaine] ?? null;
            if ($seul === null) {
                $this->error('Domaine inconnu ou sans boîte active. Rien n’est envoyé.');

                return self::FAILURE;
            }
        }
        $bilan = $essai->envoyer($ws, $seul);
        $etats = array_count_values(array_column($bilan, 'etat'));
        $depot->journaliser($ws, 'temoins_envoi', $auteur, $etats);
        $this->table(['Domaine', 'Fournisseur', 'État', 'Détail'], array_map(array_values(...), $bilan));
        $servis = ($etats[EssaiTemoins::ENVOYE] ?? 0) + ($etats[EssaiTemoins::DEJA] ?? 0);
        if ($bilan === [] || $servis < count($bilan)) {
            foreach ($raisons->pour($ws) as $raison) { // en entier ici : une colonne du tableau n'y suffit pas
                $this->error('À corriger : ' . $raison);
            }
            $this->error("{$servis} témoin(s) servi(s) sur " . count($bilan) . '. Corriger, puis relancer : un témoin déjà servi aujourd’hui ne reçoit pas deux fois.');

            return self::FAILURE;
        }
        $this->info('Tous les témoins sont servis. Constater chaque boîte, puis saisir chaque journée (envoi:temoins-journee).');

        return self::SUCCESS;
    }
}
