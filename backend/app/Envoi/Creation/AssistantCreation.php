<?php

namespace App\Envoi\Creation;

use App\Crm\Opposition\StatutOpposition;
use App\Crm\ReseauSegments\Criteres;
use App\Envoi\Campagnes\BorneDomaine;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\ExclusionsLibres;
use App\Envoi\Campagnes\FiltreOrigine;
use App\Envoi\Campagnes\FiltreOrigineContenu;
use App\Envoi\Campagnes\FiltresPreparation;
use App\Envoi\Campagnes\PremierJoignable;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\ReglesSollicitation;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Chauffe\LectureChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\JourEnvoi;
use App\Envoi\Message\VariablesMessage;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Http\Controllers\Api\TagsController;
use App\Services\Audiences\SuiviCalcul;
use App\Support\ChiffreLent;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Assistant de création (R11) : un brouillon est une ligne `envoi_campagnes` au statut « brouillon ». Rien ici ne touche
 * `sequence_id`, `envoi_sequences` ni `envoi_inscriptions`, et rien n'envoie. Les étapes vont dans `saisie.contenu`
 * (la cible et les boîtes aussi dans leurs colonnes, sous les contraintes de la base).
 */
final class AssistantCreation
{
    public const ETAPES_MAX = 5;

    /** Clés de chaque étape, telles que l'écran les envoie ; toute autre est REFUSÉE : l'ignorer perdrait une saisie sans le dire. */
    private const CLES = [1 => ['nom', 'cible', 'reseau', 'exclure_deja_recus', 'exclure_campagnes'], 2 => ['sequence', 'repli'], 3 => [...self::CLES_DEPART, 'boites', 'plafond_jour'], 4 => [], 5 => []];

    private const CLES_DEPART = ['depart_immediat', 'debut_le', 'jours', 'heures'];

    /** V2-36e — publics qui passent par le flux « reseau » ; le brouillon les garde, sans cible de prospection. */
    private const PUBLICS_RESEAU = ['apporteurs' => 'Apporteurs du réseau', 'tout_le_monde' => 'Tout le monde'];

    /** Colonne d'un brouillon sans cible : « liste 0 » ne désigne personne. */
    private const CIBLE_VIDE = ['type' => 'liste', 'reference' => '0'];

    private const JOURS = ['lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim'];

    /** Échéance globale de l'estimation (comptage du total + opposées), en secondes. */
    public const ECHEANCE_SECONDES = 3;

    /** Temps accordé à tous les nombres de l'écran des cibles, en secondes ; au-delà, les suivants sont rendus nuls (non comptés). */
    public const CIBLES_SECONDES = 6;

    /** Plafond de lignes examinées pour l'estimation : au-delà, 503 explicite plutôt qu'un chiffre inventé. */
    public const LIGNES_MAX = 200000;

    /** Estimation « joignables » : nombre de lots de 500 membres lus au plus (au-delà : `complet` faux, aucune extrapolation). */
    public const LOTS_MAX = 10;

    /**
     * @param  (\Closure(): (int|float))|null  $horloge  nanosecondes (hrtime) ; injectable pour les tests
     * @param  SelectionDestinataires|null  $selection  lecteur des lots « joignables » ; null = `new SelectionDestinataires` (production) ; injectable pour les tests
     */
    public function __construct(
        private readonly DepotCampagnes $depot,
        private readonly ?\Closure $horloge = null,
        private readonly int $lignesMax = self::LIGNES_MAX,
        private readonly ?SelectionDestinataires $selection = null,
        private readonly ?DepotSocle $socle = null,
    ) {}

    /** @return array<string, mixed> */
    public function creer(string $ws, string $auteur, string $nom): array
    {
        $id = $this->depot->sousVerrou($ws, null, fn () => $this->depot->creer($ws, $nom, self::CIBLE_VIDE + ['libelle' => 'À choisir'], [], 1, ['contenu' => [], 'etapes_faites' => []], $auteur));

        return $this->presenter($this->lire($ws, $id));
    }

    public function lire(string $ws, string $id): \stdClass
    {
        return $this->depot->lire($ws, $id) ?? throw ErreurCreation::introuvable();
    }

    /**
     * @param  array<string, mixed>  $corps
     * @param  string|null  $auteur  qui enregistre : l'auteur d'une campagne « à valider » dont la date est passée la rend au brouillon en la corrigeant
     * @param  bool  $saisie  vrai à l'entrée de l'API : un réglage que l'envoi n'applique pas y est refusé
     * @return array{0: array<string, mixed>, 1: int}
     */
    public function enregistrerEtape(string $ws, string $id, int $etape, ?int $version, array $corps, ?string $auteur = null, bool $saisie = false): array
    {
        if ($etape < 1 || $etape > self::ETAPES_MAX) {
            throw ErreurCreation::introuvable();
        }
        if ($version === null) {
            throw new ErreurCreation('version_requise', 'L\'en-tête If-Match (version du brouillon lue) est obligatoire.', 428);
        }

        return $this->depot->sousVerrou($ws, $id, fn () => $this->enregistrerEtapeVerrouillee($ws, $id, $etape, $version, $corps, $auteur, $saisie));
    }

