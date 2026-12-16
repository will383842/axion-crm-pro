<?php

namespace App\Crm\Collecte\Recette;

/**
 * V1-36 — exécution BORNÉE d'une regex écrite par un utilisateur (ReDoS) : motif ≤ 200 caractères, texte
 * ≤ 2 000 octets (la regex s'applique à l'élément extrait, pas à la page). PCRE remet la limite de retour à zéro à chaque position de départ : la durée totale vaut environ (texte × limite), donc les DEUX sont bornées (2 000 × 1 000), `pcre.backtrack_limit` bas, JIT coupé le temps de l'appel. Réglages PHP toujours rendus.
 * Limite dépassée = « rien trouvé » : la recette passe à l'extracteur suivant, jamais de boucle sans fin.
 */
final class RegexSure
{
    public const LONGUEUR_MAX = 200;

    public const TEXTE_MAX = 2_000;

    public const LIMITE_RETOUR = 1_000;

    /** Délimiteur interne : un motif qui le contient est refusé (aucun échappement à faire). */
    public const DELIMITEUR = "\x01";

    /** @return array{valeur: string|null, erreur: int} `erreur` = code PREG_*_ERROR (0 = aucune). */
    public static function executer(string $motif, string $texte): array
    {
        if (strlen($motif) > self::LONGUEUR_MAX || strlen($texte) > self::TEXTE_MAX || str_contains($motif, self::DELIMITEUR)) {
            return ['valeur' => null, 'erreur' => PREG_INTERNAL_ERROR];
        }
        $limite = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', (string) self::LIMITE_RETOUR);
        ini_set('pcre.jit', '0');
        try {
            // (*NO_JIT) : couper `pcre.jit` ne suffit pas pour un motif déjà compilé AVEC JIT et resté en cache.
            $trouve = @preg_match(self::DELIMITEUR . '(*NO_JIT)' . $motif . self::DELIMITEUR . 'u', $texte, $m);
            $erreur = $trouve === false ? max(preg_last_error(), PREG_INTERNAL_ERROR) : PREG_NO_ERROR;

            return ['valeur' => $trouve === 1 ? (string) $m[0] : null, 'erreur' => $erreur];
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limite);
            ini_set('pcre.jit', (string) $jit);
        }
    }
}
