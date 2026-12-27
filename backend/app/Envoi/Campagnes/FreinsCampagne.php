<?php

namespace App\Envoi\Campagnes;

/**
 * Frein par campagne : seuils et décision PURE. Son seul effet possible est `en_cours > en_pause` (voir `EvaluationFreinsCampagnes`).
 * Seuils en nombre de PERSONNES, sans minimum : atteints dans n'importe quelle suite de `*_FENETRE` personnes contactées.
 * Les constantes restent ici, hors de `Chauffe/Seuils` (freins du domaine et de l'espace).
 */
final class FreinsCampagne
{
    public const REBONDS_SEUIL = 3;

    public const REBONDS_FENETRE = 100;

    public const OPPOSITIONS_SEUIL = 4;

    public const OPPOSITIONS_FENETRE = 200;

    public const PLAINTES_SEUIL = 2;

    public const PLAINTES_FENETRE = 500;

    /** Préfixe du motif journalisé : un geste humain écrit « pause », jamais ceci. */
    public const PREFIXE = 'frein:';

    /**
     * Un « écart » est le nombre de personnes (rangs) couvert par la plus courte série atteignant le seuil ; nul = jamais atteint.
     * Priorité : plaintes, rebonds, oppositions.
     *
     * @param  array{personnes_premier: int, personnes_recues: int, ecart_rebonds: ?int, ecart_oppositions: ?int, ecart_plaintes: ?int}  $m
     * @return ?string le motif à journaliser, par exemple `frein:rebonds_durs:3/62`
     */
    public static function decider(array $m): ?string
    {
        foreach ([
            ['plaintes', $m['ecart_plaintes'], self::PLAINTES_SEUIL, self::PLAINTES_FENETRE, $m['personnes_recues']],
            ['rebonds_durs', $m['ecart_rebonds'], self::REBONDS_SEUIL, self::REBONDS_FENETRE, $m['personnes_premier']],
            ['oppositions', $m['ecart_oppositions'], self::OPPOSITIONS_SEUIL, self::OPPOSITIONS_FENETRE, $m['personnes_recues']],
        ] as [$code, $ecart, $seuil, $fenetre, $personnes]) {
            if ($ecart !== null && $ecart <= $fenetre) {
                return self::PREFIXE . $code . ':' . $seuil . '/' . min($personnes, $fenetre);
            }
        }

        return null;
    }

    /** @return ?array{code: string, message: string} nul pour tout motif qui n'est pas celui du frein */
    public static function lire(string $motif): ?array
    {
        if (preg_match('/^frein:(rebonds_durs|oppositions|plaintes):(\d+)\/(\d+)$/', $motif, $m) !== 1) {
            return null;
        }
        $quoi = ['rebonds_durs' => 'adresses mortes', 'oppositions' => 'oppositions', 'plaintes' => 'plaintes'][$m[1]];

        return ['code' => $m[1], 'message' => "Mise en pause par le frein : {$m[2]} {$quoi} sur {$m[3]} personnes. Vérifiez la liste avant de reprendre."];
    }
}
