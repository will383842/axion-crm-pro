<?php

namespace App\Envoi\Creation;

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Socle\Alertes\CanalEmail;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Code de validation, validation et annulation d'une campagne (R11). « Valider » passe la campagne en « programmee » :
 * AUCUNE séquence, AUCUNE inscription, aucun envoi. Le code est un courriel transactionnel, envoyé par le canal e-mail du
 * socle à l'adresse de connexion de l'auteur — jamais par le moteur d'envoi ni par une boîte d'envoi.
 * La cible est lue AVANT le verrou (`mesureAvantVerrou`), pour une version précise ; sous le verrou, une autre version = refus, jamais une vieille mesure.
 * Chaque geste prend un verrou consultatif propre à la campagne ; le code est à usage unique (UPDATE conditionnel de R08).
 */
final class ValidationCampagne
{
    public const ANNULATION_MINUTES = 5;

    public const CODE_VALIDITE_MINUTES = 10;

    public const CODES_PAR_FENETRE = 3;

    public const FENETRE_MINUTES = 15;

    public function __construct(
        private readonly DepotCampagnes $depot,
        private readonly AssistantCreation $assistant,
        private readonly CanalEmail $canal,
    ) {}

    /**
     * @param  int|null  $version  version du brouillon lue à l'écran : périmée = 409, on ne valide pas un contenu qu'on n'a pas vu
     * @return array{envoye_a: string, expire_le: string}
     */
    public function demanderCode(string $ws, string $userId, string $email, string $id, ?string $cle, ?int $version = null): array
    {
        // Le code est un secret : AVANT toute écriture et tout tirage, on refuse un transport qui le laisserait dans un journal.
        if (! CanalEmail::transportSur()) {
            throw new ErreurCreation('transport_courriel_non_sur', 'Le courriel du code ne peut pas partir : le transport d\'authentification n\'est pas sûr (MAIL_MAILER_AUTH). Prévenez l\'administrateur.', 503);
        }
        $this->auteur($ws, $userId, $id);
        $mesure = $this->mesureAvantVerrou($ws, $id, ['brouillon', 'a_valider']);
        $passee = null;
        $code = sprintf('%06d', random_int(0, 999999));
        // Contrôles, limite des 3 codes, passage en « à valider » et émission du code : UNE transaction sous verrou (pas de course).
        $ligne = $this->avecVerrou($ws, $id, function () use ($ws, $userId, $id, $cle, $code, $version, $mesure, &$passee): ?int {
            $c = $this->assistant->lire($ws, $id);
            if ($version !== null && $version !== (int) $c->version) {
                throw ErreurCreation::conflit('conflit_version', 'Ce brouillon a changé depuis que vous l\'avez ouvert : rechargez-le avant de demander un code.');
            }
            if (! in_array($c->statut, ['brouillon', 'a_valider'], true)) {
                throw ErreurCreation::conflit('campagne_non_validable', 'Cette campagne est déjà validée ou terminée.');
            }
            if (($passee = $this->departPasse($ws, $userId, $c)) !== null) {
                return null;
            }
            if ($this->bloquants($ws, $c, $mesure) > 0) {
                throw ErreurCreation::invalide('controles_bloquants', 'Des contrôles bloquants empêchent la validation : corrigez-les avant de demander un code.');
            }
            $recents = DB::table('envoi_campagne_codes')->where('workspace_id', $ws)->where('campagne_id', $id)
                ->where('cree_le', '>', DB::raw("now() - interval '" . self::FENETRE_MINUTES . " minutes'"))->count();
            if ($recents >= self::CODES_PAR_FENETRE) {
                throw new ErreurCreation('code_trop_frequent', 'Trois codes ont déjà été envoyés ces 15 dernières minutes : patientez avant d\'en demander un autre.', 429);
            }
            if ($c->statut === 'brouillon') {
                $this->transitionner($ws, $id, 'a_valider', (int) $c->version, $userId, 'Code de validation demandé', $cle ?? "code:{$id}:{$c->version}");
            }
            try {
                return $this->depot->emettreCode($ws, $id, $code, self::CODE_VALIDITE_MINUTES);
            } catch (CampagneRefusee $e) {
                throw new ErreurCreation($e->getCode() === 503 ? 'codes_indisponibles' : 'validation', $e->getMessage(), $e->getCode());
            }
        });
        if ($passee !== null) {
            throw ErreurCreation::invalide('depart_passe', $passee);
        }
        $envoye = $this->canal->envoyerA($email, 'Votre code de validation de campagne', "Votre code de validation : {$code}\nIl est valable " . self::CODE_VALIDITE_MINUTES . ' minutes et ne sert qu\'une fois. Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message.');
        if (! $envoye) {
            throw new ErreurCreation('courriel_indisponible', 'Le courriel du code n\'a pas pu partir : réessayez dans quelques minutes.', 503);
        }
        $expire = WorkspaceContext::run($ws, fn () => DB::table('envoi_campagne_codes')->where('id', $ligne)->value('expire_le'));

        return ['envoye_a' => $this->masquer($email), 'expire_le' => Carbon::parse($expire)->toIso8601String()];
    }

