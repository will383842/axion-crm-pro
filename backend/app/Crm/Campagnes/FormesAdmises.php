<?php

namespace App\Crm\Campagnes;

use App\Crm\Insee\FamillesInsee;
use App\Crm\Referentiels\NomenclatureNaf;

/**
 * FORMES JURIDIQUES admises dans le segment « entreprises » : LISTE BLANCHE des catégories juridiques INSEE, lue par
 * `EntrepriseOrdinaire` seule. Seules des personnes morales y figurent ; tout ce qui n'y est pas est écarté, et un doute
 * écarte. Libellés : `frontend/src/lib/categories-juridiques.ts` (un code absent de ce référentiel n'est pas admis).
 *
 * Écartés : entrepreneurs individuels et groupements sans personnalité morale (1, 2), droit étranger et public (3, 4, 7),
 * mutuelles, comités, syndicats et ordres (8), associations et fondations (9), sociétés civiles immobilières, formes
 * agricoles et autres formes 6 non listées ci-dessous ; et tout code vide, inconnu ou mal formé.
 */
final class FormesAdmises
{
    /**
     * Sociétés commerciales (SNC, commandites, SARL, SA, SAS, société européenne, sociétés d'exercice libéral) : personnes
     * morales commerçantes, une même raison pour toutes. Liste et non « commence par 5 » : un code inconnu est écarté.
     *
     * @var list<string>
     */
    public const COMMERCIALES = [
        '5202', '5306', '5307', '5308', '5370', '5385', '5410', '5422', '5426', '5430', '5458', '5460', '5470', '5485', '5498',
        '5499', '5505', '5510', '5515', '5520', '5522', '5525', '5530', '5531', '5532', '5542', '5543', '5546', '5547', '5548',
        '5551', '5552', '5553', '5554', '5555', '5558', '5559', '5560', '5585', '5599', '5605', '5610', '5615', '5620', '5622',
        '5625', '5630', '5631', '5632', '5642', '5643', '5646', '5647', '5648', '5651', '5652', '5653', '5654', '5655', '5658',
        '5659', '5660', '5685', '5699', '5710', '5720', '5785', '5800',
    ];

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

    /** Postes de 1973 rangés avec la santé ou le social, mais admis : vétérinaires, crèches. */
    private const NAP_ADMIS = ['84.14', '85.01'];

    /**
     * Le code de forme est lu tel quel (quatre chiffres, sans rien autour) : mal formé, il n'est dans aucune liste.
     * La santé et le médico-social sont reportés SOUS TOUTE FORME. Une société civile exige en plus une activité lisible :
     * sans elle, on ne peut pas dire qu'elle n'est pas de santé.
     */
    public static function admise(?string $forme, ?string $naf, ?string $nafRev2, ?string $tranche): bool
    {
        if (self::deSante($naf) || self::deSante($nafRev2)) {
            return false;
        }
        $forme = (string) $forme;
        if (in_array($forme, self::COMMERCIALES, true)) {
            return true;
        }
        if (! isset(self::CIVILES[$forme]) || ! (self::activiteLisible($naf) || self::activiteLisible($nafRev2))) {
            return false;
        }

        return $forme !== self::AVEC_SALARIES || FamillesInsee::avecSalaries($tranche);
    }

    /**
     * Santé humaine (86) et hébergement médico-social (87), sous toute écriture. Les codes des anciennes nomenclatures sont
     * traduits par le référentiel ; un ancien code de ces groupes, sans traduction, est tenu pour de la santé.
     */
    private static function deSante(?string $code): bool
    {
        $code = self::epure($code);
        if (preg_match('/^8[67]/', $code) === 1) {
            return true;
        }
        $lu = NomenclatureNaf::classer($code);

        return match ($lu->nomenclature) {
            NomenclatureNaf::REV1 => preg_match('/^8[67]/', $lu->codeRev2 ?? '') === 1 || ($lu->codeRev2 === null && preg_match('/^85[13]/', $code) === 1),
            NomenclatureNaf::NAP => in_array($lu->secteur, ['sante', 'medico_social'], true) && ! in_array(substr($code, 0, 2) . '.' . substr($code, 2), self::NAP_ADMIS, true),
            default => false,
        };
    }

    private static function activiteLisible(?string $code): bool
    {
        return ! in_array(NomenclatureNaf::classer(self::epure($code))->nomenclature, [null, NomenclatureNaf::INCONNUE], true);
    }

    /** « 86.21z », « 86 21Z » et « 8621Z » sont le même code. */
    private static function epure(?string $code): string
    {
        return (string) preg_replace('/[^0-9A-Z]/', '', strtoupper((string) $code));
    }
}
