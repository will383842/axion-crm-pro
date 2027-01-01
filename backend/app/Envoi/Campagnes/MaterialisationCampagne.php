<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Creation\DateDepart;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Registre\CleEmpreinteAbsente;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Sequence\FenetreHoraire;
use App\Envoi\Sequence\JoursOuvres;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Verdicts\EcrivainVerdicts;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Lot X1-L4-B : matérialise une campagne « programmee » : construit sa séquence (L3) si besoin, lit sa cible par lots à curseur (L2) et
 * crée les inscriptions, étalées sur les jours ouvrés (L4-A). AUCUN envoi, aucun passage à « en_cours », aucune ligne `envoi_messages` : la séquence
 * naît en pause et les inscriptions sont inertes. Les réglages que le transport n'applique pas encore (boîtes, plafond saisi) sont refusés SANS rien écrire.
 * Rejouable : le curseur de la ligne de matérialisation est la clé de reprise ; chaque lot s'écrit dans UNE transaction, sous les verrous de
 * l'espace, de la campagne puis de l'étalement (toujours dans cet ordre : pas d'interblocage).
 */
final class MaterialisationCampagne
{
    public const TAILLE_LOT = 200;

    public const LOTS_PAR_APPEL = 5;

    public const ESSAIS_MAX = 3;

    /** Réservé aux tests : niveau de transaction englobante toléré (celui de RefreshDatabase). Ignoré hors APP_ENV=testing. */
    public static int $niveauTolere = 0;

    public function __construct(
        private readonly DepotCampagnes $depot,
        private readonly SelectionDestinataires $selection,
        private readonly ConstructionSequence $construction,
        private readonly DepotSocle $socle,
        private readonly int $tailleLot = self::TAILLE_LOT,
        private readonly int $lotsParAppel = self::LOTS_PAR_APPEL,
        private readonly ?PreparationVerdicts $verdicts = null,
    ) {}

    /** Hors de toute transaction (la sélection ouvre sa propre transaction REPEATABLE READ, READ ONLY). */
    public function materialiser(string $ws, string $campagneId, DateTimeImmutable $maintenant): ResultatMaterialisation
    {
        if (DB::transactionLevel() > (app()->environment('testing') ? self::$niveauTolere : 0)) {
            throw new \LogicException('materialiser ne s\'appelle pas dans une transaction englobante.');
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $campagneId) !== 1) {
            throw new MaterialisationRefusee('campagne_introuvable', false, 'Campagne introuvable dans cet espace.');
        }
        try {
            return $this->derouler($ws, strtolower($campagneId), $maintenant);
        } catch (QueryException $e) {
            throw self::convertir($e);
        }
    }

    /**
     * Vrai si la préparation n'attend plus qu'une place au calendrier (le motif « horizon_plein » de `derouler`, même calcul). LECTURE SEULE.
     * Plafond nul, séquence absente : faux.
     */
    public function horizonPlein(string $ws, \stdClass $c, DateTimeImmutable $maintenant): bool
    {
        $p = min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws));
        if ($p <= 0 || $c->sequence_id === null) {
            return false;
        }
        [$fenetre, $auPlusTot] = $this->calendrier($ws, $c, (string) $c->sequence_id, $maintenant);
        [$parJour, $deja] = $this->bornes($ws, $maintenant, $auPlusTot, $p, app(BorneDomaine::class)->pour($ws, (string) $c->boites, $maintenant));

        return $parJour > 0 && EtalementEcheances::capacite($fenetre, $maintenant, $auPlusTot, $parJour, $deja, $this->relances($ws, (string) $c->sequence_id)) === 0;
    }

    /** @return array{FenetreHoraire, DateTimeImmutable} fenêtre de la séquence et première échéance possible */
    private function calendrier(string $ws, \stdClass $c, string $sequenceId, DateTimeImmutable $maintenant): array
    {
        $debutLe = DateDepart::deCampagne($c);
        $depart = $debutLe !== null && $debutLe > $maintenant ? $debutLe : $maintenant;
        [$fenetre, $delai] = $this->plan($ws, $sequenceId);

        return [$fenetre, JoursOuvres::ajouter($depart, $delai)];
    }

    private function derouler(string $ws, string $id, DateTimeImmutable $maintenant): ResultatMaterialisation
    {
        $c = $this->depot->lire($ws, $id) ?? throw new MaterialisationRefusee('campagne_introuvable', false, 'Campagne introuvable dans cet espace.');
        if (! in_array($c->statut, ['programmee', 'en_cours'], true)) {
            throw new MaterialisationRefusee('statut_non_materialisable', false, "La campagne n'est pas matérialisable (statut {$c->statut}).");
        }
        $ligne = $this->ligne($ws, $id);
        if ($ligne !== null && $ligne->etat !== 'en_cours') {
            return $this->resultat($ligne, 0, $ligne->motif);
        }
        if (RaisonBlocage::reglageNonApplique($c)) {
            throw new MaterialisationRefusee('reglage_non_applique', false, 'Plafond saisi : le transport ne l\'applique pas encore, la campagne reste programmée.');
        }
        // P-B : revérifié ici, un domaine a pu changer depuis la validation.
        $boites = SourceExpeditionDb::idsBoites((string) $c->boites);
        $refus = $boites === [] ? null : WorkspaceContext::run($ws, fn (): ?string => SourceExpeditionDb::refusDesBoites($boites, SourceExpeditionDb::faitsDesBoites($ws)));
        if ($refus !== null) {
            throw new MaterialisationRefusee($refus, false, RaisonBlocage::messagePreparation($refus));
        }

        $sequenceId = $c->sequence_id;
        if ($sequenceId === null) {
            try {
                $sequenceId = $this->construction->construire($ws, $id)->sequenceId;
            } catch (ConstructionRefusee $e) {
                if ($e->motifMaterialisation() !== null) {
                    return $this->bloquer($ws, $id, null, $e->motifMaterialisation());
                }
                throw $e->reessayable ? new MaterialisationRefusee('construction_a_reessayer', true, $e->getMessage(), $e) : $e;
            }
        }
        $sequenceId = (string) $sequenceId;
        $sequenceExclue = FiltresPreparation::exclutDejaRecus($c) ? $sequenceId : null;
        if ($ligne === null) {
            CibleFigee::figer($ws, $c); // la cible telle qu'elle est au début de la préparation, avant la ligne : un échec la fait rejouer
            $this->bloquerOuCreer($ws, $id, $sequenceId, null);
        }

        // Cible supprimée après le lancement : plus personne n'est ajouté, et la préparation se termine au lieu de se bloquer.
        if ($c->statut === 'en_cours' && $this->cibleSupprimee($ws, (string) $c->cible)) {
            return $this->clorePreparation($ws, $id, $sequenceId);
        }

        [$fenetre, $auPlusTot] = $this->calendrier($ws, $c, $sequenceId, $maintenant);
        $relances = $this->relances($ws, $sequenceId);

        $inscrits = 0;
        $ecrit = false;
        $motif = null;
        for ($tour = 0; $tour < $this->lotsParAppel; $tour++) {
            $ligne = $this->ligne($ws, $id) ?? throw new MaterialisationRefusee('concurrence', true, 'La matérialisation a disparu.');
            if ($ligne->etat !== 'en_cours') {
                break;
            }
            $curseurLu = (int) $ligne->curseur;
            $p = min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws));
            if ($p <= 0) {
                throw new MaterialisationRefusee('plafond_nul', true, 'Le plafond par jour est nul : rien n\'est planifié.');
            }
            $borne = app(BorneDomaine::class)->pour($ws, (string) $c->boites, $maintenant);
            [$parJour, $deja] = $this->bornes($ws, $maintenant, $auPlusTot, $p, $borne);
            if ($parJour === 0) {
                throw new MaterialisationRefusee('plafond_nul', true, 'Le quota du domaine est nul aujourd\'hui : rien n\'est planifié.');
            }
            $capacite = EtalementEcheances::capacite($fenetre, $maintenant, $auPlusTot, $parJour, $deja, $relances);
            if ($capacite === 0) {
                if (! $ecrit) {
                    throw new MaterialisationRefusee('horizon_plein', true, 'Aucune place sur l\'horizon des jours ouvrés : réessayez plus tard.');
                }
                $motif = 'horizon_plein';
                break;
            }
            try {
                $lot = $this->selection->lot($ws, $id, 'entreprises', $curseurLu, min($this->tailleLot, $capacite));
            } catch (SelectionRefusee $e) {
                if ($e->motif === 'cible_introuvable') {
                    if ($c->statut === 'en_cours' && $this->cibleSupprimee($ws, (string) $c->cible)) { // supprimée pendant ce passage
                        return $this->clorePreparation($ws, $id, $sequenceId);
                    }

                    return $this->bloquer($ws, $id, $sequenceId, 'cible_introuvable');
                }
                if ($e->motif === 'segment_incomplet') { // le curseur reste : un segment recalculé a de nouveaux identifiants, tous après lui
                    throw new MaterialisationRefusee($e->motif, true, $e->getMessage(), $e);
                }
                throw in_array($e->motif, ['cible_non_supportee', 'reglage_generique_seul', 'population_non_ouverte', 'filtre_origine_inactif', 'exclusions_illisibles'], true)
                    ? new MaterialisationRefusee($e->motif, false, $e->getMessage(), $e)
                    : new MaterialisationRefusee('lecture_impossible', true, $e->getMessage(), $e);
            }
            $lot = $this->trierParVerdict($ws, $lot, $maintenant, $sequenceExclue);
            $inscrits += self::relancer(fn (): int => $this->ecrire($ws, $id, $sequenceId, $curseurLu, $lot, $fenetre, $maintenant, $auPlusTot, $p, $borne, $c->envoi_prevu_le));
            $ecrit = true;
        }

        return $this->resultat($this->ligne($ws, $id), $inscrits, $motif);
    }

    private function cibleSupprimee(string $ws, string $cible): bool
    {
        return WorkspaceContext::run($ws, static fn (): bool => AppartenanceCible::supprimee($ws, $cible));
    }

    /** Préparation « terminée » avec les inscrits qu'elle a : ceux qui restaient à ajouter ne le seront plus. */
    private function clorePreparation(string $ws, string $id, string $sequenceId): ResultatMaterialisation
    {
        self::relancer(fn () => $this->depot->sousVerrou($ws, $id, static function () use ($ws, $id, $sequenceId): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::update("UPDATE envoi_campagnes_materialisations SET sequence_id = COALESCE(sequence_id, ?), etat = 'terminee', terminee_le = now(), maj_le = now()
                         WHERE workspace_id = ? AND campagne_id = ? AND etat = 'en_cours'", [$sequenceId, $ws, $id]);
        }));

        return $this->resultat($this->ligne($ws, $id), 0, null);
    }

    /**
     * Délais (jours ouvrés) des relances de la séquence, étape 2 et suivantes.
     *
     * @return list<int>
     */
    private function relances(string $ws, string $sequenceId): array
    {
        return WorkspaceContext::run($ws, static fn (): array => array_values(array_map(
            static fn (\stdClass $e): int => (int) $e->delai_jours_ouvres,
            DB::select('SELECT delai_jours_ouvres FROM envoi_sequence_etapes WHERE workspace_id = ? AND sequence_id = ? AND rang > 1 ORDER BY rang', [$ws, $sequenceId]),
        )));
    }

    /**
     * Vérifie (et écrit) les verdicts du lot AVANT l'écriture : hors de toute transaction et de tout verrou, car le DNS ne doit jamais en tenir un.
     * Adresse jamais vérifiée (la porte la refuserait au départ) : écartée et comptée « adresse_a_verifier ».
     * `invalide` et `risque` sont écartés et comptés ; seule exception (L4) : un destinataire de repli sur l'adresse générale garde un `risque` de motif
     * `generique` (jamais un autre motif, jamais un `invalide`). `valide` récent et `null` (indéterminé : la porte reste seule juge, le séquenceur reporte) sont inscrits si l'adresse est vérifiée.
     * Une personne écartée ici cède la place à sa collègue suivante ({@see PremierJoignable}) : l'entreprise n'est comptée que si aucune n'est joignable.
     * `retenus` est diminué d'autant : `membres - retenus` reste le total des exclus de préparation.
     */
    private function trierParVerdict(string $ws, LotDestinataires $lot, DateTimeImmutable $maintenant, ?string $sequenceExclue = null): LotDestinataires
    {
        if ($lot->destinataires === []) {
            return $lot;
        }
        $lot = $this->classerDejaRecus($ws, $lot, $sequenceExclue);
        if ($lot->destinataires === []) {
            return $lot;
        }
        if (! EcrivainVerdicts::schemaPret()) {
            throw new MaterialisationRefusee('verdicts_indisponibles', true, 'Verdicts d\'adresse indisponibles : rien n\'est inscrit, réessayez.');
        }
        try {
            [$gardes, $ecartes] = WorkspaceContext::run($ws, function () use ($ws, $lot, $maintenant): array {
                $nonVerifiees = (new LecteurFicheDb)->sansVerification($ws, PremierJoignable::contacts($lot->destinataires));
                $premiers = array_fill_keys(array_map(static fn (Destinataire $d): int|string => $d->cle(), $lot->destinataires), true);

                return PremierJoignable::parmi($lot->destinataires, function (array $essayes) use ($ws, $maintenant, $nonVerifiees, $premiers): array {
                    // Une remplaçante que sa fiche dit déjà non vérifiée n'est pas soumise au DNS : elle serait écartée de toute façon.
                    $aVerifier = array_values(array_filter($essayes, static fn (Destinataire $d): bool => $d->contactId === null || isset($premiers[$d->cle()]) || ! isset($nonVerifiees[$d->contactId])));
                    $adresses = FiltresPreparation::adresses($ws, $aVerifier);
                    $trouves = $adresses === [] ? [] : ($this->verdicts ?? app(PreparationVerdicts::class))->pourAdresses($ws, $adresses, $maintenant);
                    $refus = [];
                    foreach ($essayes as $d) {
                        $v = $trouves[$d->cle()] ?? null;
                        $motif = FiltresPreparation::motifAdresse($v?->verdict, $v?->motif, $d->contactId === null ? null : ($nonVerifiees[$d->contactId] ?? null), $d->repliGenerique);
                        if ($motif !== null) {
                            $refus[$d->cle()] = $motif;
                        }
                    }

                    return $refus;
                });
            });
        } catch (\Throwable $e) {
            throw new MaterialisationRefusee('verdicts_indisponibles', true, 'Vérification des adresses impossible : rien n\'est inscrit, réessayez.', $e);
        }
        $compteurs = $lot->compteurs;
        $compteurs['retenus'] = (int) ($compteurs['retenus'] ?? 0) - array_sum($ecartes);
        foreach ($ecartes as $motif => $n) {
            $compteurs[$motif] = (int) ($compteurs[$motif] ?? 0) + $n;
        }
        if (isset($compteurs['retenus_repli_generique'])) { // l'adresse générale a pu prendre la place d'une personne
            $compteurs['retenus_repli_generique'] = count(array_filter($gardes, static fn (Destinataire $d): bool => $d->repliGenerique));
        }

        return new LotDestinataires($gardes, $compteurs, $lot->curseurSuivant);
    }

    /**
     * Les destinataires déjà au registre pour CE message sont classés « deja_recu » : écartés du lot et comptés, jamais supprimés.
     * « Ce message » = le gabarit figé de l'étape 1 de la séquence (`Sequenceur::empreinteMessage`), « ce destinataire » = `EmpreinteRegistre`
     * de l'adresse de la fiche : les MÊMES calculs que l'écriture du registre par le séquenceur. Registre ou clé illisible : refus (fermé).
     */
    private function classerDejaRecus(string $ws, LotDestinataires $lot, ?string $sequenceId): LotDestinataires
    {
        if ($sequenceId === null) {
            return $lot;
        }
        try {
            $etape = WorkspaceContext::run($ws, static fn (): ?\stdClass => DB::selectOne('SELECT sujet, corps FROM envoi_sequence_etapes WHERE workspace_id = ? AND sequence_id = ? AND rang = 1', [$ws, $sequenceId]));
            if ($etape === null) {
                throw new \RuntimeException('étape 1 de la séquence introuvable');
            }
            $gardes = FiltresPreparation::sansDejaRecus($ws, Sequenceur::empreinteMessage((string) $etape->sujet, (string) $etape->corps), $lot->destinataires);
        } catch (CleEmpreinteAbsente $e) {
            throw new MaterialisationRefusee('registre_indisponible', true, 'La clé secrète qui permet de reconnaître les personnes déjà contactées manque ou est trop courte sur le serveur'
                . ' (réglage ENVOI_CLE_EMPREINTE_PERSONNES). Personne n\'est inscrit. La campagne reste programmée et sa préparation repartira seule une fois la clé posée.', $e);
        } catch (\Throwable $e) {   // la cause technique reste dans `getPrevious()`
            throw new MaterialisationRefusee('registre_indisponible', true, 'Lecture du registre des envois impossible : rien n\'est inscrit, réessayez.', $e);
        }
        $n = count($lot->destinataires) - count($gardes);
        if ($n === 0) {
            return $lot;
        }
        $compteurs = $lot->compteurs;
        $compteurs['retenus'] = (int) ($compteurs['retenus'] ?? 0) - $n;
        $compteurs['deja_recu'] = $n;

        return new LotDestinataires($gardes, $compteurs, $lot->curseurSuivant);
    }

    /**
     * Corps d'écriture d'UN lot : une transaction, sous les verrous de l'espace, de la campagne (clé puis ligne) puis de l'étalement. Rend le nombre d'inscriptions créées.
     *
     * @param  array{domaine: string, quota: int}|null  $borne
     */
    private function ecrire(string $ws, string $id, string $sequenceId, int $curseurLu, LotDestinataires $lot, FenetreHoraire $fenetre, DateTimeImmutable $maintenant, DateTimeImmutable $auPlusTot, int $p, ?array $borne, ?string $dateLue): int
    {
        return $this->depot->sousVerrou($ws, $id, function () use ($ws, $id, $sequenceId, $curseurLu, $lot, $fenetre, $maintenant, $auPlusTot, $p, $borne, $dateLue): int {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '15000'");
            $c = DB::selectOne('SELECT statut, sequence_id, envoi_prevu_le, cible FROM envoi_campagnes WHERE workspace_id = ? AND id = ? FOR SHARE', [$ws, $id]);
            if ($c === null || ! in_array($c->statut, ['programmee', 'en_cours'], true)) {
                throw new MaterialisationRefusee('statut_non_materialisable', false, 'La campagne n\'est plus matérialisable.');
            }
            if ((string) $c->sequence_id !== $sequenceId) {
                throw new MaterialisationRefusee('concurrence', true, 'La séquence de la campagne a changé.');
            }
            if ($c->envoi_prevu_le !== $dateLue) {   // « Changer la date » est passé depuis la lecture : ce lot est calé sur l'ancienne
                throw new MaterialisationRefusee('concurrence', true, 'La date de la campagne a changé : la préparation reprend sur la nouvelle.');
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_etalement:' . $ws]);
            $m = DB::selectOne('SELECT etat, curseur, compteurs FROM envoi_campagnes_materialisations WHERE workspace_id = ? AND campagne_id = ? FOR UPDATE', [$ws, $id]);
            if ($m === null || $m->etat !== 'en_cours' || (int) $m->curseur !== $curseurLu) {
                throw new MaterialisationRefusee('concurrence', true, 'Un autre appel a avancé la matérialisation.');
            }

            $compteurs = json_decode((string) $m->compteurs, true) ?: [];
            if ($curseurLu > 0 && $this->segmentRecalcule($ws, (string) $c->cible, $curseurLu)) {
                $compteurs = ['passage' => (int) ($compteurs['passage'] ?? 0) + 1]; // nouveau passage : on recompte, sans toucher aux inscriptions
            }
            [$destinataires, $compteursLot] = $this->uneFoisParEntreprise($ws, $sequenceId, $lot);

            $cles = [];
            $replis = [];
            foreach ($destinataires as $d) {
                $cle = $id . '|' . $d->cle();
                if ($d->repliGenerique) {
                    $replis[$cle] = $d;
                } else {
                    $cles[$cle] = $d;
                }
            }
            // Relu sous le verrou d'étalement : l'espace ET, pour une campagne à boîtes, son domaine.
            [$p, $dejaGeneral] = $this->bornes($ws, $maintenant, $auPlusTot, $p, $borne);
            $dejaInscrites = (int) ($compteursLot['entreprises_deja_inscrites'] ?? 0);
            unset($compteursLot['entreprises_deja_inscrites']);
            if ($dejaInscrites > 0 && isset($compteurs['passage'])) { // recompte : une entreprise inscrite à un passage précédent reste « inscrite »
                $compteursLot['entreprise_deja_couverte'] -= $dejaInscrites;
                $compteursLot['retenus'] = (int) ($compteursLot['retenus'] ?? 0) + $dejaInscrites;
            } else {
                $dejaInscrites = 0;
            }
            $relances = $this->relances($ws, $sequenceId);
            $ordre = EtalementEcheances::parUrgence(array_map(static fn (Destinataire $d): ?DateTimeImmutable => $d->informerAvant, $cles), max($maintenant, $auPlusTot));
            $nominatifs = static fn (array $deja): array => $p === 0 ? [] : EtalementEcheances::repartir($fenetre, $maintenant, $auPlusTot, $p, $deja, $ordre, $id, $relances);
            $echeances = null;
            if ($replis !== [] && $relances !== []) {
                // Une place prise par un repli peut en fermer plusieurs à des messages suivis de relances : ceux-ci d'abord, le lot tient toujours.
                foreach ($echeances = $nominatifs($dejaGeneral) as $e) {
                    ChargePrevue::ajouter($dejaGeneral, $e->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->format('Y-m-d'), $relances, 1);
                }
            }
            $echeancesRepli = [];
            if ($replis !== []) {
                // Échec fermé : interrupteur éteint ou illisible = rien n'est écrit (la base le refuse aussi, par déclencheur).
                if (! RepliGenerique::ouvert($ws)) {
                    throw new MaterialisationRefusee('repli_generique_ferme', false, 'Le repli sur l\'adresse générale est éteint : rien n\'est inscrit.');
                }
                $echeancesRepli = $this->echeancesRepli($ws, $fenetre, $maintenant, $auPlusTot, $p, $dejaGeneral, array_keys($replis), $id);
                $ecartes = count($replis) - count($echeancesRepli);
                if ($ecartes > 0) { // plafond ou horizon plein : écarté et compté, sans file d'attente
                    $compteursLot['retenus'] = (int) ($compteursLot['retenus'] ?? 0) - $ecartes;
                    $compteursLot['repli_generique_plafond'] = $ecartes;
                }
                foreach ($echeancesRepli as $e) { // compris dans le plafond général
                    $jour = $e->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->format('Y-m-d');
                    $dejaGeneral[$jour] = ($dejaGeneral[$jour] ?? 0) + 1;
                }
            }
            $echeances ??= $nominatifs($dejaGeneral);
            if (count($echeances) !== count($cles)) {
                throw new MaterialisationRefusee('concurrence', true, 'La place a été prise sur l\'horizon : réessayez.');
            }
            $inseres = 0;
            $inseresRepli = 0;
            if ($cles !== []) {
                $inseres = $this->inserer($ws, $sequenceId, $cles, $echeances, $this->versionFigee($ws, $sequenceId), false);
            }
            if ($echeancesRepli !== []) {
                $inseresRepli = $this->inserer($ws, $sequenceId, array_intersect_key($replis, $echeancesRepli), $echeancesRepli, $this->versionFigee($ws, $sequenceId, true), true);
            }
            $inseres += $inseresRepli;
            $cles += array_intersect_key($replis, $echeancesRepli);

            // Une date, pas un compte : on garde la plus proche, elle ne s'additionne pas.
            if (isset($compteursLot['redevient_possible_le'])) {
                $compteurs['redevient_possible_le'] = min((int) ($compteurs['redevient_possible_le'] ?? $compteursLot['redevient_possible_le']), (int) $compteursLot['redevient_possible_le']);
                unset($compteursLot['redevient_possible_le']);
            }
            foreach (['inscrits' => $inseres + $dejaInscrites, 'ecartes_insertion' => count($cles) - $inseres] + $compteursLot as $k => $v) {
                $compteurs[$k] = (int) ($compteurs[$k] ?? 0) + (int) $v;
            }
            $fin = $lot->curseurSuivant === null;
            $n = DB::update(
                'UPDATE envoi_campagnes_materialisations SET sequence_id = COALESCE(sequence_id, ?), curseur = ?, compteurs = ?::jsonb, maj_le = now()'
                . ($fin ? ", etat = 'terminee', terminee_le = now()" : '')
                . " WHERE workspace_id = ? AND campagne_id = ? AND curseur = ? AND etat = 'en_cours'",
                [$sequenceId, $lot->curseurSuivant ?? $curseurLu, json_encode($compteurs, JSON_THROW_ON_ERROR), $ws, $id, $curseurLu],
            );
            if ($n !== 1) {
                throw new MaterialisationRefusee('concurrence', true, 'Un autre appel a avancé la matérialisation.');
            }

            return $inseres;
        });
    }

    /** Le segment a été recalculé depuis le dernier lot : plus aucune de ses lignes n'est avant le curseur (un recalcul les réécrit toutes). */
    private function segmentRecalcule(string $ws, string $cible, int $curseur): bool
    {
        $cible = json_decode($cible, true);
        if (! is_array($cible) || ($cible['type'] ?? '') !== 'audience') {
            return false;
        }

        return DB::selectOne('SELECT 1 AS x FROM audience_members WHERE workspace_id = ? AND audience_id = ? AND id <= ? LIMIT 1', [$ws, (int) $cible['reference'], $curseur]) === null;
    }

    /**
     * Dernier contrôle, sous le verrou d'étalement : jamais deux inscriptions de la même entreprise à la séquence, ni à deux campagnes à la fois
     * (deux préparations croisées ont pu la choisir avant que l'une des deux n'écrive).
     *
     * @return array{list<Destinataire>, array<string, int>} destinataires restants et compteurs du lot
     */
    private function uneFoisParEntreprise(string $ws, string $sequenceId, LotDestinataires $lot): array
    {
        $compteurs = $lot->compteurs;
        $ids = array_values(array_unique(array_map(static fn (Destinataire $d): int => (int) $d->entrepriseId, $lot->destinataires)));
        $prises = array_fill_keys(array_keys(SelectionDestinataires::inscritesALaSequence($ws, $sequenceId, $ids)), 'inscrite');
        $adresses = [];
        foreach ($lot->destinataires as $d) {
            $adresses[(int) $d->entrepriseId] = $d->empreinte;
        }
        $ailleurs = ReglesSollicitation::activesAilleurs($ws, $ids, $sequenceId, $adresses);
        $gardes = [];
        foreach ($lot->destinataires as $d) {
            $e = (int) $d->entrepriseId;
            if (! isset($prises[$e]) && isset($ailleurs[$e])) {
                $compteurs['retenus'] = (int) ($compteurs['retenus'] ?? 0) - 1;
                if ($d->repliGenerique) {
                    $compteurs['retenus_repli_generique'] = (int) ($compteurs['retenus_repli_generique'] ?? 0) - 1;
                }
                $compteurs['deja_en_sequence'] = (int) ($compteurs['deja_en_sequence'] ?? 0) + 1;

                continue;
            }
            if (! isset($prises[$e])) {
                $prises[$e] = 'lot';
                $gardes[] = $d;

                continue;
            }
            $compteurs['retenus'] = (int) ($compteurs['retenus'] ?? 0) - 1;
            if ($d->repliGenerique) {
                $compteurs['retenus_repli_generique'] = (int) ($compteurs['retenus_repli_generique'] ?? 0) - 1; // sous-compte du repli
            }
            $compteurs['entreprise_deja_couverte'] = (int) ($compteurs['entreprise_deja_couverte'] ?? 0) + 1;
            if ($prises[$e] === 'inscrite') {
                $compteurs['entreprises_deja_inscrites'] = (int) ($compteurs['entreprises_deja_inscrites'] ?? 0) + 1;
            }
        }

        return [$gardes, $compteurs];
    }

    /**
     * Écrit les inscriptions d'un groupe (nominatifs ou repli). Rend le nombre de lignes créées.
     *
     * @param  array<string, Destinataire>  $destinataires
     * @param  array<string, DateTimeImmutable>  $echeances
     */
    private function inserer(string $ws, string $sequenceId, array $destinataires, array $echeances, string $versionFigee, bool $repli): int
    {
        $lignes = [];
        foreach ($destinataires as $cle => $d) {
            $lignes[] = ['contact_id' => $d->contactId, 'entreprise_id' => $d->entrepriseId, 'empreinte' => $d->empreinte, 'echeance' => $echeances[$cle]->format('c')];
        }

        return count(DB::select(
            'INSERT INTO envoi_inscriptions (workspace_id, sequence_id, population, contact_id, entreprise_id, empreinte_adresse, prochaine_echeance, version_figee, repli_generique)
             SELECT ?, ?, \'entreprises\', x.contact_id, x.entreprise_id, x.empreinte, x.echeance, ?::jsonb, ?
               FROM jsonb_to_recordset(?::jsonb) AS x(contact_id bigint, entreprise_id bigint, empreinte char(64), echeance timestamptz)
             ON CONFLICT DO NOTHING RETURNING contact_id',
            [$ws, $sequenceId, $versionFigee, $repli ? 'true' : 'false', json_encode($lignes, JSON_THROW_ON_ERROR)],
        ));
    }

    /**
     * Échéances des replis : plafond de repli (réglage borné 0 à 5, compris dans le plafond général $p). Pour chaque jour, la place est le plus petit de
     * « plafond de repli - replis déjà prévus » et « plafond général - inscriptions déjà prévues » ; les clés sans place sont ABSENTES du résultat.
     *
     * @param  array<string, int>  $dejaGeneral
     * @param  list<string>  $cles
     * @return array<string, DateTimeImmutable>
     */
    private function echeancesRepli(string $ws, FenetreHoraire $fenetre, DateTimeImmutable $maintenant, DateTimeImmutable $auPlusTot, int $p, array $dejaGeneral, array $cles, string $graine): array
    {
        $pr = RepliGenerique::plafondJour($ws, $p);
        if ($pr <= 0) {
            return [];
        }
        $dejaRepli = $this->dejaParJour($ws, $maintenant, $auPlusTot, true);
        $deja = [];
        foreach ($dejaGeneral as $jour => $n) {
            $place = max(0, min($pr - ($dejaRepli[$jour] ?? 0), $p - $n));
            $deja[$jour] = $pr - $place;
        }

        return EtalementEcheances::repartir($fenetre, $maintenant, $auPlusTot, $pr, $deja, $cles, $graine . '|repli');
    }

    /** Version figée au format EXACT de Inscriptions::inscrire (même séquence, mêmes étapes). */
    private function versionFigee(string $ws, string $sequenceId, bool $uneEtape = false): string
    {
        $seq = DB::selectOne('SELECT fenetre_debut, fenetre_fin FROM envoi_sequences WHERE workspace_id = ? AND id = ?', [$ws, $sequenceId]);
        $etapes = DB::select('SELECT rang, delai_jours_ouvres, sujet, corps FROM envoi_sequence_etapes WHERE workspace_id = ? AND sequence_id = ? ORDER BY rang', [$ws, $sequenceId]);
        if ($uneEtape) { // repli sur l'adresse générale : un seul message, jamais de relance
            $etapes = array_slice($etapes, 0, 1);
        }

        return json_encode([
            'fenetre' => ['debut' => (int) $seq->fenetre_debut, 'fin' => (int) $seq->fenetre_fin],
            'etapes' => array_map(static fn ($e): array => [
                'rang' => (int) $e->rang, 'delai_jours_ouvres' => (int) $e->delai_jours_ouvres,
                'sujet' => (string) $e->sujet, 'corps' => (string) $e->corps,
            ], $etapes),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array{FenetreHoraire, int} fenêtre de la séquence et délai (jours ouvrés) de la première étape */
    private function plan(string $ws, string $sequenceId): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $sequenceId): array {
            $s = DB::selectOne('SELECT fenetre_debut, fenetre_fin FROM envoi_sequences WHERE workspace_id = ? AND id = ?', [$ws, $sequenceId])
                ?? throw new MaterialisationRefusee('concurrence', true, 'Séquence introuvable.');
            $e = DB::selectOne('SELECT delai_jours_ouvres FROM envoi_sequence_etapes WHERE workspace_id = ? AND sequence_id = ? ORDER BY rang LIMIT 1', [$ws, $sequenceId]);

            return [new FenetreHoraire((int) $s->fenetre_debut, (int) $s->fenetre_fin), (int) ($e->delai_jours_ouvres ?? 0)];
        });
    }

    /**
     * Plafond par jour et places déjà prises. Sans borne de domaine : le plafond de l'espace, comme avant.
     *
     * @param  array{domaine: string, quota: int}|null  $borne
     * @return array{int, array<string, int>}
     */
    private function bornes(string $ws, DateTimeImmutable $maintenant, DateTimeImmutable $auPlusTot, int $p, ?array $borne): array
    {
        $espace = $this->dejaParJour($ws, $maintenant, $auPlusTot);
        if ($borne === null) {
            return [$p, $espace];
        }
        // Depuis aujourd'hui, même pour une date à venir : une relance de ce jour-là peut suivre un message d'avant.
        $jours = 90 + ($auPlusTot > $maintenant ? (int) $maintenant->diff($auPlusTot)->days : 0);
        $domaine = app(BorneDomaine::class)->prevuParDomaine($ws, $maintenant, [], $jours)[$borne['domaine']] ?? [];

        return BorneDomaine::combiner($p, $borne['quota'], $espace, $domaine);
    }

    /**
     * Départs déjà prévus par jour (Paris), toutes séquences : le prochain de chaque inscription active ET ses relances à venir
     * ({@see ChargePrevue}). Une relance en retard (séquence non en pause) compte aujourd'hui. Les replis n'ont pas de relance.
     *
     * @return array<string, int>
     */
    private function dejaParJour(string $ws, DateTimeImmutable $maintenant, DateTimeImmutable $auPlusTot, bool $repliSeul = false): array
    {
        $aujourdhui = $maintenant->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->setTime(0, 0);
        $lignes = WorkspaceContext::run($ws, fn (): array => DB::select(
            "SELECT to_char(GREATEST(prochaine_echeance, ?::timestamptz) AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD') AS jour, " . ChargePrevue::SUITE_SQL . ' AS suite, count(*) AS n
               FROM envoi_inscriptions i WHERE workspace_id = ? AND statut = \'active\' AND prochaine_echeance < ?
                AND (prochaine_echeance >= ? OR (' . ChargePrevue::RELANCE_VIVE_SQL . '))' . ($repliSeul ? ' AND repli_generique' : '') . ' GROUP BY 1, 2',
            [$aujourdhui->format('c'), $ws, max($maintenant, $auPlusTot)->modify('+90 days')->format('c'), $aujourdhui->format('c')],
        ));
        $par = [];
        foreach ($lignes as $l) {
            ChargePrevue::ajouter($par, (string) $l->jour, $repliSeul ? [] : ChargePrevue::delais($l->suite), (int) $l->n);
        }

        return $par;
    }

    private function ligne(string $ws, string $id): ?\stdClass
    {
        return WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT etat, sequence_id, curseur, compteurs, motif FROM envoi_campagnes_materialisations WHERE workspace_id = ? AND campagne_id = ?', [$ws, $id]));
    }

    private function resultat(?\stdClass $ligne, int $inscrits, ?string $motif): ResultatMaterialisation
    {
        $ligne ?? throw new MaterialisationRefusee('concurrence', true, 'La matérialisation a disparu.');

        return new ResultatMaterialisation((string) $ligne->etat, $inscrits, (int) $ligne->curseur, json_decode((string) $ligne->compteurs, true) ?: [], $motif ?? ($ligne->motif === null ? null : (string) $ligne->motif));
    }

    /** Naissance de la ligne (idempotente) ; avec $motif, elle passe aussitôt à « bloquee » (état terminal). */
    private function bloquerOuCreer(string $ws, string $id, ?string $sequenceId, ?string $motif): void
    {
        self::relancer(fn () => $this->depot->sousVerrou($ws, $id, function () use ($ws, $id, $sequenceId, $motif): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::insert('INSERT INTO envoi_campagnes_materialisations (campagne_id, workspace_id, sequence_id) VALUES (?, ?, ?) ON CONFLICT (campagne_id) DO NOTHING', [$id, $ws, $sequenceId]);
            if ($motif !== null) {
                DB::update("UPDATE envoi_campagnes_materialisations SET etat = 'bloquee', motif = ?, maj_le = now() WHERE workspace_id = ? AND campagne_id = ? AND etat = 'en_cours'", [$motif, $ws, $id]);
            }
        }));
    }

    private function bloquer(string $ws, string $id, ?string $sequenceId, string $motif): ResultatMaterialisation
    {
        $this->bloquerOuCreer($ws, $id, $sequenceId, $motif);

        return $this->resultat($this->ligne($ws, $id), 0, null);
    }

    /**
     * Rejoue $f sur interblocage (40P01) ou échec de sérialisation (40001), HORS transaction englobante seulement.
     * Toute erreur de base devient une MaterialisationRefusee : jamais de QueryException brute.
     *
     * @template T
     *
     * @param  \Closure(): T  $f
     * @return T
     */
    public static function relancer(\Closure $f, int $essais = self::ESSAIS_MAX): mixed
    {
        $restants = $essais;
        while (true) {
            try {
                return $f();
            } catch (QueryException $e) {
                $restants--;
                if (in_array((string) $e->getCode(), ['40P01', '40001'], true) && DB::transactionLevel() === 0 && $restants > 0) {
                    usleep(random_int(20_000, 120_000));

                    continue;
                }
                throw self::convertir($e);
            }
        }
    }

    private static function convertir(QueryException $e): MaterialisationRefusee
    {
        return in_array((string) $e->getCode(), ['40P01', '40001', '55P03', '57014', '23505'], true)
            ? new MaterialisationRefusee('concurrence', true, 'Matérialisation en concurrence avec une autre écriture : réessayez.', $e)
            : new MaterialisationRefusee('erreur_base', false, 'Erreur de base de données pendant la matérialisation.', $e);
    }
}
