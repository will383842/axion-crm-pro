<?php

namespace App\Services\LLM;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dépense IA du mois d'un espace, face à son plafond (`cost_cap_eur` ; 0 = pas de plafond).
 * SEUL calcul du dépôt : `LLMRouterService` coupe l'IA dessus et `anomaly:detect` alerte dessus. Deux calculs pourraient diverger,
 * et l'IA se couper sans alerte.
 */
final readonly class DepenseMoisLlm
{
    public const PALIER_PROCHE = 80;

    public const PALIER_COUPE = 100;

    private function __construct(public float $depense, public float $plafond) {}

    public static function debut(): Carbon
    {
        return now()->startOfMonth();
    }

    public static function lire(string $workspaceId): self
    {
        return new self(
            (float) DB::table('llm_usage')->where('workspace_id', $workspaceId)->where('created_at', '>=', self::debut())->sum('cost_eur'),
            (float) DB::table('workspaces')->where('id', $workspaceId)->value('cost_cap_eur'),
        );
    }

    public function plafondAtteint(): bool
    {
        return $this->plafond > 0 && $this->depense >= $this->plafond;
    }

    /** Dépense à partir de laquelle un palier est atteint. */
    public function seuil(int $palier): float
    {
        return $palier === self::PALIER_COUPE ? $this->plafond : round($this->plafond * $palier / 100, 6);
    }

    /** Palier le plus haut atteint, ou null (rien à dire, ou pas de plafond). */
    public function palier(): ?int
    {
        return match (true) {
            $this->plafondAtteint() => self::PALIER_COUPE,
            $this->plafond > 0 && $this->depense >= $this->seuil(self::PALIER_PROCHE) => self::PALIER_PROCHE,
            default => null,
        };
    }
}
