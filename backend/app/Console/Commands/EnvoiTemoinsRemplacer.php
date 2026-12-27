<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LitAdresseSansTrace;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Temoins\RemplacementTemoin;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Remplace le témoin perdu d'un fournisseur (commande locale, jamais par API). Comme `envoi:temoin-ajouter`,
 * l'adresse n'est jamais affichée ni journalisée, et n'est JAMAIS un argument ni une option.
 */
class EnvoiTemoinsRemplacer extends Command
{
    use LitAdresseSansTrace;

    protected $signature = 'envoi:temoins-remplacer {workspace : identifiant du workspace} {fournisseur : gmail, google_workspace, outlook_com, microsoft_365, yahoo ou orange} {--auteur= : qui demande}';

    protected $description = 'Remplace le témoin d’un fournisseur (nouvelle adresse en invite masquée ou sur STDIN ; historique gardé, journalisé)';

    public function handle(RemplacementTemoin $remplacement): int
    {
        $ws = strtolower((string) $this->argument('workspace')); // la RLS compare du texte
        $fournisseur = (string) $this->argument('fournisseur');

        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            $this->error('Workspace inconnu ou identifiant invalide. Rien n’est changé.');

            return self::FAILURE;
        }
        if (! in_array($fournisseur, DepotSocleDb::FOURNISSEURS_TEMOINS, true)) {
            $this->error('Fournisseur refusé. Valeurs permises : ' . implode(', ', DepotSocleDb::FOURNISSEURS_TEMOINS) . '.');

            return self::FAILURE;
        }
        $lue = $this->lireAdresse('Adresse du nouveau témoin (saisie masquée)');
        if ($lue === null) {
            $this->error('Adresse absente : fournissez-la par l\'invite masquée ou sur l\'entrée standard (une ligne).');

            return self::FAILURE;
        }
        $adresse = (string) preg_replace('/\s+/u', '', $lue);
        if (preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $adresse) !== 1) {
            $this->error('Adresse refusée : format invalide.');

            return self::FAILURE;
        }
        try {
            $remplacement->remplacer($ws, $fournisseur, $adresse, (string) ($this->option('auteur') ?: get_current_user()));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est changé.');

            return self::FAILURE;
        } catch (EnvoiRefuse) {
            $this->error('Refus : configuration de l\'empreinte absente. Rien n’est changé.');

            return self::FAILURE;
        } catch (QueryException) { // message fixe : ni requête ni valeur
            $this->error('NON FAIT : la base a refusé ou un autre geste est en cours. Relancer.');

            return self::FAILURE;
        }
        $this->info('Témoin remplacé (journalisé). Déposer l’accès du nouveau (envoi:temoins-acces), puis saisir ses propres journées.');

        return self::SUCCESS;
    }
}
