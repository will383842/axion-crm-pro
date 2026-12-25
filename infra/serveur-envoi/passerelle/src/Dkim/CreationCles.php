<?php

declare(strict_types=1);

namespace Passerelle\Dkim;

use Passerelle\Signature;

/**
 * EM-14 : crée une clé DKIM RSA 2048 SUR ce serveur, à la demande du CRM. La clé privée est écrite en 0600 et ne sort que dans
 * son fichier : seule la clé publique est rendue. Jamais d'écrasement. KumoMTA ne lit pas ce dossier : `dkim/poser-dkim-console.sh`
 * (root) l'y pose, une fois l'enregistrement DNS publié. Même disposition que `dkim/generer-dkim.sh` : `<domaine>/<selecteur>.pem`,
 * `principal`, `secours`.
 */
final class CreationCles
{
    /** Liste LOCALE `{"<uuid-espace>": ["domaine", …]}` (root, 0644), que le CRM ne peut pas écrire. Absente : fonction éteinte. */
    public const LISTE = '/etc/axion-envoi/passerelle/dkim-domaines.json';

    public const DOSSIER = '/var/lib/passerelle/dkim';

    public const ROLES = ['principal', 'secours'];

    // Mêmes formes que generer-dkim.sh : ni « / », ni « .. », ni majuscule ; un sélecteur n'a aucun point.
    private const DOMAINE = '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D';

    private const SELECTEUR = '/^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$/D';

    /** Attente d'une autre création sur le même domaine : 100 × 50 ms, puis 503 (rejouable). */
    private const ATTENTES = 100;

    /** @param int|null $compte UID du processus : une liste qui lui appartient est refusée (il pourrait l'étendre) ; null = non contrôlé (essais) */
    public function __construct(private readonly string $dossier, private readonly string $liste, private readonly ?int $compte = null) {}

    public static function formeValide(string $domaine, string $selecteur, string $role): bool
    {
        return strlen($domaine) <= 253 && preg_match(self::DOMAINE, $domaine) === 1 && preg_match(self::SELECTEUR, $selecteur) === 1
            && strlen($selecteur) + strlen('._domainkey.') + strlen($domaine) <= 253 && in_array($role, self::ROLES, true);
    }

    /**
     * @return string clé publique (DER en base64)
     *
     * @throws RefusDkim 400 forme, 409 clé ou place déjà prise, 422 domaine non autorisé, 503 fonction éteinte ou occupée
     */
    public function creer(string $ws, string $commandeId, string $domaine, string $selecteur, string $role): string
    {
        if (! self::formeValide($domaine, $selecteur, $role)) {
            throw new RefusDkim(400, 'corps');
        }
        if (! in_array($domaine, $this->domaines()[$ws] ?? [], true)) {
            throw new RefusDkim(422, 'domaine_non_autorise');
        }
        $umask = umask(0077);
        try {
            $rep = $this->dossierDe($domaine);
            $verrou = $this->verrouiller($rep);
            try {
                return $this->sousVerrou($rep, $ws.' '.$commandeId, $selecteur, $role);
            } finally {
                fclose($verrou); // rend le verrou
            }
        } finally {
            umask($umask);
        }
    }

    private function sousVerrou(string $rep, string $commande, string $selecteur, string $role): string
    {
        array_map(unlink(...), glob($rep.'/.tmp-*') ?: []); // restes d'un arrêt brutal, jamais posés
        $place = $this->lire($rep.'/'.$role);
        $autre = $this->lire($rep.'/'.($role === 'principal' ? 'secours' : 'principal'));
        $pem = $rep.'/'.$selecteur.'.pem';
        if ($autre === $selecteur) {
            throw new RefusDkim(409, 'cle_deja_presente');
        }
        if ($place !== null && $place !== $selecteur) {
            throw new RefusDkim(409, 'role_deja_pris');
        }
        if (file_exists($pem)) {
            // Réponse perdue : la MÊME commande retrouve sa clé publique. Toute autre demande est refusée.
            if ($this->lire($rep.'/'.$selecteur.'.commande') !== $commande) {
                throw new RefusDkim(409, 'cle_deja_presente');
            }
            $privee = openssl_pkey_get_private((string) file_get_contents($pem));

            return $this->publique($privee);
        }
        // La commande et la place d'abord : un arrêt avant la clé laisse une place reprenable, jamais une clé sans auteur.
        $this->poser($rep.'/'.$selecteur.'.commande', $commande."\n", true);
        if ($place === null && ! $this->poser($rep.'/'.$role, $selecteur."\n")) {
            throw new RefusDkim(409, 'role_deja_pris');
        }
        $privee = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if ($privee === false || ! openssl_pkey_export($privee, $contenu)) {
            throw new RefusDkim(503, 'indisponible');
        }
        if (! $this->poser($pem, $contenu)) {
            throw new RefusDkim(409, 'cle_deja_presente');
        }

        return $this->publique($privee);
    }