    /**
     * @param  array<string, mixed>  $corps
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function enregistrerEtapeVerrouillee(string $ws, string $id, int $etape, int $version, array $corps, ?string $auteur, bool $entreeApi): array
    {
        $c = $this->lire($ws, $id);
        $saisie = json_decode($c->saisie, true) ?: [];
        $contenu = $saisie['contenu'] ?? [];
        // « À valider » (code demandé) mais date de départ passée : elle ne peut plus être validée. Son auteur la corrige donc, ce qui la rend au
        // brouillon ; sinon elle resterait coincée après un rechargement de la page. Date encore à venir, ou autre compte : figée, comme avant.
        $aValider = $c->statut === 'a_valider' && $auteur !== null && $c->cree_par === $auteur && DateDepart::motifPassee(is_array($contenu) ? $contenu : []) !== null;
        if ($c->statut !== 'brouillon' && ! $aValider) {
            throw ErreurCreation::conflit('campagne_figee', 'Seul un brouillon se modifie : cette campagne est en cours de validation.');
        }
        $changes = [];
        // Nom effacé à l'écran (« '' » arrive à null) : le dernier nom reste. Refuser l'étape entière garderait l'ANCIENNE cible,
        // que l'écran ne montre plus.
        if (in_array($corps['nom'] ?? null, [null, ''], true)) {
            unset($corps['nom']);
        }
        $etrangeres = array_diff(array_keys($corps), self::CLES[$etape]);
        if ($etrangeres !== []) {
            throw ErreurCreation::invalide('validation', 'Réglage inconnu à l\'étape ' . $etape . ' : ' . mb_substr(implode(', ', $etrangeres), 0, 200) . '. Rien n\'a été enregistré.');
        }
        foreach (self::CLES[$etape] as $cle) {
            if (array_key_exists($cle, $corps)) {
                $contenu[$cle] = $corps[$cle];
            }
        }
        if ($etape === 1) {
            if (array_key_exists('nom', $corps)) {
                $changes['nom'] = $corps['nom'];
            }
            if (array_key_exists('cible', $corps)) {
                $contenu['cible'] = $this->cible($corps['cible']);
                if (array_key_exists('origine', $contenu['cible'])) {
                    [$contenu['cible']['origine'], $changes['filtre_origine'], $changes['filtre_origine_contenu']] = $this->filtreOrigine($ws, $contenu['cible']['origine']);
                }
                $this->refuserOpposes($ws, $contenu['cible']);
                $changes['cible'] = array_intersect_key($contenu['cible'], array_flip(['type', 'reference', 'libelle']));
                unset($contenu['reseau']);
            }
            if (array_key_exists('reseau', $corps)) {
                unset($contenu['reseau']);
                if ($corps['reseau'] !== null) {
                    $contenu['reseau'] = $this->reseau($corps['reseau']);
                }
                // V2-36e : un public au réseau, ou plus aucune cible choisie, ne laisse AUCUNE cible de prospection.
                if ($corps['reseau'] !== null || ! array_key_exists('cible', $corps)) {
                    unset($contenu['cible']);
                    $changes['cible'] = self::CIBLE_VIDE + ['libelle' => isset($contenu['reseau']) ? self::PUBLICS_RESEAU[$contenu['reseau']['public']] : 'À choisir'];
                    if (($c->filtre_origine ?? null) !== null || ($c->filtre_origine_contenu ?? null) !== null) {
                        $changes['filtre_origine'] = $changes['filtre_origine_contenu'] = null;
                    }
                }
            }
        } elseif ($etape === 2) {
            if (array_key_exists('sequence', $corps)) {
                $changes['nb_etapes'] = $this->sequence($corps['sequence']);
                $identiques = $this->relancesIdentiques($ws, $corps['sequence']);
                if ($identiques !== null) {
                    throw ErreurCreation::invalide('relance_identique', $identiques . ' Rien n\'a été enregistré.');
                }
            }
            if (array_key_exists('repli', $corps)) {
                $contenu['repli'] = $this->repli($corps['repli']);
            }
        } elseif ($etape === 3) {
            if ($entreeApi && ! RaisonBlocage::reglagesAppliques()) {
                if (($corps['plafond_jour'] ?? null) !== null) {
                    throw ErreurCreation::invalide('validation', 'Le plafond par jour par campagne n\'est pas pris en charge par l\'envoi : laissez-le vide, le plafond des réglages d\'envoi s\'applique. Rien n\'a été enregistré.');
                }
                unset($contenu['plafond_jour'], $corps['plafond_jour']); // saisi avant ce refus : réenregistrer l'étape le retire
            }
            if (array_key_exists('boites', $corps)) {
                $changes['boites'] = array_values((array) $corps['boites']);
            }
            // ENV-PLAFOND : même borne que la passerelle (plafond dur de l'espace, 300 tant que rien n'est posé).
            $dur = $this->socle?->plafondDur($ws) ?? PasserelleLocale::PLAFOND_MAX;
            if (array_key_exists('plafond_jour', $corps) && (! is_int($corps['plafond_jour']) || $corps['plafond_jour'] < 1 || $corps['plafond_jour'] > $dur)) {
                throw ErreurCreation::invalide('validation', 'Le plafond par jour est un entier de 1 à ' . $dur . '.');
            }
            $this->programmation($corps);
            // Valeur effacée à l'écran (null), ou départ immédiat : la date d'avant ne reste pas, la préparation la suivrait.
            foreach (self::CLES_DEPART as $cle) {
                if (($contenu[$cle] ?? null) === null || ($cle === 'debut_le' && ($contenu['depart_immediat'] ?? false) === true)) {
                    unset($contenu[$cle]);
                }
            }
            $passee = DateDepart::motifPassee($contenu);
            if ($passee !== null) {
                throw ErreurCreation::invalide('depart_passe', $passee . ' Rien n\'a été enregistré.');
            }
        }
        // « Exclure ceux qui ont déjà reçu » : rangé hors de `contenu`, là où la matérialisation le lit ; seul « false » est écrit (absent = exclure).
        if ($etape === 1 && array_key_exists('exclure_deja_recus', $corps)) {
            if (! is_bool($corps['exclure_deja_recus'])) {
                throw ErreurCreation::invalide('validation', '« exclure_deja_recus » doit être vrai ou faux.');
            }
            unset($saisie['exclure_deja_recus'], $contenu['exclure_deja_recus']);
            if ($corps['exclure_deja_recus'] === false) {
                $saisie['exclure_deja_recus'] = false;
            }
        }
        if ($etape === 1 && array_key_exists('exclure_campagnes', $corps)) {
            $choisies = $this->campagnesExclues($ws, $id, $corps['exclure_campagnes']);
            unset($saisie['exclure_campagnes'], $contenu['exclure_campagnes']);
            if ($choisies !== []) {
                $saisie['exclure_campagnes'] = $contenu['exclure_campagnes'] = $choisies;
            }
        }
        $saisie['contenu'] = $contenu;
        $saisie['etapes_faites'] = array_values(array_unique([...($saisie['etapes_faites'] ?? []), $etape]));
        sort($saisie['etapes_faites']);
        $saisie['etape_courante'] = $etape;
        $changes['saisie'] = $saisie;
        if ($aValider) {
            if ($version !== (int) $c->version) {
                throw ErreurCreation::conflit('conflit_version', 'Cette campagne a changé depuis que vous l\'avez ouverte : rechargez-la.');
            }
            $version = $this->rouvrir($ws, $c, (string) $auteur);
        }
        try {
            $nouvelle = $this->depot->modifier($ws, $id, $version, $changes);
        } catch (CampagneRefusee $e) {
            throw new ErreurCreation($e->getCode() === 409 ? 'conflit_version' : 'validation', $e->getMessage(), $e->getCode());
        }

        return [$this->presenter($this->lire($ws, $id)), $nouvelle];
    }

    /**
     * « Exclure aussi ceux qui ont reçu » : des campagnes de CET espace, jamais la campagne elle-même ; 20 au plus.
     *
     * @return list<string>
     */
    private function campagnesExclues(string $ws, string $id, mixed $v): array
    {
        $ids = is_array($v) && array_is_list($v) ? $v : null;
        if ($ids === null || array_filter($ids, static fn (mixed $x): bool => ! is_string($x) || ! Str::isUuid($x)) !== []) {
            throw ErreurCreation::invalide('validation', 'Les campagnes à exclure sont une liste de campagnes existantes.');
        }
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        if (count($ids) > ReglesSollicitation::EXCLUES_MAX || count($v) > ReglesSollicitation::EXCLUES_MAX) {
            throw ErreurCreation::invalide('validation', 'On exclut au plus ' . ReglesSollicitation::EXCLUES_MAX . ' campagnes.');
        }
        $connues = $ids === [] ? 0 : WorkspaceContext::run($ws, fn (): int => DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', '<>', $id)->whereIn('id', $ids)->count());
        if ($connues !== count($ids)) {
            throw ErreurCreation::invalide('validation', 'Une campagne à exclure est introuvable : choisissez-la de nouveau dans la liste.');
        }

        return $ids;
    }

    /** « À valider » → « brouillon », journalisé ; les codes déjà envoyés meurent avec (`DepotCampagnes::transitionner`). Rend la nouvelle version. */
    private function rouvrir(string $ws, \stdClass $c, string $auteur): int
    {
        try {
            if (! $this->depot->transitionner($ws, $c->id, 'brouillon', (int) $c->version, $auteur, 'Date de départ passée, étape corrigée : retour au brouillon', "etape:{$c->id}:{$c->version}")) {
                throw ErreurCreation::conflit('conflit_version', 'Cette campagne a changé depuis que vous l\'avez ouverte : rechargez-la.');
            }
        } catch (CampagneRefusee $e) {
            throw new ErreurCreation($e->getCode() === 409 ? 'conflit_version' : 'validation', $e->getMessage(), $e->getCode());
        }

        return (int) $c->version + 1;
    }

    /**
     * Forme `Brouillon` du contrat.
     *
     * @return array<string, mixed>
     */
    public function presenter(\stdClass $c): array
    {
        $saisie = json_decode($c->saisie, true) ?: [];
        $fait = $saisie['etapes_faites'] ?? [];
        $valide = $c->statut === 'programmee'; // « à valider » n'est pas validée : l'écran rouvert annoncerait à tort « Campagne programmée »
        $limite = $c->statut === 'programmee' ? $this->finAnnulation($c) : null;
        $contenu = $saisie['contenu'] ?? [];
        if (isset($contenu['reseau']) && is_array($contenu['reseau'])) {
            $r = $contenu['reseau'];
            $contenu['reseau'] = ['public' => $r['public'], 'criteres' => $r['criteres'] === [] ? (object) [] : $r['criteres'], 'periode' => $r['periode'], 'texte' => $r['texte']]
                // Un brouillon d'avant l'objet n'en porte pas : il se relit tel quel.
                + (isset($r['objet']) ? ['objet' => $r['objet']] : []);
        } else {
            unset($contenu['reseau']);
        }
        if (isset($contenu['repli'])) {
            $contenu['repli'] = (object) $contenu['repli'];
        }
        $contenu['cible'] = $this->cibleAffichee($c, $contenu);
        if ($contenu['cible'] === null) {
            unset($contenu['cible']);
        } else {
            // La COLONNE fait foi : la saisie ne sert qu'à l'écran et n'est jamais relue pour décider (ni ici, ni à la sélection).
            $contenu['cible']['origine'] = $this->origineDesColonnes($c);
            unset($contenu['cible']['reverifier_anciennes']);
        }

        if (($saisie['exclure_deja_recus'] ?? true) === false) {
            $contenu['exclure_deja_recus'] = false;
        }

        return [
            'id' => $c->id, 'nom' => $c->nom, 'version' => (int) $c->version, 'statut' => $c->statut,
            // Brouillon : la dernière étape enregistrée, on rouvre là où l'on était (l'enregistrement est automatique, il ne vaut pas « Continuer »).
            'etape_courante' => ($c->statut === 'brouillon' ? $saisie['etape_courante'] ?? null : null) ?? min(self::ETAPES_MAX, ($fait === [] ? 0 : max($fait)) + 1), 'etapes_faites' => $fait,
            'contenu' => (object) $contenu,
            'mis_a_jour_le' => Carbon::parse($c->maj_le)->toIso8601String(),
            'campagne_id' => $valide ? $c->id : null,
            'annulable_jusqua' => $limite?->toIso8601String(),
        ];
    }

    /**
     * Cible montrée ET contrôlée : celle de la saisie, seulement si la COLONNE (seule lue à l'envoi) désigne la même. Sinon aucune :
     * on ne valide jamais une autre cible que celle affichée.
     *
     * @param  array<string, mixed>  $contenu
     * @return array<string, mixed>|null
     */
    private function cibleAffichee(\stdClass $c, array $contenu): ?array
    {
        $saisie = $contenu['cible'] ?? null;
        $colonne = json_decode((string) $c->cible, true);

        return is_array($saisie) && is_array($colonne) && ($saisie['type'] ?? null) === ($colonne['type'] ?? null)
            && (string) ($saisie['reference'] ?? '') === (string) ($colonne['reference'] ?? '') ? $saisie : null;
    }

    /** Fin de la fenêtre d'annulation (5 minutes après la validation), lue dans le journal. */
    public function finAnnulation(\stdClass $c): ?Carbon
    {
        $le = WorkspaceContext::run($c->workspace_id, fn () => DB::table('envoi_campagnes_journal')->where('campagne_id', $c->id)
            ->where('transition', 'a_valider>programmee')->orderByDesc('id')->value('cree_le'));

        return $le === null ? null : Carbon::parse($le)->addMinutes(ValidationCampagne::ANNULATION_MINUTES);
    }

    /**
     * Brouillon au réseau : forme fermée. Les valeurs des critères sont jugées à l'aperçu et à la validation (saisie en cours).
     *
     * @return array{public: string, criteres: array<mixed>, periode: array<mixed>|null, texte: string, objet?: string}
     */
    private function reseau(mixed $r): array
    {
        $refus = static fn (): ErreurCreation => ErreurCreation::invalide('validation', 'Public au réseau : public (apporteurs ou tout_le_monde), critères du registre, période, objet et texte.');
        if (! is_array($r) || array_diff(array_keys($r), ['public', 'criteres', 'periode', 'texte', 'objet']) !== []) {
            throw $refus();
        }
        $public = $r['public'] ?? null;
        $criteres = $r['criteres'] ?? [];
        $periode = $r['periode'] ?? null;
        $texte = $r['texte'] ?? '';
        $objet = $r['objet'] ?? '';
        if (! is_string($public) || ! isset(self::PUBLICS_RESEAU[$public]) || ! is_array($criteres)
            || array_diff_key($criteres, Criteres::REGISTRE) !== [] || ($periode !== null && ! is_array($periode))
            || ! is_string($texte) || mb_strlen($texte) > 20000 || ! is_string($objet) || mb_strlen($objet) > 300) {
            throw $refus();
        }

        // Borne vide : le cadre l'a changée en null, le contrat et l'écran attendent un texte.
        $periode = $periode === null ? null : array_map(static fn (mixed $v): mixed => $v ?? '', $periode);

        return ['public' => $public, 'criteres' => $criteres, 'periode' => $periode, 'texte' => $texte]
            + (array_key_exists('objet', $r) ? ['objet' => $objet] : []);
    }

    /** @return array<string, mixed> */
    private function cible(mixed $cible): array
    {
        if (! is_array($cible) || ! in_array($cible['type'] ?? null, ['liste', 'audience', 'etiquette', 'carnet', 'tous'], true)
            || ! is_string($cible['reference'] ?? null) || trim($cible['reference']) === '') {
            throw ErreurCreation::invalide('validation', 'La cible a un type connu (liste, segment, étiquette, entreprise, tous) et une référence.');
        }
        // Ancien réglage d'écran, sans effet : toute adresse vue il y a plus de 20 jours est revérifiée d'office (`EcrivainVerdicts`).
        unset($cible['reverifier_anciennes']);
        try {
            ExclusionsLibres::depuisListe($cible['exclusions_libres'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw ErreurCreation::invalide('exclusions_illisibles', $e->getMessage() . ' Rien n\'a été enregistré.');
        }
        if (str_contains(json_encode($cible, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), '@')) {
            throw ErreurCreation::invalide('validation', 'La cible ne contient aucune adresse e-mail : choisissez une liste, un segment ou une étiquette.');
        }
        $cible['libelle'] = is_string($cible['libelle'] ?? null) && trim($cible['libelle']) !== '' ? $cible['libelle'] : $cible['reference'];

        return $cible;
    }

    /**
     * Filtre d'origine de l'étape 1 (`cible.origine`) : null = retrait des DEUX colonnes (permis même porte fermée, c'est un choix du
     * fondateur) ; sinon un objet de clés `reseaux` (colonne `filtre_origine`) et/ou `mots`, `guides` (colonne `filtre_origine_contenu`),
     * forme exacte, ET porte ouverte dans l'espace (sinon refus : ignorer un filtre élargirait la cible). Les deux colonnes sont rendues
     * ensemble pour une SEULE écriture (`version + 1`). La COLONNE fait foi.
     *
     * @return array{0: array<string, list<string>>|null, 1: array{reseaux: list<string>}|null, 2: array{mots?: list<string>, guides?: list<string>}|null} [valeur gardée dans la saisie, colonne réseau, colonne contenu]
     */
    private function filtreOrigine(string $ws, mixed $origine): array
    {
        if ($origine === null) {
            return [null, null, null];
        }
        try {
            if (! is_array($origine) || $origine === [] || array_diff(array_keys($origine), ['reseaux', 'mots', 'guides']) !== []) {
                throw new \InvalidArgumentException('forme');
            }
            $reseaux = array_key_exists('reseaux', $origine) ? FiltreOrigine::depuisColonne(['reseaux' => $origine['reseaux']]) : null;
            $partieContenu = array_intersect_key($origine, array_flip(['mots', 'guides']));
            $contenu = $partieContenu === [] ? null : FiltreOrigineContenu::depuisSaisie($partieContenu);
        } catch (\InvalidArgumentException) {
            throw ErreurCreation::invalide('validation', 'Le filtre d\'origine est {"reseaux": [...], "mots": [...], "guides": [...]} (au moins une clé) : 1 à ' . FiltreOrigine::RESEAUX_MAX . ' éléments par clé (minuscules, chiffres, . _ -).');
        }
        if (! FiltreOrigine::actif($ws)) {
            throw ErreurCreation::invalide('filtre_origine_inactif', 'Le filtre par réseau, mot ou guide d\'origine est inactif dans cet espace : retirez-le ou attendez son ouverture.');
        }
        $colReseaux = $reseaux?->enColonne();
        $colContenu = $contenu?->enColonne();

        return [($colReseaux ?? []) + ($colContenu ?? []), $colReseaux, $colContenu];
    }

    /**
     * `cible.origine` rendu depuis les COLONNES (jamais depuis la saisie) : fusion de `filtre_origine` et `filtre_origine_contenu`, null si aucune.
     *
     * @return array<string, list<string>>|null
     */
    private function origineDesColonnes(\stdClass $c): ?array
    {
        $reseaux = isset($c->filtre_origine) ? json_decode((string) $c->filtre_origine, true) : null;
        $contenu = isset($c->filtre_origine_contenu) ? json_decode((string) $c->filtre_origine_contenu, true) : null;
        $fusion = (is_array($reseaux) ? $reseaux : []) + (is_array($contenu) ? $contenu : []);

        return $fusion === [] ? null : $fusion;
    }

    private function sequence(mixed $sequence): int
    {
        if (! is_array($sequence) || ! array_is_list($sequence) || $sequence === [] || count($sequence) > 3) {
            throw ErreurCreation::invalide('validation', 'La séquence compte 1 à 3 messages (la base n\'en accepte pas plus pour le moment).');
        }
        foreach ($sequence as $i => $e) {
            if (! is_array($e) || ($e['etape'] ?? null) !== $i + 1 || ! is_string($e['message_id'] ?? null)
                || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $e['message_id'])
                || ! is_int($e['delai_jours'] ?? null) || $e['delai_jours'] < 0) {
                throw ErreurCreation::invalide('validation', 'Chaque message de la séquence a son numéro, un message type et un délai en jours.');
            }
            if ($i > 0 && $e['delai_jours'] < 1) {
                throw ErreurCreation::invalide('validation', 'Une relance part au moins 1 jour ouvré après le message précédent. Rien n\'a été enregistré.');
            }
        }

        return count($sequence);
    }

    /**
     * Deux étapes au même texte, tel qu'il partirait : au jour prévu, la seconde serait annulée (`deja_recu`). La phrase à dire, ou null.
     */
    private function relancesIdentiques(string $ws, mixed $sequence): ?string
    {
        $ids = array_map(static fn (mixed $e): string => strtolower(is_array($e) && is_string($e['message_id'] ?? null) ? $e['message_id'] : ''), is_array($sequence) ? array_values($sequence) : []);
        $connus = array_values(array_unique(array_filter($ids, Str::isUuid(...))));
        $textes = $connus === [] ? [] : WorkspaceContext::run($ws, fn () => DB::table('envoi_modeles as m')
            ->join('envoi_modele_versions as v', fn ($j) => $j->on('v.workspace_id', 'm.workspace_id')->on('v.modele_id', 'm.id')->on('v.numero', 'm.version_validee'))
            ->where('m.workspace_id', $ws)->whereIn('m.id', $connus)->get(['m.id', 'v.objet', 'v.corps'])
            ->mapWithKeys(static fn (\stdClass $v): array => [(string) $v->id => Sequenceur::empreinteMessage((string) $v->objet, (string) $v->corps)])->all());
        $vus = [];
        foreach ($ids as $i => $id) {
            $cle = $textes[$id] ?? $id;
            if ($cle !== '' && isset($vus[$cle])) {
                return 'Les messages ' . $vus[$cle] . ' et ' . ($i + 1) . ' de la séquence ont le même texte : une personne ne reçoit jamais deux fois le même message, le second serait annulé. Choisissez un autre message.';
            }
            $vus[$cle] = $i + 1;
        }

        return null;
    }

    /**
     * Valeurs de repli par champ. Une valeur vide arrive à null : elle est gardée vide, comme saisie.
     *
     * @return array<string, string>
     */
    private function repli(mixed $repli): array
    {
        $repli = is_array($repli) ? array_map(static fn (mixed $v): mixed => $v ?? '', $repli) : null;
        if ($repli === null || array_filter($repli, static fn (mixed $v): bool => ! is_string($v)) !== []) {
            throw ErreurCreation::invalide('validation', 'Chaque valeur de repli est un texte.');
        }

        return $repli;
    }

    /** @param array<string, mixed> $c */
    private function programmation(array $c): void
    {
        $ok = (! isset($c['jours']) || (is_array($c['jours']) && array_diff($c['jours'], self::JOURS) === []))
            && (! isset($c['heures']) || (is_array($c['heures']) && preg_match('/^\d{2}:\d{2}$/', (string) ($c['heures']['de'] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string) ($c['heures']['a'] ?? ''))))
            && (! isset($c['depart_immediat']) || is_bool($c['depart_immediat']))
            && (! isset($c['debut_le']) || DateDepart::lire($c['debut_le']) !== null);
        if (! $ok) {
            throw ErreurCreation::invalide('validation', 'Programmation invalide : jours (lun…dim), heures HH:MM, début daté.');
        }
    }

    /**
     * Mesure bornée : échéance GLOBALE de 3 s (total + opposées, contrôlée entre les lots) et plafond de lignes examinées ;
     * trop long ou trop gros = 503 explicite, jamais un chiffre inventé.
     *
     * @param  array<string, mixed>  $cible
     * @param  bool  $siTypeOuvert  dire aussi ce que donnerait le type « entreprises » ouvert, quand il est fermé
     * @return array<string, mixed>
     */
    public function estimer(string $ws, array $cible, ?string $brouillonId = null, bool $siTypeOuvert = true): array
    {
        if ($brouillonId !== null) {
            $debut = $this->maintenant();
            $vraie = $this->estimerJoignables($ws, $cible, $brouillonId, debut: $debut);
            if ($vraie !== null && $siTypeOuvert) {
                $vraie += $this->typeFerme($ws, $cible, $brouillonId, $vraie, $debut);
            }
            if ($vraie !== null) {
                return $vraie;
            }
        }
        if (($incomplet = $this->segmentIncomplet($ws, $cible)) !== null) {
            throw ErreurCreation::conflit('segment_incomplet', $incomplet);
        }
        [$total, $opposees] = $this->mesurer($ws, (string) ($cible['type'] ?? ''), (string) ($cible['reference'] ?? ''));

        // Les autres exclusions ne sont pas évaluées : `exclusions_evaluees` reste faux (booléen global du contrat), jamais un zéro
        // inventé pour elles. Aucun motif par personne n'est rendu.

        return ['total' => $total, 'exclus' => $opposees, 'restant' => max(0, $total - $opposees), 'exclusions' => ['opposition' => $opposees], 'estimation' => true, 'exclusions_evaluees' => false];
    }

    public const EXEMPLES_MAX = 20;

    /** Jugés après la sélection : la personne n'est ni opposée, ni protégée. */
    private const APRES_SELECTION = ['retenus', 'deja_recu', PremierJoignable::INVALIDE, PremierJoignable::RISQUEE, PremierJoignable::A_VERIFIER];

    /** @return list<string> ce dont on peut demander des exemples */
    public static function motifsIllustrables(): array
    {
        return [...self::APRES_SELECTION, ...SelectionDestinataires::MOTIFS];
    }

    /**
     * Au plus 20 fiches retenues, ou écartées pour ce motif : par la MÊME lecture que l'estimation, à la demande, sans rien enregistrer. Les
     * adresses sont masquées sans le droit aux coordonnées, et jamais données pour une fiche écartée par la sélection (elle peut être opposée) ;
     * une fiche supprimée n'est pas nommée.
     *
     * @param  array<string, mixed>  $cible
     * @return list<array{entreprise: string|null, ville: string|null, personne: string|null, adresse: string|null}>
     */
    public function exemples(string $ws, array $cible, string $id, string $motif): array
    {
        $fiches = [];
        $voir = static function (string $m, ?int $entreprise, ?int $contact) use (&$fiches, $motif): void {
            if ($m === $motif && count($fiches) < self::EXEMPLES_MAX) {
                $fiches[] = [$entreprise, $contact];
            }
        };
        if ($this->estimerJoignables($ws, $cible, $id, $voir) === null) {
            throw ErreurCreation::conflit('cible_non_enregistree', 'Enregistrez d\'abord cette cible, puis redemandez les exemples.');
        }

        $sansAdresse = ! in_array($motif, self::APRES_SELECTION, true);

        return WorkspaceContext::run($ws, static function () use ($ws, $fiches, $sansAdresse): array {
            $contacts = DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->whereIn('id', array_filter(array_column($fiches, 1)))
                ->get(['id', 'company_id', 'first_name', 'last_name', 'email'])->keyBy('id');
            $entreprises = DB::table('companies')->where('workspace_id', $ws)->whereNull('deleted_at')
                ->whereIn('id', array_filter([...array_column($fiches, 0), ...$contacts->pluck('company_id')->all()]))->get(['id', 'denomination', 'city_name', 'city', 'email_generic'])->keyBy('id');
            $masquer = MasquageCoordonnees::requis();

            return array_map(static function (array $f) use ($contacts, $entreprises, $masquer, $sansAdresse): array {
                $k = $f[1] === null ? null : $contacts->get($f[1]);
                $e = $entreprises->get($f[0] ?? $k?->company_id);
                $nom = $k === null ? '' : trim(($k->first_name ?? '') . ' ' . ($k->last_name ?? ''));
                $adresse = $sansAdresse ? null : ($f[1] === null ? $e?->email_generic : $k?->email);

                return [
                    'entreprise' => $e?->denomination, 'ville' => $e->city_name ?? $e->city ?? null, 'personne' => $nom === '' ? null : $nom,
                    'adresse' => $adresse === null || trim((string) $adresse) === '' ? null : ($masquer ? MasquageCoordonnees::email((string) $adresse) : (string) $adresse),
                ];
            }, $fiches);
        });
    }

    /**
     * B8-C — « joignables » vrais : la cible demandée est celle enregistrée dans le brouillon ; on lit les lots de la sélection réelle
     * (500 membres, lecture seule, aucun DNS, aucun verdict écrit) jusqu'à la fin, l'échéance globale ou LOTS_MAX lots.
     * Verdicts : lus seulement. Jamais d'extrapolation : `complet` faux = « au moins N sur M examinés ». Null = voie non applicable.
     *
     * @param  array<string, mixed>  $cible
     * @return array<string, mixed>|null
     */
    private function estimerJoignables(string $ws, array $cible, string $id, ?\Closure $voir = null, bool $typeSuppose = false, int|float|null $debut = null): ?array
    {
        $type = (string) ($cible['type'] ?? '');
        $reference = (string) ($cible['reference'] ?? '');
        $c = $this->lire($ws, $id);
        $enregistree = json_decode((string) $c->cible, true);
        $saisie = json_decode((string) $c->saisie, true);
        // Toute cible enregistrée passe par la sélection réelle, « tous » et une fiche seule compris.
        if (! is_array($enregistree)
            || ($enregistree['type'] ?? null) !== $type || (string) ($enregistree['reference'] ?? '') !== $reference) {
            return null;
        }
        $ids = is_array($saisie) && is_array($saisie['contenu'] ?? null) && is_array($saisie['contenu']['cible'] ?? null) ? ($saisie['contenu']['cible']['contact_ids'] ?? null) : null;
        if (is_array($ids) && $ids !== []) {
            return null;
        }

        $echeance = ($debut ?? $this->maintenant()) + self::ECHEANCE_SECONDES * 1_000_000_000;
        $selection = $typeSuppose ? new SelectionDestinataires(typeSuppose: true) : ($this->selection ?? new SelectionDestinataires);
        $somme = array_fill_keys([...SelectionDestinataires::MOTIFS, 'sans_contact_generique_disponible', 'adresse_invalide', 'adresse_risquee', 'adresse_a_verifier', 'deja_recu'], 0);
        $message = FiltresPreparation::exclutDejaRecus($c) ? $this->premierMessage($ws, $c) : null;
        $servies = []; // empreintes retenues, tous lots confondus
        $elements = $this->elementsExclus($saisie);
        $effets = array_fill(0, count($elements), 0);
        $touchees = []; // entreprise => rangs des éléments qui y écartent une adresse, tous lots confondus
        $contactees = []; // entreprises dont au moins une adresse reçoit le message, même au titre d'une autre fiche
        $generales = []; // retenus sur l'adresse générale
        $depart = DateDepart::deCampagne($c);
        $attendront = 0; // retenus dont les 30 jours tombent avant la date de départ : à informer avant leur message
        $total = 0;
        $retenus = 0;
        $apres = 0;
        $complet = false;
        for ($n = 1; $n <= self::LOTS_MAX; $n++) {
            if ($n > 1 && $this->maintenant() > $echeance) {
                break;
            }
            try {
                $lot = $selection->lot($ws, $id, 'entreprises', $apres, SelectionDestinataires::TAILLE_MAX);
            } catch (SelectionRefusee $e) {
                if ($e->motif === 'filtre_origine_inactif') {
                    throw ErreurCreation::conflit('filtre_origine_inactif', 'Le filtre par réseau d\'origine est inactif dans cet espace : retirez-le ou attendez son ouverture.');
                }
                if ($e->motif === 'exclusions_illisibles') {
                    throw ErreurCreation::invalide('exclusions_illisibles', $e->getMessage());
                }
                if (in_array($e->motif, ['segment_incomplet', 'exclusions_incompletes', 'reglage_generique_seul'], true)) {
                    throw ErreurCreation::conflit($e->motif, $e->getMessage());
                }
                if ($e->motif === 'lecture_trop_longue') {
                    throw new ErreurCreation('estimation_trop_longue', 'L\'estimation a pris trop de temps : réessayez ou choisissez une cible plus petite.', 503);
                }
                if ($e->reessayable) {
                    throw new ErreurCreation('estimation_impossible', 'L\'estimation n\'a pas pu être lue : réessayez.', 503);
                }

                return null; // cible introuvable ou non prise en charge : ancienne estimation
            }
            foreach ($lot->compteurs as $cle => $v) {
                if (isset($somme[$cle])) {
                    $somme[$cle] += $v;
                }
            }
            foreach ($lot->effetsExclusions as $i => $ecartees) { // jamais `$n` : c'est le compteur de lots
                if (isset($effets[$i])) { // liste raccourcie entre deux lots : on ne prête pas un effet à un autre élément
                    $effets[$i] += $ecartees;
                }
            }
            foreach ($lot->entreprisesTouchees as $entreprise => $rangs) {
                $touchees[$entreprise] = ($touchees[$entreprise] ?? []) + array_fill_keys($rangs, true);
            }
            $total += $lot->compteurs['membres'];
            if ($voir !== null) {
                foreach ($lot->ecartes as [$motif, $entreprise, $contact]) {
                    $voir($motif, $entreprise, $contact);
                }
            }
            $destinataires = $lot->destinataires;
            if ($message !== null && $destinataires !== []) { // le même contrôle, et dans le même ordre, que la préparation
                try {
                    $gardes = FiltresPreparation::sansDejaRecus($ws, $message, $destinataires);
                } catch (\Throwable $e) {
                    report($e);
                    throw new ErreurCreation('estimation_impossible', 'L\'estimation n\'a pas pu être lue : réessayez.', 503);
                }
                $somme['deja_recu'] += count($destinataires) - count($gardes);
                if ($voir !== null) {
                    foreach (array_udiff($destinataires, $gardes, static fn (Destinataire $a, Destinataire $b): int => (string) $a->cle() <=> (string) $b->cle()) as $d) {
                        $voir('deja_recu', $d->entrepriseId, $d->contactId);
                    }
                }
                $destinataires = $gardes;
            }
            // Mêmes faits, mêmes lectures et même ordre que la préparation (`MaterialisationCampagne::trierParVerdict`), sans nouvelle vérification.
            $refus = FiltresPreparation::motifsConnus($ws, $destinataires);
            [$joignables, $ecartes, $motifs] = PremierJoignable::parmi($destinataires, static fn (): array => $refus);
            foreach ($ecartes as $cle => $v) {
                $somme[$cle] += $v;
            }
            if ($voir !== null) {
                foreach ($motifs as $rang => $motif) {
                    $voir($motif, $destinataires[$rang]->entrepriseId, $destinataires[$rang]->contactId);
                }
            }
            foreach ($joignables as $d) {
                if (isset($servies[$d->empreinte])) { // même adresse dans deux lots : la préparation n'en inscrit qu'une
                    $somme['doublon']++;
                    if ($voir !== null) {
                        $voir('doublon', $d->entrepriseId, $d->contactId);
                    }

                    continue;
                }
                $servies[$d->empreinte] = true;
                if ($d->repliGenerique) {
                    $generales[] = $d;
                }
                if ($voir !== null) {
                    $voir('retenus', $d->entrepriseId, $d->contactId);
                }
                $retenus++;
                $attendront += $depart !== null && $d->informerAvant !== null && $d->informerAvant <= $depart ? 1 : 0;
                $contactees[$d->entrepriseId] = true;
                $contactees += array_fill_keys($lot->entreprisesDoublons[$d->empreinte] ?? [], true); // même adresse, portée aussi par ces fiches
            }
            if ($lot->curseurSuivant === null) {
                $complet = true;
                break;
            }
            $apres = $lot->curseurSuivant;
        }

        // Une adresse exclue n'écarte pas l'entreprise si une autre de ses adresses est retenue : à dire, sinon on la croit écartée.
        $restent = array_fill(0, count($elements), 0);
        foreach (array_intersect_key($touchees, $contactees) as $rangs) {
            foreach (array_keys($rangs) as $rang) {
                if (isset($restent[$rang])) {
                    $restent[$rang]++;
                }
            }
        }

        return ['total' => $total, 'exclus' => $total - $retenus, 'restant' => $retenus, 'exclusions' => $somme, 'estimation' => true, 'exclusions_evaluees' => true, 'complet' => $complet,
            'a_informer' => ['ecartees' => $somme[SelectionDestinataires::INFORMATION_A_DONNER], 'attendront' => $attendront]]
            + ($generales === [] ? [] : ['adresse_generale' => ApercuAdresseGenerale::pour($ws, $generales)])
            + ($elements === [] ? [] : ['exclusions_par_element' => array_map(static fn (string $e, int $n, int $r): array => ['element' => $e, 'ecartees' => $n, 'restent_contactees' => $r], $elements, $effets, $restent)]);
    }

    /**
     * Type « entreprises » FERMÉ et des entreprises ordinaires dans la cible : aucune ne partirait. `si_ouvert` : combien de plus seraient retenues
     * s'il était ouvert, par la MÊME estimation, dans la même échéance ; null si elle n'a pas pu tout relire (jamais un nombre partiel).
     *
     * @param  array<string, mixed>  $cible
     * @param  array<string, mixed>  $reelle
     * @return array{}|array{type_ferme: array{partiraient: int, si_ouvert: int|null}}
     */
    private function typeFerme(string $ws, array $cible, string $id, array $reelle, int|float $debut): array
    {
        if (($reelle['exclusions'][SelectionDestinataires::SEGMENT_FERME] ?? 0) === 0) {
            return [];
        }
        $supposee = null;
        if ($reelle['complet'] && $this->maintenant() - $debut < self::ECHEANCE_SECONDES * 1_000_000_000) {
            try {
                $supposee = $this->estimerJoignables($ws, $cible, $id, typeSuppose: true, debut: $debut);
            } catch (ErreurCreation) {
                // Le nombre supposé manque ; le vrai reste dit.
            }
        }

        return ['type_ferme' => ['partiraient' => 0, 'si_ouvert' => $supposee !== null && $supposee['complet'] ? max(0, (int) $supposee['restant'] - (int) $reelle['restant']) : null]];
    }

    /**
     * Empreinte du premier message tel qu'il partirait : l'étape 1 de la séquence, sinon la version validée choisie au brouillon ; null = pas
     * encore choisi (rien ne peut avoir été « déjà reçu »).
     */
    private function premierMessage(string $ws, \stdClass $c): ?string
    {
        return WorkspaceContext::run($ws, static function () use ($ws, $c): ?string {
            if ($c->sequence_id !== null) {
                $e = DB::selectOne('SELECT sujet, corps FROM envoi_sequence_etapes WHERE workspace_id = ? AND sequence_id = ? AND rang = 1', [$ws, $c->sequence_id]);

                return $e === null ? null : Sequenceur::empreinteMessage((string) $e->sujet, (string) $e->corps);
            }
            $saisie = json_decode((string) $c->saisie, true);
            $id = $saisie['contenu']['sequence'][0]['message_id'] ?? null;
            if (! is_string($id) || ! Str::isUuid($id)) {
                return null;
            }
            $v = DB::selectOne('SELECT v.objet, v.corps FROM envoi_modeles m JOIN envoi_modele_versions v ON v.workspace_id = m.workspace_id AND v.modele_id = m.id AND v.numero = m.version_validee WHERE m.workspace_id = ? AND m.id = ?', [$ws, $id]);

            return $v === null ? null : Sequenceur::empreinteMessage((string) $v->objet, (string) $v->corps);
        });
    }

    /**
     * La phrase à dire quand la cible est un segment en calcul, ou dont le dernier calcul n'est pas allé au bout ; sinon null.
     *
     * @param  array<string, mixed>|null  $cible
     */
    private function segmentIncomplet(string $ws, ?array $cible): ?string
    {
        $ref = (string) ($cible['reference'] ?? '');
        if (($cible['type'] ?? null) !== 'audience' || ! ctype_digit($ref) || strlen($ref) >= 18) {
            return null;
        }

        return WorkspaceContext::run($ws, static fn (): ?string => SuiviCalcul::incomplets($ws, [(int) $ref])[(int) $ref] ?? null);
    }

    /** Des exclusions sont saisies (lisibles ou non). */
    private function aDesExclusions(mixed $saisie): bool
    {
        try {
            return ! ExclusionsLibres::deSaisie($saisie)->vide();
        } catch (\InvalidArgumentException) {
            return true;
        }
    }

    /** @return list<string> éléments de « Exclure aussi », dans l'ordre ; illisibles : aucun (la sélection les refuse aussitôt) */
    private function elementsExclus(mixed $saisie): array
    {
        try {
            return ExclusionsLibres::deSaisie($saisie)->elements();
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    /**
     * Total et opposées lus dans UNE seule transaction (instantané cohérent : exclus ne dépasse jamais total), lecture seule.
     *
     * @return array{0: int, 1: int} [total, opposées]
     */
    private function mesurer(string $ws, string $type, string $reference): array
    {
        $trop = static fn (): ErreurCreation => new ErreurCreation('estimation_trop_longue', 'L\'estimation a pris trop de temps : réessayez ou choisissez une cible plus petite.', 503);
        $echeance = $this->maintenant() + self::ECHEANCE_SECONDES * 1_000_000_000;
        $racine = DB::transactionLevel() === 0;
        try {
            return WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $type, $reference, $echeance, $racine, $trop): array {
                if ($racine) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                }
                DB::statement("SET LOCAL statement_timeout = '3000'");
                $total = $this->compterDansTransaction($ws, $type, $reference);
                $opposees = $this->compterOpposees($ws, $type, $reference, $echeance, $trop);

                return [$total, min($opposees, $total)];
            }));
        } catch (QueryException $e) {
            if ($e->getCode() === '57014') {
                throw $trop();
            }
            throw $e;
        }
    }

