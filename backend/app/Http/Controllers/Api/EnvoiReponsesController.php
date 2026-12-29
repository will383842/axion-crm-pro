<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Reponses\EnvoiReponse;
use App\Envoi\Reponses\ServiceReponses;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Réponses (contrat backend/openapi/envoi/reponses.yaml, lot R12). Lecture : `users.manage` ; gestes : `workspaces.manage`.
 * « Répondre » passe par `EnvoiReponse`, donc par toutes les portes d'envoi ; envoi éteint (défaut) : 409 `envoi_ferme_palier_0`, sans aucun effet.
 * Aucune route ne résout `ServeurEnvoi` ici, n'écrit `envoi_drapeaux` ni ne touche aux témoins.
 */
class EnvoiReponsesController extends ApiController
{
    public function __construct(private readonly ServiceReponses $service) {}

    public function index(Request $request): JsonResponse
    {
        $file = (string) $request->query('file', 'a_traiter');
        $classement = $request->query('classement');
        if (! in_array($file, ['a_traiter', 'a_rattacher', 'traitees'], true)
            || ($classement !== null && ! in_array($classement, [...ServiceReponses::CLASSEMENTS, 'a_rattacher'], true))) {
            return $this->erreur('validation', 'La file ou le classement demandé n’existe pas.', 422);
        }
        $parPage = min(100, max(1, (int) $request->query('par_page', 25)));
        $q = $request->query('q');
        // Lot 3 F11 : filtre optionnel sur un contact (entier strictement positif, au plus 18 chiffres : tient dans un bigint).
        $contact = $request->query('contact_id');
        if ($request->has('contact_id') && (! is_string($contact) || preg_match('/^[1-9][0-9]{0,17}$/', $contact) !== 1)) {
            return $this->erreur('validation', 'Le contact demandé n’est pas valide.', 422);
        }

        return response()->json($this->service->lister(
            $this->espace(),
            $file,
            $classement === null ? null : (string) $classement,
            is_string($q) ? $q : null,
            max(1, (int) $request->query('page', 1)),
            $parPage,
            $contact === null ? null : (int) $contact,
        ));
    }

    public function show(string $id): JsonResponse
    {
        $r = ctype_digit($id) ? $this->service->lire($this->espace(), (int) $id) : null;

        return $r === null ? $this->introuvable() : response()->json($r);
    }

    public function classer(Request $request, string $id): JsonResponse
    {
        $classement = $request->json('classement');
        if (! is_string($classement) || ! in_array($classement, ServiceReponses::CLASSEMENTS, true)) {
            return $this->erreur('validation', 'Ce classement n’existe pas.', 422);
        }
        // Booléen strict, et pour un STOP seulement : une extension demandée n'est jamais ignorée en silence.
        $etendre = $request->json()->has('toute_organisation') ? $request->json('toute_organisation') : false;
        if (! is_bool($etendre) || ($etendre && $classement !== 'stop')) {
            return $this->erreur('validation', 'L’extension à toute l’organisation se demande par vrai ou faux, et pour un STOP seulement.', 422);
        }
        try {
            $r = ctype_digit($id) ? $this->service->classer($this->espace(), (string) $request->user()?->getAuthIdentifier(), (int) $id, $classement, $request->json('creer_tache') === true, $etendre) : null;
        } catch (\DomainException $e) {
            if ($e->getMessage() === ServiceReponses::STOP_DEFINITIF) {
                return $this->stopDefinitif();
            }
            throw $e;
        }

        return $r === null ? $this->introuvable() : response()->json($r);
    }

    /** Annule le classement humain courant : rien n'est effacé ni défait (arrêts, tâches, opposition gardés). */
    public function annuler(Request $request, string $id): JsonResponse
    {
        if (! ctype_digit($id)) {
            return $this->introuvable();
        }
        [$etat, $res] = $this->service->annuler($this->espace(), (string) $request->user()?->getAuthIdentifier(), (int) $id);

        return match ($etat) {
            'ok' => response()->json($res),
            'inconnue' => $this->introuvable(),
            'stop_definitif' => $this->stopDefinitif(),
            default => $this->erreur('pas_traitee', 'Cette réponse n’a pas de classement à annuler.', 409),
        };
    }

    public function rattacher(Request $request, string $id): JsonResponse
    {
        $type = $request->json('type');
        $reference = $request->json('reference');
        if ($type !== 'contact' || ! is_string($reference) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $reference) !== 1) {
            return $this->erreur('validation', 'Seul le rattachement à un envoi précis (type « contact », identifiant d’envoi) est possible pour le moment.', 422);
        }
        if (! ctype_digit($id)) {
            return $this->introuvable();
        }
        [$etat, $res] = $this->service->rattacher($this->espace(), (string) $request->user()?->getAuthIdentifier(), (int) $id, $reference);

