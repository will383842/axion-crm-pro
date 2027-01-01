<?php

namespace App\Envoi;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\ConsultationAcceptation;
use App\Envoi\Contrat\EtatMessage;
use App\Envoi\Contrat\EtatReprise;
use App\Envoi\Contrat\EtatServeur;
use App\Envoi\Contrat\LotEvenements;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\NatureReport;
use App\Envoi\Contrat\RenvoiParMemeCle;
use App\Envoi\Contrat\RepriseEspace;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\SanteServeur;
use App\Envoi\Contrat\SanteTemoins;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Depot\DepotTentatives;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Smtp\EnvoiSmtpRefuse;
use App\Envoi\Temoins\PorteTemoins;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Le « socle local » : enveloppe du contrat. Ordre des portes, à chaque
 * injection, lues À CHAQUE FOIS (jamais mises en cache) :
 *   1. ENVOI_REEL_ACTIF éteint  => exception, zéro appel au serveur, zéro accès base ;
 *   2. message d'un autre espace que le contexte courant => exception ;
 *   puis, SOUS UN VERROU PAR JOUR (transaction + pg_advisory_xact_lock) :
 *   3. Tout arrêter             => exception ;
 *   3b. le STOP est relu (opposition, liste de suppression, événements de l'adresse) : refus DÉFINITIF `EnvoiRefuse::opposition()`,
 *       AVANT le rejeu, une place `reservee` est rendue ;
 *   4. mode témoins             => refuse toute adresse hors liste (empreintes) ;
 *   5. rejeu idempotent (même clé) => passe sans recompter, MAIS un renvoi (serveur RenvoiParMemeCle) repasse par les portes L7 sans les quotas ;
 *   5b. (L7) hors fenêtre d'envoi 8 h-19 h, homme mort (silence de sante()), pauses, freins, expéditeur inconnu,
 *       quota de chauffe de la boîte et du domaine => report au lendemain ;
 *   6. plafonds durs du jour (par espace ET global, bornés à 300) => report au lendemain ;
 *   7. (L8-F14a) « réserver, injecter, conclure » : la RÉSERVATION (qui compte dans les plafonds) se valide dans la
 *      transaction courte A ; le serveur est appelé HORS de toute transaction (B) ; la conclusion (`acceptee`,
 *      `liberee`, `a_verifier`) se note dans une transaction courte C. Issue incertaine : la place reste prise, alerte,
 *      et JAMAIS de renvoi automatique sauf serveur dédoublonnant par clé (RenvoiParMemeCle). Deux workers ne
 *      peuvent pas dépasser le plafond : la réservation est comptée sous le même verrou.
 * Le jour est le jour civil d'Europe/Paris (JourEnvoi).
 * Le mode témoins ne s'éteint que par `envoi:temoins-off` et se rallume par `envoi:temoins-on` (voir DepotSocle).
 */
final class PasserelleLocale implements ConsultationAcceptation, RepriseEspace, SanteTemoins, ServeurEnvoi
{
    /** Borne haute V0 des plafonds (par espace et global) : au-delà, la configuration est rejetée. */
    public const PLAFOND_MAX = 300;

    /** ENV-PLAFOND : butée absolue du plafond dur réglable (jamais dépassée, même si la ligne de réglage dit plus). */
    public const PLAFOND_ABSOLU = 5000;

    /** Clé de `envoi_reglages` (valeur posée par le seul responsable du projet, jamais par l'API) ; absente = 300. */
    public const CLE_PLAFOND_DUR = 'plafond.dur_max';

    /**
     * Une réservation sans issue au-delà de ce délai passe en `a_verifier`. 60 minutes : bien plus que le délai d'un
     * appel SMTP lent ou d'une reprise, pour qu'une réservation encore VIVANTE ne soit pas périmée sous les pieds de son worker.
     */
    public const DELAI_RESERVATION_MINUTES = 60;

    /** Sous le verrou du jour, seules les réservations de ces derniers jours sont périmées (plus celle de la clé en cours). */
    private const JOURS_PERIMES_SOUS_VERROU = 2;

    private const RESERVEE = 'reservee_ici';

    private const OPPOSEE = 'opposee';

    public function __construct(
        private readonly ServeurEnvoi $serveur,
        private readonly DepotSocle $depot,
        private readonly bool|\Closure $reelActif,
        private readonly int|\Closure $plafondJour,
        private readonly ?\Closure $maintenant = null,
        private readonly string $espaceDefaut = '',
        private readonly int|\Closure|null $plafondGlobal = null,
        private readonly ?\Closure $contexteCourant = null,
        private readonly ?GardeChauffe $chauffe = null,
        /** R06 : journal des tentatives (source du frein « reports »), écrit dans la transaction de conclusion. */
        private readonly ?DepotTentatives $tentatives = null,
        /** Résolveur utilisé seulement si aucune garde de chauffe n'est liée (tests). */
        private readonly ?ResolveurFournisseur $resolveur = null,
        /** Borne du plafond GLOBAL : réglage de déploiement (config), JAMAIS le dur d'un espace. 300 par défaut, 5000 au plus. */
        private readonly int $borneGlobale = self::PLAFOND_MAX,
        /** Condition de la seule `pause()`, plus large que la porte : une base restaurée ferme l'envoi, jamais l'arrêt. Nulle : la porte. */
        private readonly ?\Closure $arretPossible = null,
        /** Contrôle des essais aux témoins ; sans lui, un tel message est refusé. */
        private readonly ?PorteTemoins $porteTemoins = null,
        /** Raison d'une porte fermée ; sans elle, seul l'interrupteur est cité. */
        private readonly ?\Closure $motifFermeture = null,
    ) {}

    public function injecter(MessageAEnvoyer $message): ResultatInjection
    {
        // Porte 1, sans aucun accès base : drapeau éteint => rien ne se passe.
        if (! $this->reel()) {
            $motif = $this->motifFermeture === null ? null : ($this->motifFermeture)();
            throw $motif === null ? EnvoiRefuse::envoiReelInactif() : EnvoiRefuse::porteFermee($motif);
        }
        $ws = $message->workspaceId;
        if ($this->contexteCourant !== null && ($this->contexteCourant)() !== $ws) {
            throw EnvoiRefuse::autreEspace();
        }
        $jour = $this->jour();
        // Fournisseur résolu UNE fois, AVANT le verrou (jamais de DNS sous verrou), puis réutilisé par refus() et noter().
        $fournisseur = $this->chauffe?->preparer($message)
            ?? ($this->tentatives !== null ? $this->resolveur?->fournisseurDe($message->destinataire, $message->workspaceId) : null);
        $dur = max(1, min($this->depot->plafondDur($ws), self::PLAFOND_ABSOLU)); // 300 tant que rien n'est posé
        // Le dur ne peut que RESSERRER : contrôle 0..max(dur, 300) (toujours <= 5000), puis min(plafond du jour, dur).
        // Un dur posé plus bas que ENVOI_PLAFOND_JOUR borne donc l'injection au lieu de la bloquer ; 301 reste refusé par défaut.
        $plafond = min($this->plafond($this->plafondJour, max($dur, self::PLAFOND_MAX)), $dur);
        $global = $this->plafond($this->plafondGlobal ?? self::PLAFOND_MAX, max(1, min($this->borneGlobale, self::PLAFOND_ABSOLU)));

        // (A) Transaction COURTE sous le verrou du jour : portes, chauffe, plafonds, puis RÉSERVATION (elle compte). COMMIT.
        $perimee = false; // la réservation de CETTE clé vient d'être périmée ici (alerte déjà émise : le séquenceur n'en émet pas une seconde)
        $reservation = null; // place encore sans issue : le repère d'appel s'écrit sur ELLE, jamais sur celle qu'un autre processus aurait prise depuis
        $rejeu = null; // jeton du rejeu commencé sous le verrou : `envoi:temoins-on` l'attend, comme une réservation
        $decision = $this->depot->sousVerrouInjection($jour, function () use ($message, $ws, $jour, $plafond, $global, $dur, $fournisseur, &$perimee, &$rejeu, &$reservation): ResultatInjection|string {
            $perimee = false;
            // (D) Réservation restée `reservee` trop longtemps (même horloge que la réservation) : issue inconnue => `a_verifier`
            // (compte toujours). L'alerte ne part qu'APRÈS le COMMIT de cette conclusion.
            // Lecture BORNÉE (le verrou ne doit pas grossir avec l'historique) : réservations récentes, par la colonne `jour`, et
            // celle de CETTE clé, quel que soit son âge (sans quoi un refus au rejeu rendrait la place d'un message peut-être
            // parti). Le reste est périmé par le cycle, avant ses envois.
            $perimees = $this->depot->perimerReservations(
                $ws,
                $this->instant()->modify('-' . self::DELAI_RESERVATION_MINUTES . ' minutes'),
                $jour->modify('-' . self::JOURS_PERIMES_SOUS_VERROU . ' days'),
                $this->depot->cleReservation($ws, $message->cleIdempotence),
            );
            foreach ($perimees as $cle) {
                if ($cle === $message->cleIdempotence || str_starts_with($cle, $message->cleIdempotence . '~')) {
                    $perimee = true;
                }
                DB::afterCommit(function () use ($ws, $cle): void {
                    Log::critical('envoi.injection_a_verifier : réservation restée sans issue, intervention requise.', ['workspace_id' => $ws, 'cle' => $cle]);
                    AlerteGrave::issueInconnue();
                });
            }
            if ($this->depot->toutArreter($ws)) {
                throw EnvoiRefuse::toutArreter();
            }
            // Un essai ne va qu'à un témoin, mode allumé OU éteint.
            if (($this->depot->modeTemoins($ws) || $message->essaiTemoin) && ! $this->depot->estTemoin($ws, $message->destinataire)) {
                throw EnvoiRefuse::horsTemoins();
            }
            // Le STOP gagne toujours : l'opposition (ou un STOP sur une autre inscription de la même adresse) a pu être validée
            // entre la réservation du séquenceur et ici. Relue sous le verrou, AVANT le rejeu et toute réservation.
            if ($this->depot->adresseOpposee($ws, $message->destinataire)) {
                // Une place `reservee` est rendue (rien n'est parti) ; `a_verifier` reste comptée (le message est peut-être parti).
                if ($this->depot->etatInjection($ws, $message->cleIdempotence) === 'reservee') {
                    $this->depot->concluireInjection($ws, $jour, $message->cleIdempotence, 'liberee');
                }

                return self::OPPOSEE; // la levée se fait APRÈS le COMMIT : une exception défairait la libération
            }
            // Rejeu (même clé) : rien n'est recompté, l'appel se fait HORS verrou et hors transaction.
            $etat = $this->depot->etatInjection($ws, $message->cleIdempotence);
            $reservation = $etat === 'reservee' ? $this->depot->cleReservation($ws, $message->cleIdempotence) : null;
            // Appel jamais commencé (base en panne ou processus arrêté avant) : rien n'est parti, la place est rendue et le message repart de
            // zéro. Un serveur qui dédoublonne garde la même place : le rejeu lui suffit.
            if ($reservation !== null && ! ($this->serveur instanceof RenvoiParMemeCle) && $this->depot->libererSansAppel($ws, $reservation)) {
                $etat = null;
            }
            if ($etat !== null) {
                // Rejeu d'une clé `reservee` / `a_verifier` : un serveur qui dédoublonne par clé ENVERRAIT, il ne doit
                // donc contourner aucune porte L7 (fenêtre, homme mort, pauses, freins, expéditeur). Sa place est déjà
                // comptée : on n'applique que les portes, sans recompter les quotas. Une porte fermée = attente, serveur non appelé.
                if ($etat !== 'acceptee' && $this->serveur instanceof RenvoiParMemeCle && $this->chauffe?->portes($message, $this->instant(), $fournisseur) !== null) {
                    return ResultatInjection::reporte($jour->modify('+1 day'));
                }
                if ($this->serveur instanceof RenvoiParMemeCle) {
                    $rejeu = $this->depot->debuterRejeu($ws, $jour, $message->cleIdempotence);
                }

                return $etat;
            }
            if ($this->depot->injectesLe($ws, $jour) >= $plafond || $this->depot->injectesLeGlobal($jour) >= $global) {
                return ResultatInjection::reporte($jour->modify('+1 day'));
            }
            if ($message->essaiTemoin && $this->depot->essaisTemoinsLe($ws, $jour) >= PorteTemoins::plafondDuJour($ws)) {
                return ResultatInjection::reporte($jour->modify('+1 day'));
            }
            // Chauffe et freins (lot L7) : pause ou quota => report, aucune réservation.
            // Les réservations en vol (ou d'issue incertaine) comptent dans les quotas : sous le même verrou, aucun dépassement.
            $ressources = $this->chauffe?->ressources($message) ?? [];
            // IP du domaine d'envoi (inventaire) : écrite avec la réservation, au même endroit que la boîte et le domaine, pour que
            // le plafond de l'IP compte aussi les envois en vol des autres ouvriers. Sans IP connue : rien n'est écrit, compte 0.
            if (isset($ressources['domaine'])) {
                $ressources['ip'] = (new DepotIps)->ipDuDomaine($ws, $ressources['domaine']);
            }
            $enCours = $this->depot->reservationsEnCours($ws, $jour, $ressources['boite'] ?? null, $ressources['domaine'] ?? null, $ressources['ip'] ?? null);
            // Essai aux témoins : toutes les portes, mais pas les quotas de chauffe, où il n'est pas compté non plus.
            $refus = $message->essaiTemoin ? $this->chauffe?->portes($message, $this->instant(), $fournisseur)
                : $this->chauffe?->refus($message, $jour, $this->instant(), $fournisseur, $enCours);
            if ($refus !== null) {
                return ResultatInjection::reporte($jour->modify('+1 day'));
            }
            // Butée en base (D7) : DERNIER contrôle avant la réservation, même transaction. Un refus rend un report SANS lever
            // (une exception défairait les péremptions et leurs alertes) ; aucune ligne de journal ni de compteur global ne reste.
            if (! $this->depot->reserverPlaceEspace($ws, $jour, min($plafond, $this->depot->plafondEspace($ws), $dur))) {
                return ResultatInjection::reporte($jour->modify('+1 day'));
            }
            // Autour de minuit, deux ouvriers tiennent deux verrous de jour différents : un seul a la place. L'autre défait tout et attend.
            if (! $this->depot->reserverInjection($ws, $jour, $message->cleIdempotence, $this->instant(), $ressources + [DepotSocleDb::REPERE_APPEL => '1'] + ($message->essaiTemoin ? ['essai' => 'temoin'] : []))) {
                throw EnvoiRefuse::reservationReprise();
            }
            $reservation = $this->depot->cleReservation($ws, $message->cleIdempotence);

            return self::RESERVEE;
        });
        if ($decision === self::OPPOSEE) {
            throw EnvoiRefuse::opposition();
        }
        if ($decision instanceof ResultatInjection) {
            return $decision;
        }
        if ($decision !== self::RESERVEE) {
            try {
                return $this->rejouer($message, $decision, $ws, $jour, $fournisseur, $perimee, $reservation);
            } finally {
                $this->finirRejeu($ws, $jour, $rejeu);
            }
        }

        // (B) HORS de toute transaction : le seul endroit où le serveur est appelé.
        try {
            $resultat = $this->remettre($message, $reservation);
        } catch (EnvoiRefuse|RefusDefinitifServeur $e) {
            // Refus CERTAIN (porte du serveur, 5xx définitif) : rien n'est parti, la place est rendue, pas d'alerte « incertaine ».
            $this->conclure($ws, $jour, $message, 'liberee', $fournisseur, null, $e instanceof RefusDefinitifServeur ? DepotTentatives::REFUSEE : null, $e instanceof RefusDefinitifServeur ? $e->codeSmtp : null, reservation: $reservation);
            throw $e;
        } catch (EnvoiSmtpRefuse|ServeurEnvoiRefuse $e) {
            // Refus local fait AVANT toute transmission (enveloppe, expéditeur, message vide, transaction englobante, boîte
            // introuvable, garde de Kumo) : refus CERTAIN, la place est rendue, aucune alerte.
            $this->conclure($ws, $jour, $message, 'liberee', reservation: $reservation);
            throw $e;
        } catch (Throwable $e) {
            // Échec APRÈS le début de transmission (coupure, réponse inconnue) : issue incertaine, la place reste prise.
            // L'alerte ne part qu'après le COMMIT de `a_verifier`.
            $this->conclure($ws, $jour, $message, 'a_verifier', reservation: $reservation);
            DB::afterCommit(function () use ($ws, $e): void {
                Log::critical('envoi.injection_a_verifier : issue incertaine, intervention requise.', ['workspace_id' => $ws, 'erreur' => $e::class]);
                AlerteGrave::issueInconnue();
            });
            throw new InjectionIncertaine($e);
        }

        // (C) Transaction COURTE : la conclusion (et, si acceptée, la chauffe) se notent une seule fois.
        // Accepté => acceptee ; INCERTAIN (report sans exception : coupure après DATA, réponse inconnue, clé a_verifier ou
        // injection_en_cours côté serveur) => a_verifier (la place COMPTE toujours, le plafond N n'est jamais dépassé) ;
        // report CERTAIN (rien n'est parti) => liberee.
        if ($resultat->accepte) {
            $statut = 'acceptee';
        } elseif ($resultat->incertain) {
            $statut = 'a_verifier';
        } else {
            $statut = 'liberee';
        }
        // Tentative notée dans la même transaction : acceptée, ou REPORT d'échec du serveur (4xx différé) ; un report
        // d'attente local (plafond, pause) ne vient pas du fournisseur et n'est pas compté.
        $issue = $statut === 'acceptee' ? DepotTentatives::ACCEPTEE
            : ($statut === 'liberee' && $resultat->nature === NatureReport::Echec ? DepotTentatives::REPORTEE : null);
        $this->conclure($ws, $jour, $message, $statut, $fournisseur, $resultat->idInjection, $issue, $issue === DepotTentatives::REPORTEE ? $resultat->codeSmtp : null, reservation: $reservation);
        if ($statut === 'a_verifier') {
            DB::afterCommit(function () use ($ws): void {
                Log::critical('envoi.injection_a_verifier : issue incertaine rapportée par le serveur, intervention requise.', ['workspace_id' => $ws]);
                AlerteGrave::issueInconnue();
            });
        }

        return $resultat;
    }

    /**
     * SEUL appel au serveur. Le mode témoins est relu ici, hors verrou : `envoi:temoins-on` a pu passer depuis la réservation. Refus
     * CERTAIN (rien n'est parti), base en échec comprise : la place est rendue, jamais `a_verifier`. Ce qui passe malgré tout entre cette
     * lecture et l'appel est attendu par la commande. Le repère d'appel vient en dernier : sans lui, rien n'est parti ; non écrit, rien ne part.
     */
    private function remettre(MessageAEnvoyer $message, ?string $reservation): ResultatInjection
    {
        if ($message->essaiTemoin) {
            return ($this->porteTemoins ?? throw EnvoiRefuse::conditionNonRemplie('essai_temoin_indisponible'))
                ->remettre($message, fn (): ResultatInjection => $this->appeler($message, $reservation));
        }
        try {
            $retenu = $this->depot->modeTemoins($message->workspaceId) && ! $this->depot->estTemoin($message->workspaceId, $message->destinataire);
        } catch (EnvoiRefuse $e) {
            throw $e;
        } catch (Throwable $e) { // classe seulement : un message d'exception peut contenir une donnée de personne
            Log::error('envoi.temoins_illisibles : mode témoins illisible juste avant l’appel, rien n’est parti.', ['workspace_id' => $message->workspaceId, 'erreur' => $e::class]);
            throw EnvoiRefuse::lectureImpossible('mode témoins');
        }
        if ($retenu) {
            throw EnvoiRefuse::horsTemoins();
        }

        return $this->appeler($message, $reservation);
    }

    /** Repère d'appel, puis l'appel : message ordinaire comme essai aux témoins. */
    private function appeler(MessageAEnvoyer $message, ?string $reservation): ResultatInjection
    {
        try {
            $aMoi = $reservation === null || $this->depot->debuterAppel($message->workspaceId, $reservation);
        } catch (Throwable $e) {
            Log::error('envoi.repere_appel_non_ecrit : début de l’appel impossible à noter, rien n’est parti.', ['workspace_id' => $message->workspaceId, 'erreur' => $e::class]);
            throw EnvoiRefuse::lectureImpossible('repère d’appel');
        }
        if (! $aMoi) {
            throw EnvoiRefuse::reservationReprise();
        }

        return $this->serveur->injecter($message);
    }

    /** Fin non écrite (base en échec) : jamais une erreur de l'envoi lui-même. Le rejeu reste compté une heure, sens sûr. */
    private function finirRejeu(string $ws, DateTimeImmutable $jour, ?string $jeton): void
    {
        if ($jeton === null) {
            return;
        }
        try {
            $this->depot->finirRejeu($ws, $jour, $jeton);
        } catch (Throwable $e) {
            Log::warning('envoi.rejeu_fin_non_ecrite', ['workspace_id' => $ws, 'erreur' => $e::class]);
        }
    }

    /**
     * Rejeu d'une clé déjà réservée.
     *   - `acceptee` : le message est parti, le serveur n'est PAS rappelé (l'identifiant conservé est rendu) ;
     *   - `reservee` / `a_verifier` : renvoi seulement si le serveur dédoublonne lui-même (Kumo, simulateur), sinon JAMAIS ;
     *     un renvoi CONFIRMÉ (`accepte`) conclut la ligne en `acceptee` (une seule fois) et note la chauffe.
     */
    private function rejouer(MessageAEnvoyer $message, string $etat, string $ws, DateTimeImmutable $jour, ?string $fournisseur, bool $alerteDejaEmise = false, ?string $reservation = null): ResultatInjection
    {
        if ($etat === 'acceptee') {
            $id = $this->depot->idInjection($ws, $message->cleIdempotence);
            if ($id !== null || ! ($this->serveur instanceof RenvoiParMemeCle)) {
                // Acceptée : jamais de rappel du serveur. Sans identifiant conservé, on ne rappelle le serveur que s'il
                // dédoublonne lui-même par clé (jamais en SMTP direct) ; sinon le message est parti, l'identifiant manque.
                return ResultatInjection::dejaAccepte($id);
            }
            // Ligne ancienne sans identifiant conservé et serveur dédoublonnant : repli sur le serveur.
        } elseif (! ($this->serveur instanceof RenvoiParMemeCle)) {
            throw EnvoiRefuse::issueIncertaine($alerteDejaEmise); // `reservee` ou `a_verifier` en SMTP direct : on perd plutôt que de doubler
        }
        try {
            $resultat = $this->remettre($message, $reservation);
        } catch (EnvoiRefuse|RefusDefinitifServeur|EnvoiSmtpRefuse|ServeurEnvoiRefuse $e) {
            // Refus CERTAIN d'un rejeu depuis `reservee` : la place est rendue. Depuis `a_verifier`, l'envoi précédent est
            // peut-être parti : la place reste prise.
            if ($etat === 'reservee' && ! ($e instanceof EnvoiRefuse && $e->getCode() === EnvoiRefuse::ISSUE_INCERTAINE)) {
                $this->conclure($ws, $jour, $message, 'liberee', reservation: $reservation);
            }
            throw $e;
        }
        if ($etat !== 'acceptee' && $resultat->accepte) {
            $this->conclure($ws, $jour, $message, 'acceptee', $fournisseur, $resultat->idInjection, reservation: $reservation);
        }

        // Le serveur a pu dédoublonner : rien ne prouve que CE texte soit celui qui est parti.
        return $resultat->accepte ? ResultatInjection::dejaAccepte($resultat->idInjection) : $resultat;
    }

    private function conclure(string $ws, DateTimeImmutable $jour, MessageAEnvoyer $message, string $statut, ?string $fournisseur = null, ?string $idInjection = null, ?string $issueTentative = null, ?int $codeSmtp = null, ?string $reservation = null): void
    {
        // `$reservation` : la place prise par CE processus ; déjà rendue par un autre, la conclure ne change rien.
        $this->depot->sousVerrouInjection($jour, function () use ($ws, $jour, $message, $statut, $fournisseur, $idInjection, $issueTentative, $codeSmtp, $reservation): void {
            // Acceptation TARDIVE (réservation périmée en `a_verifier` pendant l'appel, ou renvoi confirmé) : `concluireInjection`
            // ajoute la confirmation (journal « ajout seul », transition a_verifier -> acceptee, une seule fois) et rend vrai.
            // Option la plus prudente : un message PARTI est toujours compté dans la chauffe (jamais sauté), quitte à compter
            // une fois de plus ; la place, elle, ne se libère jamais en retard.
            if ($this->depot->concluireInjection($ws, $jour, $message->cleIdempotence, $statut, $idInjection, $reservation) && $statut === 'acceptee' && ! $message->essaiTemoin) { // un essai n'avance pas la montée en charge
                $this->chauffe?->noter($message, $jour, $fournisseur);
            }
            // R06 : même transaction que la conclusion (annulée avec elle) ; la clé unique rend le rejeu inoffensif.
            if ($issueTentative !== null && $fournisseur !== null && ! $message->essaiTemoin) {
                $this->tentatives?->noter($ws, $fournisseur, $issueTentative, $message->cleIdempotence, $this->instant(), $codeSmtp);
            }
        });
    }

    /** Message déjà accepté par cette passerelle pour cette clé (reprise après plantage) : résultat sans rappeler le serveur. */
    public function dejaAccepte(string $workspaceId, string $cleIdempotence): ?ResultatInjection
    {
        if ($this->depot->etatInjection($workspaceId, $cleIdempotence) !== 'acceptee') {
            return null;
        }

        return ResultatInjection::dejaAccepte($this->depot->idInjection($workspaceId, $cleIdempotence));
    }

    public function etatEnvoi(string $idInjection): EtatMessage
    {
        return $this->reel() ? $this->serveur->etatEnvoi($idInjection) : EtatMessage::Inconnu;
    }

    public function pause(): void
    {
        if ($this->arretPossible === null ? $this->reel() : ($this->arretPossible)()) {
            $this->serveur->pause();
        }
    }

    public function reprise(): void
    {
        if ($this->reel()) {
            $this->serveur->reprise();
        }
    }

    /** L'aiguilleur constate lui-même, porte fermée comprise (il ne contacte alors personne) : une pause restante n'est jamais tue. */
    public function reprendreEspace(int $repere): array
    {
        if ($this->serveur instanceof RepriseEspace) {
            return $this->serveur->reprendreEspace($repere);
        }
        if (! $this->reel() || ! $this->serveur->etat()->enPause) {
            return [];
        }
        $this->serveur->reprise();
        $enPause = $this->serveur->etat()->enPause;

        return [new EtatReprise('serveur d’envoi', $enPause ? EtatReprise::EN_PAUSE : EtatReprise::REPRIS, $enPause ? 'le serveur se dit toujours en pause.' : '')];
    }

    public function repauserEspace(): array
    {
        if ($this->serveur instanceof RepriseEspace) {
            return $this->serveur->repauserEspace();
        }
        $this->pause();

        return [new EtatReprise('serveur d’envoi', $this->etat()->enPause ? EtatReprise::EN_PAUSE : EtatReprise::INCONNU, 'arrêt demandé pendant la reprise.')];
    }

    public function modeTemoins(): bool
    {
        return $this->espaceDefaut === '' ? true : $this->depot->modeTemoins($this->espaceDefaut);
    }

    public function etat(): EtatServeur
    {
        return $this->reel() ? $this->serveur->etat() : new EtatServeur(true, 0);
    }

    public function sante(): SanteServeur
    {
        return $this->battreSiOk(fn (): SanteServeur => $this->serveur->sante());
    }

    public function santeAvantFeuVert(): SanteServeur
    {
        return $this->battreSiOk(fn (): SanteServeur => $this->serveur instanceof SanteTemoins ? $this->serveur->santeAvantFeuVert() : new SanteServeur(false, 'aucun adaptateur réel'));
    }

    /** @param  \Closure(): SanteServeur  $sonde */
    private function battreSiOk(\Closure $sonde): SanteServeur
    {
        if (! $this->reel()) {
            return new SanteServeur(false, 'envoi réel inactif' . ($this->motifFermeture === null ? '' : ' : ' . ($this->motifFermeture)()));
        }
        // Homme mort (INF-025, plan 26) : le battement n'est noté que si le serveur répond OK ;
        // 15 minutes sans battement OK = pause de toutes les files (dans la fenêtre d'envoi, la seule où l'on envoie).
        $sante = $sonde();
        if ($sante->ok) {
            $this->chauffe?->battre($this->instant());
        }

        return $sante;
    }

    public function lireEvenements(?string $curseur, int $limite = 100): LotEvenements
    {
        return $this->reel() ? $this->serveur->lireEvenements($curseur, $limite) : new LotEvenements([], $curseur);
    }

    private function reel(): bool
    {
        return $this->reelActif instanceof \Closure ? (bool) ($this->reelActif)() : $this->reelActif;
    }

    private function plafond(int|\Closure $valeur, int $max): int
    {
        $n = $valeur instanceof \Closure ? (int) $valeur() : $valeur;
        if ($n < 0 || $n > $max) {
            throw EnvoiRefuse::plafondInvalide($n, $max);
        }

        return $n;
    }

    private function instant(): DateTimeImmutable
    {
        return $this->maintenant === null ? now()->toDateTimeImmutable() : DateTimeImmutable::createFromInterface(($this->maintenant)());
    }

    private function jour(): DateTimeImmutable
    {
        return JourEnvoi::de($this->maintenant === null ? null : ($this->maintenant)());
    }
}
