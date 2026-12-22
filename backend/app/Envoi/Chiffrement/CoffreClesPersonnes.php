<?php

namespace App\Envoi\Chiffrement;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\EmpreinteTemoin;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Coffre des clés de données PAR PERSONNE (table `envoi_cles_personnes`). Chaque clé (256 bits) est enveloppée par la clé de
 * l'application (Crypt::encryptString). Chiffrement AES-256-GCM ; format : base64(iv 12 o . étiquette 16 o . chiffré).
 * Le clair n'est jamais journalisé. Aucune destruction automatique : `detruire()` n'est appelée que sur décision écrite.
 *
 * Tous les accès à la table passent par WorkspaceContext::run (RLS FORCE sur `app.current_workspace_id`).
 * L'empreinte de la personne est un HMAC avec une clé DÉDIÉE et stable (`envoi.cle_empreinte_personnes`, ENVOI_CLE_EMPREINTE_PERSONNES),
 * distincte de APP_KEY : une rotation de APP_KEY ne change aucune empreinte (la clé enveloppée se relit via APP_PREVIOUS_KEYS).
 * Changer cette clé dédiée rendrait les clés existantes introuvables : c'est INTERDIT, sauf migration planifiée des empreintes.
 */
final class CoffreClesPersonnes
{
    public const DECISION_REF_MAX = 200;

    public const CLE_EMPREINTE_MIN = 32;

    public function __construct(private readonly ?DepotSocle $journal = null) {}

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

    /**
     * Destruction de la clé : UNIQUEMENT sur décision écrite (`decision_ref` non vide, 200 caractères au plus). Jamais appelée
     * automatiquement. Renvoie le nombre de clés détruites (0 = personne inconnue ou clé déjà détruite : rien n'a été fait).
     * Chaque destruction effective laisse une ligne d'audit (journal des commandes), sans adresse ni clé.
     */
    public function detruire(string $ws, string $personne, string $decisionRef, string $par): int
    {
        $decisionRef = trim($decisionRef);
        if ($decisionRef === '') {
            throw new RuntimeException('Destruction refusée : décision écrite (decision_ref) requise.');
        }
        if (mb_strlen($decisionRef) > self::DECISION_REF_MAX) {
            throw new RuntimeException('Destruction refusée : decision_ref trop long (' . self::DECISION_REF_MAX . ' caractères au plus).');
        }
        $empreinte = $this->empreinte($ws, $personne);
        $n = WorkspaceContext::run($ws, fn (): int => DB::table('envoi_cles_personnes')
            ->where('workspace_id', $ws)->where('empreinte_personne', $empreinte)->whereNull('detruite_le')
            ->update(['cle_enveloppee' => '', 'detruite_le' => now(), 'detruite_par' => $par, 'decision_ref' => $decisionRef]));
        if ($n > 0) {
            ($this->journal ?? app(DepotSocle::class))->journaliser($ws, 'destruction_cle_personne', $par, [
                'empreinte' => substr($empreinte, 0, 12), 'decision_ref' => $decisionRef, 'cles' => $n,
            ]);
        }

        return $n;
    }

    /** HMAC-SHA256 de l'adresse normalisée avec la clé dédiée et le sel de l'espace. Sans clé dédiée valable : refus (fermé). */
    private function empreinte(string $ws, string $personne): string
    {
        $cle = (string) config('envoi.cle_empreinte_personnes');
        if (strlen($cle) < self::CLE_EMPREINTE_MIN) {
            throw new RuntimeException('Configuration invalide : ENVOI_CLE_EMPREINTE_PERSONNES (' . self::CLE_EMPREINTE_MIN . ' caractères au moins) requise.');
        }
        $sel = hash_hmac('sha256', 'envoi-cle-personne|' . $ws, $cle);

        return hash_hmac('sha256', EmpreinteTemoin::normaliser($personne), $sel);
    }

    private function cle(string $ws, string $empreinte, bool $creer): ?string
    {
        $ligne = WorkspaceContext::run($ws, function () use ($ws, $empreinte, $creer): ?object {
            $lire = fn () => DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->where('empreinte_personne', $empreinte)->first();
            $ligne = $lire();
            if ($ligne === null && $creer) {
                DB::table('envoi_cles_personnes')->insertOrIgnore([
                    'workspace_id' => $ws, 'empreinte_personne' => $empreinte,
                    'cle_enveloppee' => Crypt::encryptString(base64_encode(random_bytes(32))),
                ]);
                $ligne = $lire();
            }

            return $ligne;
        });
        if ($ligne === null) {
            return null;
        }
        if ($ligne->detruite_le !== null) {
            throw CleDetruite::pour();
        }

        return (string) base64_decode(Crypt::decryptString((string) $ligne->cle_enveloppee), true);
    }
}
