<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Campagnes\BorneDomaine;
use App\Envoi\Campagnes\ConstructionRefusee;
use App\Envoi\Campagnes\PlanSequence;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Creation\ApercuReel;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Exceptions\ModeleRefuse;
use App\Envoi\Message\MessageRefuse;
use App\Envoi\Message\VariablesMessage;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Création, partie 1 (lot R10) : messages types et outils de contenu (contrat backend/openapi/envoi/creation.yaml).
 * Lecture : `users.manage` ; écriture : `workspaces.manage` (voir routes/envoi/creation.php).
 * AUCUNE route ne fait partir un message : `test` répond 409 `envoi_ferme_palier_0`, `suggestion` 501 (décision du
 * propriétaire : coût et données confiées à un tiers). Ce contrôleur ne résout jamais `ServeurEnvoi`.
 */
class EnvoiMessagesController extends ApiController
{
    public function __construct(private readonly ServiceMessagesTypes $service, private readonly ApercuReel $apercuReel) {}

    public function index(Request $request): JsonResponse
    {
        return $this->dansEspace(function (string $ws) use ($request) {
            $q = $request->query('q');

            return response()->json($this->service->page($ws, is_string($q) ? $q : null, $request->boolean('archives'), min(100_000, max(1, $request->integer('page', 1)))) + ['blocs' => []]);
        });
    }

