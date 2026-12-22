<?php

namespace App\Envoi\Chiffrement;

use App\Envoi\EmpreinteTemoin;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Coffre des clés de données PAR PERSONNE (table `envoi_cles_personnes`). Chaque clé (256 bits) est enveloppée par la clé de
 * l'application (Crypt::encryptString). Chiffrement AES-256-GCM ; format : base64(iv 12 o . étiquette 16 o . chiffré).
 * Le clair n'est jamais journalisé. Aucune destruction automatique : `detruire()` n'est appelée que sur décision écrite.
 */
final class CoffreClesPersonnes
{
    public function chiffrer(string $ws, string $personne, string $clair): string
    {
        $empreinte = $this->empreinte($ws, $personne);
        $cle = $this->cle($ws, $empreinte, true);
        if ($cle === null) {
            throw new RuntimeException('Clé de la personne indisponible.');
        }
        $iv = random_bytes(12);
        $etiquette = '';
        $chiffre = openssl_encrypt($clair, 'aes-256-gcm', $cle, OPENSSL_RAW_DATA, $iv, $etiquette, $ws . '|' . $empreinte, 16);
        if ($chiffre === false) {
            throw new RuntimeException('Chiffrement impossible.');
        }

        return base64_encode($iv . $etiquette . $chiffre);
    }

    /** @throws CleDetruite si la clé de la personne a été détruite */
    public function dechiffrer(string $ws, string $personne, string $chiffre): string
    {
        $empreinte = $this->empreinte($ws, $personne);
        $cle = $this->cle($ws, $empreinte, false);
        $brut = base64_decode($chiffre, true);
        if ($cle === null || $brut === false || strlen($brut) < 28) {
            throw new RuntimeException('Déchiffrement impossible.');
        }
        $clair = openssl_decrypt(substr($brut, 28), 'aes-256-gcm', $cle, OPENSSL_RAW_DATA, substr($brut, 0, 12), substr($brut, 12, 16), $ws . '|' . $empreinte);
        if ($clair === false) {
            throw new RuntimeException('Déchiffrement impossible.');
        }

        return $clair;
    }

    /** Destruction de la clé : UNIQUEMENT sur décision écrite (`decision_ref` non vide). Jamais appelée automatiquement. */
    public function detruire(string $ws, string $personne, string $decisionRef, string $par): void
    {
        if (trim($decisionRef) === '') {
            throw new RuntimeException('Destruction refusée : décision écrite (decision_ref) requise.');
        }
        DB::table('envoi_cles_personnes')
            ->where('workspace_id', $ws)->where('empreinte_personne', $this->empreinte($ws, $personne))->whereNull('detruite_le')
            ->update(['cle_enveloppee' => '', 'detruite_le' => now(), 'detruite_par' => $par, 'decision_ref' => $decisionRef]);
    }

    /** sha256 de l'adresse normalisée et du sel de l'espace (sel dérivé de l'espace et de la clé d'application). */
    private function empreinte(string $ws, string $personne): string
    {
        $sel = hash_hmac('sha256', 'envoi-cle-personne|' . $ws, (string) config('app.key'));

        return hash('sha256', EmpreinteTemoin::normaliser($personne) . '|' . $sel);
    }

    private function cle(string $ws, string $empreinte, bool $creer): ?string
    {
        $lire = fn () => DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->where('empreinte_personne', $empreinte)->first();
        $ligne = $lire();
        if ($ligne === null && $creer) {
            DB::table('envoi_cles_personnes')->insertOrIgnore([
                'workspace_id' => $ws, 'empreinte_personne' => $empreinte,
                'cle_enveloppee' => Crypt::encryptString(base64_encode(random_bytes(32))),
            ]);
            $ligne = $lire();
        }
        if ($ligne === null) {
            return null;
        }
        if ($ligne->detruite_le !== null) {
            throw CleDetruite::pour();
        }

        return (string) base64_decode(Crypt::decryptString((string) $ligne->cle_enveloppee), true);
    }
}

/** La clé de la personne a été détruite sur décision écrite : le texte chiffré est définitivement illisible. */
final class CleDetruite extends RuntimeException
{
    public static function pour(): self
    {
        return new self('Clé de la personne détruite : lecture impossible.');
    }
}
