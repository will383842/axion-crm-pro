<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\PhrasePauses;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\CampagneRefusee;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Gestes sur une campagne (R09, L5-A) : lancer, pause, reprise, terminer, dupliquer, changer la date.
 * Aucun geste ne fait partir un message ni n'écrit `sequence_id` : le statut (matrice de DepotCampagnes), la date prévue et, pour
 * « lancer » et « reprise », UN geste « reprise » de la séquence liée (écrit par l'application, jamais par un déclencheur : un oubli
 * laisse la séquence en pause = fermé). La pause de séquence reste écrite par le déclencheur de la base.
 * TOUT passe sous les verrous de DepotCampagnes::sousVerrou (espace puis campagne), puis celui de la séquence si elle existe :
 * deux gestes qui se croisent s'exécutent l'un après l'autre. lock_timeout 5 s posé AVANT les verrous (sinon l'attente est sans borne) ;
 * verrou occupé ou interblocage = refus 409 « concurrence », y compris quand il n'arrive que sous la forme « transaction avortée ».
 * Lancer et reprendre refusent sous frein (arrêt général, pause automatique) et tant que la préparation (matérialisation) n'est pas terminée
 * (sauf au fil de l'eau : {@see self::partAuFilDeLEau}) ; un rejeu d'une clé déjà appliquée ne contrôle rien.
 */
final class GestesCampagne
{
    /** Verrou occupé, interblocage, conflit de sérialisation. */
    private const CONCURRENCE = ['55P03', '40P01', '40001'];

    public function __construct(
        private readonly DepotCampagnes $depot,
        private readonly DepotSocle $socle,
        private readonly DepotChauffe $chauffe,
        private readonly ClotureInscriptionsCampagne $cloture,
        private readonly ReetalementStock $reetalement,
        private readonly MaterialisationCampagne $materialisation,
    ) {}

    public function pause(string $ws, string $id, string $auteur, ?string $cle): \stdClass
    {
        return $this->transition($ws, $id, 'en_pause', 'pause', $auteur, $cle);
    }

    /**
     * Frein par campagne : `en_cours > en_pause`, et rien d'autre. Faux sans rien écrire si la campagne est introuvable, n'est plus en cours,
     * ou a changé depuis la mesure (`$version`). Verrou occupé : refus « concurrence », comme les gestes humains.
     */
    public function pauserParFrein(string $ws, string $id, int $version, string $motif): bool
    {
        return $this->sousVerrou($ws, $id, function () use ($ws, $id, $version, $motif): bool {
            $c = $this->depot->lire($ws, $id);
            if ($c === null || $c->statut !== 'en_cours' || (int) $c->version !== $version) {
                return false;
            }
            if ($c->sequence_id !== null) {
                $this->verrouSequence($ws, (string) $c->sequence_id);
            }

            // « : » est interdit à l'en-tête `Idempotency-Key` : aucun utilisateur ne peut prendre cette clé d'avance.
            return $this->depot->transitionner($ws, $id, 'en_pause', $version, 'freins', $motif, "frein:{$id}:{$version}");
        });
    }

    /** programmee -> en_cours : exige séquence, au moins un inscrit, préparation terminée (ou au fil de l'eau), aucun frein ; relance la séquence. */
    public function lancer(string $ws, string $id, string $auteur, ?string $cle): \stdClass
    {
        return $this->relancer($ws, $id, 'programmee', 'lancer', $auteur, $cle);
    }

    public function reprendre(string $ws, string $id, string $auteur, ?string $cle): \stdClass
    {
        return $this->relancer($ws, $id, 'en_pause', 'reprise', $auteur, $cle);
    }

    /** Étapes de « lancer » (cahier L5-A 2.3) ; « reprendre » en saute 4 et 6 (une campagne en pause a déjà tout cela). */
    private function relancer(string $ws, string $id, string $depart, string $motif, string $auteur, ?string $cle): \stdClass
    {
        return $this->sousVerrou($ws, $id, function () use ($ws, $id, $depart, $motif, $auteur, $cle): \stdClass {
            $c = $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
            if ($cle !== null && $this->depot->rejeu($ws, $id, 'en_cours', $cle)) {
                return $c;   // rejeu : rien d'écrit, aucun contrôle (une clé rejouée après une pause rend « en_pause »)
            }
            if ($c->statut !== $depart) {
                throw CampagneRefusee::transition($c->statut, 'en_cours');
            }
            $m = DB::selectOne('SELECT etat, compteurs, motif FROM envoi_campagnes_materialisations WHERE workspace_id = ? AND campagne_id = ? FOR SHARE', [$ws, $id]);
            $compteurs = $m === null ? [] : (array) json_decode((string) $m->compteurs, true);
            if ($m?->etat === 'bloquee') {   // avant « sans séquence » : une préparation bloquée n'a jamais de séquence, le motif est plus utile
                throw CampagneRefusee::materialisationBloquee((string) $m->motif);
            }
            if ($motif === 'lancer' && AppartenanceCible::supprimee($ws, (string) $c->cible)) {   // supprimée APRÈS le lancement seulement, les inscrits continuent
                throw CampagneRefusee::materialisationBloquee('cible_introuvable');
            }
            if ($c->sequence_id === null) {
                throw CampagneRefusee::sansSequence('en_cours', 'La campagne n\'a pas encore de séquence : elle sera préparée automatiquement ; si des boîtes ou un plafond sont choisis, la préparation attend le transport.');
            }
            $this->verrouSequence($ws, (string) $c->sequence_id);
            if ($m === null || ($m->etat !== 'terminee' && ! $this->partAuFilDeLEau($ws, $c, $motif))) {
                throw CampagneRefusee::materialisationEnCours((int) ($compteurs['inscrits'] ?? 0), isset($compteurs['membres']) ? (int) $compteurs['membres'] : null);
            }
            if ($motif === 'lancer' && $m->etat === 'terminee' && (int) ($compteurs['inscrits'] ?? 0) === 0) {
                throw CampagneRefusee::aucunDestinataire();   // on ne lance jamais une campagne vide
            }
            if ($this->socle->toutArreter($ws)) {
                throw CampagneRefusee::frein('frein_arret_general', 'Reprise impossible : l’arrêt général est armé pour cet espace.');
            }
            $pauses = $this->chauffe->pausesActives($ws, new DateTimeImmutable('now'));
            if ($pauses !== []) {
                throw CampagneRefusee::frein('frein_pause_automatique', 'Reprise impossible : une pause automatique est active (frein de réputation ou de chauffe).' . PhrasePauses::decrire($pauses));
            }
            if ($this->depot->transitionner($ws, $id, 'en_cours', (int) $c->version, $auteur, $motif, $cle ?? "auto:{$motif}:{$id}:{$c->version}")) {
                $this->relancerSequence($ws, (string) $c->sequence_id, 'campagne:' . $motif);
            }

            return $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
        });
    }

    /**
     * Préparation inachevée qu'on laisse partir : au moins un inscrit, rien qui la bloque et, pour « lancer », un calendrier plein (la suite
     * s'ajoute au fil des jours). « Reprendre » n'exige pas le calendrier plein : la préparation ne tourne pas pendant une pause, des places
     * se libèrent, et l'exiger interdirait de reprendre pour toujours. Décidé sur des codes et un calcul, jamais sur le texte d'un message.
     * « Inscrit » se lit dans les inscriptions (comme la garde de la base) : les compteurs repartent de zéro quand le segment est recalculé.
     */
    private function partAuFilDeLEau(string $ws, \stdClass $c, string $motif): bool
    {
        if (! DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('sequence_id', $c->sequence_id)->exists()) {
            return false;
        }
        $blocage = (new RaisonBlocage)->pour($ws, [$c])[$c->id]['code'] ?? null;
        if (in_array($blocage, ['reglage_non_applique', 'preparation_bloquee', 'segment_incomplet'], true)) {
            return false;
        }

        return $motif !== 'lancer' || $this->materialisation->horizonPlein($ws, $c, Carbon::now()->toDateTimeImmutable());
    }

    /** Écrit « reprise » sur la séquence si son dernier geste est « pause » ; un refus de la base (P0001) annule TOUT (même transaction). */
    private function relancerSequence(string $ws, string $sequence, string $auteur): void
    {
        $dernier = DB::selectOne('SELECT geste FROM envoi_sequences_gestes WHERE workspace_id = ? AND sequence_id = ? ORDER BY cree_le DESC, id DESC LIMIT 1', [$ws, $sequence]);
        if ($dernier?->geste !== 'pause') {
            return;
        }
        try {
            DB::insert('INSERT INTO envoi_sequences_gestes (workspace_id, sequence_id, geste, auteur) VALUES (?, ?, \'reprise\', ?)', [$ws, $sequence, $auteur]);
        } catch (QueryException $e) {
            throw $e->getCode() === 'P0001' ? CampagneRefusee::repriseRefuseeBase() : $e;
        }
    }

    /** Ordre fixe des verrous : espace, campagne, séquence (même clé que DepotSequences::geste). */
    private function verrouSequence(string $ws, string $sequence): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_sequence_geste|' . $ws . '|' . $sequence]);
    }

    /** Irréversible : « terminee » n'a aucune sortie dans la matrice (et la base la porte aussi). Ferme les inscriptions (premier lot). */
    public function terminer(string $ws, string $id, string $auteur, ?string $cle): \stdClass
    {
        return $this->transition($ws, $id, 'terminee', 'terminer', $auteur, $cle, true);
    }

    /**
     * Arrêter (L5-B) : programmee reliée, en_cours ou en_pause -> arretee ; le déclencheur met la séquence en pause, puis les inscriptions
     * actives sont fermées (premier lot, même transaction ; le reste par la commande). Aucun frein : arrêter est toujours permis.
     */
    public function arreter(string $ws, string $id, string $auteur, ?string $cle): \stdClass
    {
        return $this->transition($ws, $id, 'arretee', 'arreter', $auteur, $cle, true);
    }

    /**
     * Copie en BROUILLON (version 1, sans séquence, sans date) : jamais une campagne validée. Une clé rejouée rend la même copie.
     *
     * @param  string|null  $compte  identifiant du compte qui copie : il devient le créateur, seul à pouvoir valider la copie ; `$auteur` (nom affichable) va au journal
     * @param  array{nom: string, garder_cible: bool, garder_messages: bool, exclure_deja_recus?: bool, meme_campagne?: bool}  $options  `meme_campagne` absent = comme `garder_cible`
     */
    public function dupliquer(string $ws, string $id, array $options, string $auteur, ?string $cle, ?string $compte = null): \stdClass
    {
        return $this->sousVerrou($ws, $id, function () use ($ws, $id, $options, $auteur, $cle, $compte): \stdClass {
            $source = $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
            if ($cle !== null && ($deja = $this->dejaFait($ws, 'campagne.dupliquer', $cle, $id)) !== null) {
                return $this->depot->lire($ws, (string) $deja['copie']) ?? throw CampagneRefusee::introuvable();
            }
            $cible = $options['garder_cible']
                ? (array) json_decode($source->cible, true)
                : ['type' => 'liste', 'reference' => 'a-choisir', 'libelle' => 'À choisir'];
            $origine = (array) json_decode($source->saisie, true);
            $saisie = $options['garder_messages'] ? $origine : [];
            $filtres = [];
            if ($options['garder_cible']) {
                // La même cible, c'est aussi ses exclusions et son filtre d'origine, avec ou sans les messages : les perdre élargirait l'envoi sans le dire.
                if (isset($origine['contenu']['cible'])) {
                    $saisie['contenu']['cible'] = $origine['contenu']['cible'];
                }
                if (isset($origine['exclure_campagnes'])) {
                    $saisie['exclure_campagnes'] = $origine['exclure_campagnes'];
                    $saisie['contenu']['exclure_campagnes'] = $origine['exclure_campagnes'];
                }
                foreach (['filtre_origine', 'filtre_origine_contenu'] as $colonne) {
                    if (isset($source->{$colonne})) {
                        $filtres[$colonne] = json_decode((string) $source->{$colonne}, true);
                    }
                }
            }
            if (! $options['garder_cible']) {
                unset($saisie['exclure_campagnes'], $saisie['contenu']['exclure_campagnes']);
            }
            unset($saisie['contenu']['debut_le']);   // la date de la source ne vaut pas pour la copie : passée, elle partirait dès la validation
            if (! RaisonBlocage::reglagesAppliques()) {
                unset($saisie['contenu']['plafond_jour']);   // non pris en charge : la copie resterait « programmée » sans se préparer
            }
            unset($saisie['exclure_deja_recus']);   // le choix du geste l'emporte sur celui de la source ; absent = exclure
            if (($options['exclure_deja_recus'] ?? true) === false) {   // gardé même sans les messages : l'assistant le relit
                $saisie['exclure_deja_recus'] = false;
            }
            // « La même campagne, pour les nouveaux » : la famille de la source, et donc jamais deux fois la même entreprise.
            $famille = ($options['meme_campagne'] ?? $options['garder_cible']) ? (string) ($source->famille_id ?? $source->id) : null;
            $copie = $this->depot->creer($ws, $options['nom'], $cible, self::boites($source->boites), (int) $source->nb_etapes, $saisie, $compte ?? $auteur, $filtres, $famille);
            $this->noter($ws, 'campagne.dupliquer', $auteur, ['cle' => $cle, 'source' => $id, 'copie' => $copie]);

            return $this->depot->lire($ws, $copie) ?? throw CampagneRefusee::introuvable();
        });
    }

    /**
     * Date du prochain envoi : campagne « programmee » seulement (une campagne commencée est refusée), strictement dans le futur et dans la
     * fenêtre configurée. Les premiers messages déjà préparés sont déplacés dans la même transaction. La même date redemandée (sans clé, ou
     * avec une nouvelle clé) les replace à nouveau, par exemple après un plafond nul ; le rejeu d'une clé ne fait rien.
     */
    public function changerDate(string $ws, string $id, DateTimeImmutable $le, string $auteur, ?string $cle): \stdClass
    {
        return $this->sousVerrou($ws, $id, function () use ($ws, $id, $le, $auteur, $cle): \stdClass {
            $c = $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
            if ($cle !== null && $this->dejaFait($ws, 'campagne.date', $cle, $id) !== null) {
                return $c;   // rejeu : déjà appliqué
            }
            if ($c->statut !== 'programmee') {
                throw CampagneRefusee::transition($c->statut, 'nouvelle date');
            }
            $maintenant = Carbon::now()->toDateTimeImmutable();
            $fenetre = (int) config('envoi.campagne_date_fenetre_jours', 90);
            if ($le <= $maintenant) {
                throw CampagneRefusee::contenu('la date doit être dans le futur');
            }
            if ($le > $maintenant->modify("+{$fenetre} days")) {
                throw CampagneRefusee::contenu("la date doit tomber dans les {$fenetre} prochains jours");
            }
            $memeDate = $c->envoi_prevu_le !== null && (new DateTimeImmutable((string) $c->envoi_prevu_le))->getTimestamp() === $le->getTimestamp();
            if (! $memeDate) {
                $this->depot->changerDate($ws, $id, (int) $c->version, $le);
            }
            if ($c->sequence_id !== null) {
                $this->reetalement->suivreLaDate($ws, (string) $c->sequence_id, $maintenant);
            }
            if ($memeDate && $cle === null) {
                return $c;   // double clic : la date ne change pas, rien à journaliser
            }
            $this->noter($ws, 'campagne.date', $auteur, ['cle' => $cle, 'campagne' => $id, 'le' => $le->format('c')]);

            return $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
        });
    }

    private function transition(string $ws, string $id, string $vers, string $geste, string $auteur, ?string $cle, bool $clore = false): \stdClass
    {
        return $this->sousVerrou($ws, $id, function () use ($ws, $id, $vers, $geste, $auteur, $cle, $clore): \stdClass {
            $c = $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
            if ($vers === 'arretee' && $c->statut === 'programmee' && $c->sequence_id === null) {
                throw CampagneRefusee::sansSequence($vers, 'Cette campagne n\'a pas encore de séquence : renvoyez-la à valider (annulation de la validation) au lieu de l\'arrêter.');
            }
            if ($c->sequence_id !== null) {
                $this->verrouSequence($ws, (string) $c->sequence_id);   // le déclencheur écrira le geste « pause » de la séquence
            }
            $fait = $this->depot->transitionner($ws, $id, $vers, (int) $c->version, $auteur, $geste, $cle ?? "auto:{$geste}:{$id}:{$c->version}");
            if ($fait && $clore) {
                $this->cloture->clore($ws, $id, new DateTimeImmutable('now'));   // rejeu (false) : déjà fait, rien à fermer ici
            }

            return $this->depot->lire($ws, $id) ?? throw CampagneRefusee::introuvable();
        });
    }

    /**
     * Verrous de DepotCampagnes::sousVerrou (espace puis campagne) dans UNE transaction ; `lock_timeout` est posé AVANT, dans la transaction
     * englobante (posé après, l'attente des verrous serait sans borne).
     *
     * @template T
     *
     * @param  \Closure(): T  $f
     * @return T
     */
    private function sousVerrou(string $ws, string $id, \Closure $f): mixed
    {
        try {
            return DB::transaction(function () use ($ws, $id, $f) {
                DB::statement("SET LOCAL lock_timeout = '5s'");

                return $this->depot->sousVerrou($ws, $id, $f);
            });
        } catch (QueryException $e) {
            $etat = (string) $e->getCode();
            if ($etat === '25P02') {
                // La remise du contexte d'espace, dans la transaction avortée, masque l'erreur d'origine : elle reste dans la chaîne.
                $etat = self::etatOrigine($e);
                // Jamais le message de la base : il porte la requête et ses valeurs.
                Log::log(
                    in_array($etat, self::CONCURRENCE, true) ? 'warning' : 'error',
                    'envoi.geste_campagne_transaction_avortee',
                    ['workspace_id' => $ws, 'campagne_id' => $id, 'origine_sqlstate' => $etat],
                );
            }
            throw in_array($etat, self::CONCURRENCE, true) ? CampagneRefusee::concurrence() : $e;
        }
    }

    /** Premier état SQL de la chaîne qui n'est pas « transaction avortée » ; 25P02 s'il n'y en a aucun. */
    private static function etatOrigine(\Throwable $e): string
    {
        while (($e = $e->getPrevious()) !== null) {
            $etat = $e->getCode();
            if (is_string($etat) && $etat !== '25P02') {
                return $etat;
            }
        }

        return '25P02';
    }

    /** @param array<string, mixed> $details */
    private function noter(string $ws, string $commande, string $auteur, array $details): void
    {
        $this->socle->journaliser($ws, $commande, $auteur, $details);
    }

    /**
     * Retrouve un geste déjà journalisé sous cette clé ; une clé prise pour une AUTRE campagne est un refus.
     *
     * @return ?array<string, mixed>
     */
    private function dejaFait(string $ws, string $commande, string $cle, string $campagne): ?array
    {
        $ligne = DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', $commande)
            ->whereRaw("(details::jsonb)->>'cle' = ?", [$cle])->first(['details']);
        if ($ligne === null) {
            return null;
        }
        $d = (array) json_decode($ligne->details, true);
        if (($d['source'] ?? $d['campagne'] ?? null) !== $campagne) {
            throw CampagneRefusee::cleReutilisee();
        }

        return $d;
    }

    /** @return list<string> */
    private static function boites(string $pg): array
    {
        $interieur = trim($pg, '{}');

        return $interieur === '' ? [] : explode(',', $interieur);
    }
}