    /** @return array{campagne: array<string, mixed>, annulable_jusqua: string} */
    public function valider(string $ws, string $userId, string $id, string $code, ?string $cle): array
    {
        $this->auteur($ws, $userId, $id);
        $mesure = $this->mesureAvantVerrou($ws, $id, ['a_valider']);
        // Le verdict est calculé DANS la transaction, rendu APRÈS le COMMIT : un refus ne doit pas défaire le compte des tentatives.
        $passee = null;
        $verdict = $this->avecVerrou($ws, $id, function () use ($ws, $userId, $id, $code, $cle, $mesure, &$passee): string {
            $c = $this->assistant->lire($ws, $id);
            if ($c->statut !== 'a_valider') {
                return 'statut';
            }
            if (($passee = $this->departPasse($ws, $userId, $c)) !== null) {
                return 'depart';
            }
            if ($this->bloquants($ws, $c, $mesure) > 0) {
                return 'controles';
            }
            if (! $this->depot->consommerCode($ws, $id, $code)) {
                return 'code';
            }
            $this->transitionner($ws, $id, 'programmee', (int) $c->version, $userId, 'Validée par code e-mail', $cle ?? "valider:{$id}:{$c->version}");

            return 'ok';
        });
        match ($verdict) {
            'statut' => throw ErreurCreation::conflit('campagne_non_a_valider', 'Demandez d\'abord un code : cette campagne n\'attend pas de validation.'),
            'depart' => throw ErreurCreation::invalide('depart_passe', (string) $passee),
            'controles' => throw ErreurCreation::invalide('controles_bloquants', 'Des contrôles bloquants empêchent la validation.'),
            'code' => throw ErreurCreation::invalide('code_invalide', 'Code invalide, expiré, déjà utilisé ou trop d\'essais : demandez un nouveau code.'),
            default => null,
        };
        $c = $this->assistant->lire($ws, $id);

        return ['campagne' => $this->resume($c), 'annulable_jusqua' => (string) $this->assistant->finAnnulation($c)?->toIso8601String()];
    }

    /** @return array<string, mixed> le brouillon */
    public function annuler(string $ws, string $userId, string $id, ?string $cle): array
    {
        $this->auteur($ws, $userId, $id);
        $this->avecVerrou($ws, $id, function () use ($ws, $userId, $id, $cle): void {
            $c = $this->assistant->lire($ws, $id);
            if ($c->statut === 'programmee') {
                if ($this->assistant->finAnnulation($c)?->isPast() !== false) {
                    throw ErreurCreation::conflit('delai_annulation_depasse', 'Le délai de 5 minutes pour annuler la validation est dépassé.');
                }
                $this->transitionner($ws, $id, 'a_valider', (int) $c->version, $userId, 'Validation annulée', ($cle ?? "annuler:{$id}:{$c->version}") . ':1');
                $c = $this->assistant->lire($ws, $id);
            }
            if ($c->statut !== 'a_valider') {
                throw ErreurCreation::conflit('annulation_impossible', 'Cette campagne n\'est pas en attente de validation.');
            }
            $this->transitionner($ws, $id, 'brouillon', (int) $c->version, $userId, 'Retour au brouillon', ($cle ?? "annuler:{$id}:{$c->version}") . ':2');
        });

        return $this->assistant->presenter($this->assistant->lire($ws, $id));
    }

    /** Seul l'auteur demande, valide ou annule : le code part à SON adresse. */
    private function auteur(string $ws, string $userId, string $id): \stdClass
    {
        $c = $this->assistant->lire($ws, $id);
        if ($c->cree_par !== $userId) {
            throw ErreurCreation::interdit('Seul l\'auteur de la campagne peut demander le code, valider ou annuler.');
        }

        return $c;
    }

