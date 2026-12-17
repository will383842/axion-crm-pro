<?php

namespace App\Crm\Collecte\Classement;

use App\Crm\Referentiels\Classement;
use App\Crm\Taxonomy;

/**
 * V2-06 — classement AUTOMATIQUE par règles d'un commercial collecté : secteur, cible, qualité de la personne, confiance.
 * Pur : aucune base, aucun réseau, aucun appel à une IA payante. Ordre des règles (la première qui répond gagne) :
 *   1. secteur donné par la recette (seulement s'il est dans la liste fermée `Taxonomy::SECTEURS`) → confiance haute ;
 *   2. code NAF → `Classement::secteur` (le seul classeur NAF du dépôt) → confiance haute ;
 *   3. mots du texte de la page → confiance moyenne ;
 *   4. rien → `non_classe`, confiance basse.
 * Une correction manuelle n'est JAMAIS écrasée : `appliquer()` refuse d'écrire dès que `manuel_le` est posé.
 */
final class ClasseurCommerciaux
{
    public const CIBLES = ['particuliers', 'entreprises', 'mixte', 'non_determinee'];

    public const QUALITES = ['agent_commercial', 'courtier', 'conseiller', 'dirigeant', 'inconnue'];

    public const CONFIANCES = ['haute', 'moyenne', 'basse'];

    /** @var array<string, list<string>> secteur => mots (minuscules, sans accent) */
    private const MOTS_SECTEUR = [
        'immobilier' => ['immobilier', 'immobiliere', 'agent immobilier', 'transaction', 'syndic'],
        'assurance' => ['assurance', 'assureur', 'mutuelle', 'prevoyance'],
        'banque_finance' => ['patrimoine', 'credit', 'pret', 'banque', 'placement', 'financement'],
        'energie' => ['energie', 'photovoltaique', 'electricite', 'gaz'],
        'btp' => ['renovation', 'batiment', 'construction', 'travaux'],
        'numerique_telecoms' => ['telecom', 'fibre', 'internet', 'logiciel', 'numerique'],
        'conseil_management' => ['conseil en gestion', 'consultant', 'management'],
        'sante' => ['sante', 'medical', 'pharmacie'],
        'enseignement_formation' => ['formation', 'enseignement', 'coaching'],
    ];

    /** @var array<string, list<string>> */
    private const MOTS_QUALITE = [
        'agent_commercial' => ['agent commercial', 'agent independant', 'vrp', 'mandataire'],
        'courtier' => ['courtier', 'courtage'],
        'dirigeant' => ['dirigeant', 'gerant', 'directeur', 'fondateur', 'president'],
        'conseiller' => ['conseiller', 'conseillere', 'conseil'],
    ];

    private const MOTS_PARTICULIERS = ['particulier', 'particuliers', 'famille', 'familles', 'menage', 'menages'];

    private const MOTS_ENTREPRISES = ['entreprise', 'entreprises', 'professionnel', 'professionnels', 'tpe', 'pme', 'societe', 'societes', 'artisan', 'artisans'];

    /**
     * @param  array{secteur_recette?: ?string, naf?: ?string, texte?: ?string}  $entree
     * @return array{secteur: string, cible: string, qualite_personne: string, confiance: string, regles: list<string>}
     */
    public static function classer(array $entree): array
    {
        $texte = self::simplifier((string) ($entree['texte'] ?? ''));
        $regles = [];
        $secteur = Taxonomy::SECTEUR_NON_CLASSE;
        $confiance = 'basse';

        $recette = (string) ($entree['secteur_recette'] ?? '');
        $naf = Classement::secteur($entree['naf'] ?? null);
        if ($recette !== '' && $recette !== Taxonomy::SECTEUR_NON_CLASSE && array_key_exists($recette, Taxonomy::SECTEURS)) {
            $secteur = $recette;
            $confiance = 'haute';
            $regles[] = 'recette';
        } elseif ($naf !== Taxonomy::SECTEUR_NON_CLASSE && array_key_exists($naf, Taxonomy::SECTEURS)) {
            $secteur = $naf;
            $confiance = 'haute';
            $regles[] = 'naf';
        } elseif (($mot = self::secteurParMots($texte)) !== null) {
            $secteur = $mot;
            $confiance = 'moyenne';
            $regles[] = 'mots';
        }

        $qualite = 'inconnue';
        foreach (self::MOTS_QUALITE as $q => $mots) {
            if (self::contient($texte, $mots)) {
                $qualite = $q;
                $regles[] = 'qualite_mots';
                break;
            }
        }

        $p = self::contient($texte, self::MOTS_PARTICULIERS);
        $e = self::contient($texte, self::MOTS_ENTREPRISES);
        $cible = $p && $e ? 'mixte' : ($p ? 'particuliers' : ($e ? 'entreprises' : 'non_determinee'));
        if ($cible !== 'non_determinee') {
            $regles[] = 'cible_mots';
        }

        return ['secteur' => $secteur, 'cible' => $cible, 'qualite_personne' => $qualite, 'confiance' => $confiance, 'regles' => $regles];
    }

    /**
     * Décide si le classement automatique peut être écrit. `$existant` = ligne de classement actuelle (ou null).
     * Une correction manuelle (`manuel_le` non vide) n'est jamais écrasée ; seules les colonnes `auto_*` sont rendues.
     *
     * @param  array<string, mixed>|null  $existant
     * @param  array{secteur: string, cible: string, qualite_personne: string, confiance: string, regles: list<string>}  $auto
     * @return array{ecrit: false, raison: string}|array{ecrit: true, valeurs: array<string, mixed>}
     */
    public static function appliquer(?array $existant, array $auto): array
    {
        if ($existant !== null && ! empty($existant['manuel_le'])) {
            return ['ecrit' => false, 'raison' => 'correction_manuelle'];
        }

        return ['ecrit' => true, 'valeurs' => [
            'auto_secteur' => $auto['secteur'],
            'auto_cible' => $auto['cible'],
            'auto_qualite_personne' => $auto['qualite_personne'],
            'auto_confiance' => $auto['confiance'],
            'auto_regles' => json_encode($auto['regles'], JSON_THROW_ON_ERROR),
        ]];
    }

    private static function secteurParMots(string $texte): ?string
    {
        foreach (self::MOTS_SECTEUR as $secteur => $mots) {
            if (self::contient($texte, $mots)) {
                return $secteur;
            }
        }

        return null;
    }

    /** @param list<string> $mots */
    private static function contient(string $texte, array $mots): bool
    {
        foreach ($mots as $m) {
            if (preg_match('/(?<![a-z0-9])' . preg_quote($m, '/') . '(?![a-z0-9])/', $texte) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function simplifier(string $t): string
    {
        $t = mb_strtolower(mb_substr($t, 0, 4000), 'UTF-8');
        $t = strtr($t, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', '’' => "'"]);

        return trim(preg_replace('/[^a-z0-9\']+/', ' ', $t) ?? '');
    }
}
