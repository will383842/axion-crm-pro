<?php

namespace App\Envoi\Dns;

use InvalidArgumentException;

/** Paramètres DNS d'un domaine d'envoi. Viennent de l'environnement, jamais du dépôt. */
final class ConfigurationDomaine
{
    public readonly string $domaine;

    public readonly string $helo;

    public function __construct(
        string $domaine,
        public readonly string $selecteur,
        string $helo,
        public readonly string $ip,
        public readonly OrigineNom $origine = OrigineNom::REGLAGE,
    ) {
        $this->domaine = self::enAscii($domaine);
        $this->helo = self::enAscii($helo);
        foreach ([$this->domaine, $this->helo] as $nom) {
            if (! self::nomValide($nom)) {
                throw new InvalidArgumentException('nom de domaine invalide');
            }
        }
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/i', $selecteur) !== 1) {
            throw new InvalidArgumentException('sélecteur DKIM invalide');
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('adresse IP invalide');
        }
    }

    /** Le même domaine, jugé sur le nom que le serveur annonce (null : non lu ; `$exige` : il devait l'être). */
    public function avecNomAnnonce(?string $nom, bool $exige): self
    {
        $origine = match (true) {
            $nom !== null => OrigineNom::ANNONCE,
            $exige => OrigineNom::ILLISIBLE,
            default => OrigineNom::REGLAGE,
        };

        return new self($this->domaine, $this->selecteur, $nom ?? $this->helo, $this->ip, $origine);
    }

    public static function nomValide(string $nom): bool
    {
        return filter_var($nom, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && str_contains($nom, '.');
    }

    /** Forme canonique d'une adresse IP (zéros, casse) ; une valeur qui n'est pas une IP reste telle quelle. */
    public static function normaliserIp(string $ip): string
    {
        $bin = @inet_pton(trim($ip));

        return $bin === false ? $ip : (string) inet_ntop($bin);
    }

    /** Minuscules + punycode (IDN) : le DNS ne connaît que l'ASCII. */
    private static function enAscii(string $nom): string
    {
        $nom = mb_strtolower(trim($nom));
        if (preg_match('/[^\x00-\x7F]/', $nom) === 1 && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($nom, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            return $ascii === false ? $nom : $ascii;
        }

        return $nom;
    }
}