    /**
     * Fichier écrit en entier à côté, puis posé d'un coup : `link` échoue si la cible existe, donc rien n'est jamais écrasé.
     *
     * @return bool faux : la cible existait déjà, elle est intacte
     */
    private function poser(string $cible, #[\SensitiveParameter] string $contenu, bool $remplacer = false): bool
    {
        $tmp = dirname($cible).'/.tmp-'.bin2hex(random_bytes(8));
        $f = @fopen($tmp, 'x');
        if ($f === false) {
            throw new RefusDkim(503, 'indisponible');
        }
        $ecrit = chmod($tmp, 0600) && fwrite($f, $contenu) === strlen($contenu) && fflush($f) && fsync($f);
        fclose($f);
        $pose = $ecrit && ($remplacer ? rename($tmp, $cible) : @link($tmp, $cible));
        @unlink($tmp);
        if (! $pose && ! file_exists($cible)) {
            throw new RefusDkim(503, 'indisponible'); // disque plein, droits : ce n'est pas « déjà présent »
        }

        return $pose;
    }

    private function publique(#[\SensitiveParameter] \OpenSSLAsymmetricKey|false $cle): string
    {
        $d = $cle === false ? false : openssl_pkey_get_details($cle);
        if ($d === false) {
            throw new RefusDkim(503, 'indisponible');
        }

        return (string) preg_replace('/-----[^-]+-----|\s/', '', $d['key']); // `key` est la clé PUBLIQUE
    }

    private function lire(string $fichier): ?string
    {
        return is_file($fichier) ? trim((string) file_get_contents($fichier)) : null;
    }

    private function dossierDe(string $domaine): string
    {
        $rep = $this->dossier.'/'.$domaine;
        foreach ([$this->dossier, $rep] as $d) {
            if ((! is_dir($d) && ! @mkdir($d, 0700) && ! is_dir($d)) || is_link($d)) {
                throw new RefusDkim(503, 'indisponible');
            }
        }

        return $rep;
    }

    /** @return resource */
    private function verrouiller(string $rep)
    {
        $f = @fopen($rep.'/.verrou', 'c');
        for ($i = 0; $f !== false && $i < self::ATTENTES; $i++) {
            if (flock($f, LOCK_EX | LOCK_NB)) {
                return $f;
            }
            usleep(50_000);
        }
        throw new RefusDkim(503, 'dkim_occupe');
    }

    /**
     * Absente, illisible, modifiable par d'autres, à nous, ou mal formée : échec fermé, rien n'est créé.
     *
     * @return array<string,list<string>> domaines autorisés par espace
     */
    private function domaines(): array
    {
        clearstatcache(true, $this->liste);
        $lisible = is_file($this->liste) && is_readable($this->liste) && (fileperms($this->liste) & 0022) === 0
            && ($this->compte === null || fileowner($this->liste) !== $this->compte);
        $d = $lisible ? json_decode((string) file_get_contents($this->liste), true, 3) : null;
        $vus = [];
        foreach (is_array($d) ? $d : [] as $ws => $domaines) {
            if (! Signature::estUuid((string) $ws) || ! is_array($domaines) || ! array_is_list($domaines)) {
                throw new RefusDkim(503, 'dkim_non_disponible');
            }
            foreach ($domaines as $n) {
                // Un domaine n'a qu'un espace : sinon l'un créerait la clé de l'autre.
                if (! is_string($n) || preg_match(self::DOMAINE, $n) !== 1 || isset($vus[$n])) {
                    throw new RefusDkim(503, 'dkim_non_disponible');
                }
                $vus[$n] = true;
            }
        }
        if ($vus === []) {
            throw new RefusDkim(503, 'dkim_non_disponible');
        }

        /** @var array<string,list<string>> $d */
        return $d;
    }
}
