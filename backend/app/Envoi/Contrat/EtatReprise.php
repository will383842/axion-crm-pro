<?php

namespace App\Envoi\Contrat;

/** État CONSTATÉ d'un élément (serveur, registre, boîte) après une demande de reprise. « Repris » n'est dit que s'il est prouvé. */
final class EtatReprise
{
    public const REPRIS = 'repris';

    public const EN_PAUSE = 'en_pause';

    /** Réponse perdue, illisible ou en échec : on ne sait pas. Jamais présenté comme repris. */
    public const INCONNU = 'inconnu';

    /** Serveur désactivé laissé en pause : signalé, mais l'envoi ne s'en sert pas. */
    public const HORS_SERVICE = 'hors_service';

    /** @param string $detail raison et geste à faire (vide si repris) ; jamais d'adresse ni de secret */
    public function __construct(
        public readonly string $cible,
        public readonly string $etat,
        public readonly string $detail = '',
    ) {}

    public function bloque(): bool
    {
        return in_array($this->etat, [self::EN_PAUSE, self::INCONNU], true);
    }
}
