<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\LectureChauffe;
use App\Envoi\Exceptions\ReculRefuse;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * D5 : chauffe des domaines et des adresses IP (contrat `openapi/envoi/infrastructure.yaml`).
 *
 * `index` lit les compteurs de l'espace courant (jamais `ServeurEnvoi`). `reculer` est le seul geste : il ramène UNE
 * ressource d'un palier (propriétaire seul), il est idempotent pour la même journée et ne peut jamais faire monter.
 * L'identifiant `ip:<clé>` / `domaine:<nom de domaine>` est la clé sous laquelle `envoi_chauffe_jours` compte la ressource.
 * Chaque requête est bornée à l'espace courant, et une ressource d'un autre espace est inconnue (404).
 */
class EnvoiChauffeController extends ApiController
{
    public function __construct(private readonly DepotChauffe $depot, private readonly LectureChauffe $lecture) {}

    public function index(Request $request): JsonResponse
    {
        $lu = $this->lecture->lire((string) WorkspaceContext::current(), JourEnvoi::de(new DateTimeImmutable('now')));

        return response()->json(['ressources' => array_map(fn (array $r): array => self::selonLeDroit($r, $request), $lu['ressources'])] + $lu);
    }

    public function reculer(Request $request, string $id): JsonResponse
    {
        $ws = (string) WorkspaceContext::current();
        $jour = JourEnvoi::de(new DateTimeImmutable('now'));
        [$type, $cle] = explode(':', $id, 2) + [1 => ''];
        $connue = null;
        foreach ($this->lecture->ressourcesConnues($ws, $jour) as $r) {
            if ($r['type'] === $type && $r['cle'] === $cle) {
                $connue = $r;
            }
        }
        if ($connue === null) {
            return response()->json(['error' => 'non_trouve', 'message' => 'Cette ressource de chauffe est introuvable.'], 404);
        }
        try {
            $this->depot->reculer($ws, $type, $cle, 'Recul demandé par le propriétaire', (string) $request->user()?->id, new DateTimeImmutable('now'));
        } catch (ReculRefuse) {
            return response()->json(['error' => 'recul_impossible', 'message' => 'Cette ressource est déjà au palier le plus bas : elle ne peut pas reculer.'], 409);
        }

        return response()->json(self::selonLeDroit($this->lecture->ressource($ws, $type, $cle, $connue['envoyes'], $jour), $request));
    }

    /**
     * Met UN domaine en pause (propriétaire seul) : geste prudent, idempotent, journalisé par `pauseDomaine`.
     * Une adresse IP n'a pas de pause propre (422) ; une ressource d'un autre espace est inconnue (404). Aucune route ne lève la pause ni ne fait monter.
     */
    public function pauser(Request $request, string $id): JsonResponse
    {
        $ws = (string) WorkspaceContext::current();
        $jour = JourEnvoi::de(new DateTimeImmutable('now'));
        [$type, $cle] = explode(':', $id, 2) + [1 => ''];
        $connue = null;
        foreach ($this->lecture->ressourcesConnues($ws, $jour) as $r) {
            if ($r['type'] === $type && $r['cle'] === $cle) {
                $connue = $r;
            }
        }
        if ($connue === null) {
            return response()->json(['error' => 'non_trouve', 'message' => 'Cette ressource de chauffe est introuvable.'], 404);
        }
        if ($type !== BudgetChauffe::RESSOURCE_DOMAINE) {
            return response()->json(['error' => 'pause_ip_impossible', 'message' => 'Une adresse IP ne se met pas en pause seule : mettez en pause le domaine ou la boîte.'], 422);
        }
        $this->depot->pauseDomaine($ws, $cle, 'Pause demandée par le propriétaire', (string) $request->user()?->id, new DateTimeImmutable('now'));

        return response()->json(self::selonLeDroit($this->lecture->ressource($ws, $type, $cle, $connue['envoyes'], $jour), $request));
    }

    /**
     * Reculer et mettre en pause exigent `workspaces.manage` : le geste n'est annoncé qu'à qui peut le faire.
     *
     * @param  array<string, mixed>  $ressource
     * @return array<string, mixed>
     */
    private static function selonLeDroit(array $ressource, Request $request): array
    {
        $droit = $request->user()?->can('workspaces.manage') === true;

        return ['peut_reculer' => $droit && $ressource['peut_reculer'], 'peut_pauser' => $droit && $ressource['peut_pauser']] + $ressource;
    }
}
