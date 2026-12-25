<?php

namespace App\Envoi\Temoins;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Retour au mode témoins : commande locale seulement. Aucune condition de fond. La porte d'abord (sous le verrou des décisions : ni un accord
 * ni une sortie ne s'intercale), PUIS l'attente des envois déjà commencés, dans cet ordre :
 *   1. drapeau et journal validés : la passerelle refuse tout vrai destinataire, à la réservation comme juste avant l'appel au serveur ;
 *   2. passage par le verrou d'injection : une réservation qui a lu l'ancien drapeau est désormais visible ;
 *   3. attente de l'issue de chaque réservation. Zéro : plus rien ne peut partir du CRM vers un vrai destinataire.
 */
final class RetourTemoins
{
    private const VERROU_MAX_SECONDES = 10;

    public function __construct(private readonly DepotSocle $depot, private readonly ListeFeuVert $liste) {}

    /** @throws QueryException verrou occupé ou base en erreur : rien n'est changé */
    public function activer(string $ws, string $auteur, string $motif, int $attente): void
    {
        DB::transaction(function () use ($ws, $auteur, $motif, $attente): void {
            $this->bornerVerrou($attente);
            DecisionFeuVert::verrouiller($ws);
            $this->depot->rallumerTemoins($ws, $auteur, $motif, $this->liste->derniereDecision($ws)['id'] ?? null);
        });
    }

    /** @return ?int envois commencés avant le retour et toujours sans issue après $attente secondes ; null : pas pu être compté */
    public function enCours(string $ws, int $attente): ?int
    {
        try {
            // Le jour d'une injection est lu avant son verrou : autour de minuit, il peut être celui de la veille.
            foreach ([JourEnvoi::de()->modify('-1 day'), JourEnvoi::de()] as $jour) {
                DB::transaction(function () use ($jour, $attente): void {
                    $this->bornerVerrou($attente);
                    $this->depot->sousVerrouInjection($jour, static fn () => null);
                });
            }
            while (($n = $this->depot->injectionsSansIssue($ws)) > 0 && $attente-- > 0) {
                Sleep::for(1)->second();
            }
        } catch (QueryException) {
            return null;
        }

        return $n;
    }

    private function bornerVerrou(int $attente): void
    {
        DB::statement("SET LOCAL lock_timeout = '" . min(self::VERROU_MAX_SECONDES, max(1, $attente)) . "s'");
    }
}