    private function maintenant(): int|float
    {
        return $this->horloge === null ? hrtime(true) : ($this->horloge)();
    }

    /**
     * Nombre de membres de la cible dont l'adresse (ou le SIREN) est opposée, lues par lots sur la clé réelle de la table
     * parcourue (jamais companies.id, jamais N+1). Échéance globale contrôlée entre les lots ; plafond de lignes examinées.
     * Lecture seule ; mêmes filtres d'espace que `compter`. Audience et étiquette : adresse nominative du contact (s'il y en a un)
     * ET adresse générique de l'entreprise ET SIREN ; un membre est exclu si l'une d'elles est opposée.
     */
    private function compterOpposees(string $ws, string $type, string $reference, int|float $echeance, \Closure $trop): int
    {
        $numerique = ctype_digit($reference) && strlen($reference) < 18;
        $colonneCle = 'm.id';
        $requete = match (true) {
            $type === 'liste' && $numerique => DB::table('listes_manuelles_membres as m')
                ->leftJoin('contacts', 'contacts.id', '=', 'm.contact_id')
                ->leftJoin('companies', 'companies.id', '=', DB::raw('CASE WHEN m.company_id IS NOT NULL THEN m.company_id ELSE contacts.company_id END'))
                ->where('m.workspace_id', $ws)->where('m.liste_id', (int) $reference)->whereNull('m.retire_le')
                ->select(['m.id as cle', DB::raw('COALESCE(contacts.email, companies.email_generic) as email'), DB::raw('NULL as email2'), 'companies.siren as siren']),
            $type === 'audience' && $numerique => DB::table('audience_members as m')->join('companies', 'companies.id', '=', 'm.company_id')
                ->leftJoin('contacts', fn ($j) => $j->on('contacts.id', '=', 'm.contact_id')->where('contacts.workspace_id', '=', $ws))
                ->where('m.workspace_id', $ws)->where('m.audience_id', (int) $reference)
                ->select(['m.id as cle', 'contacts.email as email', 'companies.email_generic as email2', 'companies.siren as siren']),
            $type === 'etiquette' => $this->requeteEtiquette($ws, $reference),
            $type === 'carnet' && $numerique => DB::table('companies')->where('workspace_id', $ws)->where('id', (int) $reference)
                ->select(['id as cle', 'email_generic as email', DB::raw('NULL as email2'), 'siren as siren']), // G4-ENVOI : une opposition survit à la corbeille, cette lecture ignore deleted_at volontairement
            // V2-36a : « tous » = fiches de l'espace hors corbeille (même périmètre que le comptage), adresse générique + SIREN
            $type === 'tous' => DB::table('companies')->where('workspace_id', $ws)->whereNull('deleted_at')
                ->select(['id as cle', 'email_generic as email', DB::raw('NULL as email2'), 'siren as siren']),
            default => null,
        };
        if ($requete === null) {
            return 0;
        }
        if ($type === 'etiquette') {
            $colonneCle = 'company_tag.company_id';
        } elseif ($type === 'carnet' || $type === 'tous') {
            $colonneCle = 'id';
        }

        $n = 0;
        $examinees = 0;
        $requete->chunkById(1000, function ($lignes) use ($ws, &$n, &$examinees, $echeance, $trop): bool {
            if ($this->maintenant() > $echeance) {
                throw $trop();
            }
            $examinees += count($lignes);
            if ($examinees > $this->lignesMax) {
                throw $trop();
            }
            $paquet = [];
            foreach ($lignes as $i => $l) {
                $paquet['a' . $i] = ['email' => $l->email, 'siren' => $l->siren];
                if ($l->email2 !== null) {
                    $paquet['b' . $i] = ['email' => $l->email2, 'siren' => null];
                }
            }
            $statuts = (new StatutOpposition)->pourLignes($ws, $paquet);
            foreach ($lignes as $i => $l) {
                if (($statuts['a' . $i]['opposee'] ?? false) || ($statuts['b' . $i]['opposee'] ?? false)) {
                    $n++;
                }
            }

            return true;
        }, $colonneCle, 'cle');

        return $n;
    }

