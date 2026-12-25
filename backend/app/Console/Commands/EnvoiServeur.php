<?php

namespace App\Console\Commands;

use App\Envoi\Serveur\DepotServeurs;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * SEULE voie d'inscription d'un serveur d'envoi (dette K16-D5) : commande LOCALE, journalisée, jamais une route. Ne touche
 * jamais `ENVOI_REEL_ACTIF`, n'ouvre aucune connexion, n'affiche ni adresse ni secret.
 */
class EnvoiServeur extends Command
{
    protected $signature = 'envoi:serveur {workspace : identifiant du workspace} {action : inscrire|lister|desactiver} {source? : nom de la source, comme dans ENVOI_SERVEUR_URLS} {url? : adresse https du serveur (inscrire)} {--auteur= : qui agit (obligatoire pour inscrire et desactiver)} {--malgre-retraits : désactiver même si des demandes de retrait attendent}';

    protected $description = 'Inscrit, liste ou désactive le serveur d\'envoi d\'un espace (local, journalisé, jamais par API)';

    public function handle(DepotServeurs $depot): int
    {
        $ws = (string) $this->argument('workspace');
        $source = (string) $this->argument('source');
        $auteur = trim((string) $this->option('auteur'));
        try {
            return match ($this->argument('action')) {
                'inscrire' => $this->inscrire($depot, $ws, $source, (string) $this->argument('url'), $auteur),
                'desactiver' => $this->desactiver($depot, $ws, $source, $auteur),
                'lister' => $this->lister($depot, $ws),
                default => throw new InvalidArgumentException('action inconnue (inscrire, lister ou desactiver)'),
            };
        } catch (InvalidArgumentException $e) {
            $this->error('Refusé : ' . $e->getMessage() . '. Rien n’est changé.');
        } catch (QueryException) {
            $this->error('Refusé par la base (accès refusé ou autre geste en cours). Rien n’est changé.'); // message fixe : ni requête ni valeur
        }

        return self::FAILURE;
    }

    private function inscrire(DepotServeurs $depot, string $ws, string $source, string $url, string $auteur): int
    {
        $this->info(match ($depot->inscrire($ws, $source, $url, $auteur)) {
            'inscrit' => "Serveur « {$source} » inscrit et actif (journalisé).",
            'reactive' => "Serveur « {$source} » réactivé (journalisé).",
            default => "Serveur « {$source} » déjà inscrit et actif : rien n’est changé.",
        });
        $serveurs = $depot->lister($ws);
        $attente = count($serveurs) > 1 ? $depot->retraitsEnAttente($ws) : 0;
        if ($attente > 0) {
            $this->warn("{$attente} demande(s) de retrait en attente partiront vers CE serveur : un message resté dans la file d’un ancien serveur ne sera pas retiré.");
        }
        foreach ($serveurs as $s) {
            if ($s['source'] !== $source) {
                continue;
            }
            if ($s['manque'] !== []) {
                $this->warn('Aucune entrée pour cette source dans : ' . implode(', ', $s['manque']) . '. Tout envoi reste refusé.');
            }
            if ($s['tirage_arrete']) {
                $this->warn("Le tirage des événements de cette source est arrêté : après vérification, envoi:tirer-evenements <espace> --reprendre={$source}.");
            }
        }

        return self::SUCCESS;
    }

    private function desactiver(DepotServeurs $depot, string $ws, string $source, string $auteur): int
    {
        $fait = $depot->desactiver($ws, $source, $auteur, (bool) $this->option('malgre-retraits'));
        $this->warn($fait
            ? "Serveur « {$source} » désactivé (journalisé, ligne conservée). Ses événements ne sont plus tirés et l’espace n’a plus de serveur d’envoi actif."
            : "Serveur « {$source} » déjà inactif : rien n’est changé.");
        $attente = $fait ? $depot->retraitsEnAttente($ws) : 0;
        if ($attente > 0) {
            $this->warn("{$attente} demande(s) de retrait n’ont pas été envoyées à ce serveur : les messages encore dans sa file peuvent partir. Vider ou couper sa file.");
        }

        return self::SUCCESS;
    }

    private function lister(DepotServeurs $depot, string $ws): int
    {
        $lignes = $depot->lister($ws);
        if ($lignes === []) {
            $this->info('Aucun serveur d’envoi inscrit pour cet espace.');

            return self::SUCCESS;
        }
        $this->table(['Source', 'État', 'Tirage', 'Configuration', 'Inscrit le'], array_map(static fn (array $s): array => [
            $s['source'], $s['actif'] ? 'actif' : 'inactif', $s['tirage_arrete'] ? 'arrêté' : 'normal',
            $s['manque'] === [] ? 'complète' : 'manque ' . implode(', ', $s['manque']), $s['cree_le'],
        ], $lignes));

        return self::SUCCESS;
    }
}
