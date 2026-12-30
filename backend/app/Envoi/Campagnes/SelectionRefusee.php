<?php

namespace App\Envoi\Campagnes;

/**
 * X1-L2 — refus de la sélection, motif dans une liste fermée. Jamais de `QueryException` brute vers l'appelant.
 */
final class SelectionRefusee extends \RuntimeException
{
    public function __construct(public readonly string $motif, public readonly bool $reessayable, string $message, ?\Throwable $prev = null)
    {
        parent::__construct($message, 0, $prev);
    }

    public static function populationNonOuverte(): self
    {
        return new self('population_non_ouverte', false, 'Cette population n\'est pas ouverte à la sélection.');
    }

    public static function cibleIntrouvable(): self
    {
        return new self('cible_introuvable', false, 'La cible de la campagne est introuvable.');
    }

    /** Segment en calcul, ou dernier calcul pas allé au bout : ses membres sont vides ou partiels. */
    public static function segmentIncomplet(string $message): self
    {
        return new self('segment_incomplet', true, $message);
    }

    /** Un apporteur sans adresse connue. `$dicible` : seul l'espace principal ou du réseau peut le nommer. */
    public static function exclusionsIncompletes(bool $dicible): self
    {
        return new self('exclusions_incompletes', true, $dicible
            ? 'La liste des apporteurs est incomplète : aucune prospection ne part tant que le site n’a pas transmis leur empreinte.'
            : 'Une liste d’exclusion est incomplète : aucun destinataire n’est retenu tant qu’elle n’est pas complétée.');
    }

    public static function cibleNonSupportee(): self
    {
        return new self('cible_non_supportee', false, 'Une cible par identifiants de contacts n\'est pas prise en charge.');
    }

    public static function reglageGeneriqueSeul(): self
    {
        return new self('reglage_generique_seul', false, 'Ce segment demande « l’adresse générale seulement » : les campagnes n’écrivent pas encore à ces adresses. Choisissez un autre réglage dans le segment.');
    }

    public static function lectureOppositionImpossible(?\Throwable $prev = null): self
    {
        return new self('lecture_opposition_impossible', true, 'Les exclusions n\'ont pas pu être lues : aucun destinataire n\'est rendu.', $prev);
    }

    public static function lectureTropLongue(): self
    {
        return new self('lecture_trop_longue', true, 'La lecture a pris trop de temps : réessayez avec un lot plus petit.');
    }

    public static function filtreOrigineInactif(): self
    {
        return new self('filtre_origine_inactif', false, 'Le filtre par réseau d\'origine est inactif dans cet espace : rien n\'est sélectionné.');
    }

    public static function exclusionsIllisibles(string $message = ExclusionsLibres::MESSAGE): self
    {
        return new self('exclusions_illisibles', false, $message);
    }

    public static function lectureOrigineImpossible(\Throwable $prev): self
    {
        return new self('lecture_origine_impossible', true, 'Les origines n\'ont pas pu être lues : aucun destinataire n\'est rendu.', $prev);
    }

    public static function campagneIntrouvable(): self
    {
        return new self('campagne_introuvable', false, 'Campagne introuvable.');
    }

    public static function tailleInvalide(): self
    {
        return new self('taille_invalide', false, 'La taille du lot est de 1 à 500 et le curseur positif ou nul.');
    }

    public static function adressesApporteursIndisponibles(): self
    {
        return new self('adresses_apporteurs_indisponibles', false, 'Aucune source d\'adresses des apporteurs n\'est branchée : la lettre du réseau ne part vers personne.');
    }
}