    /** Étiquette : on résout d'abord l'étiquette de l'espace, puis on parcourt `company_tag` sur sa clé (company_id). */
    private function requeteEtiquette(string $ws, string $slug): ?Builder
    {
        $tag = DB::table('tags')->where('workspace_id', $ws)->where('slug', $slug)->value('id');
        if ($tag === null) {
            return null;
        }

        return DB::table('company_tag')->join('companies', 'companies.id', '=', 'company_tag.company_id')
            ->where('company_tag.tag_id', $tag)
            ->select(['company_tag.company_id as cle', DB::raw('NULL as email'), 'companies.email_generic as email2', 'companies.siren as siren']);
    }

    /**
     * Identifiants passés explicitement dans la cible (`contact_ids`, ou le carnet visé) : un seul opposé ⇒ 422 `adresse_opposee`.
     * Le refus ne dit ni lequel ni pourquoi. Les identifiants d'un autre espace sont ignorés (cloisonnement).
     *
     * @param  array<string, mixed>  $cible
     */
    private function refuserOpposes(string $ws, array $cible): void
    {
        $ids = $cible['contact_ids'] ?? [];
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 500 || array_filter($ids, static fn ($i): bool => ! is_int($i) || $i < 1) !== []) {
            throw ErreurCreation::invalide('validation', 'contact_ids est une liste de 500 identifiants entiers au plus.');
        }
        $lignes = [];
        $trouves = 0;
        $absente = false;
        WorkspaceContext::run($ws, function () use ($ws, $ids, $cible, &$lignes, &$trouves, &$absente): void {
            if ($ids !== []) {
                foreach (DB::table('contacts')->leftJoin('companies', 'companies.id', '=', 'contacts.company_id')->where('contacts.workspace_id', $ws)
                    ->whereIn('contacts.id', $ids)->get(['contacts.id', 'contacts.email', 'companies.siren']) as $c) {
                    $lignes['c' . $c->id] = ['email' => $c->email, 'siren' => $c->siren];
                    $trouves++;
                }
            }
            $ref = (string) ($cible['reference'] ?? '');
            if (($cible['type'] ?? null) === 'carnet' && ctype_digit($ref) && strlen($ref) < 18) {
                // G4-ENVOI : une opposition survit à la corbeille, ces deux lectures ignorent deleted_at volontairement
                $e = DB::table('companies')->where('workspace_id', $ws)->where('id', (int) $ref)->first(['siren', 'email_generic']);
                if ($e === null) {
                    $absente = true;
                } else {
                    $lignes['carnet'] = ['email' => $e->email_generic, 'siren' => $e->siren];
                }
            }
        });
        // Un identifiant inexistant ou d'un autre espace : même refus, sans dire lequel (cloisonnement).
        if ($absente || $trouves !== count(array_unique($ids))) {
            throw ErreurCreation::invalide('validation', 'contact_ids ou la fiche choisie contient un identifiant inconnu.');
        }
        if ($lignes === []) {
            return;
        }
        if (array_filter((new StatutOpposition)->pourLignes($ws, $lignes), static fn (array $s): bool => $s['opposee']) !== []) {
            throw ErreurCreation::invalide('adresse_opposee', 'Une adresse choisie est opposée : elle ne peut pas être sélectionnée pour un envoi.');
        }
    }

    public function compter(string $ws, string $type, string $reference): int
    {
        return WorkspaceContext::run($ws, fn (): int => DB::transaction(function () use ($ws, $type, $reference): int {
            DB::statement("SET LOCAL statement_timeout = '3000'");

            return $this->compterDansTransaction($ws, $type, $reference);
        }));
    }

    /** Pour l'écran des cibles seulement : null (jamais zéro) quand le nombre n'a pas pu être compté à temps. Toute autre erreur est levée. */
    private function compterSiPossible(string $ws, string $type, string $reference, int|float $echeance): ?int
    {
        if ($this->maintenant() > $echeance) {
            return null;
        }
        try {
            return $this->compter($ws, $type, $reference);
        } catch (QueryException $e) {
            return $e->getCode() === '57014' ? null : throw $e;
        }
    }

    /** À appeler dans une transaction déjà ouverte (et un contexte d'espace posé). */
    private function compterDansTransaction(string $ws, string $type, string $reference): int
    {
        $numerique = ctype_digit($reference) && strlen($reference) < 18;

        return match (true) {
            $type === 'liste' && $numerique => DB::table('listes_manuelles_membres')->where('workspace_id', $ws)->where('liste_id', (int) $reference)->whereNull('retire_le')->count(),
            $type === 'audience' && $numerique => DB::table('audience_members')->where('workspace_id', $ws)->where('audience_id', (int) $reference)->count(),
            // L'étiquette d'abord, puis ses fiches par son identifiant : sans jointure, une étiquette très répandue se compte par l'index.
            $type === 'etiquette' => ($tag = DB::table('tags')->where('workspace_id', $ws)->where('slug', $reference)->value('id')) === null ? 0 : DB::table('company_tag')->where('tag_id', $tag)->count(),
            $type === 'carnet' && $numerique => DB::table('companies')->where('workspace_id', $ws)->where('id', (int) $reference)->count(),
            $type === 'tous' => DB::table('companies')->where('workspace_id', $ws)->whereNull('deleted_at')->count(),
            default => 0,
        };
    }

    /**
     * Les 7 contrôles (et, s'il y a lieu, départ, « Exclure aussi », filtre d'origine et textes trop proches). Un contrôle non évalué ici est « attention », jamais « ok » : le constat peut freiner, jamais libérer.
     *
     * @param  array{version: int, total: int, opposes: int|null, exclusions: array{string, string}|null, retenus: int|null, aucun_sur: int|null, complet: bool, refus?: string|null}|null  $mesure  lue avant (`mesurerCible`) ; null = lue ici
     * @return array{controles: list<array<string, string|null>>, bloquants: int}
     */
    public function controles(string $ws, \stdClass $c, ?array $mesure = null): array
    {
        if ($mesure !== null && $mesure['version'] !== (int) $c->version) {
            throw new \LogicException('mesure d\'une autre version de la campagne');
        }
        $lue = $mesure ?? $this->mesurerCible($ws, $c);
        ['total' => $total, 'opposes' => $opposes, 'exclusions' => $exclusions, 'retenus' => $retenus, 'aucun_sur' => $aucunSur, 'complet' => $complet] = $lue;
        $refus = $lue['refus'] ?? null;
        $contenu = (json_decode($c->saisie, true) ?: [])['contenu'] ?? [];
        $c7 = static fn (string $code, string $libelle, string $etat, ?string $detail = null): array => compact('code', 'libelle', 'etat', 'detail');
        $nonEvalue = 'Contrôle fait par la porte d\'envoi au moment du départ ; non évalué à la création.';

        // Lecture partielle qui ne garde personne : la suite n'est pas lue, ce n'est donc pas « vide ».
        $incomplet = $this->segmentIncomplet($ws, $this->cibleAffichee($c, $contenu));
        $restant = $retenus ?? ($aucunSur !== null ? $total : $total - ($opposes ?? 0));
        $idsBoites = trim((string) $c->boites, '{}') === '' ? [] : explode(',', trim((string) $c->boites, '{}'));
        $boites = $this->boitesChoisies($ws, $idsBoites);
        $plafond = $contenu['plafond_jour'] ?? null;
        // Des boîtes d'un même domaine : la capacité est le quota de ce domaine aujourd'hui, lu comme la porte le lit.
        $quota = app(BorneDomaine::class)->pour($ws, (string) $c->boites, now()->toDateTimeImmutable())['quota'] ?? null;
        // Le même plafond du jour que l'étape 3 (boîtes et domaine en chauffe, espace) : un seul nombre dans tout l'assistant.
        $quota = $quota === null ? null : (app(BorneDomaine::class)->rythme($ws, $idsBoites, now()->toDateTimeImmutable(), 1)['par_jour'] ?? $quota);
        $capacite = $quota ?? array_sum(array_column($boites['trouvees'], 'limite_jour'));
        $phraseQuota = $quota === null ? '' : ' Ce domaine peut expédier ' . $quota . ' messages par jour aujourd\'hui.';

        $liste = [
            $c7('cible_non_vide', 'La cible contient des personnes', match (true) {
                $refus !== null, $restant <= 0 => 'bloquant',
                $incomplet !== null => 'attention', // nombre provisoire : la préparation attendra un segment complet
                $aucunSur !== null => 'attention', // la suite de la cible n'a pas été lue : ni un « ok », ni un refus
                default => 'ok',
            }, match (true) {
                $refus !== null => $refus,
                $incomplet !== null => $incomplet,
                $restant > 0 && $aucunSur !== null && $exclusions !== null => 'Aucune des ' . $aucunSur . ' premières personnes examinées ne reste après « Exclure aussi » et les retraits d\'office. La suite de la cible n\'a pas été examinée : vérifiez vos exclusions, l\'envoi pourrait ne toucher personne.',
                $restant > 0 && $aucunSur !== null => 'Aucune des ' . $aucunSur . ' premières personnes examinées n\'est joignable. La suite de la cible n\'a pas été examinée : l\'envoi pourrait ne toucher personne.',
                $restant > 0 => null,
                isset($contenu['reseau']) => 'Campagne adressée au réseau : elle ne se valide pas ici. La partie apporteurs se valide à l\'étape 1, au journal du réseau.',
                $retenus !== null && $exclusions !== null => 'Il ne reste personne après « Exclure aussi » et les retraits d\'office : allégez vos exclusions ou élargissez la cible.',
                $retenus !== null && $total > 0 => 'Personne n\'est joignable dans cette cible, comme l\'étape 1 l\'indique : choisissez-en une autre.',
                default => 'Choisissez une cible qui n\'est pas vide (les personnes opposées ne comptent pas).',
            }),
            match (true) {
                $opposes === null || $total === 0 => $c7('opposition_retiree', 'Les oppositions sont retirées', 'attention', $nonEvalue),
                $opposes === 0 && $complet => $c7('opposition_retiree', 'Les oppositions sont retirées', 'ok'),
                default => $c7('opposition_retiree', 'Les oppositions sont retirées', 'attention', $opposes . ($opposes > 1 ? ' personnes opposées' : ' personne opposée')
                    . ($complet ? ' dans la cible' : ' parmi les ' . $total . ' premières examinées ; la suite est vérifiée à la préparation')
                    . ($opposes === 0 ? '.' : ($opposes > 1 ? ' : elles sont écartées de l\'envoi.' : ' : elle est écartée de l\'envoi.'))),
            },
            $c7('lien_desinscription', 'Lien de désinscription présent', 'attention', $nonEvalue),
            $c7('identite_expediteur', 'Identité de l\'expéditeur', ...$this->controleIdentite($ws)),
            $c7('boites_pretes', 'Boîtes d\'envoi prêtes', ...$this->controleBoites($ws, $idsBoites, $boites)),
            $c7('domaines_sains', 'Domaines sains', 'attention', (isset($contenu['reseau']) ? null : $this->domaineTropJeune($ws, $idsBoites, $boites['trouvees'])) ?? $nonEvalue),
            $c7(
                'plafond_respecte',
                'Plafond journalier respecté',
                $plafond === null ? 'attention' : ($plafond <= $capacite ? 'ok' : 'bloquant'),
                match (true) {
                    $plafond === null => 'Aucun plafond saisi.' . $phraseQuota,
                    $plafond <= $capacite => null,
                    default => 'Le plafond dépasse la capacité des boîtes choisies.' . $phraseQuota,
                },
            ),
        ];

        // Programmée sans date : la préparation partirait aussitôt, alors que l'écran n'affiche aucun départ.
        if (($contenu['depart_immediat'] ?? null) === false && ! isset($contenu['debut_le'])) {
            $liste[] = $c7('depart_a_choisir', 'Jour de départ', 'bloquant', 'Choisissez le jour de départ, ou le départ au clic sur « Lancer ».');
        }
        $passee = DateDepart::motifPassee($contenu);
        if ($passee !== null) {
            $liste[] = $c7('depart_passe', 'Date de départ', 'bloquant', $passee);
        }
        if ($exclusions !== null) {
            $liste[] = $c7('exclusions_saisies', 'Vos exclusions (« Exclure aussi »)', ...$exclusions);
        }
        array_push($liste, ...$this->controlesFiltreOrigine($ws, $c, $c7));
        $identiques = $this->relancesIdentiques($ws, $contenu['sequence'] ?? []); // brouillon d'avant la règle, ou message modifié depuis
        if ($identiques !== null) {
            $liste[] = $c7('relance_identique', 'Relances différentes du premier message', 'bloquant', $identiques);
        }
        $champs = $this->champsACorriger($ws, $contenu['sequence'] ?? []);
        if ($champs !== []) {
            $liste[] = $c7('champs_a_corriger', 'Champs des messages', 'bloquant', implode(' ', $champs));
        }
        // À l'affichage seulement : demande de code et validation (mesure fournie, sous le verrou de l'espace) ne lisent que les « bloquants ».
        $proches = $mesure === null ? $this->textesProches($ws, $c) : null;
        if ($proches !== null) {
            $liste[] = $c7('textes_proches', 'Texte différent de vos autres campagnes', 'attention', $proches); // jamais « bloquant » (lot P-C)
        }

        return ['controles' => $liste, 'bloquants' => count(array_filter($liste, static fn (array $x): bool => $x['etat'] === 'bloquant'))];
    }

    /**
     * « bloquant » : sans identité complète, `SourceExpeditionDb` ne laisse rien partir ; le dire avant la validation, pas au départ.
     *
     * @return array{string, string|null}
     */
    private function controleIdentite(string $ws): array
    {
        $identite = app(DepotReglages::class)->identite($ws);
        $manque = array_values(array_filter(SourceExpeditionDb::CHAMPS_OBLIGATOIRES, static fn (string $champ): bool => trim((string) $identite[$champ]) === '', ARRAY_FILTER_USE_KEY));

        return $manque === [] ? ['ok', null] : ['bloquant', 'Il manque ' . implode(', ', $manque) . ' : rien ne partira tant que la page « Identité de l\'expéditeur » n\'est pas complétée.'];
    }

    /** Une simple alerte ne fait jamais échouer l'écran : toute panne devient une phrase prudente. Transaction à part : une erreur SQL n'annule qu'elle. */
    private function textesProches(string $ws, \stdClass $c): ?string
    {
        try {
            return WorkspaceContext::run($ws, static fn (): ?string => DB::transaction(static fn (): ?string => app(TextesProches::class)->detail($ws, $c)));
        } catch (\Throwable $e) {
            report($e);

            return 'Comparaison impossible pour le moment : vérifiez vous-même que ce texte est différent de celui de vos autres campagnes. Cela n\'empêche pas l\'envoi.';
        }
    }

    /**
     * Champs mal écrits des messages choisis (objet, version B, texte), relus tels qu'ils partiraient : un message enregistré avant la règle est vu ici.
     *
     * @return list<string>
     */
    private function champsACorriger(string $ws, mixed $sequence): array
    {
        $etapes = array_filter(is_array($sequence) ? $sequence : [], static fn (mixed $e): bool => is_array($e) && Str::isUuid($e['message_id'] ?? null));
        $textes = array_filter(array_column($etapes, 'objet_b'), is_string(...));
        $ids = array_column($etapes, 'message_id');
        foreach ($ids === [] ? [] : WorkspaceContext::run($ws, fn () => DB::table('envoi_modeles as m')
            ->join('envoi_modele_versions as v', fn ($j) => $j->on('v.workspace_id', 'm.workspace_id')->on('v.modele_id', 'm.id')->on('v.numero', 'm.version_validee'))
            ->where('m.workspace_id', $ws)->whereIn('m.id', $ids)->orderBy('m.id')->get(['v.objet', 'v.corps'])->all()) as $v) {
            array_push($textes, (string) $v->objet, (string) $v->corps);
        }

        return VariablesMessage::refus(...array_values($textes));
    }

    /**
     * La partie LONGUE des contrôles : lecture de la cible (jusqu'à 3 s). Elle ne dépend que du contenu de la
     * campagne, désigné par sa version : elle se lit donc AVANT le verrou de l'espace, qui n'a jamais figé ni les listes ni les oppositions.
     *
     * @return array{version: int, total: int, opposes: int|null, exclusions: array{string, string}|null, retenus: int|null, aucun_sur: int|null, complet: bool, refus?: string|null} `opposes` null = non évalué (trop long) ; `aucun_sur` = nombre de membres examinés quand la lecture s'est arrêtée sans en garder un seul
     */
    public function mesurerCible(string $ws, \stdClass $c): array
    {
        $contenu = (json_decode($c->saisie, true) ?: [])['contenu'] ?? [];
        $cible = $this->cibleAffichee($c, $contenu);
        $mesure = ['version' => (int) $c->version, 'total' => 0, 'opposes' => null, 'exclusions' => null, 'retenus' => null, 'aucun_sur' => null, 'complet' => true, 'refus' => null];
        if ($cible === null) {
            return $mesure;
        }
        $refus = null;
        try {
            // La MÊME estimation que l'étape 1 : un seul nombre d'opposés, un seul nombre de joignables dans tout l'assistant.
            $e = $this->estimer($ws, $cible, $c->id, false);
        } catch (ErreurCreation $x) {
            $refus = $x;
            $e = null;
            $mesure['refus'] = $x->erreur === 'reglage_generique_seul' ? $x->getMessage() : null; // la préparation refuserait : à dire avant de programmer
        }
        $evaluee = $e !== null && $e['exclusions_evaluees'] ? $e : null;
        if ($e === null) {
            $mesure['total'] = $this->compter($ws, $cible['type'], $cible['reference']);
        } else {
            $mesure['total'] = (int) $e['total'];
            $mesure['opposes'] = (int) $e['exclusions']['opposition'];
        }
        if ($evaluee !== null) {
            $mesure['complet'] = (bool) $evaluee['complet'];
            $mesure['retenus'] = $evaluee['complet'] ? (int) $evaluee['restant'] : null;
            $mesure['aucun_sur'] = ! $evaluee['complet'] && (int) $evaluee['restant'] === 0 ? (int) $evaluee['total'] : null;
        }
        if ($this->aDesExclusions(json_decode((string) $c->saisie, true))) {
            $mesure['exclusions'] = $refus?->erreur === 'exclusions_illisibles' ? ['bloquant', $refus->getMessage()] : $this->controleExclusions($evaluee);
        }

        return $mesure;
    }

    /**
     * État et détail du contrôle « Exclure aussi », d'après l'estimation de la sélection réelle ; null = non mesuré.
     *
     * @param  array<string, mixed>|null  $e
     * @return array{string, string}
     */
    private function controleExclusions(?array $e): array
    {
        if ($e === null) {
            return ['attention', 'Effet non mesuré ici ; vos exclusions s\'appliquent à la préparation de l\'envoi.'];
        }
        $n = (int) $e['exclusions']['saisies'];
        $sur = $e['complet'] ? '' : ' parmi les ' . $e['total'] . ' premières examinées';

        // Élément par élément : un seul sans effet, ou une entreprise encore contactée par une autre adresse, suffit à avertir.
        $parElement = $e['exclusions_par_element'] ?? [];
        $detail = implode(' ', array_map(static fn (array $x): string => $x['ecartees'] > 0
            ? '« ' . $x['element'] . ' » : ' . $x['ecartees'] . ($x['restent_contactees'] > 0 ? ', mais ' . $x['restent_contactees'] . ' entreprise(s) reste(nt) contactée(s) par une autre adresse que celle exclue' : '') . '.'
            : '« ' . $x['element'] . ' » n\'écarte personne : vérifiez son écriture.', $parElement));
        $sansEffet = in_array(0, array_column($parElement, 'ecartees'), true);
        $autreAdresse = array_sum(array_column($parElement, 'restent_contactees')) > 0;
        $resume = match (true) {
            $n > 0 => $n . ' personne(s) écartée(s) de plus',
            $autreAdresse => 'Des adresses sont écartées, mais aucune entreprise ne l\'est en entier',
            default => 'Personne de plus n\'est écarté',
        };

        return [$sansEffet || $autreAdresse ? 'attention' : 'ok', $resume . $sur . '. ' . $detail];
    }

    /**
     * Éléments « filtre par réseau » : AUCUN sans filtre. Filtre actif = ok ; inactif ou illisible = bloquant (la campagne ne partirait pas :
     * mieux vaut le dire avant). L'estimation ignore le filtre : toujours signalé.
     *
     * @param  \Closure(string, string, string, ?string=): array<string, string|null>  $c7
     * @return list<array<string, string|null>>
     */
    private function controlesFiltreOrigine(string $ws, \stdClass $c, \Closure $c7): array
    {
        $brut = $c->filtre_origine ?? null;
        $brutContenu = $c->filtre_origine_contenu ?? null;
        if ($brut === null && $brutContenu === null) {
            return [];
        }
        // Les DEUX colonnes sont couvertes : une forme illisible ou la porte fermée = bloquant (jamais ignoré).
        $parties = [];
        $filtre = null;
        $filtreContenu = null;
        try {
            $filtre = FiltreOrigine::depuisColonne($brut);
            $filtreContenu = FiltreOrigineContenu::depuisColonne($brutContenu);
            $actif = FiltreOrigine::actif($ws);
            if ($filtre !== null) {
                $parties[] = 'réseau ' . implode(', ', $filtre->reseaux);
            }
            foreach (['mots' => 'mot', 'guides' => 'guide'] as $cle => $nom) {
                if ($filtreContenu?->{$cle} !== null) {
                    $parties[] = $nom . ' ' . implode(', ', $filtreContenu->{$cle});
                }
            }
        } catch (\InvalidArgumentException) {
            $actif = false;
        }

        return [
            $actif && $parties !== []
                ? $c7('filtre_origine', 'Filtre par réseau d\'origine', 'ok', $filtreContenu === null ? 'Filtre par réseau : ' . implode(', ', $filtre->reseaux ?? []) : 'Filtre : ' . implode(' ; ', $parties))
                : $c7('filtre_origine', 'Filtre par réseau d\'origine', 'bloquant', 'Le filtre d\'origine est inactif : retirez-le ou attendez son ouverture'),
            $c7('filtre_origine_estimation', 'Estimation et filtre par réseau', 'attention', 'L\'estimation affichée ne tient pas compte du filtre ; le compte exact (hors réseau) apparaît à la préparation de l\'envoi'),
        ];
    }

    /**
     * Sans boîte choisie : le séquenceur prend lui-même une boîte active du premier domaine prêt de l'espace. Il en faut donc une, sinon rien ne pourrait partir. Ce contrôle n'ouvre aucun envoi :
     * la porte (`ENVOI_REEL_ACTIF`, feu vert, pauses, chauffe) reste seule juge. Une boîte CHOISIE garde toutes ses règles,
     * et les boîtes choisies sont d'un seul domaine de prospection non réservé aux clients (P-B).
     *
     * @param  list<string>  $ids
     * @param  array{trouvees: list<array<string, mixed>>, manquantes: int, actives: bool}  $boites
     * @return array{string, string|null} [état, détail]
     */
    private function controleBoites(string $ws, array $ids, array $boites): array
    {
        if ($ids !== []) {
            if ($boites['manquantes'] > 0 || ! $boites['actives']) {
                return ['bloquant', 'Une boîte choisie est introuvable ou en pause.'];
            }
            $refus = WorkspaceContext::run($ws, fn (): ?string => SourceExpeditionDb::refusDesBoites($ids, SourceExpeditionDb::faitsDesBoites($ws)));

            return $refus === null ? ['ok', null] : ['bloquant', RaisonBlocage::messagePreparation($refus)];
        }
        $n = (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('etat', 'active')->count());

        return $n === 0
            ? ['bloquant', 'Aucune boîte active dans cet espace : ajoutez une boîte ou reprenez celle qui est en pause, dans « Boîtes d\'envoi ».']
            : ['attention', 'Aucune boîte choisie : au moment du départ, l\'envoi prendra une boîte active de cet espace (' . $n . ($n > 1 ? ' boîtes actives' : ' boîte active') . ' aujourd\'hui).'];
    }

    /**
     * @param  list<string>  $ids
     * @return array{trouvees: list<array<string, mixed>>, manquantes: int, actives: bool}
     */
    private function boitesChoisies(string $ws, array $ids): array
    {
        $lignes = $ids === [] ? [] : WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->whereIn('id', $ids)->get(['id', 'etat', 'limite_jour', 'adresse'])->map(fn ($b) => (array) $b)->all());

        return ['trouvees' => array_values($lignes), 'manquantes' => count($ids) - count($lignes), 'actives' => array_filter($lignes, fn ($b) => $b['etat'] !== 'active') === []];
    }

    /**
     * Domaine(s) de départ encore trop jeunes pour la porte d'envoi ({@see EnvoiAutorise::DOMAINE_AGE_MIN_JOURS}), avec la date où ils
     * seront prêts ; null = rien à signaler. Domaines jugés : ceux des boîtes choisies, sinon celui qui expédierait (le premier prêt).
     *
     * @param  list<string>  $idsBoites
     * @param  list<array<string, mixed>>  $boites  les boîtes choisies trouvées
     */
    private function domaineTropJeune(string $ws, array $idsBoites, array $boites): ?string
    {
        $noms = $idsBoites === []
            ? array_slice(app(SourceExpeditionDb::class)->domainesPrets($ws, 'prospection'), 0, 1)
            : array_map(static fn (array $b): string => Str::afterLast((string) $b['adresse'], '@'), $boites);
        $noms = array_values(array_unique(array_map('mb_strtolower', $noms)));
        $domaines = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->whereIn('nom', $noms)->orderBy('nom')->get(['nom', 'achete_le']));
        $phrases = [];
        foreach ($domaines as $d) {
            // Même compte que la porte : jours CALENDAIRES de Paris depuis l'ajout au CRM.
            $pret = Carbon::parse((string) $d->achete_le, 'Europe/Paris')->startOfDay()->addDays(EnvoiAutorise::DOMAINE_AGE_MIN_JOURS);
            if (Carbon::now('Europe/Paris') < $pret) {
                $phrases[] = 'Le domaine ' . $d->nom . ' est trop jeune : il sera prêt le ' . $pret->format('d/m/Y') . ', ' . EnvoiAutorise::DOMAINE_AGE_MIN_JOURS . ' jours après son ajout au CRM. D\'ici là, les messages attendent.';
            }
        }

        return $phrases === [] ? null : implode(' ', $phrases);
    }

    /**
     * Membres par étiquette : UN comptage groupé, le même que la page Étiquettes, gardé en mémoire et refait après la
     * réponse. Compter une par une laissait sans nombre toutes les étiquettes au-delà du temps accordé, à chaque affichage.
     *
     * @return array{valeurs: array<int, int>|null, ancien: bool} `valeurs` nul : pas encore compté (jamais zéro)
     */
    private function comptesEtiquettes(string $ws): array
    {
        $lu = ChiffreLent::lireDate(TagsController::cleComptes($ws), $ws, TagsController::COMPTES_FRAIS_S, TagsController::calculComptes($ws));
        $valeurs = is_array($lu['valeur']) && is_array($lu['valeur']['comptes'] ?? null) ? $lu['valeur']['comptes'] : null;

        return ['valeurs' => $valeurs === null ? null : array_map('intval', $valeurs), 'ancien' => $valeurs !== null && $lu['a_relire']];
    }

    /**
     * Parmi des étiquettes absentes du comptage (donc vides quand il a été fait), celles qui ont des fiches aujourd'hui.
     *
     * @param  list<mixed>  $ids
     * @return list<int>
     */
    private function rempliesDepuis(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(DB::table('tags')->whereIn('id', $ids)
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('company_tag')->whereColumn('company_tag.tag_id', 'tags.id'))
            ->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    /**
     * 50 cibles au plus par type, plus celles déjà choisies (`$audience`, `$etiquette`), toujours proposées en tête.
     * `$type` : ne lire qu'un type (recherche à l'écran).
     *
     * @return list<array<string, mixed>>
     */
    public function cibles(string $ws, ?string $recherche, ?string $entreprise, ?string $audience = null, ?string $etiquette = null, ?string $type = null): array
    {
        $veut = static fn (string $t): bool => $type === null || $type === $t;
        // Avant la transaction des cibles : un comptage coupé par le délai ne doit pas l'emporter.
        $comptes = $veut('etiquette') ? $this->comptesEtiquettes($ws) : ['valeurs' => null, 'ancien' => false];

        return WorkspaceContext::run($ws, function () use ($ws, $recherche, $entreprise, $audience, $etiquette, $veut, $comptes): array {
            $sortie = [];
            $echeance = $this->maintenant() + self::CIBLES_SECONDES * 1_000_000_000;
            // Sans recherche, les 50 premières par nom ; avec, on lit tout l'espace et on compare sans accents.
            $trouver = static function (Builder $q, string $col, array $colonnes) use ($recherche): Collection {
                $q->orderBy($col)->orderBy('id');
                if ($recherche === null || trim($recherche) === '') {
                    return $q->limit(50)->get($colonnes);
                }

                return $q->get($colonnes)->filter(static fn (\stdClass $l): bool => RechercheCibles::correspond($recherche, (string) $l->{$col}))->take(50)->values();
            };
            if ($veut('audience')) {
                // B8-D : l'audience demandée (chiffres seulement) est TOUJOURS proposée, en tête, même hors des 50 premières par nom ;
                // hors espace, supprimée ou inactive : ignorée sans erreur (aucun oracle d'existence entre espaces).
                $demandee = null;
                if ($audience !== null && ctype_digit($audience) && strlen($audience) < 18) {
                    $demandee = DB::table('email_audiences')->where('workspace_id', $ws)->whereNull('deleted_at')->where('is_active', true)->where('id', (int) $audience)->first(['id', 'name', 'member_count']);
                    if ($demandee !== null) {
                        $sortie[] = ['type' => 'audience', 'reference' => (string) $demandee->id, 'libelle' => $demandee->name, 'total' => (int) $demandee->member_count, 'joignables' => null, 'provisoire' => SuiviCalcul::incomplets($ws, [(int) $demandee->id]) !== []];
                    }
                }
            }
            if ($veut('liste')) {
                foreach ($trouver(DB::table('listes_manuelles')->where('workspace_id', $ws)->whereNull('deleted_at'), 'nom', ['id', 'nom']) as $l) {
                    $n = $this->compterSiPossible($ws, 'liste', (string) $l->id, $echeance);
                    $sortie[] = ['type' => 'liste', 'reference' => (string) $l->id, 'libelle' => $l->nom, 'total' => $n, 'joignables' => null];
                }
            }
            if ($veut('audience')) {
                $audiences = $trouver(DB::table('email_audiences')->where('workspace_id', $ws)->whereNull('deleted_at')->where('is_active', true), 'name', ['id', 'name', 'member_count']);
                $incomplets = SuiviCalcul::incomplets($ws, array_values($audiences->map(static fn (\stdClass $a): int => (int) $a->id)->all()));
                foreach ($audiences as $a) {
                    if ($demandee !== null && (int) $a->id === (int) $demandee->id) {
                        continue;
                    }
                    $sortie[] = ['type' => 'audience', 'reference' => (string) $a->id, 'libelle' => $a->name, 'total' => (int) $a->member_count, 'joignables' => null, 'provisoire' => isset($incomplets[(int) $a->id])];
                }
            }
            if ($veut('etiquette')) {
                array_push($sortie, ...$this->etiquettesProposees($ws, $recherche, $etiquette, $comptes));
            }
            if ($veut('carnet') && $entreprise !== null && ctype_digit($entreprise) && strlen($entreprise) < 18) {
                $e = DB::table('companies')->where('workspace_id', $ws)->where('id', (int) $entreprise)->first(['id', 'denomination']);
                if ($e !== null) {
                    $sortie[] = ['type' => 'carnet', 'reference' => (string) $e->id, 'libelle' => $e->denomination, 'total' => 1, 'joignables' => null];
                }
            }

            return $sortie;
        });
    }

    /**
     * Étiquettes remplies (ou pas encore comptées) d'abord, puis les vides, chaque groupe par nom. Un espace a au plus
     * quelques milliers d'étiquettes : elles sont toutes lues, puis filtrées et rangées ici.
     *
     * @param  array{valeurs: array<int, int>|null, ancien: bool}  $comptes
     * @return list<array<string, mixed>>
     */
    private function etiquettesProposees(string $ws, ?string $recherche, ?string $choisie, array $comptes): array
    {
        $valeurs = $comptes['valeurs'];
        $toutes = DB::table('tags')->where('workspace_id', $ws)->orderBy('name')->orderBy('id')->get(['id', 'slug', 'name']);
        $aRecompter = $valeurs === null ? [] : array_flip($this->rempliesDepuis(array_values($toutes->pluck('id')->diff(array_keys($valeurs))->all())));
        $nombre = static fn (\stdClass $t): ?int => $valeurs === null || isset($aRecompter[(int) $t->id]) ? null : ($valeurs[(int) $t->id] ?? 0);

        $estChoisie = static fn (\stdClass $t): bool => $t->slug === $choisie;
        $demandee = $toutes->filter($estChoisie);
        $autres = $toutes->reject($estChoisie)
            ->filter(static fn (\stdClass $t): bool => RechercheCibles::correspond($recherche, $t->name, RechercheCibles::libelleEtiquette($t->slug, $t->name)));
        $estVide = static fn (\stdClass $t): bool => $nombre($t) === 0;
        $rangees = $autres->reject($estVide)->concat($autres->filter($estVide));

        if ($aRecompter !== []) {
            ChiffreLent::recalculerApres(TagsController::cleComptes($ws), $ws, TagsController::COMPTES_FRAIS_S, TagsController::calculComptes($ws), true);
        }

        return array_values($demandee->concat($rangees->take(50))->map(static function (\stdClass $t) use ($nombre, $comptes): array {
            $n = $nombre($t);

            return ['type' => 'etiquette', 'reference' => $t->slug, 'libelle' => $t->name, 'total' => $n, 'joignables' => null, 'provisoire' => $comptes['ancien'] && $n !== null];
        })->all());
    }

    /** @return array<int, array<string, mixed>> */
    public function boites(string $ws): array
    {
        $quotas = app(LectureChauffe::class)->capacite($ws, JourEnvoi::de())['boites']; // le quota du jour des autres écrans

        return WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->orderBy('adresse')->limit(200)->get(['id', 'adresse', 'etat'])
            ->map(fn ($b) => ['id' => $b->id, 'adresse' => $b->adresse, 'statut' => $b->etat === 'active' ? 'prete' : 'suspendue', 'quota_jour' => $quotas[(string) $b->id] ?? 0])->values()->all());
    }

    /**
     * 3 fiches au plus, champs du contrat seulement ; jamais d'adresse e-mail. Une adresse opposée n'est jamais proposée
     * (les 200 premières fiches sont examinées, par lot).
     *
     * @return array<int, array<string, mixed>>
     */
    public function destinatairesExemples(string $ws): array
    {
        return WorkspaceContext::run($ws, function () use ($ws): array {
            $fiches = DB::table('contacts')->leftJoin('companies', 'companies.id', '=', 'contacts.company_id')
                ->where('contacts.workspace_id', $ws)->whereNull('contacts.deleted_at')->orderBy('contacts.id')->limit(200)
                ->get(['contacts.id', 'contacts.first_name', 'contacts.email', 'companies.denomination', 'companies.siren']);
            $lignes = [];
            foreach ($fiches as $f) {
                $lignes[$f->id] = ['email' => $f->email, 'siren' => $f->siren];
            }
            $statuts = (new StatutOpposition)->pourLignes($ws, $lignes);

            return $fiches->filter(static fn ($f): bool => ! $statuts[$f->id]['opposee'])->take(3)
                ->map(fn ($x) => ['id' => (string) $x->id, 'libelle' => $x->denomination ?? 'Contact sans entreprise', 'prenom' => $x->first_name, 'organisation' => $x->denomination])->values()->all();
        });
    }
}
