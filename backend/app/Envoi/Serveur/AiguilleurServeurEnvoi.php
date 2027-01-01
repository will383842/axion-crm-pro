<?php

namespace App\Envoi\Serveur;

use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Contrat\EtatMessage;
use App\Envoi\Contrat\EtatReprise;
use App\Envoi\Contrat\EtatServeur;
use App\Envoi\Contrat\LotEvenements;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\RepriseDatee;
use App\Envoi\Contrat\RepriseEspace;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\SanteServeur;
use App\Envoi\Contrat\SanteTemoins;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use App\Envoi\Smtp\DepotBoites;
use App\Envoi\Temoins\PreuveDomaine;
use App\Support\WorkspaceContext;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Aiguilleur par domaine (D11) : serveur interne de `PasserelleLocale`. Choisit l'adaptateur selon le domaine de l'expéditeur
 * (`envoi_domaines.adaptateur` : faux, kumo, smtp). Un adaptateur RÉEL n'est atteint que si LES TROIS conditions valent :
 *   1. `PorteEnvoiReelle::ouverte()` ;
 *   2. dernière décision de feu vert = « accorde » ET conditions pour CONTINUER remplies MAINTENANT (`ListeFeuVert::motifsDeNePasContinuer`) ;
 *      (essai aux témoins seulement : `ListeFeuVert::motifsDeNePasEssayer` à la place) ;
 *   3. dernier contrôle DNS du jour (Europe/Paris) du domaine : `pret = true` et `pause = false`, lu en base, jamais résolu ; et aucun
 *      défaut propre à ce domaine, ni mise à l'écart (`ListeFeuVert::motifsDuDomaine`).
 * Sinon : `EnvoiRefuse` de code ATTENTE (report sans compteur), JAMAIS de repli silencieux sur le faux serveur.
 * N'implémente PAS `RenvoiParMemeCle` : un rejeu de clé `reservee` ou `a_verifier` n'est jamais renvoyé, quel que soit l'adaptateur.
 * Les adaptateurs réels sont construits à la demande par des fabriques `(espace, domaine)` (jamais au chargement, JAMAIS mis en cache :
 * l'aiguilleur vit dans un singleton, un worker de longue durée servirait sinon l'adaptateur de l'espace A à l'espace B ; l'état vit
 * dans le registre). Une fabrique n'ouvre AUCUNE connexion à la construction : aucune connexion réseau ici.
 */
final class AiguilleurServeurEnvoi implements RepriseEspace, SanteTemoins, ServeurEnvoi
{
    /**
     * @param  array<string, Closure(string $workspaceId, string $domaine): ServeurEnvoi>  $fabriques  adaptateurs réels (`kumo`, `smtp`), appelés seulement quand les trois conditions valent (sauf `pause()`)
     * @param  Closure(): bool  $porte  `PorteEnvoiReelle::ouverte()`
     * @param  Closure(): ListeFeuVert  $liste  liste des points du feu vert (lue à chaque appel)
     * @param  (Closure(): list<array{workspace_id: string, domaine: string, adaptateur: string}>)|null  $couplesPortes  lecteur des couples (espace, domaine, adaptateur réel) (défaut : `envoi_couples_reels_portes()`)
     * @param  (Closure(): ?string)|null  $motifFermeture  `PorteEnvoiReelle::motifFermeture()`, pour dire la vraie raison d'une porte fermée
     */
    public function __construct(
        private readonly ServeurEnvoi $faux,
        private readonly array $fabriques,
        private readonly Closure $porte,
        private readonly Closure $liste,
        private readonly ?Closure $maintenant = null,
        private readonly ?Closure $couplesPortes = null,
        private readonly GardeConformiteSortie $garde = new GardeConformiteSortie,
        private readonly JournalCommandes $journal = new JournalCommandes,
        private readonly ?Closure $motifFermeture = null,
    ) {}

