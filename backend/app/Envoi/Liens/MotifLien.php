<?php

namespace App\Envoi\Liens;

use App\Envoi\Message\MessageRefuse;

/**
 * ENV-L5B — SEUL endroit où vivent le préfixe d'un refus de contenu noté sur l'inscription et les motifs liés aux liens.
 * Le serveur écrit ces textes (`texte`), la lecture de l'écran les reconnaît (`depuis`), et la valeur de chaque cas est le code du
 * contrat OpenAPI. Ajouter un motif = ajouter un cas ici.
 */
enum MotifLien: string
{
    case PremierMessage = 'premier_message';
    case HorsDomaine = 'hors_domaine';
    case SitePrincipal = 'site_principal';
    case Raccourcisseur = 'raccourcisseur';
    case Traqueur = 'traqueur';
    case ListeNoire = 'liste_noire';
    case Illisible = 'illisible';
    case Variable = 'variable';
    /** L'hôte est suspendu (liste noire constatée par la surveillance) : reprise manuelle. */
    case HoteSuspendu = 'hote_suspendu';
    /** La sonde a constaté plusieurs échecs de suite : repart dès que l'hôte répond. */
    case LienInjoignable = 'lien_injoignable';
    /** Aucun contrôle favorable récent : le message attend le prochain contrôle. */
    case ControleEnAttente = 'controle_en_attente';

    /** Début de `envoi_inscriptions.derniere_erreur` pour un refus de contenu. */
    public const PREFIXE = 'Contenu refusé : ';

    /** Début écrit avant la surveillance des hôtes : des inscriptions le portent encore. */
    public const ANCIEN_PREFIXE = MessageRefuse::class . ' : ';

    /** Entre deux motifs. */
    public const SEPARATEUR = ' ; ';

    /** Deux motifs écrits par `ControleurContenu`, qui valent un cas ci-dessus. */
    public const CONTENU_SITE_PRINCIPAL = 'Lien ou adresse vers axion-ia.com';

    public const CONTENU_TRAQUEUR = 'Lien réécrit ou redirigé par un traqueur';

    public function debut(): string
    {
        return match ($this) {
            self::PremierMessage => 'Lien dans le premier message à froid',
            self::HorsDomaine => 'Hôte hors du domaine d\'envoi',
            self::SitePrincipal => 'Lien vers le site principal',
            self::Raccourcisseur => 'Raccourcisseur de liens interdit',
            self::Traqueur => 'Traqueur de liens interdit',
            self::ListeNoire => 'Hôte signalé sur une liste noire',
            self::Illisible => 'Lien illisible ou vers une adresse IP',
            self::Variable => 'La variable',
            self::HoteSuspendu => 'Hôte suspendu (liste noire)',
            self::LienInjoignable => 'Lien injoignable',
            self::ControleEnAttente => 'Hôte sans contrôle favorable récent',
        };
    }

    /** Texte écrit au journal et sur l'inscription. `$cible` : l'hôte, ou le nom de la variable. */
    public function texte(string $cible = ''): string
    {
        return match ($this) {
            self::PremierMessage => $this->debut() . '.',
            self::SitePrincipal => $this->debut() . " (« {$cible} ») hors campagne clients.",
            self::Variable => $this->debut() . " « {$cible} » produit un lien : interdit.",
            default => $this->debut() . " : « {$cible} ».",
        };
    }

    /** Motif d'un texte noté ; null s'il ne concerne pas les liens. */
    public static function depuis(string $texte): ?self
    {
        foreach (self::cases() as $motif) {
            if (str_starts_with($texte, $motif->debut())) {
                return $motif;
            }
        }

        return match (true) {
            str_starts_with($texte, self::CONTENU_SITE_PRINCIPAL) => self::SitePrincipal,
            str_starts_with($texte, self::CONTENU_TRAQUEUR) => self::Traqueur,
            default => null,
        };
    }

    /** Hôte cité par un texte noté ; null s'il n'en cite pas (ou s'il cite le nom d'une variable). */
    public static function hoteDe(string $texte): ?string
    {
        $motif = self::depuis($texte);

        return $motif !== null && $motif !== self::Variable && preg_match('/« (\S+) »/u', $texte, $m) === 1 ? $m[1] : null;
    }

    /** L'opérateur peut-il autoriser ce motif (niveau 2) ? Le site principal reste refusé même autorisé. */
    public function autorisable(): bool
    {
        return $this === self::PremierMessage || $this === self::HorsDomaine;
    }

    /** Le motif tient à l'état de l'hôte, pas au message : rien à y corriger ni à autoriser. */
    public function tientALHote(): bool
    {
        return in_array($this, [self::HoteSuspendu, self::LienInjoignable, self::ControleEnAttente], true);
    }
}
