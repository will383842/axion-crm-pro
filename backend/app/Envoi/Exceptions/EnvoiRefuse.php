<?php

namespace App\Envoi\Exceptions;

use RuntimeException;

/** Refus de la passerelle locale : rien n'est parti. */
final class EnvoiRefuse extends RuntimeException
{
    /** Code de l'issue incertaine : le message est peut-être parti, il ne repart JAMAIS tout seul. */
    public const ISSUE_INCERTAINE = 4201;

    /** Code d'un refus d'ATTENTE (porte fermée, qui se rouvre d'elle-même) : report sans compteur ni limite. */
    public const ATTENTE = 4202;

    /** Code d'un refus DÉFINITIF pour opposition (STOP, liste de suppression) : ni attente, ni plafond, jamais de renvoi. */
    public const OPPOSITION = 4203;

    /** Code d'un refus DÉFINITIF pour doublon (la personne a déjà reçu ce message) : ce n'est PAS une opposition. */
    public const DEJA_RECU = 4204;

    /** Code d'un refus DÉFINITIF : empreinte de message vide ou mal formée (garde fermée par défaut). */
    public const EMPREINTE_INVALIDE = 4205;

    /** Vrai si l'alerte « issue incertaine » a déjà été émise par la passerelle pour ce même incident (réservation périmée). */
    public bool $alerteDejaEmise = false;

    public static function issueIncertaine(bool $alerteDejaEmise = false): self
    {
        $e = new self('Issue incertaine d\'une injection précédente (a_verifier) : aucun renvoi automatique.', self::ISSUE_INCERTAINE);
        $e->alerteDejaEmise = $alerteDejaEmise;

        return $e;
    }

    /** Vrai pour une opposition constatée par la passerelle : refus définitif, le stop gagne toujours. */
    public function estOpposition(): bool
    {
        return $this->getCode() === self::OPPOSITION;
    }

    public static function opposition(): self
    {
        return new self('Opposition constatée sur l\'adresse : aucune injection.', self::OPPOSITION);
    }

    /** Refus d'attente : envoi réel éteint, arrêt général, mode témoins. */
    public function estAttente(): bool
    {
        return $this->getCode() === self::ATTENTE;
    }

    public static function envoiReelInactif(): self
    {
        return new self('Envoi réel inactif (ENVOI_REEL_ACTIF éteint) : aucune connexion tentée.', self::ATTENTE);
    }

    /**
     * Condition d'envoi réel non remplie (aiguilleur par domaine, D11) : feu vert non accordé, DNS non vert, domaine inconnu ou
     * resté sur le faux serveur. Code ATTENTE : report SANS compteur (jamais `ServeurEnvoiRefuse`, qui arrêterait l'inscription au 10e report).
     */
    public static function conditionNonRemplie(string $raison): self
    {
        return new self("Envoi réel refusé par l'aiguilleur : {$raison} (aucune connexion tentée).", self::ATTENTE);
    }

    /** Refus d'un garde-fou du serveur d'envoi (plafond, domaine, lien) : attente, jamais d'écartement du contact. */
    public static function gardeFouServeur(string $motif): self
    {
        return new self("Refusé par le serveur d'envoi (garde-fou : {$motif}) : rien n'est parti.", self::ATTENTE);
    }

    public static function toutArreter(): self
    {
        return new self('Tout arrêter est actif : aucune injection.', self::ATTENTE);
    }

    public static function horsTemoins(): self
    {
        return new self('Mode témoins : destinataire hors de la liste des témoins.', self::ATTENTE);
    }

    /** Refus définitif : la personne a déjà reçu ce message (registre anti-doublon). Ne dit rien de la personne. */
    public static function dejaRecu(): self
    {
        return new self('Message déjà reçu par la personne : aucun nouvel envoi.', self::DEJA_RECU);
    }

    /** Vrai pour un doublon (code propre, distinct de l'opposition) : refus définitif, sans attente ni plafond. */
    public function estDejaRecu(): bool
    {
        return $this->getCode() === self::DEJA_RECU;
    }

    /** Refus définitif : l'empreinte du message n'est pas 64 caractères hexadécimaux, donc le doublon ne peut pas être vérifié. */
    public static function empreinteInvalide(): self
    {
        return new self('Empreinte de message invalide (64 caractères hexadécimaux attendus) : refus.', self::EMPREINTE_INVALIDE);
    }

    /** Vrai si l'empreinte de message fournie est vide ou mal formée. */
    public function estEmpreinteInvalide(): bool
    {
        return $this->getCode() === self::EMPREINTE_INVALIDE;
    }

    public static function cleEmpreinteAbsente(): self
    {
        return new self('Clé d\'empreinte des témoins absente (ENVOI_CLE_EMPREINTE) : refus.');
    }

    public static function autreEspace(): self
    {
        return new self('Le message appartient à un autre espace que le contexte courant : refus.');
    }

    public static function plafondInvalide(int $valeur, int $max): self
    {
        return new self("Plafond d'injection invalide ({$valeur}) : attendu entre 0 et {$max}.");
    }
}
