<?php

namespace App\Http\Controllers\Internal;

use App\Crm\EspaceApporteur\Annuaire;
use App\Support\EspaceApporteur\VoisinsDepartements;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * V4-03 — annuaire de l'espace apporteur : `POST annuaire/recherche` et `POST annuaire/fiche`, derrière le canal signé
 * (`VerificateurCanalEspace` : mode off = 404). Le SIRET voyage dans le CORPS, jamais dans l'URL. Tout champ inconnu est
 * refusé (400). Chaque appel authentifié est écrit dans `espace_apporteur_journal`, sans rien qui désigne un apporteur ;
 * journal impossible = 503, rien n'est rendu.
 */
final class EspaceAnnuaireController
{
    public function __construct(private readonly Annuaire $annuaire) {}

    public function recherche(Request $request): JsonResponse
    {
        return $this->servir('recherche', function (string $ws) use ($request): array {
            $corps = self::corps($request, ['naf', 'departement', 'code_postal', 'page']) ?? [];
            $page = $corps['page'] ?? 1;
            unset($corps['page']);
            $formes = [
                'naf' => static fn (string $v): bool => preg_match('/^[0-9]{2}\.[0-9]{2}[A-Z]$/D', $v) === 1,
                'departement' => VoisinsDepartements::connu(...),
                'code_postal' => static fn (string $v): bool => preg_match('/^[0-9]{5}$/D', $v) === 1,
            ];
            $filtres = [];
            foreach ($corps as $cle => $valeur) {
                if (is_string($valeur) && $formes[$cle]($valeur)) {
                    $filtres[$cle] = $valeur;
                }
            }
            if ($filtres === [] || count($filtres) !== count($corps) || ! is_int($page) || $page < 1 || $page > Annuaire::PAGE_MAX) {
                return [400, ['error' => 'requete_invalide'], []];
            }
            $reponse = $this->annuaire->rechercher($ws, $filtres, $page);

            return [200, $reponse, $filtres + ['page' => $page, 'nb_resultats' => count($reponse['resultats'])]];
        });
    }

    public function fiche(Request $request): JsonResponse
    {
        return $this->servir('fiche', function (string $ws) use ($request): array {
            $corps = self::corps($request, ['siren', 'siret']) ?? [];
            $cle = array_key_first($corps);
            $valeur = $cle === null ? null : $corps[$cle];
            if (count($corps) !== 1 || ! is_string($valeur) || preg_match($cle === 'siret' ? '/^[0-9]{14}$/D' : '/^[0-9]{9}$/D', $valeur) !== 1) {
                return [400, ['error' => 'requete_invalide'], []];
            }
            // Une fiche du CRM est une entreprise (un SIREN) : un SIRET désigne la fiche de son SIREN.
            $trouvee = $this->annuaire->fiche($ws, substr($valeur, 0, 9));

            return $trouvee === null
                ? [404, ['error' => 'introuvable'], ['nb_resultats' => 0]]
                : [200, ['fiche' => $trouvee['fiche']], ['nb_resultats' => 1, 'company_id' => $trouvee['id']]];
        });
    }

    /**
     * @param  list<string>  $admises
     * @return array<string, mixed>|null null : pas un objet JSON, ou un champ inconnu
     */
    private static function corps(Request $request, array $admises): ?array
    {
        $objet = json_decode($request->getContent());
        $champs = $objet instanceof \stdClass ? (array) $objet : null;

        return $champs === null || array_diff(array_keys($champs), $admises) !== [] ? null : $champs;
    }

    /** @param  callable(string): array{int, array<string, mixed>, array<string, mixed>}  $geste */
    private function servir(string $nom, callable $geste): JsonResponse
    {
        try {
            $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
            $ws = DB::table('workspaces')->whereNull('deleted_at')->where('slug', $slug)->value('id');
            if ($ws === null) {
                return response()->json(['error' => 'indisponible'], 503);
            }

            return WorkspaceContext::run((string) $ws, static fn (): JsonResponse => DB::transaction(static function () use ($ws, $nom, $geste): JsonResponse {
                [$statut, $reponse, $trace] = $geste((string) $ws);
                DB::table('espace_apporteur_journal')->insert(['workspace_id' => $ws, 'geste' => $nom, 'statut' => $statut] + $trace);

                return response()->json($reponse, $statut);
            }));
        } catch (Throwable $e) {
            // Jamais le message : une erreur SQL y recopie les valeurs liées (dont le SIREN demandé).
            Log::error('annuaire espace apporteur : ' . $e::class . ' (code ' . $e->getCode() . ')');

            return response()->json(['error' => 'indisponible'], 503);
        }
    }
}