    public function show(string $id): JsonResponse
    {
        return $this->dansEspace(fn (string $ws) => response()->json($this->service->lire($ws, $id)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->ecrire($request, 'creation', fn (string $ws, array $s, string $par) => response()->json($this->service->creer($ws, $s['nom'], $s['objet'], $s['corps'], $par), 201));
    }

    /** PUT : ajoute toujours une NOUVELLE version (ajout seul, rien n'est écrasé : deux saisies simultanées gardent chacune la leur). */
    public function update(Request $request, string $id): JsonResponse
    {
        // Verrou par numéro de version : `If-Match: "<version_courante>"` ou champ `version_base` ; absent = comportement d'origine.
        $base = trim((string) $request->header('If-Match'), 'W/" ');
        $base = $base !== '' ? $base : $request->json('version_base');
        if ($base !== null && $base !== '' && filter_var($base, FILTER_VALIDATE_INT) === false) {
            return $this->erreur('validation', 'La version de base doit être un numéro de version.', 422);
        }
        $base = ($base === null || $base === '') ? null : (int) $base;

        return $this->ecrire($request, 'version', fn (string $ws, array $s, string $par) => response()->json($this->service->enregistrer($ws, $id, $s['objet'], $s['corps'], $par, $base)), $id);
    }

    public function restaurer(Request $request, string $id, int $numero): JsonResponse
    {
        return $this->dansEspace(function (string $ws) use ($request, $id, $numero) {
            $this->journaliser('restauration', $request, $id);

            return response()->json($this->service->restaurer($ws, $id, $numero, $this->auteur($request)));
        });
    }

    public function valider(Request $request, string $id, int $numero): JsonResponse
    {
        return $this->dansEspace(function (string $ws) use ($request, $id, $numero) {
            $this->journaliser('validation', $request, $id);

            return response()->json($this->service->valider($ws, $id, $numero));
        });
    }

    public function archivage(Request $request, string $id): JsonResponse
    {
        $corps = $request->json()->all();
        if (! is_bool($corps['archive'] ?? null)) {
            return $this->erreur('validation', 'Indiquez « archive » : vrai ou faux.', 422);
        }
        if ($corps['archive'] === false) {
            return $this->erreur('transition_interdite', 'Un message archivé ne se désarchive pas : créez un nouveau message à partir de son contenu.', 409);
        }

        return $this->dansEspace(function (string $ws) use ($request, $id) {
            $this->journaliser('archivage', $request, $id);

            return response()->json($this->service->archiver($ws, $id));
        });
    }

    public function controler(Request $request): JsonResponse
    {
        $s = $this->saisie($request, false);

        return $s instanceof JsonResponse ? $s : response()->json($this->service->controler($s['objet'], $s['corps'], $s['bloc_information']));
    }

    public function apercu(Request $request): JsonResponse
    {
        $corps = $request->json()->all();
        if (! is_string($corps['objet'] ?? null) || ! is_string($corps['corps'] ?? null)) {
            return $this->erreur('validation', 'L’objet et le texte sont obligatoires.', 422);
        }

        $exemple = filter_var($corps['destinataire_exemple_id'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        // Rendu seul : ni écriture, ni signature, ni envoi. Un exemple hors de l'espace n'est pas lu : valeurs de repli.
        return $this->dansEspace(fn (string $ws) => response()->json($this->service->apercu($ws, $corps['objet'], $corps['corps'], $exemple)));
    }

    public function test(): JsonResponse
    {
        return $this->erreur('envoi_ferme_palier_0', 'L’envoi de test est fermé : aucun message ne part tant que l’envoi réel n’est pas ouvert. Utilisez l’aperçu pour relire le message.', 409);
    }

    public function suggestion(): JsonResponse
    {
        return $this->erreur('non_disponible', 'La suggestion par intelligence artificielle n’est pas ouverte : elle a un coût et confierait des données à un tiers. Rédigez la séquence vous-même.', 501);
    }

    public function contexte(Request $request, BorneDomaine $borne): JsonResponse
    {
        $ws = (string) WorkspaceContext::current();
        $boites = array_values(array_filter((array) $request->query('boites', []), static fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));

        return response()->json(['maintenant' => now()->utc()->toIso8601String(), 'fuseau' => (string) config('app.timezone'), 'capacites' => $this->capacites(),
            'champs' => VariablesMessage::pourEcran(), 'corps_propose' => VariablesMessage::corpsPropose(),
            'rythme' => $ws === '' ? null : $borne->rythme($ws, array_slice($boites, 0, 50), now()->toDateTimeImmutable())]);
    }

    /** `ab` n'est vrai que si la sonde n'est refusée par AUCUN motif : tout refus (objet_b ou autre) laisse `ab` faux. */
    public static function abApplique(Closure $sonde): bool
    {
        try {
            $sonde();
        } catch (ConstructionRefusee) {
            return false;
        }

        return true;
    }

    /**
     * Ce que l'envoi sait appliquer, LU des refus du serveur (jamais une constante du front) : `ab` = faux tant que `PlanSequence` refuse
     * un `objet_b` ; `boites` = `RaisonBlocage::BOITES_APPLIQUEES` ; `plafond` = faux tant que `REGLAGES_APPLIQUES` l'est (comme la matérialisation).
     *
     * @return array{ab: bool, boites: bool, plafond: bool}
     */
    private function capacites(): array
    {
        $ab = self::abApplique(static function (): void {
            PlanSequence::depuisCampagne((object) ['nb_etapes' => 1, 'saisie' => ['contenu' => ['sequence' => [['etape' => 1, 'objet_b' => 'sonde']]]]]);
        });

        return ['ab' => $ab, 'boites' => RaisonBlocage::BOITES_APPLIQUEES, 'plafond' => RaisonBlocage::reglagesAppliques()];
    }

    /**
     * Champs de fusion de la séquence. Avec `brouillon_id` : vrais comptes sur la cible retenue (jusqu'à 5 000 premiers, `partiel`) ;
     * sans : `manquants_connus` vaut faux (la cible n'est pas parcourue). `repli` = celui ÉCRIT dans le message, le seul que l'envoi
     * connaisse. Nom hors liste fermée ⇒ `bloquant` ; `a_corriger` : ce qui empêchera les messages de partir.
     */
    public function champs(Request $request): JsonResponse
    {
        $corps = $request->json()->all();
        $etapes = $corps['sequence'] ?? null;
        $brouillon = $corps['brouillon_id'] ?? null;
        if (! is_array($corps['cible'] ?? null) || ! is_array($etapes) || $etapes === [] || count($etapes) > 3 || ! (is_array($corps['repli'] ?? []))
            || ($brouillon !== null && ! is_string($brouillon))) {
            return $this->erreur('validation', 'La cible et une séquence de 1 à 3 messages sont obligatoires.', 422);
        }

        return $this->dansEspace(function (string $ws) use ($etapes, $brouillon) {
            $textes = [];
            $replis = [];
            foreach ($etapes as $e) {
                $id = is_array($e) ? ($e['message_id'] ?? null) : null;
                if (! is_string($id)) {
                    return $this->erreur('validation', 'Chaque étape désigne un message type.', 422);
                }
                $m = $this->service->lire($ws, $id);
                $v = ServiceMessagesTypes::derniere($m);
                array_push($textes, $v['objet'], $v['corps']);
            }
            preg_match_all('/\{\{(.*?)\}\}/s', implode("\n", $textes), $trouves);
            foreach ($trouves[1] as $i) {
                [$nom, $r] = array_pad(explode('|', $i, 2), 2, '');
                $replis[trim($nom)] ??= trim($r) === '' ? null : trim($r);
            }
            $noms = ServiceMessagesTypes::champs(...$textes);
            try {
                $comptes = is_string($brouillon) ? $this->apercuReel->compter($ws, $brouillon, $noms) : null;
            } catch (SelectionRefusee $e) {   // échec fermé : pas de compte inventé
                if (in_array($e->motif, ['segment_incomplet', 'exclusions_incompletes', 'reglage_generique_seul'], true)) {
                    return $this->erreur($e->motif, $e->getMessage(), 409);
                }

                return $this->erreur($e->reessayable ? 'indisponible' : 'non_trouve', $e->getMessage(), $e->reessayable ? 503 : 404);
            }
            $champs = array_map(static function (string $nom) use ($replis, $comptes): array {
                $c = $comptes[$nom] ?? null;

                return ['nom' => $nom, 'obligatoire' => false, 'manquants' => $c['manquants'] ?? 0, 'sur' => $c['sur'] ?? 0, 'partiel' => $c['partiel'] ?? false,
                    'manquants_connus' => $c !== null, 'repli' => $replis[$nom] ?? null, 'bloquant' => ! in_array($nom, VariablesMessage::noms(), true)];
            }, $noms);

            return response()->json(['champs' => $champs, 'bloquants' => count(array_filter($champs, static fn (array $c): bool => $c['bloquant'])), 'a_corriger' => VariablesMessage::refus(...$textes, ...array_values(array_filter(array_column($etapes, 'objet_b'), is_string(...))))]);
        });
    }

    /** @param Closure(string, array{nom:string,objet:string,corps:string,bloc_information:bool}, string): JsonResponse $f */
    private function ecrire(Request $request, string $geste, Closure $f, ?string $id = null): JsonResponse
    {
        $s = $this->saisie($request, true);
        if ($s instanceof JsonResponse) {
            return $s;
        }

        return $this->dansEspace(function (string $ws) use ($request, $geste, $f, $s, $id) {
            $this->journaliser($geste, $request, $id);

            return $f($ws, $s, $this->auteur($request));
        });
    }

    /** @return array{nom:string,objet:string,corps:string,bloc_information:bool}|JsonResponse */
    private function saisie(Request $request, bool $ecriture): array|JsonResponse
    {
        $d = $request->json()->all();
        $v = Validator::make($d, ['nom' => ['required', 'string', 'max:200'], 'objet' => ['required', 'string', 'max:300'], 'corps' => ['required', 'string', 'max:20000'],
            'objet_b' => ['nullable'], 'bloc_information' => ['sometimes', 'boolean']]);
        if ($v->fails()) {
            return $this->erreur('validation', 'Le nom, l’objet et le texte sont obligatoires (objet 300, texte 20 000 caractères au plus).', 422);
        }
        if (($d['objet_b'] ?? null) !== null) {
            return $this->erreur('validation', 'L’objet B (test A/B) n’est pas encore disponible : un seul objet par message.', 422);
        }
        $bloc = $d['bloc_information'] ?? true;
        if ($ecriture && $bloc !== true) {
            return $this->erreur('validation', 'Le bloc d’information et le lien de désinscription sont obligatoires dans chaque message.', 422);
        }

        return ['nom' => $d['nom'], 'objet' => $d['objet'], 'corps' => $d['corps'], 'bloc_information' => (bool) $bloc];
    }

    /** @param Closure(string): JsonResponse $f */
    private function dansEspace(Closure $f): JsonResponse
    {
        $ws = (string) WorkspaceContext::current();
        if ($ws === '') {
            return $this->erreur('interdit', 'Aucun espace de travail n’est sélectionné pour votre compte.', 403);
        }
        try {
            return $f($ws);
        } catch (ModeleRefuse $e) {
            return $this->erreur($e->codeMachine ?? match ($e->getCode()) {
                404 => 'non_trouve', 409 => 'conflit', default => 'validation'
            }, $e->getMessage(), (int) $e->getCode());
        } catch (MessageRefuse $e) {
            return response()->json(['error' => 'contenu_refuse', 'message' => 'Le contenu est refusé : corrigez les points ci-dessous.', 'details' => ['contenu' => $e->motifs]], 422);
        }
    }

    private function auteur(Request $request): string
    {
        return Str::limit(trim((string) $request->user()?->name) ?: 'compte', 100, '');
    }

    /** Geste tracé sans contenu (ni objet, ni texte) : qui, quoi, quel message. */
    private function journaliser(string $geste, Request $request, ?string $id): void
    {
        Log::info('envoi.messages_types', ['geste' => $geste, 'compte' => $request->user()?->getKey(), 'modele' => $id]);
    }

    private function erreur(string $code, string $message, int $statut): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $statut);
    }
}
