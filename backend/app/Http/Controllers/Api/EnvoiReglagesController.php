<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Campagnes\ReglesSollicitation;
use App\Envoi\Conformite\LecteurOppositions;
use App\Envoi\Message\VariablesMessage;
use App\Envoi\Reglages\AssouplissementRefuse;
use App\Envoi\Reglages\DepotAlertes;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Reglages\ReglesPrudence;
use App\Support\AuditLogger;
use App\Support\PanneSansCoordonnee;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * R14b : réglages d'envoi (contrat openapi/envoi/conformite.yaml). On ne peut que DURCIR (sens porté par ReglesPrudence).
 * Aucune route ici ne fait partir un message, ne résout `ServeurEnvoi`, ni n'écrit `envoi_drapeaux`.
 */
class EnvoiReglagesController extends ApiController
{
    private const JOURS = ['lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim'];

    private const CHAMPS_REGLES = ['pause_si_refus_pct', 'pause_si_plaintes_pour_mille', 'test_du_matin_bloquant', 'frein_reponses_par_jour',
        'pression_max_par_organisation_30j', 'heure_de', 'heure_a', 'jours_ouvres_seulement'];

    /** Champ facultatif en écriture (anciens clients), toujours présent en lecture. */
    private const CHAMP_DELAI = 'delai_recontact_jours';

    public function __construct(private readonly DepotReglages $depot) {}

    public function regles(): JsonResponse
    {
        return response()->json($this->vueRegles());
    }

    public function enregistrerRegles(Request $r): JsonResponse
    {
        $d = $r->json()->all();
        $manque = array_diff(self::CHAMPS_REGLES, array_keys($d));
        $faute = $manque !== [] ? 'Il manque : ' . implode(', ', $manque) . '.' : ReglesPrudence::invalide($d);
        if ($faute !== null) {
            return $this->erreur('validation', $faute);
        }

        return $this->durcir(array_intersect_key($d, array_flip([...self::CHAMPS_REGLES, self::CHAMP_DELAI])), $r, fn () => $this->vueRegles());
    }