    /**
     * Date de départ passée : le motif à dire, sinon null. Une campagne « à valider » est rendue au brouillon (même transaction), car seul un
     * brouillon se corrige : la personne choisit une nouvelle date, puis redemande un code.
     */
    private function departPasse(string $ws, string $userId, \stdClass $c): ?string
    {
        $contenu = (json_decode((string) $c->saisie, true) ?: [])['contenu'] ?? [];
        $motif = DateDepart::motifPassee(is_array($contenu) ? $contenu : []);
        if ($motif !== null && $c->statut === 'a_valider') {
            $this->transitionner($ws, $c->id, 'brouillon', (int) $c->version, $userId, 'Date de départ passée', "depart-passe:{$c->id}:{$c->version}");
        }

        return $motif;
    }

    /**
     * Lecture longue de la cible, hors verrou. Null quand elle ne servira pas : statut refusé ou date passée, jugés de nouveau sous le verrou.
     *
     * @param  list<string>  $statuts
     * @return array{version: int, total: int, opposes: int|null, exclusions: array{string, string}|null, retenus: int|null, aucun_sur: int|null, complet: bool}|null
     */
    private function mesureAvantVerrou(string $ws, string $id, array $statuts): ?array
    {
        $c = $this->assistant->lire($ws, $id);
        $contenu = (json_decode((string) $c->saisie, true) ?: [])['contenu'] ?? [];

        return in_array($c->statut, $statuts, true) && DateDepart::motifPassee(is_array($contenu) ? $contenu : []) === null ? $this->assistant->mesurerCible($ws, $c) : null;
    }

    /**
     * Contrôles bloquants sous le verrou, avec la mesure faite avant lui. La campagne a changé entre-temps : refus, rien n'est fait.
     *
     * @param  array{version: int, total: int, opposes: int|null, exclusions: array{string, string}|null, retenus: int|null, aucun_sur: int|null, complet: bool}|null  $mesure
     */
    private function bloquants(string $ws, \stdClass $c, ?array $mesure): int
    {
        if ($mesure === null || $mesure['version'] !== (int) $c->version) {
            throw ErreurCreation::conflit('conflit_version', 'Cette campagne a changé pendant sa vérification : rechargez-la, puis recommencez.');
        }

        return $this->assistant->controles($ws, $c, $mesure)['bloquants'];
    }

    private function transitionner(string $ws, string $id, string $vers, int $version, string $auteur, string $motif, string $cle): void
    {
        try {
            if (! $this->depot->transitionner($ws, $id, $vers, $version, $auteur, $motif, substr($cle, 0, 100))) {
                // Clé déjà journalisée pour cette transition : rien n'a été appliqué. Jamais un faux succès (la transaction du geste est défaite).
                throw ErreurCreation::conflit('cle_idempotence_reutilisee', 'Cette clé d\'idempotence a déjà servi pour une autre demande : utilisez une clé neuve.');
            }
        } catch (CampagneRefusee $e) {
            throw new ErreurCreation($e->getCode() === 409 ? 'conflit_version' : 'validation', $e->getMessage(), $e->getCode());
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $f
     * @return T
     */
    private function avecVerrou(string $ws, string $id, \Closure $f): mixed
    {
        return $this->depot->sousVerrou($ws, $id, $f);
    }

    private function masquer(string $email): string
    {
        [$local, $domaine] = explode('@', $email, 2) + ['', ''];

        return mb_substr($local, 0, 1) . '***@' . $domaine;
    }

    /**
     * Forme `CampagneResume` du contrat.
     *
     * @return array<string, mixed>
     */
    private function resume(\stdClass $c): array
    {
        $saisie = json_decode($c->saisie, true) ?: [];
        $cible = json_decode($c->cible, true);

        return [
            'id' => $c->id, 'nom' => $c->nom, 'statut' => $c->statut,
            'cible' => $cible + ['total' => $this->assistant->compter($c->workspace_id, $cible['type'], $cible['reference'])],
            'envoyes' => 0, 'total' => 0, 'reponses' => 0, 'reponses_interessees' => 0,
            'ab_objet' => ! empty($saisie['contenu']['sequence'][0]['objet_b']), 'prochain_envoi_le' => null,
            'cree_le' => Carbon::parse($c->cree_le)->toIso8601String(),
            'boites' => $c->boites === '{}' ? [] : explode(',', trim($c->boites, '{}')), 'etapes' => (int) $c->nb_etapes,
        ];
    }
}
