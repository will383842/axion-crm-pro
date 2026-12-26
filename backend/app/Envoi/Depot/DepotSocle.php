<?php

namespace App\Envoi\Depot;

use Closure;
use DateTimeImmutable;

/** État local du socle d'envoi, par workspace. Ajout seulement : rien ne s'efface. */
interface DepotSocle
{
    public function toutArreter(string $workspaceId): bool;

    public function modeTemoins(string $workspaceId): bool;

    public function estTemoin(string $workspaceId, string $adresse): bool;

    public function injectesLe(string $workspaceId, DateTimeImmutable $jour): int;

    /** Dont essais aux témoins (ressource `essai` de la réservation), réservations libérées exclues. */
    public function essaisTemoinsLe(string $workspaceId, DateTimeImmutable $jour): int;

    /** Injections du jour, tous espaces confondus (plafond global). */
    public function injectesLeGlobal(DateTimeImmutable $jour): int;

    /** Cette clé d'idempotence a-t-elle déjà été comptée pour cet espace ? */
    public function dejaInjecte(string $workspaceId, string $cleIdempotence): bool;

    /**
     * Exécute $f en exclusion mutuelle pour ce jour (transaction + verrou
     * consultatif) : comptage, appel du serveur et note de l'injection y sont
     * atomiques, donc le plafond dur ne peut jamais être dépassé en concurrence.
     *
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     */
    public function sousVerrouInjection(DateTimeImmutable $jour, Closure $f): mixed;

    /**
     * État EFFECTIF de la clé : `reservee` | `acceptee` | `a_verifier`, ou null (jamais réservée, ou réservation libérée).
     * Tout état non null COMPTE dans les plafonds.
     */
    public function etatInjection(string $workspaceId, string $cleIdempotence): ?string;

    /**
     * Le STOP gagne toujours : l'adresse est-elle opposée (opposition, liste de suppression, désinscription ou
     * événement STOP / opposition / rebond dur sur cette adresse dans cet espace) ? À relire SOUS le verrou, juste
     * avant toute réservation ou rejeu.
     */
    public function adresseOpposee(string $workspaceId, string $adresse): bool;

