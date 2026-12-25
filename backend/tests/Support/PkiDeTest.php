<?php

namespace Tests\Support;

/** Petite PKI jetable, fabriquée à l'exécution : aucune clé dans le dépôt. AC privée, certificat « client » et certificat « serveur ». */
final class PkiDeTest
{
    private const CONFIG = "[req]\ndistinguished_name=dn\n[dn]\n[ac]\nbasicConstraints=critical,CA:TRUE\n[feuille]\nbasicConstraints=critical,CA:FALSE\nsubjectAltName=DNS:envoi.exemple.test\n";

    /**
     * `$jours` = 0 : certificat client déjà périmé (il finit à l’instant où il naît ; PHP récent refuse une durée négative).
     *
     * @return array{ac: string, certificat: string, cle_privee: string, serveur: string, serveur_cle: string}
     */
    public static function creer(int $jours = 30): array
    {
        $conf = (string) tempnam(sys_get_temp_dir(), 'pki-test');
        file_put_contents($conf, self::CONFIG);
        try {
            [$acPem, $acCle] = self::certificat($conf, 'AC de test', 'ac', null, null, 30);
            [$client, $clientCle] = self::certificat($conf, 'crm-de-test', 'feuille', $acPem, $acCle, $jours);
            [$serveur, $serveurCle] = self::certificat($conf, 'envoi.exemple.test', 'feuille', $acPem, $acCle, 30);
        } finally {
            unlink($conf);
        }

        return ['ac' => $acPem, 'certificat' => $client, 'cle_privee' => $clientCle, 'serveur' => $serveur, 'serveur_cle' => $serveurCle];
    }

    /** @return array{0: string, 1: string} */
    private static function certificat(string $conf, string $cn, string $ext, ?string $acPem, ?string $acCle, int $jours): array
    {
        $o = ['config' => $conf, 'digest_alg' => 'sha256', 'x509_extensions' => $ext];
        $cle = openssl_pkey_new(['config' => $conf, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => $cn], $cle, $o);
        $x = openssl_csr_sign($csr, $acPem, $acCle ?? $cle, $jours, $o, random_int(1, PHP_INT_MAX));
        openssl_x509_export($x, $pem);
        openssl_pkey_export($cle, $clePem, null, ['config' => $conf]);

        return [$pem, $clePem];
    }
}