    public function injecter(MessageAEnvoyer $message): ResultatInjection
    {
        $ws = $message->workspaceId;
        if (WorkspaceContext::current() !== $ws) { // F2 : contexte absent compris, AVANT toute lecture
            throw EnvoiRefuse::autreEspace();
        }
        $domaine = Fournisseur::domaine($message->expediteur);
        $adaptateur = self::lue('domaine d’envoi', fn (): ?string => $this->adaptateurDuDomaine($ws, $domaine));
        if ($adaptateur === null) {
            throw EnvoiRefuse::conditionNonRemplie('domaine_inconnu');
        }
        $ouverte = ($this->porte)();
        if ($adaptateur === 'faux') {
            if ($ouverte) {
                throw EnvoiRefuse::conditionNonRemplie('domaine_sur_faux_serveur');
            }

            return $this->faux->injecter($message);
        }
        if (! $ouverte) {
            throw EnvoiRefuse::conditionNonRemplie('envoi_reel_inactif');
        }
        if ($message->essaiTemoin) { // avant ou après l'ouverture : `PorteTemoins` a vérifié le destinataire, ici les points
            $motifs = $this->motifsTemoins($ws);
            if ($motifs !== []) {
                throw EnvoiRefuse::conditionNonRemplie('à corriger avant d’écrire aux témoins : ' . implode(', ', $motifs));
            }
        } elseif (! $this->feuVertAccorde($ws)) {
            throw EnvoiRefuse::conditionNonRemplie('feu_vert_non_accorde');
        }
        if (! self::lue('contrôle DNS', fn (): bool => $this->dnsVertDuJour($ws, $domaine))) {
            throw EnvoiRefuse::conditionNonRemplie('dns_non_vert');
        }
        // Le feu vert vaut dès qu'UN domaine est bon : celui de ce message doit l'être aussi, sinon lui seul attend.
        $defauts = self::lue('état du domaine d’envoi', fn (): array => ($this->liste)()->motifsDuDomaine($ws, $domaine));
        if ($defauts !== []) {
            throw EnvoiRefuse::conditionNonRemplie('domaine_en_defaut : ' . implode(', ', $defauts));
        }
        // Hors mode témoins (vrais destinataires) : le domaine doit avoir atteint les six témoins récemment. Comme pour le frein « famille
        // non mesurée », une réponse écrite à la main à quelqu'un qui nous a écrit n'est pas retenue.
        if (! $message->essaiTemoin && ! $message->reponseManuelle && ! self::lue('preuve aux témoins', fn (): bool => $this->enModeTemoins($ws) || (new PreuveDomaine)->fraiche($ws, $domaine, $this->maintenant === null ? null : ($this->maintenant)()))) {
            throw EnvoiRefuse::conditionNonRemplie('domaine_sans_essai_temoin');
        }

        $this->garde->verifier($message->corps); // E6 : adaptateurs réels seulement, avant la fabrique

        return $this->adaptateur($adaptateur, $ws, $domaine)->injecter($message);
    }

