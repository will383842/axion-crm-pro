<?php

namespace App\Envoi\Serveur\Acces;

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Support\WorkspaceContext;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Accès enregistrés (`envoi_serveurs_acces`) : seul endroit qui chiffre et déchiffre, avec la clé SÉPARÉE `ENVOI_SERVEUR_ACCES_CLE`.
 * Aucun réseau. L'espace et la source sont dans le contenu chiffré : une ligne recopiée ailleurs ne se lit pas.
 */
final class DepotAccesServeur
{
    public const AUCUN = 'aucun';

    public const ENREGISTRE = 'enregistre';

    public const ILLISIBLE = 'illisible';

    private const ALGO = 'aes-256-gcm';

    /** L'accès ACTIF de cette source ; null : aucun, l'environnement fait foi. Illisible : refus, jamais de repli. */
    public function lire(string $ws, string $source): ?AccesServeur
    {
        $l = $this->active($ws, $source);
        if ($l === null) {
            return null;
        }
        try {
            $d = json_decode($this->chiffreur()->decryptString((string) $l->acces_chiffre), true, 4, JSON_THROW_ON_ERROR);
            if ($d['ws'] === strtolower($ws) && $d['source'] === $source) {
                return new AccesServeur($d['url'], $d['secret'], $d['ac'], $d['certificat'], $d['cle_privee']);
            }
        } catch (Throwable) {
            // message fixe ci-dessous : jamais celui d'origine
        }

        throw ServeurEnvoiRefuse::configuration('accès enregistré illisible (clé de chiffrement absente ou changée), appel refusé.');
    }

    /**
     * État pour un écran : ni déchiffrement, ni réseau.
     *
     * @return array{etat: self::AUCUN|self::ENREGISTRE|self::ILLISIBLE, le: ?string}
     */
    public function etat(string $ws, string $source): array
    {
        $l = $this->active($ws, $source);
        if ($l === null) {
            return ['etat' => self::AUCUN, 'le' => null];
        }
        $lisible = $this->clePosee() && hash_equals((string) $l->cle_empreinte, $this->empreinteCle());

        return ['etat' => $lisible ? self::ENREGISTRE : self::ILLISIBLE, 'le' => (string) $l->confirme_le];
    }

    public function clePosee(): bool
    {
        try {
            $this->cle();

            return true;
        } catch (ErreurCreation) {
            return false;
        }
    }

    /**
     * @return array{acces_chiffre: string, cle_empreinte: string}
     *
     * @throws ErreurCreation 409 clé absente ou invalide
     */
    public function chiffrer(string $ws, string $source, AccesServeur $a): array
    {
        $clair = json_encode([
            'ws' => strtolower($ws), 'source' => $source, 'url' => $a->url, 'secret' => $a->secret,
            'ac' => $a->ac, 'certificat' => $a->certificat, 'cle_privee' => $a->clePrivee,
        ], JSON_THROW_ON_ERROR);

        return ['acces_chiffre' => $this->chiffreur()->encryptString($clair), 'cle_empreinte' => $this->empreinteCle()];
    }

    private function active(string $ws, string $source): ?\stdClass
    {
        return WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)
            ->where('source', $source)->where('etat', 'actif')->first(['acces_chiffre', 'cle_empreinte', 'confirme_le']));
    }

    private function chiffreur(): Encrypter
    {
        return new Encrypter($this->cle(), self::ALGO);
    }

    /** Reconnaît la clé sans la révéler. */
    private function empreinteCle(): string
    {
        return substr(hash_hmac('sha256', 'envoi_serveurs_acces', $this->cle()), 0, 16);
    }

    private function cle(): string
    {
        $brute = trim((string) config('envoi.serveur.acces_cle', ''));
        if ($brute === '') {
            throw ErreurCreation::conflit('cle_absente', 'Enregistrement impossible : la clé de chiffrement des accès n’est pas posée sur le serveur (ENVOI_SERVEUR_ACCES_CLE). Prévenez l’administrateur.');
        }
        $cle = self::decoder($brute);
        $cleApplication = array_map(self::decoder(...), array_map(strval(...), [config('app.key'), ...(array) config('app.previous_keys', [])]));
        if ($cle === null || strlen($cle) !== 32 || in_array($cle, $cleApplication, true)) {
            throw ErreurCreation::conflit('cle_invalide', 'Enregistrement impossible : la clé ENVOI_SERVEUR_ACCES_CLE doit être « base64: » suivi de 32 octets, et différente de celle de l’application. Prévenez l’administrateur.');
        }

        return $cle;
    }

    private static function decoder(#[\SensitiveParameter] string $cle): ?string
    {
        $d = str_starts_with($cle, 'base64:') ? base64_decode(substr($cle, 7), true) : false;

        return $d === false ? null : $d;
    }
}
