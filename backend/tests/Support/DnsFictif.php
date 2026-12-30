<?php

namespace Tests\Support {
    /**
     * Le DNS vu par `SsrfGuard`, pour les fichiers de test dont tout le réseau est simulé.
     *
     * `Http::fake` n'arrête pas la garde SSRF : avant chaque page, elle demande au VRAI résolveur les adresses A et AAAA du domaine fictif.
     * Un paquet perdu coûte alors 2 s d'attente (mesuré le 24/12/2026 : 53 s d'attente sur 62 dans « pannes en série » de
     * MediasRegionPannesEtOppositionsTest), et la durée du test dépend du réseau de la machine.
     *
     * `muet()` : chaque nom demandé par la garde rend « aucun enregistrement », ce que le vrai résolveur répond pour ces noms inventés.
     * Tout le reste de la garde tourne (schéma, port, hôtes et adresses interdits). `reel()` : le vrai résolveur, l'état par défaut.
     */
    final class DnsFictif
    {
        private static bool $muet = false;

        /** @var array<string, string> hôte → adresse d'essai (plages réservées à la documentation) */
        private static array $table = [];

        /** @var list<string> « hôte type » demandés, table en place */
        public static array $demandes = [];

        /** @param array<string, string> $table */
        public static function adresses(array $table): void
        {
            self::$muet = false;
            self::$table = $table;
            self::$demandes = [];
        }

        public static function muet(): void
        {
            self::$muet = true;
        }

        public static function reel(): void
        {
            self::$muet = false;
            self::$table = [];
        }

        /** @return list<array<string, mixed>>|false */
        public static function interroger(string $hote, int $type): array|false
        {
            if (self::$table !== []) {
                self::$demandes[] = $hote . ' ' . $type;

                return $type === DNS_A && isset(self::$table[$hote]) ? [['ip' => self::$table[$hote]]] : [];
            }

            return self::$muet ? [] : \dns_get_record($hote, $type);
        }
    }
}

namespace App\Services\Http {
    use Tests\Support\DnsFictif;

    /**
     * `SsrfGuard` appelle `dns_get_record()` sans `\` : PHP prend d'abord celle de son espace de noms. À charger AVANT le premier appel
     * (`tests/Pest.php`) : PHP retient ensuite la fonction trouvée.
     *
     * @return list<array<string, mixed>>|false
     */
    function dns_get_record(string $hote, int $type): array|false
    {
        return DnsFictif::interroger($hote, $type);
    }
}
