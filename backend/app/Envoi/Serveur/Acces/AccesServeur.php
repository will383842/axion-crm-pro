<?php

namespace App\Envoi\Serveur\Acces;

use App\Envoi\Creation\ErreurCreation;
use JsonSerializable;
use LogicException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;

/**
 * Accès au serveur d'envoi, EN CLAIR et en mémoire seulement (ADR K0, D7 bis) : adresse, secret HMAC, AC épinglée, certificat et clé client.
 * Ne se journalise pas, ne se sérialise pas, n'écrit aucun fichier.
 */
final class AccesServeur implements JsonSerializable
{
    private const PEM_MAX_OCTETS = 16_384;

    public function __construct(
        #[SensitiveParameter]
        public readonly string $url,
        #[SensitiveParameter]
        public readonly string $secret,
        #[SensitiveParameter]
        public readonly string $ac,
        #[SensitiveParameter]
        public readonly string $certificat,
        #[SensitiveParameter]
        public readonly string $clePrivee,
    ) {}

    /**
     * Contrôles de forme, sans réseau ni fichier. Les messages ne citent jamais la saisie. L'adresse est contrôlée à part (GardeHoteServeur).
     *
     * @throws ErreurCreation 422
     */
    public static function valider(#[SensitiveParameter] string $url, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $ac, #[SensitiveParameter] string $certificat, #[SensitiveParameter] string $clePrivee): self
    {
        if (preg_match('/^[\x21-\x7E]{32,512}$/D', $secret) !== 1) {
            throw ErreurCreation::invalide('secret_invalide', 'Le secret doit faire au moins 32 caractères, sans espace ni accent.');
        }
        $acPem = self::certificatSeul($ac);
        if ($acPem === null || ! str_contains((string) ($acPem['infos']['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')) {
            throw ErreurCreation::invalide('ac_invalide', 'L’autorité de certification n’est pas valable : collez le fichier de l’autorité (un seul certificat, non périmé).');
        }
        $client = self::certificatSeul($certificat);
        if ($client === null) {
            throw ErreurCreation::invalide('certificat_invalide', 'Le certificat du CRM n’est pas valable : collez un seul certificat, non périmé, sans sa clé.');
        }
        $cle = strlen($clePrivee) <= self::PEM_MAX_OCTETS && ! str_contains($clePrivee, 'ENCRYPTED') ? @openssl_pkey_get_private($clePrivee) : false;
        if (! $cle instanceof OpenSSLAsymmetricKey || ! openssl_x509_check_private_key($client['pem'], $cle)) {
            throw ErreurCreation::invalide('cle_privee_invalide', 'La clé privée ne va pas avec le certificat du CRM, ou elle est protégée par un mot de passe.');
        }

        return new self($url, $secret, $acPem['pem'], $client['pem'], trim($clePrivee) . "\n");
    }

    /** @return ?array{pem: string, infos: array<string, mixed>} null : pas exactement un certificat, illisible, périmé ou pas encore valable */
    private static function certificatSeul(#[SensitiveParameter] string $pem): ?array
    {
        if (strlen($pem) > self::PEM_MAX_OCTETS || substr_count($pem, '-----BEGIN ') !== 1) {
            return null;
        }
        $x = @openssl_x509_read($pem);
        $infos = $x === false ? false : openssl_x509_parse($x);
        if ($x === false || $infos === false || $infos['validTo_time_t'] <= time() || $infos['validFrom_time_t'] > time() || ! openssl_x509_export($x, $propre)) {
            return null;
        }

        return ['pem' => $propre, 'infos' => $infos];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['acces' => '[masqué]'];
    }

    public function jsonSerialize(): object
    {
        return (object) [];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('Un accès au serveur d’envoi ne se sérialise pas.');
    }
}
