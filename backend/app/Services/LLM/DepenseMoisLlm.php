<?php

namespace App\Services\LLM;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dépense IA du mois d'un espace, face à son plafond (`cost_cap_eur` ; 0 = pas de plafond).
 * Calcul PARTAGÉ : `LLMRouterService` coupe l'IA dessus et `anomaly:detect` alerte dessus. Deux calculs pourraient diverger,
 * et l'IA se couper sans alerte.
 *
 * Ce n'est pas le seul calcul du dépôt : `ClassementLlm::moisPermet` et `AppelClaude::moisPermet` (V3-17) gardent le leur, plus
 * prudent (mois en UTC, coût réservé avant l'appel, plafond 0 = fermé). Ils ne coupent que le classement des commerciaux, et la
 * recherche et l'arbitrage de sites par Claude ; `anomaly:detect` n'alerte pas dessus.
 */
final readonly class DepenseMoisLlm
{
    public const PALIER_PROCHE = 80;

    public const PALIER_COUPE = 100;

    /** @param Carbon $debut début du mois lu, UNE fois : l'appelant s'en sert au lieu de le recalculer (passage à minuit le 1er) */
    private function __construct(public float $depense, public float $plafond, public Carbon $debut) {}

    public static function lire(string $workspaceId): self
    {
        $debut = now()->startOfMonth();

        return new self(
            (float) DB::table('llm_usage')->where('workspace_id', $workspaceId)->where('created_at', '>=', $debut)->sum('cost_eur'),
            (float) DB::table('workspaces')->where('id', $workspaceId)->value('cost_cap_eur'),
            $debut,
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
