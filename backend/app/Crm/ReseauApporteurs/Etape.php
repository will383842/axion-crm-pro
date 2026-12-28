<?php

namespace App\Crm\ReseauApporteurs;

/**
 * L'étape d'un apporteur, plus fine que son `statut`. Le statut garde son sens : `en_attente` jusqu'à la contresignature, et seul `actif` ouvre les
 * déclarations, les transmissions et les campagnes. L'écran montre l'étape : une personne « sans suite » qui n'a jamais signé n'est pas « terminée ».
 */
final class Etape
{
    /** @var array<string, list<string>> étape => statuts possibles ; même règle que la contrainte `reseau_apporteurs_etape_coherente` */
    private const STATUTS = [
        'prospect' => ['en_attente'],
        'rendez_vous' => ['en_attente'],
        'contrat_envoye' => ['en_attente'],
        'contrat_signe' => ['en_attente'],
        'actif' => ['actif'],
        'suspendu' => ['suspendu'],
        'termine' => ['termine'],
        'sans_suite' => ['en_attente', 'termine'],
    ];

    public const TOUTES = ['prospect', 'rendez_vous', 'contrat_envoye', 'contrat_signe', 'actif', 'suspendu', 'termine', 'sans_suite'];

    /** Fiche `en_attente` reçue par un ancien message, sans étape. */
    public const NON_PRECISEE = 'non_precisee';

    /** L'étape à montrer : celle reçue, sinon celle que dit le statut. */
    public const SQL = "COALESCE(etape, CASE WHEN statut = 'en_attente' THEN '" . self::NON_PRECISEE . "' ELSE statut END)";

    /** Ordre de l'écran : sous contrat, contrats terminés, pas encore signé, puis sans suite. */
    public const RANG_SQL = "CASE WHEN etape = 'sans_suite' THEN 4 WHEN statut = 'en_attente' THEN 3 WHEN statut = 'termine' THEN 2 ELSE 1 END";

    public static function coherente(string $etape, string $statut): bool
    {
        return in_array($statut, self::STATUTS[$etape] ?? [], true);
    }

    /** @return list<string> les étapes qu'une fiche de ce statut peut garder */
    public static function possibles(string $statut): array
    {
        return array_values(array_filter(self::TOUTES, static fn (string $e): bool => self::coherente($e, $statut)));
    }
}