    /**
     * Les deux délais entre deux campagnes différentes : de 0 à 365 jours, dans les deux sens (l'écran demande confirmation), inscrits au journal.
     * L'ancien délai de recontact d'une personne est aligné : sinon le plus long des deux l'emporterait sur le choix fait ici.
     */
    public function enregistrerDelais(Request $r): JsonResponse
    {
        $d = $r->json()->all();
        $entreprise = $d['delai_entreprise_jours'] ?? null;
        $personne = $d['delai_personne_jours'] ?? null;
        foreach ([$entreprise, $personne] as $v) {
            if (! is_int($v) || $v < 0 || $v > ReglesSollicitation::DELAI_MAX) {
                return $this->erreur('validation', 'Chaque délai est un nombre entier de 0 à ' . ReglesSollicitation::DELAI_MAX . ' jours.');
            }
        }
        $ws = $this->ws();
        $auteur = $this->auteur($r);
        $trace = WorkspaceContext::run($ws, function () use ($ws, $auteur, $entreprise, $personne): bool {
            DB::beginTransaction();
            try {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_reglages|' . $ws]);
                [$avantEntreprise, $avantPersonne] = ReglesSollicitation::delais($ws);
                $this->depot->poser($ws, ReglesSollicitation::CLE_ENTREPRISE, (string) $entreprise, $auteur);
                $this->depot->poser($ws, ReglesSollicitation::CLE_PERSONNE, (string) $personne, $auteur);
                $this->depot->poser($ws, 'regles.delai_recontact_jours', (string) $personne, $auteur);
                $trace = AuditLogger::log('envoi.regles.delais', ['workspace_id' => $ws, 'resource_type' => 'envoi_reglages', 'resource_id' => $ws,
                    'avant' => ['entreprise' => $avantEntreprise, 'personne' => $avantPersonne], 'apres' => ['entreprise' => $entreprise, 'personne' => $personne]]);
                $trace ? DB::commit() : DB::rollBack(); // jamais un changement sans sa trace

                return $trace;
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        });
        if (! $trace) {
            return response()->json(['error' => 'journal_indisponible', 'message' => 'Le journal n’a pas pu être écrit : les délais n’ont pas changé. Réessayez.'], 503);
        }

        return response()->json($this->vueRegles());
    }

    public function reglages(): JsonResponse
    {
        return response()->json($this->vueReglages());
    }

    public function enregistrerReglages(Request $r): JsonResponse
    {
        $d = $r->json()->all();
        $h = $d['heures'] ?? null;
        if (! isset($d['plafond_jour'], $d['jours'], $d['fuseau'], $d['pause_si_refus_pct']) || ! is_array($h) || ! isset($h['de'], $h['a'])) {
            return $this->erreur('validation', 'Réglages incomplets (plafond, jours, heures, fuseau, seuil de refus).');
        }
        if ($d['fuseau'] !== 'Europe/Paris') {
            return $this->erreur('validation', 'Le fuseau d’envoi est Europe/Paris et ne se change pas ici.');
        }
        $demande = ['plafond_jour' => $d['plafond_jour'], 'jours' => $d['jours'], 'heure_de' => $h['de'], 'heure_a' => $h['a'], 'pause_si_refus_pct' => $d['pause_si_refus_pct']];
        if (($faute = ReglesPrudence::invalide($demande)) !== null) {
            return $this->erreur('validation', $faute);
        }

        return $this->durcir($demande, $r, fn () => $this->vueReglages());
    }

    public function apercu(DepotAlertes $alertes): JsonResponse
    {
        $ws = $this->ws();
        $regles = $alertes->regles($ws);
        $canaux = array_values(array_unique(array_merge(...array_map(fn (array $x): array => $x['actif'] ? $x['canaux'] : [], $regles))));
        // Le même compte que le registre (lien, manuel et import).
        $oppositions = WorkspaceContext::run($ws, fn (): int => app(LecteurOppositions::class)->resume($ws)['total']);
        // Aucune source automatique ne confirme ces boucles : elles restent « à faire » (jamais un faux « fait »).
        $boucles = array_map(
            fn (string $n): array => ['nom' => $n, 'etat' => 'a_faire', 'detail' => 'À confirmer par le responsable du projet : aucune source automatique ne le vérifie.'],
            ['Boucle de retour Gmail', 'Boucle de retour Microsoft', 'Boucle de retour Yahoo'],
        );

        return response()->json([
            'regles_actives' => count(array_filter($regles, fn (array $x): bool => $x['actif'])), 'canaux' => $canaux,
            'oppositions' => $oppositions, 'absence' => $this->depot->absence($ws), 'boucles_de_retour' => $boucles,
        ]);
    }

    public function absence(Request $r): JsonResponse
    {
        $d = $r->json()->all();
        $date = fn (mixed $v): bool => $v === null || (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false);
        if (! is_bool($d['actif'] ?? null) || ! $date($d['du'] ?? null) || ! $date($d['au'] ?? null)) {
            return $this->erreur('validation', 'Indiquez si l’absence est active et, au besoin, deux dates AAAA-MM-JJ.');
        }
        if (isset($d['du'], $d['au']) && $d['du'] > $d['au']) {
            return $this->erreur('validation', 'La date de début doit précéder la date de fin.');
        }

        return response()->json($this->depot->reglerAbsence($this->ws(), $d['actif'], $d['du'] ?? null, $d['au'] ?? null, $this->auteur($r)));
    }

    public function identite(): JsonResponse
    {
        return response()->json($this->depot->identite($this->ws()));
    }

    public function enregistrerIdentite(Request $r): JsonResponse
    {
        $d = $r->json()->all();
        foreach (['raison_sociale' => 200, 'forme' => 50, 'adresse_postale' => 500, 'signature' => 2000, 'bloc_information' => 4000] as $c => $max) {
            // Le middleware global change « » en `null` : un champ envoyé vide reste un texte vide.
            if (array_key_exists($c, $d)) {
                $d[$c] ??= '';
            }
            if (! is_string($d[$c] ?? null) || mb_strlen($d[$c]) > $max) {
                return $this->erreur('validation', "« {$c} » doit être un texte d’au plus {$max} caractères.");
            }
        }
        foreach (['raison_sociale' => 'La raison sociale', 'forme' => 'La forme', 'adresse_postale' => 'L’adresse postale', 'signature' => 'La signature', 'bloc_information' => 'Le bloc d’information'] as $c => $libelle) {
            if (VariablesMessage::aUneAccolade($d[$c])) {
                return $this->erreur('validation', "{$libelle} ne peut pas contenir d’accolade : ce texte part tel quel. Retirez-la.");
            }
        }
        if (self::resteACompleter($d['bloc_information'])) {
            return $this->erreur('validation', 'Le bloc d’information contient encore un passage « [à compléter ] » : complétez-le avant d’enregistrer.');
        }
        if (($d['lien_desinscription'] ?? null) !== true) {
            return $this->erreur('validation', 'Le lien de désinscription est obligatoire dans chaque message.');
        }
        $rdv = $d['lien_rendez_vous'] ?? null;
        if ($rdv !== null && (! is_string($rdv) || mb_strlen($rdv) > 500 || preg_match('#^https://#', $rdv) !== 1)) {
            return $this->erreur('validation', 'Le lien de rendez-vous doit être une adresse https.');
        }
        $this->depot->enregistrerIdentite($this->ws(), $d + ['lien_rendez_vous' => null], $this->auteur($r));

        return response()->json($this->depot->identite($this->ws()));
    }

    /** Lire ou tester : la même vraie lecture des contacts de l'espace. La connexion est « interne » : rien n'est appelé à l'extérieur, donc aucune « synchronisation ». */
    public function connexionCrm(): JsonResponse
    {
        try {
            $ws = $this->ws();
            // Point de sauvegarde : un échec se dit (rouge), il ne casse pas la réponse.
            $vus = WorkspaceContext::run($ws, fn (): int => DB::transaction(fn (): int => DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->count()));
            $etat = 'vert';
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('envoi.connexion_crm_lecture_impossible', $e, ['workspace_id' => $this->ws()]);
            [$vus, $etat] = [0, 'rouge'];
        }

        return response()->json([
            'adaptateur' => 'interne', 'etat' => $etat, 'derniere_synchro_le' => null, 'contacts_vus' => $vus,
            'ce_qui_passe' => ['Envoi lit les contacts du CRM de la même application, sans connexion extérieure.'],
            'ce_qui_ne_passe_pas' => ['Aucun message n’est envoyé par ce test.', 'Aucun contact n’est copié, modifié ni supprimé.'],
        ]);
    }

    /** 409 et non 501 : la suite R00 refuse tout 5xx sur un GET /envoi/*, et l'écran doit pouvoir expliquer. */
    public function carnet(): JsonResponse
    {
        return response()->json(['error' => 'carnet_indisponible', 'message' => 'Le carnet de destinataires (Envoi sans CRM) n’est pas disponible : décision à prendre par le responsable du projet.'], 409);
    }

    /** @param array<string, mixed> $demande */
    private function durcir(array $demande, Request $r, callable $vue): JsonResponse
    {
        try {
            $this->depot->durcir($this->ws(), $demande, $this->auteur($r));
        } catch (AssouplissementRefuse $e) {
            return response()->json(['error' => 'assouplissement_refuse', 'message' => $e->getMessage(), 'details' => ['champs' => $e->champs]], 422);
        }

        return response()->json($vue());
    }

    /** @return array<string, mixed> */
    private function vueRegles(): array
    {
        return array_intersect_key($this->depot->effectives($this->ws()), array_flip([...self::CHAMPS_REGLES, self::CHAMP_DELAI]))
            + ['delai_entreprise_jours' => ReglesSollicitation::delais($this->ws())[0]];
    }

    /** @return array<string, mixed> */
    private function vueReglages(): array
    {
        $v = $this->depot->effectives($this->ws());

        return [
            'plafond_jour' => $v['plafond_jour'], 'jours' => array_values(array_intersect(self::JOURS, $v['jours'])),
            'heures' => ['de' => $v['heure_de'], 'a' => $v['heure_a']], 'fuseau' => 'Europe/Paris', 'pause_si_refus_pct' => $v['pause_si_refus_pct'],
        ];
    }

    private function auteur(Request $r): string
    {
        return (string) $r->user()?->name;
    }

    private function erreur(string $code, string $message): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], 422);
    }

    private function ws(): string
    {
        return (string) WorkspaceContext::current();
    }

    /** « [à compléter » quelle que soit sa forme : majuscules, accents absents ou décomposés, espaces (même insécables). */
    private static function resteACompleter(string $texte): bool
    {
        $nu = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($texte, \Normalizer::FORM_D));

        return preg_match('/\[\s*a\s*completer/iu', $nu) === 1;
    }
}
