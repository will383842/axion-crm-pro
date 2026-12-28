<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\ConfigurationUrlParser;

/**
 * Vide le cache au déploiement, sauf s'il partage sa base Redis avec les files ou le suivi Horizon.
 *
 * `cache:clear` n'efface pas « les clés du cache » : il joue `FLUSHDB` sur TOUTE la base de la connexion du cache
 * (`RedisStore::flush`). Si une file y vit aussi, ses tâches en attente disparaissent, sans erreur.
 *
 * La comparaison lit la configuration réelle de l'application (URL comprise, elle l'emporte sur `database`).
 * Le journal du déploiement est PUBLIC : seuls des numéros de base sont affichés.
 */
class CrmCacheViderAuDeploiement extends Command
{
    protected $signature = 'crm:cache:vider-au-deploiement';

    protected $description = 'Vide le cache, sauf si sa base Redis est aussi celle des files ou du suivi Horizon.';

    public function handle(): int
    {
        $magasin = config('cache.stores.' . config()->string('cache.default'));
        if (! is_array($magasin) || ($magasin['driver'] ?? null) !== 'redis') {
            return $this->call('cache:clear');
        }

        $cache = $this->emplacement($magasin['connection'] ?? 'default');
        $voisins = ['suivi Horizon' => $this->emplacement(config('horizon.use', 'default'))];
        foreach (config()->array('queue.connections') as $file) {
            if (is_array($file) && ($file['driver'] ?? null) === 'redis') {
                $voisins['files'] = $this->emplacement($file['connection'] ?? 'default');
                // Une seule file dans la base du cache suffit : ne pas la laisser masquer par la suivante.
                if ($this->partage($cache, $voisins['files'])) {
                    break;
                }
            }
        }

        $bases = 'cache : base ' . ($cache['base'] ?? 'inconnue');
        $partage = false;
        foreach ($voisins as $nom => $voisin) {
            $bases .= " ; {$nom} : base " . ($voisin['base'] ?? 'inconnue');
            $partage = $partage || $this->partage($cache, $voisin);
        }

        if ($partage) {
            $this->line("::warning::Cache NON vidé : sa base Redis porte aussi des tâches ou leur suivi, ou n'a pas pu être comparée ({$bases}). Donner au cache sa propre base.");

            return self::SUCCESS;
        }

        $this->line("Bases Redis séparées ({$bases}).");

        return $this->call('cache:clear');
    }

    /**
     * @param  array{serveur: string, base: int}|null  $cache
     * @param  array{serveur: string, base: int}|null  $voisin
     */
    private function partage(?array $cache, ?array $voisin): bool
    {
        // Emplacement illisible : dans le doute, on n'efface pas.
        return $cache === null || $voisin === null || $cache === $voisin;
    }

    /** @return array{serveur: string, base: int}|null */
    private function emplacement(mixed $connexion): ?array
    {
        $reglage = is_string($connexion) ? config("database.redis.{$connexion}") : null;
        if (! is_array($reglage)) {
            return null;
        }
        $reglage = (new ConfigurationUrlParser)->parseConfiguration($reglage);

        return [
            'serveur' => strtolower(($reglage['path'] ?? '') . '|' . ($reglage['host'] ?? '') . ':' . ($reglage['port'] ?? 6379)),
            'base' => (int) ($reglage['database'] ?? 0),
        ];
    }
}