    /**
     * À appeler SOUS le verrou : réserve la place (statut `reservee`, compte dans les plafonds). Vrai si la réservation est nouvelle.
     * `$ressources` (boîte, domaine d'envoi) sert à compter la réservation dans la chauffe tant qu'elle n'y est pas notée.
     *
     * @param  array{boite?: ?string, domaine?: ?string, ip?: ?string, essai?: string}  $ressources
     */
    public function reserverInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence, DateTimeImmutable $instant, array $ressources = []): bool;

    /**
     * Plafond du jour propre à l'espace : réglage R14 (`regles.plafond_jour`), à défaut `ENVOI_PLAFOND_JOUR`. Lecture seule ;
     * la passerelle en prend le minimum avec son propre plafond.
     */
    public function plafondEspace(string $workspaceId): int;

    /**
     * ENV-PLAFOND : plafond DUR de l'espace (ligne `plafond.dur_max` de `envoi_reglages`, posée par le seul responsable du projet).
     * Absent ou illisible : 300 (inchangé). Jamais au-dessus de 5000. Lecture seule.
     */
    public function plafondDur(string $workspaceId): int;

    /**
     * À appeler SOUS le verrou, en DERNIER contrôle juste avant `reserverInjection`, dans la même transaction : butée en base
     * (`envoi_compteur_espace`, D7). Vrai = une place d'espace est prise ; faux = plafond (borné au plafond dur) atteint ou nul, rien d'écrit.
     * Une réservation libérée rend sa place par `envoi_injection_liberer`.
     */
    public function reserverPlaceEspace(string $workspaceId, DateTimeImmutable $jour, int $plafond): bool;

    /**
     * Réservations qui n'ont PAS (encore) été notées dans la chauffe, sur la boîte, sur le domaine et sur l'IP, pour ce jour :
     * `reservee` et `a_verifier` non confirmée. À lire SOUS le verrou, avec les envois déjà notés. Une ressource inconnue (null) compte 0.
     *
     * @return array{boite: int, domaine: int, ip: int}
     */
    public function reservationsEnCours(string $workspaceId, DateTimeImmutable $jour, ?string $boite, ?string $domaine, ?string $ip = null): array;

    /** Identifiant d'injection conservé à la conclusion `acceptee` (null si inconnu). */
    public function idInjection(string $workspaceId, string $cleIdempotence): ?string;

    /**
     * Conclut la réservation en cours : `acceptee` | `liberee` (la place est rendue) | `a_verifier` (elle compte toujours).
     * Une seule conclusion par réservation : vrai la première fois, faux ensuite (rien ne change).
     * Seule transition permise ensuite : `a_verifier` -> `acceptee` (renvoi confirmé), une seule fois.
     * `$reservation` ({@see self::cleReservation()}) : CETTE place et elle seule, même si un autre processus en a pris une depuis.
     */
    public function concluireInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence, string $statut, ?string $idInjection = null, ?string $reservation = null): bool;

    /**
     * À appeler SOUS le verrou : toute réservation restée `reservee` depuis avant $avant passe en `a_verifier`, sauf si son appel n'a
     * jamais commencé : sa place est alors rendue, sans être listée ici.
     *
     * Par défaut : balayage COMPLET, depuis l'origine (chef d'orchestre et commande). Version courte, réservée à la passerelle :
     * avec `$depuisJour`, seulement les réservations dont la colonne `jour` est >= `$depuisJour`, plus `$reservationEnCours`
     * ({@see self::cleReservation()}), retrouvée par égalité quel que soit son âge.
     *
     * @return list<string> clés passées en `a_verifier`
     */
    public function perimerReservations(string $workspaceId, DateTimeImmutable $avant, ?DateTimeImmutable $depuisJour = null, ?string $reservationEnCours = null): array;

    /**
     * Balaie TOUS les espaces : comme `perimerReservations`, pour chacun.
     *
     * @return list<array{0: string, 1: string}> couples [espace, clé] passés en `a_verifier`
     */
    public function perimerToutesLesReservations(DateTimeImmutable $avant): array;

    /** À appeler SOUS le verrou. Une même clé ne compte qu'une fois. */
    public function noterInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence): void;

    /** Commande locale uniquement (artisan). `$decision` : feu vert accordé qui autorise la sortie, écrit au journal ; sans lui, l'envoi ne continue pas. */
    public function eteindreTemoins(string $workspaceId, string $auteur, ?int $decision = null): void;

    /** Commande locale : retour au mode témoins, journalisé avec le feu vert alors en vigueur (il ne permettra plus de sortie). Vrai s'il était déjà actif. */
    public function rallumerTemoins(string $workspaceId, string $auteur, string $motif, ?int $decision): bool;

    /** Clé au journal de la réservation en cours (`<clé>`, puis `<clé>~2`… après une place rendue). */
    public function cleReservation(string $workspaceId, string $cleIdempotence): string;

    /**
     * Repère écrit et validé juste AVANT l'appel au serveur : à partir de là, le message a pu partir. `$reservation` : {@see self::cleReservation()}
     * lue en réservant, jamais relue ici. Faux : cette place a été rendue entre-temps, NE PAS appeler le serveur.
     */
    public function debuterAppel(string $workspaceId, string $reservation): bool;

    /**
     * Rend la place d'une réservation dont l'appel n'a JAMAIS commencé. Vrai : rendue, et son premier processus, s'il vit encore, n'appellera plus.
     * Faux, rien ne change : appel commencé ou en train de l'être, déjà conclue, ou réservation d'avant ce repère.
     */
    public function libererSansAppel(string $workspaceId, string $reservation): bool;

    /** À appeler SOUS le verrou d'injection : un rejeu va rappeler le serveur pour cette clé. Rend le jeton à passer à {@see self::finirRejeu()}. */
    public function debuterRejeu(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence): string;

    /** Le serveur a répondu (ou refusé) : ce rejeu n'est plus en route. */
    public function finirRejeu(string $workspaceId, DateTimeImmutable $jour, string $jeton): void;

    /** Appels au serveur commencés et pas finis : réservations sans issue, tous jours confondus, et rejeux de moins d'une heure. Ils ont pu partir ou partir encore. */
    public function injectionsSansIssue(string $workspaceId): int;

    /**
     * Commande locale : ajoute un témoin (empreinte HMAC seulement, jamais l'adresse), journalisé dans la MÊME
     * transaction. Idempotent : un doublon n'est pas une erreur. Vrai si le témoin est nouveau.
     */
    public function ajouterTemoin(string $workspaceId, string $adresse, string $fournisseur, string $libelle, string $auteur): bool;

    /** @return list<array{empreinte: string, libelle: string, fournisseur: string|null, cree_le: string}> */
    public function listerTemoins(string $workspaceId): array;

    /** Commande locale : arme « Tout arrêter » (journalisé). */
    public function armerToutArreter(string $workspaceId, string $auteur): void;

    /** Commande locale : désarme « Tout arrêter » (journalisé, dans la même transaction). Faux si rien n'était armé. */
    public function leverToutArreter(string $workspaceId, string $auteur): bool;

    /** @param array<string, mixed> $details */
    public function journaliser(string $workspaceId, string $commande, string $auteur, array $details = [], ?DateTimeImmutable $jour = null): void;
}
