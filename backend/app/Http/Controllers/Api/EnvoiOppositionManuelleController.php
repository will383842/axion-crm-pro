<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\SansCoordonnees;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Http\Middleware\AuditHashChainLogger;
use App\Services\Audit\AuditHashChain;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * POST /envoi/opposition (lot R13) : inscrit une adresse, un SIREN, un domaine ou un numéro de téléphone au registre manuel. Propriétaire seul.
 * 201 à la création, 200 si déjà inscrit (aucun doublon). N'envoie rien, ne retire rien. L'audit écrit la portée,
 * jamais la valeur. Un numéro suit les règles de {@see OppositionParCanal::inscrireTelephone()} : partagé, il est fermé sans marquer ses porteurs.
 */
class EnvoiOppositionManuelleController extends ApiController
{
    public function __invoke(Request $request, RegistreOppositionManuel $registre): JsonResponse
    {
        // La valeur peut être une adresse : le journal HTTP générique s'efface, la ligne d'audit est écrite ici.
        $request->attributes->set(AuditHashChainLogger::ATTRIBUT_JOURNAL_PROPRE, true);
        $v = $request->validate([
            'portee' => ['required', 'string', 'in:' . implode(',', [...RegistreOppositionManuel::PORTEES, 'telephone'])],
            'valeur' => ['required', 'string', 'max:254'],
            'motif' => ['required', 'string', 'min:1', 'max:500', 'not_regex:/@/'],
        ], ['motif.not_regex' => 'Le motif ne doit contenir aucune adresse e-mail.']);

        $ws = (string) WorkspaceContext::current();
        $uid = $request->user()?->id;
        try {
            $auteur = is_string($uid) ? $uid : 'inconnu';
            if ($v['portee'] === 'telephone' && ! self::clePresente()) {
                return response()->json(['error' => 'cle_absente', 'message' => 'Le numéro n’a pas été enregistré : un réglage du serveur manque. Prévenez l’administrateur, puis recommencez.'], 503);
            }
            ['ligne' => $ligne, 'creee' => $creee] = SansCoordonnees::executer(static fn (): array => $v['portee'] === 'telephone'
                ? self::inscrireNumero($ws, $v['valeur'], $v['motif'], $auteur)
                : $registre->inscrire($ws, $v['portee'], $v['valeur'], $v['motif'], $auteur), 'inscription', 'L’enregistrement a pris trop de temps. Recommencez.');
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['valeur' => [$e->getMessage()]])->errorBag('default')->status(422);
        }
        $this->auditer($request, $ws, $v['portee'], $creee ? 201 : 200);

        $valeur = match ((string) $ligne->portee) {
            'adresse' => (string) MasquageCoordonnees::email(Crypt::decryptString((string) $ligne->valeur_chiffree)),
            'telephone' => (string) MasquageCoordonnees::telephone(Crypt::decryptString((string) $ligne->valeur_chiffree)),
            default => (string) $ligne->valeur,
        };

        return response()->json([
            'id' => (string) $ligne->id,
            'portee' => (string) $ligne->portee,
            'valeur' => $valeur,
            'motif' => (string) $ligne->motif,
            'inscrite_le' => Carbon::parse((string) $ligne->cree_le)->toIso8601String(),
            'source' => (string) $ligne->source,
        ], $creee ? 201 : 200);
    }

    /** POST /envoi/opposition/apercu-numero : LECTURE SEULE, sans ligne d'audit. Un compte de fiches, jamais un nom. */
    public function apercuNumero(Request $request): JsonResponse
    {
        $request->attributes->set(AuditHashChainLogger::ATTRIBUT_JOURNAL_PROPRE, true);
        $v = $request->validate(['valeur' => ['required', 'string', 'max:254']]);

        return response()->json(SansCoordonnees::executer(static fn (): array => EcartTelephone::apercu((string) WorkspaceContext::current(), self::numeros($v['valeur'])), 'aperçu d’un numéro'));
    }

    /**
     * L'inscription et les marques ensemble ; rejouée si deux oppositions simultanées se gênent.
     *
     * @return array{ligne: stdClass, creee: bool} la ligne du premier numéro saisi
     */
    private static function inscrireNumero(string $ws, string $saisie, string $motif, string $auteur): array
    {
        $premier = self::numeros($saisie)[0];
        $creee = DB::transaction(static fn (): bool => (new OppositionParCanal)->inscrireTelephone($ws, $saisie, $motif, $auteur), 3);
        $ligne = DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')
            ->where('empreinte', OppositionParCanal::empreinteTelephone($premier))->first();

        return ['ligne' => $ligne ?? throw new RuntimeException('Registre d’opposition : ligne introuvable après inscription.'), 'creee' => $creee];
    }

    /** @return non-empty-list<string> */
    private static function numeros(string $saisie): array
    {
        try {
            return OppositionParCanal::numerosAInscrire($saisie);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['valeur' => ['Numéro illisible. Exemple : 01 99 00 00 00.']]);
        }
    }

    private static function clePresente(): bool
    {
        try {
            EmpreinteTelephone::exigerCle();

            return true;
        } catch (RuntimeException $e) {
            report($e);

            return false;
        }
    }

    private function auditer(Request $request, string $ws, string $portee, int $statut): void
    {
        try {
            $uid = $request->user()?->id;
            app(AuditHashChain::class)->record([
                'workspace_id' => $ws,
                'user_id' => is_string($uid) ? $uid : null,
                'method' => $request->method(),
                'path' => 'api/v1/envoi/opposition | portee=' . $portee,
                'status' => $statut,
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'payload_hash' => hash('sha256', '[]'),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