        return match ($etat) {
            'ok' => response()->json($res),
            'inconnue' => $this->introuvable(),
            'inconnue_injection' => $this->erreur('validation', 'Cet envoi est inconnu dans votre espace.', 422),
            default => $this->erreur('deja_rattachee', 'Cette réponse est déjà rattachée.', 409),
        };
    }

    public function creerFiche(Request $request, string $id): JsonResponse
    {
        $d = $request->json()->all();
        foreach (['prenom', 'nom', 'provenance'] as $champ) {
            if (! is_string($d[$champ] ?? null) || trim($d[$champ]) === '' || mb_strlen($d[$champ]) > 200) {
                return $this->erreur('validation', 'Le prénom, le nom et la provenance sont obligatoires.', 422);
            }
        }
        $leverDoute = $d['lever_doute'] ?? false;
        if (! is_bool($leverDoute)) {
            return $this->erreur('validation', 'Lever le contrôle se demande par vrai ou faux.', 422);
        }
        $organisation = is_string($d['organisation'] ?? null) && trim($d['organisation']) !== '' ? $d['organisation'] : null;
        $entreprise = $d['entreprise_id'] ?? null;
        if ($entreprise !== null && (! is_int($entreprise) || $entreprise < 1)) {
            return $this->erreur('validation', 'L’entreprise choisie n’est pas valide.', 422);
        }
        if (! ctype_digit($id)) {
            return $this->introuvable();
        }
        [$etat, $res] = $this->service->creerFiche($this->espace(), (string) $request->user()?->getAuthIdentifier(), (int) $id, trim($d['prenom']), trim($d['nom']), $organisation, trim($d['provenance']), $leverDoute, $entreprise);

        return match ($etat) {
            'ok' => response()->json($res),
            'inconnue' => $this->introuvable(),
            default => $this->erreur('validation', 'Indiquez une organisation déjà connue : la création d’une organisation n’est pas possible depuis cet écran.', 422),
        };
    }

    /** Le destinataire, la boîte, l'objet et le fil viennent de la réponse reçue ; de la demande, seuls le texte et la clé de rejeu sont lus. */
    public function repondre(Request $request, EnvoiReponse $envoi, string $id): JsonResponse
    {
        $r = ctype_digit($id) ? $this->service->resumeDe($this->espace(), (int) $id) : null;
        if ($r === null) {
            return $this->introuvable();
        }
        $corps = is_string($request->json('corps')) ? $request->json('corps') : '';
        $cle = $request->json()->all()['cle_rejeu'] ?? null;
        if ($request->json()->has('cle_rejeu')) {
            if (! is_string($cle) || ! Str::isUuid($cle)) {
                return $this->erreur('validation', 'La clé de rejeu n’est pas valide.', 422);
            }
            // Un départ resté sans issue : le serveur dit peut-être ce qu'il en est. Puis le même envoi, redemandé après une réponse perdue : reconnu, il ne repart jamais.
            $envoi->verifier($this->espace(), (int) $id, $corps);
            $issue = $this->service->envoiDejaVu($this->espace(), (int) $id, $cle, $corps);
            if ($issue === 'autre_contenu') {
                return $this->refusDEnvoi('cle_autre_contenu');
            }
            if ($issue === 'parti') {
                return response()->json($r + ['resume_crm' => null]);
            }
            if ($issue === 'en_cours') {
                return $this->refusDEnvoi(EnvoiReponse::INCONNU);
            }
        }

        // Tout ce qui s'oppose à l'envoi, avant tout effet. Refait au départ, sous les verrous.
        $refus = $envoi->refus($this->espace(), (int) $id);
        if ($refus !== null) {
            return $this->refusDEnvoi($refus);
        }
        if (! is_string($cle)) {
            return $this->erreur('validation', 'La clé de rejeu est obligatoire : sans elle, un double clic enverrait deux messages.', 422);
        }
        if (trim($corps) === '' || mb_strlen($corps) > EnvoiReponse::TEXTE_MAX || preg_match('/[^\P{Cc}\t\r\n]/u', $corps) !== 0) {
            return $this->erreur('validation', 'Écrivez votre réponse, en ' . EnvoiReponse::TEXTE_MAX . ' caractères au plus.', 422);
        }
        if (preg_match('/\{[^{}\r\n]{1,80}\}/u', $corps, $champ) === 1) {
            return $this->erreur('champ_a_remplir', "Votre texte contient un champ à remplir : {$champ[0]}. Écrivez la valeur à sa place, puis renvoyez.", 422);
        }
        [$issue, $motifs] = $envoi->envoyer($this->espace(), (string) $request->user()?->getAuthIdentifier(), (int) $id, $cle, $corps);

        return $issue === EnvoiReponse::PARTI ? response()->json($r + ['resume_crm' => null]) : $this->refusDEnvoi($issue, $motifs);
    }

    /** @param  list<string>  $motifs  ce que le contrôle du contenu reproche au message */
    private function refusDEnvoi(string $code, array $motifs = []): JsonResponse
    {
        return $this->erreur($code, trim(EnvoiReponse::phrase($code) . ' ' . implode(' ', $motifs)), 409);
    }

    public function raccourcis(): JsonResponse
    {
        return response()->json(['data' => [], 'collegues' => []]);
    }

    private function espace(): string
    {
        return (string) WorkspaceContext::current();
    }

    private function introuvable(): JsonResponse
    {
        return $this->erreur('non_trouve', 'Cette réponse n’existe pas.', 404);
    }

    private function stopDefinitif(): JsonResponse
    {
        return $this->erreur('stop_definitif', 'Un STOP est définitif : il ne peut être ni annulé ni corrigé.', 409);
    }

    private function erreur(string $code, string $message, int $statut): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $statut);
    }
}
