<?php

namespace App\Crm\CollecteGithub;

use RuntimeException;

/** Échec d'un appel à GitHub. Ne porte QUE un code et un texte écrit ici : jamais le corps reçu ni le jeton. */
class ErreurGithub extends RuntimeException
{
    private const MESSAGES = [
        'github_jeton_refuse' => 'GitHub refuse le jeton (absent, expiré ou révoqué).',
        'github_droit_insuffisant' => 'Le jeton n’a pas le droit « Actions » sur ce dépôt.',
        'github_introuvable' => 'GitHub ne trouve pas ce workflow avec ce jeton.',
        'github_parametres_refuses' => 'GitHub refuse les paramètres envoyés.',
        'github_limite' => 'Limite d’appels GitHub atteinte. Réessayez plus tard.',
        'github_indisponible' => 'GitHub ne répond pas correctement. Vérifiez les derniers runs avant de réessayer.',
    ];

    public function __construct(public readonly string $codeErreur)
    {
        parent::__construct(self::MESSAGES[$codeErreur]);
    }

    /** `$limite` : 403 dû au quota (en-tête `x-ratelimit-remaining: 0` ou `retry-after`). */
    public static function deStatut(int $statut, bool $limite = false): self
    {
        return new self(match (true) {
            $statut === 429 || ($statut === 403 && $limite) => 'github_limite',
            $statut === 401 => 'github_jeton_refuse',
            $statut === 403 => 'github_droit_insuffisant',
            $statut === 404 => 'github_introuvable',
            $statut === 422 => 'github_parametres_refuses',
            default => 'github_indisponible',
        });
    }

    /** L'ordre de lancement a-t-il pu partir quand même ? */
    public function issueInconnue(): bool
    {
        return $this->codeErreur === 'github_indisponible';
    }
}