    /**
     * L'adaptateur qui a pris l'injection est résolu à partir de l'identifiant RENDU par `injecter` (contrat du kit de conformité),
     * dans le contexte d'espace (RLS), jamais deviné par `actifs()[0]` : `envoi_injections_locales` d'abord (faux, kumo, et smtp si
     * une ligne y existe), PUIS `envoi_injections_smtp` (l'identifiant rendu par l'adaptateur smtp est l'UUID de cette table).
     * Kumo : depuis C1 l'identifiant du registre (`envoi_injections_locales.id_injection`, `adaptateur = 'kumo'`) EST l'identifiant posté à
     * Kumo (`id_injection` de `/v1/injections`) : ce chemin est celui de la production. Sans ligne (faux serveur : « sim-N », non UUID) : le faux
     * serveur répond s'il est le seul actif (aucun adaptateur réel autorisé), sinon `Inconnu`. Un adaptateur réel n'est interrogé que si
     * les trois conditions valent encore. Le domaine passé à la fabrique est celui de la boîte pour smtp quand il est connu ; sinon le
     * premier domaine vert de l'adaptateur (limite : `envoi_injections_locales` ne porte pas le domaine).
     */
    public function etatEnvoi(string $idInjection): EtatMessage
    {
        $ws = WorkspaceContext::current();
        if ($ws === null) {
            return $this->faux->etatEnvoi($idInjection);
        }
        $trouve = Str::isUuid($idInjection) ? $this->adaptateurDeLInjection($ws, $idInjection) : null;
        $actifs = $this->actifs();
        if ($trouve === null) {
            return $actifs === [] ? $this->faux->etatEnvoi($idInjection) : EtatMessage::Inconnu;
        }
        [$adaptateur, $domaineConnu] = $trouve;
        if ($adaptateur === 'faux') {
            return $this->faux->etatEnvoi($idInjection);
        }
        $domaine = $domaineConnu ?? ($actifs[$adaptateur] ?? null);

        return isset($actifs[$adaptateur]) && $domaine !== null ? $this->adaptateur($adaptateur, $ws, $domaine)->etatEnvoi($idInjection) : EtatMessage::Inconnu;
    }

