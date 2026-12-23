<?php

declare(strict_types=1);

namespace Passerelle;

/**
 * Liste UNIQUE des sources d'envoi : sources.json = {"nom": "ip", ...}, lue aussi par kumomta/sources.lua (mêmes règles).
 * Relue à chaque appel. Absente ou invalide : exception (échec fermé), jamais de source par défaut.
 */
final class Sources
{
    public const FICHIER = '/etc/axion-envoi/sources.json';

    public const MAX = 8;

    public const NOM = '/^[a-z0-9][a-z0-9-]{0,30}$/D';

    public function __construct(private readonly string $fichier) {}

    /** @return non-empty-list<string> @throws \RuntimeException */
    public function noms(): array
    {
        $d = is_readable($this->fichier) ? json_decode((string) file_get_contents($this->fichier), true) : null;
        if (! is_array($d) || $d === [] || count($d) > self::MAX || array_is_list($d)) {
            throw new \RuntimeException('sources_invalides');
        }
        foreach ($d as $nom => $ip) {
            if (preg_match(self::NOM, (string) $nom) !== 1 || ! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new \RuntimeException('sources_invalides');
            }
        }

        return array_map('strval', array_keys($d));
    }
}
