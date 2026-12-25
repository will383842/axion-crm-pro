<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\LeveePauses;
use App\Envoi\Temoins\RetourTemoins;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Retour au mode témoins : geste humain local, journalisé, toujours permis (aucune condition de fond), rejouable. Jamais une route. */
class EnvoiTemoinsOn extends Command
{
    protected $signature = 'envoi:temoins-on {workspace : identifiant du workspace} {--auteur= : qui demande (obligatoire)} {--motif= : pourquoi, 10 à 500 caractères, sans adresse (obligatoire)} {--attente=60 : secondes laissées aux envois déjà commencés pour finir (0 à 600)}';

    protected $description = 'Rallume le mode témoins d\'un workspace : plus aucun vrai destinataire (local, journalisé, jamais par API)';

    public function handle(RetourTemoins $retour): int
    {
        $ws = strtolower((string) $this->argument('workspace')); // la RLS compare du texte
        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            $this->error('Workspace inconnu ou identifiant invalide. Rien n’est changé.');

            return self::FAILURE;
        }
        $attente = max(0, min(600, (int) $this->option('attente')));
        try {
            [$auteur, $motif] = LeveePauses::valider((string) $this->option('auteur'), (string) $this->option('motif'));
            $retour->activer($ws, $auteur, $motif, $attente);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est changé.');

            return self::FAILURE;
        } catch (QueryException) { // message fixe : ni requête ni valeur
            $this->error('NON FAIT : la base a refusé ou un autre geste est en cours. Relancer tout de suite ; en cas d’urgence, envoi:tout-arreter.');

            return self::FAILURE;
        }
        $this->info('Mode témoins ACTIF (journalisé). Une nouvelle sortie exigera un nouveau feu vert.');
        $this->warn('Les messages déjà remis au serveur d’envoi ne sont pas rappelés. Pour les retenir : envoi:tout-arreter.');

        $n = $retour->enCours($ws, $attente);
        if ($n === 0) {
            return self::SUCCESS;
        }
        $this->error(($n === null ? 'Des envois' : "{$n} envoi(s)") . ' commencé(s) avant ce geste sont peut-être encore en route : leur issue n’est pas connue. Relancer cette commande jusqu’au code 0.');

        return self::FAILURE;
    }
}