    /** @return array{0: string, 1: ?string}|null [adaptateur, domaine connu de l'injection] ; lectures sous le contexte et la RLS de l'espace */
    private function adaptateurDeLInjection(string $ws, string $id): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): ?array {
            $l = DB::selectOne('SELECT adaptateur FROM envoi_injections_locales WHERE workspace_id = ? AND id_injection = ?', [$ws, $id]);
            if ($l !== null) {
                return [(string) $l->adaptateur, null];
            }
            $s = DB::selectOne('SELECT b.adresse FROM envoi_injections_smtp i JOIN envoi_boites b ON b.id = i.boite_id WHERE i.workspace_id = ? AND i.id_injection = ?', [$ws, $id]);
            if ($s === null) {
                return null;
            }
            $domaine = strtolower(substr((string) strrchr((string) $s->adresse, '@'), 1));

            return ['smtp', $domaine === '' ? null : $domaine];
        });
    }

    /**
     * Sens sûr : pause GLOBALE (M1). Transmise à CHAQUE couple (espace, domaine, adaptateur réel) lu par la fonction
     * `envoi_couples_reels_portes()` (RLS contournée par la fonction, jamais par un SELECT direct), quel que soit le contexte courant,
     * MÊME porte fermée, sans feu vert ni DNS. Chaque fabrique reçoit SON espace et SON domaine (jamais '' ni l'espace courant).
     * Le stop gagne : chaque couple est tenté, la première erreur est relancée à la fin. Dédoublonné par (espace, adaptateur, domaine) seulement.
     */
    public function pause(): void
    {
        $this->faux->pause();
        $premiere = null;
        $vus = [];
        foreach ($this->couples() as $c) {
            $cle = $c['workspace_id'] . '|' . $c['adaptateur'] . '|' . $c['domaine'];
            if (isset($vus[$cle])) {
                continue;
            }
            $vus[$cle] = true;
            $echec = $this->pauserCouple($c);
            $premiere ??= $echec; // le stop gagne : les autres couples sont tout de même interrogés
        }
        if ($premiere !== null) {
            throw $premiere;
        }
    }

    /** Contrat `ServeurEnvoi` : ne dit pas ce qui reste en pause. `envoi:reprendre` passe par {@see self::reprendreEspace()}. */
    public function reprise(): void
    {
        $ws = (string) WorkspaceContext::current();
        $actifs = $this->actifs();
        if ($actifs === []) {
            $this->faux->reprise();

            return;
        }
        foreach ($actifs as $nom => $domaine) {
            $this->adaptateur($nom, $ws, $domaine)->reprise();
        }
    }

    /**
     * Reprise de l'espace du contexte, avec l'état CONSTATÉ après coup (journal des commandes et registre relus). Mêmes conditions que
     * l'envoi (porte, feu vert, DNS) : lever la pause du serveur laisserait partir ce qu'il garde en file. Si l'une manque, aucune commande
     * n'est envoyée et ce qui reste en pause est dit. Une boîte n'est jamais reprise ici : sa cause doit être vérifiée.
     */
    public function reprendreEspace(int $repere): array
    {
        $ws = WorkspaceContext::require('reprise de l’envoi d’un espace');
        $this->faux->reprise();
        [$serveurs, $registre] = $this->etatKumo($ws);
        $enCause = array_filter($serveurs, static fn (array $s): bool => $s['actif'] && in_array($s['etat'], ['pause', 'inconnu'], true));

        return $this->constater($ws, $registre || $enCause !== [], $registre || $enCause !== [] ? $this->reprendreKumo($ws, $repere) : null);
    }

    public function repauserEspace(): array
    {
        $ws = WorkspaceContext::require('pause de l’envoi d’un espace');
        $this->faux->pause();
        foreach ($this->couples() as $c) {
            if ($c['workspace_id'] === $ws && $c['adaptateur'] === 'kumo') {
                $this->pauserCouple($c);
                break; // un seul serveur par espace
            }
        }

        return $this->constater($ws, true, 'arrêt demandé pendant la reprise.');
    }

    /** @param array{workspace_id: string, domaine: string, adaptateur: string} $c */
    private function pauserCouple(array $c): ?Throwable
    {
        try {
            $this->adaptateur($c['adaptateur'], $c['workspace_id'], $c['domaine'])->pause();

            return null;
        } catch (Throwable $e) {
            if ($c['adaptateur'] === 'kumo') {
                // Adaptateur impossible à construire (serveur ambigu, clé absente) : l'arrêt est au moins posé, et daté, au registre local.
                try {
                    app(RegistreInjections::class)->fixerPause($c['workspace_id'], true);
                } catch (Throwable $x) {
                    Log::critical('envoi.pause_registre_en_echec', ['workspace_id' => $c['workspace_id'], 'classe' => $x::class]);
                }
            }

            return $e;
        }
    }

    /** @return list<EtatReprise> état lu en base ; `$raison` : pourquoi ce n'est pas repris */
    private function constater(string $ws, bool $kumo, ?string $raison): array
    {
        [$serveurs, $registre] = $this->etatKumo($ws);
        $etats = [];
        if ($kumo) {
            foreach ($serveurs as $s) {
                if ($s['actif'] && ! ($s['etat'] === 'aucune' && $raison === null)) {
                    $etats[] = new EtatReprise("serveur « {$s['source']} »", match ($s['etat']) {
                        'repris' => EtatReprise::REPRIS, 'pause' => EtatReprise::EN_PAUSE, default => EtatReprise::INCONNU,
                    }, $s['etat'] === 'repris' ? '' : ($raison ?? 'relancer envoi:reprendre.'));
                }
            }
            $etats[] = new EtatReprise('registre local', $registre ? EtatReprise::EN_PAUSE : EtatReprise::REPRIS, $registre ? ($raison ?? 'relancer envoi:reprendre.') : '');
        }
        foreach ($serveurs as $s) {
            if ($etats !== [] && ! $s['actif'] && in_array($s['etat'], ['pause', 'inconnu'], true)) {
                $etats[] = new EtatReprise("serveur « {$s['source']} »", EtatReprise::HORS_SERVICE, 'désactivé, laissé en pause ; l’envoi ne s’en sert pas. Le réactiver puis relancer envoi:reprendre s’il doit resservir.');
            }
        }
        foreach (WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('etat', 'en_pause')->where('pause_motif', DepotBoites::MOTIF_TOUT_ARRETER)->orderBy('id')->pluck('id')) as $boite) {
            $etats[] = new EtatReprise("boîte {$boite}", EtatReprise::EN_PAUSE, "la lever par envoi:boite-lever-pause {$ws} {$boite} --auteur= --motif=");
        }

        return $etats;
    }

    /** @return string|null raison (et geste) si la reprise n'a pas été menée à bien, null si la commande est passée */
    private function reprendreKumo(string $ws, int $repere): ?string
    {
        if (! ($this->porte)()) {
            $motif = $this->motifFermeture === null ? null : ($this->motifFermeture)();
            if ($motif !== null && (bool) config('envoi.reel_actif')) {
                return "envoi fermé, aucune commande n’a été envoyée au serveur : {$motif}. Ensuite, relancer envoi:reprendre.";
            }

            return 'envoi réel éteint, aucune commande n’a été envoyée au serveur. Quand le responsable du projet aura rallumé ENVOI_REEL_ACTIF, relancer envoi:reprendre.';
        }
        $motifs = $this->motifsFeuVert($ws);
        if ($motifs !== [] && ! $this->filePourTemoinsSeuls($ws)) {
            return 'le feu vert ne permet pas de continuer (' . implode(', ', $motifs) . '). Corriger ces points, puis relancer envoi:reprendre.'
                . ($this->journal->rattrape($ws) ? ' Après une restauration, pour écrire aux seuls témoins avant le feu vert : envoi:restauration-file-vide.' : '');
        }
        $domaines = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->where('adaptateur', 'kumo')->orderBy('nom')->pluck('nom')->all());
        if ($domaines === []) {
            return 'aucun domaine n’est relié au serveur d’envoi. En relier un (envoi:domaine-adaptateur), puis relancer envoi:reprendre.';
        }
        foreach ($domaines as $domaine) {
            if (! $this->dnsVertDuJour($ws, (string) $domaine)) {
                continue;
            }
            try {
                $adaptateur = $this->adaptateur('kumo', $ws, (string) $domaine); // un seul serveur par espace : le premier domaine vert suffit
                $adaptateur instanceof RepriseDatee ? $adaptateur->reprendreDepuis($repere) : $adaptateur->reprise();

                return null;
            } catch (EnvoiRefuse|ServeurEnvoiRefuse $e) { // messages sans secret ni extrait de réponse
                return $e->getMessage() . ' Corriger, puis relancer envoi:reprendre.';
            } catch (Throwable $e) {
                Log::error('envoi.reprise_en_echec', ['workspace_id' => $ws, 'classe' => $e::class]);

                return 'erreur inattendue (' . class_basename($e) . ', voir le journal). Relancer envoi:reprendre.';
            }
        }

        return 'aucun domaine relié n’a de contrôle DNS vert aujourd’hui. Lancer envoi:controle-dns, corriger, puis relancer envoi:reprendre.';
    }

    /** @return array{0: list<array{source: string, actif: bool, etat: string}>, 1: bool} serveurs de l'espace, registre en pause */
    private function etatKumo(string $ws): array
    {
        return [$this->journal->etatServeurs($ws), WorkspaceContext::run($ws, fn (): bool => (bool) DB::table('envoi_kumo_etat')->where('workspace_id', $ws)->value('en_pause'))];
    }

    public function modeTemoins(): bool
    {
        return true; // décidé par la passerelle (drapeau en base), jamais par l'adaptateur
    }

    public function etat(): EtatServeur
    {
        $actifs = $this->actifs();
        if ($actifs === []) {
            return $this->faux->etat();
        }
        $pause = false;
        $injectes = 0;
        $ws = (string) WorkspaceContext::current();
        foreach ($actifs as $nom => $domaine) {
            $e = $this->adaptateur($nom, $ws, $domaine)->etat();
            $pause = $pause || $e->enPause;
            $injectes += $e->injectes;
        }

        return new EtatServeur($pause, $injectes);
    }

    /** Hors contexte ou sans adaptateur autorisé : `ok = false`, aucun adaptateur interrogé (la passerelle ne note alors aucun battement). */
    public function sante(): SanteServeur
    {
        return $this->santeDe($this->actifs());
    }

    /** Mêmes conditions que l'essai aux témoins (contrôles de moins de quinze minutes exceptés), à la place du feu vert accordé. */
    public function santeAvantFeuVert(): SanteServeur
    {
        return $this->santeDe($this->actifs(avantFeuVert: true));
    }

    /** @param  array<string, string>  $actifs */
    private function santeDe(array $actifs): SanteServeur
    {
        if ($actifs === []) {
            return new SanteServeur(false, 'aucun adaptateur réel');
        }
        $ok = true;
        $details = [];
        $ws = (string) WorkspaceContext::current();
        foreach ($actifs as $nom => $domaine) {
            $s = $this->adaptateur($nom, $ws, $domaine)->sante();
            $ok = $ok && $s->ok;
            $details[] = $nom . ' : ' . ($s->ok ? 'ok' : 'ko'); // F3 : le detail de l'adaptateur n'est jamais recopié
        }

        return new SanteServeur($ok, implode(' ; ', $details));
    }

    public function lireEvenements(?string $curseur, int $limite = 100): LotEvenements
    {
        $actifs = $this->actifs();
        if ($actifs === []) {
            return $this->faux->lireEvenements($curseur, $limite);
        }
        $nom = array_key_first($actifs);

        return $this->adaptateur($nom, (string) WorkspaceContext::current(), $actifs[$nom])->lireEvenements($curseur, $limite);
    }

    // ── lectures ─────────────────────────────────────────────────────────────

    /** Construit à chaque appel, pour l'espace et le domaine donnés : aucun cache (voir l'en-tête de classe). */
    private function adaptateur(string $nom, string $workspaceId, string $domaine): ServeurEnvoi
    {
        if (! isset($this->fabriques[$nom])) {
            throw EnvoiRefuse::conditionNonRemplie('adaptateur_indisponible');
        }

        return ($this->fabriques[$nom])($workspaceId, $domaine);
    }

    /** @return list<array{workspace_id: string, domaine: string, adaptateur: string}> couples réels, TOUS espaces (lecture par la fonction, sans contexte) */
    private function couples(): array
    {
        if ($this->couplesPortes !== null) {
            return ($this->couplesPortes)();
        }

        return array_values(array_map(
            static fn ($l): array => ['workspace_id' => (string) $l->workspace_id, 'domaine' => (string) $l->domaine, 'adaptateur' => (string) $l->adaptateur],
            DB::select('SELECT workspace_id, domaine, adaptateur FROM envoi_couples_reels_portes()'),
        ));
    }

    /**
     * Lecture AVANT tout appel à l'adaptateur : en échec, rien n'est parti. Attente, jamais « issue incertaine ».
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    private static function lue(string $quoi, Closure $lecture): mixed
    {
        try {
            return $lecture();
        } catch (Throwable $e) {
            Log::error('envoi.aiguilleur : lecture impossible, aucun envoi.', ['lecture' => $quoi, 'exception' => $e::class]);
            throw EnvoiRefuse::lectureImpossible($quoi);
        }
    }

    private function adaptateurDuDomaine(string $ws, string $domaine): ?string
    {
        $l = WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT adaptateur FROM envoi_domaines WHERE workspace_id = ? AND nom = ?', [$ws, $domaine]));

        return $l === null ? null : (string) $l->adaptateur;
    }

    /**
     * Adaptateurs réels dont les trois conditions valent pour AU MOINS UN domaine de l'espace courant (nom => premier domaine vert).
     * Hors contexte : aucun.
     *
     * @return array<string, string>
     */
    private function actifs(bool $avantFeuVert = false): array
    {
        $ws = WorkspaceContext::current();
        if ($ws === null || ! ($this->porte)() || ! ($avantFeuVert ? $this->temoinsPrets($ws) : $this->feuVertAccorde($ws))) {
            return [];
        }
        $domaines = WorkspaceContext::run($ws, fn () => DB::select("SELECT nom, adaptateur FROM envoi_domaines WHERE workspace_id = ? AND adaptateur <> 'faux' ORDER BY adaptateur, nom", [$ws]));
        $actifs = [];
        foreach ($domaines as $d) {
            if (! isset($actifs[(string) $d->adaptateur]) && $this->dnsVertDuJour($ws, (string) $d->nom)) {
                $actifs[(string) $d->adaptateur] = (string) $d->nom;
            }
        }

        return $actifs;
    }

    /**
     * Le feu vert vaut encore maintenant (`ListeFeuVert::motifsDeNePasContinuer`, même règle que le chef d'orchestre). Lecture impossible :
     * refus CERTAIN (attente), rien n'a été transmis ; laisser remonter l'exception classerait à tort le message « issue incertaine ».
     */
    private function feuVertAccorde(string $ws): bool
    {
        return $this->motifsFeuVert($ws) === [];
    }

    /** @return list<string> motifs de ne pas continuer (vide : le feu vert vaut encore) */
    private function motifsFeuVert(string $ws): array
    {
        try {
            return ($this->liste)()->motifsDeNePasContinuer($ws);
        } catch (Throwable $e) {
            Log::critical('envoi.aiguilleur : feu vert illisible, aucun envoi.', ['workspace_id' => $ws, 'exception' => $e::class]);

            return ['feu_vert_illisible'];
        }
    }

    /** @return list<string> motifs de ne pas écrire aux témoins (vide : permis) ; illisible = refus certain */
    private function motifsTemoins(string $ws): array
    {
        try {
            return ($this->liste)()->motifsDeNePasEssayer($ws);
        } catch (Throwable $e) {
            Log::critical('envoi.aiguilleur : points des témoins illisibles, aucun envoi.', ['workspace_id' => $ws, 'exception' => $e::class]);

            return ['points_illisibles'];
        }
    }

    /** Pour la santé et la reprise, qui n'envoient rien : comme l'essai, sans exiger des contrôles de moins de quinze minutes. */
    private function temoinsPrets(string $ws): bool
    {
        return array_diff($this->motifsTemoins($ws), ['auto.batterie_fraiche']) === [];
    }

    /**
     * Avant tout feu vert, « Tout arrêter » doit pouvoir être levé, sinon les journées de témoins ne reprendraient jamais. Permis seulement si
     * l'espace n'est JAMAIS sorti du mode témoins : la file du serveur ne peut alors contenir que des messages à des témoins. Une base restaurée peut
     * avoir oublié cette sortie : après un rattrapage, la réponse est non.
     */
    private function filePourTemoinsSeuls(string $ws): bool
    {
        return ! WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->whereIn('commande', ['temoins_off', JournalCommandes::RATTRAPAGE])->exists())
            && $this->temoinsPrets($ws);
    }

    /** Comme la passerelle : sans ligne de drapeaux, le mode témoins est allumé. */
    private function enModeTemoins(string $ws): bool
    {
        $mode = WorkspaceContext::run($ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->value('mode_temoins'));

        return $mode === null || (bool) $mode;
    }

    /** Dernière ligne du domaine pour le jour Europe/Paris : `pret = true` et `pause = false`. Lue en base, jamais résolue. */
    private function dnsVertDuJour(string $ws, string $domaine): bool
    {
        $debut = JourEnvoi::de($this->maintenant === null ? null : ($this->maintenant)());
        $fin = $debut->modify('+1 day');
        $l = WorkspaceContext::run($ws, fn () => DB::selectOne(
            'SELECT pret, pause FROM envoi_controles_dns WHERE workspace_id = ? AND domaine = ? AND controle_le >= ? AND controle_le < ? ORDER BY controle_le DESC, id DESC LIMIT 1',
            [$ws, $domaine, $debut->format(DateTimeImmutable::ATOM), $fin->format(DateTimeImmutable::ATOM)],
        ));

        return $l !== null && (bool) $l->pret && ! (bool) $l->pause;
    }
}
