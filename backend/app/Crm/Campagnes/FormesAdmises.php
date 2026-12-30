<?php

namespace App\Crm\Campagnes;

use App\Crm\Insee\FamillesInsee;

/**
 * FORMES JURIDIQUES admises dans le segment « entreprises » : LISTE BLANCHE des catégories juridiques INSEE, lue par
 * `EntrepriseOrdinaire` seule. Seules des personnes morales y figurent ; tout ce qui n'y est pas est écarté, et un doute
 * écarte. Libellés : `frontend/src/lib/categories-juridiques.ts` (un code absent de ce référentiel n'est pas admis).
 *
 * Écartés : entrepreneurs individuels et groupements sans personnalité morale (1, 2), droit étranger et public (3, 4, 7),
 * mutuelles, comités, syndicats et ordres (8), associations et fondations (9), sociétés civiles immobilières, formes
 * agricoles et autres formes 6 non listées ci-dessous.
 */
final class FormesAdmises
{
    /** Famille des sociétés commerciales (SARL, SAS, SA, SNC, sociétés d'exercice libéral) : personnes morales, toutes. */
    private const COMMERCIALES = '5';

    /** @var array<int, string> sociétés civiles d'activité admises : code => raison (clés entières, PHP les convertit) */
    public const CIVILES = [
        '6561' => 'SCP d\'avocats : personne morale qui exerce une profession.',
        '6562' => 'SCP d\'avocats aux conseils : personne morale qui exerce une profession.',
        '6563' => 'SCP d\'avoués d\'appel : personne morale qui exerce une profession.',
        '6565' => 'SCP de notaires : personne morale qui exerce une profession.',
        '6566' => 'SCP de commissaires-priseurs : personne morale qui exerce une profession.',
        '6567' => 'SCP de greffiers : personne morale qui exerce une profession.',
        '6568' => 'SCP de conseils juridiques : personne morale qui exerce une profession.',
        '6569' => 'SCP de commissaires aux comptes : personne morale qui exerce une profession.',
        '6576' => 'SCP de vétérinaires : personne morale qui exerce une profession.',
        '6577' => 'SCP de géomètres experts : personne morale qui exerce une profession.',
        '6578' => 'SCP d\'architectes : personne morale qui exerce une profession.',
        '6585' => 'Autre société civile professionnelle : personne morale qui exerce une profession.',
        '6589' => 'Société civile de moyens : personne morale au service d\'une activité professionnelle.',
        '6599' => 'Autre société civile : personne morale, admise seulement avec des salariés connus.',
    ];

    /** Forme fourre-tout : sans salariés connus, rien ne montre une activité. */
    private const AVEC_SALARIES = '6599';

    /**
     * La santé est reportée SOUS TOUTE FORME. Une société civile exige en plus une activité connue : sans code, on ne
     * peut pas dire qu'elle n'est pas de santé.
     */
    public static function admise(?string $forme, ?string $naf, ?string $nafRev2, ?string $tranche): bool
    {
        $forme = trim((string) $forme);
        $codes = [];
        foreach ([$naf, $nafRev2] as $code) {
            $code = strtoupper(trim((string) $code));
            if ($code !== '' && ! str_starts_with($code, '00')) {
                $codes[] = $code;
            }
        }
        foreach ($codes as $code) {
            // 86 : santé humaine ; « 85.1x » avec une seule décimale et une lettre : la même dans l'ancienne nomenclature.
            if (str_starts_with($code, '86') || preg_match('/^85\.?1[A-Z]$/', $code) === 1) {
                return false;
            }
        }
        if (str_starts_with($forme, self::COMMERCIALES)) {
            return true;
        }
        if (! isset(self::CIVILES[$forme]) || $codes === []) {
            return false;
        }

        return $forme !== self::AVEC_SALARIES || FamillesInsee::avecSalaries($tranche);
    }
}
