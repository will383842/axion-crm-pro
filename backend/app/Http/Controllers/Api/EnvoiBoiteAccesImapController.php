<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Imap\DepotAccesImap;
use App\Envoi\Imap\HotesImapBoites;
use App\Envoi\Smtp\DepotBoites;
use App\Http\Middleware\AuditHashChainLogger;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saisie du secret de relève (accès IMAP) d'une boîte depuis la console. ÉCRITURE SEULE : le secret n'est jamais relu,
 * ni renvoyé, ni journalisé (le journal HTTP générique est coupé, la ligne d'audit est écrite ici sans corps).
 * Aucune connexion IMAP n'est ouverte : {@see DepotAccesImap::poser} chiffre et ajoute une ligne.
 */
class EnvoiBoiteAccesImapController extends ApiController
{
    public function poser(Request $request, string $id, DepotBoites $boites, DepotAccesImap $depot): JsonResponse
    {
        $request->attributes->set(AuditHashChainLogger::ATTRIBUT_JOURNAL_PROPRE, true);
        $ws = (string) WorkspaceContext::current();
        $statut = 500;
        try {
            if ($boites->resumer($ws, $id) === null) { // boîte d'un autre espace ou inconnue : 404, avant toute validation
                $statut = 404;

                return response()->json(['error' => 'introuvable', 'message' => 'Ressource introuvable.'], 404);
            }
            $v = $request->validate([
                'hote' => ['bail', 'required', 'string', static function (string $champ, mixed $hote, \Closure $refuser): void {
                    if ($hote === HotesImapBoites::HOTE_MICROSOFT) {
                        $refuser(HotesImapBoites::REFUS_MICROSOFT);
                    }
                }, Rule::in(HotesImapBoites::PROPOSES)],
                'port' => ['required', 'integer', 'in:993'],
                'identifiant' => ['required', 'string', 'max:254', 'email:rfc'],
                'secret' => ['required', 'string', 'min:1', 'max:512'],
            ]);
            $depot->poser($ws, $id, (string) $v['hote'], (string) $v['identifiant'], (string) $v['secret']);
            $statut = 200;

            return response()->json(['acces' => 'pose']);
        } catch (ValidationException $e) {
            $statut = 422;

            throw $e;
        } catch (\Throwable $e) {
            if ($statut === 404) {
                throw $e;
            }

            // Message fixe : celui d'origine pourrait citer des valeurs liées.
            throw new \RuntimeException('Échec de la pose de l\'accès IMAP (' . $e::class . ').');
        } finally {
            $this->auditer($request, $ws, $id, $statut);
        }
    }

    private function auditer(Request $request, string $ws, string $id, int $statut): void
    {
        try {
            $uid = $request->user()?->id;
            app(AuditHashChain::class)->record([
                'workspace_id' => $ws, 'user_id' => is_string($uid) ? $uid : null, 'method' => $request->method(),
                'path' => 'api/v1/envoi/boites/' . $id . '/acces-imap', 'status' => $statut, 'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255), 'payload_hash' => hash('sha256', '[]'),
            ]);
        } catch (\Throwable) {
            report(new \RuntimeException('Échec de l\'écriture de la ligne d\'audit de l\'accès IMAP.'));
        }
    }
}
