<?php

namespace App\Crm\Ingest;

use stdClass;

/**
 * MC-05 — jusqu'où remonter un champ quand un lot s'annule. RÈGLE PURE : aucune requête, aucune écriture.
 *
 * Le journal d'une fiche est relu TOUS LOTS CONFONDUS, du geste le plus récent au plus ancien (`id` du journal : l'ordre réel des validations,
 * jamais celui des numéros de transmission). Tant que la fiche porte exactement ce qu'une écriture ÉCARTÉE a posé (valeur ET origine
 * `apporteur`), on revient à ce qu'il y avait avant elle. On s'arrête sur une saisie humaine, une autre source, ou un lot encore valide :
 * annuler A puis B ne remet donc jamais la valeur de A.
 *
 * Écartée : le lot est annulé (ou en cours d'annulation), ou sa transmission est `opposee` ou `effacee`. La création d'une fiche compte comme
 * l'écriture de ses champs (empreintes gardées par la ligne `fiche_creee`) : avant elle, il n'y avait rien.
 *
 * @phpstan-type Remontee array{valeur: ?string, origine: ?string, date: ?string, suivent: array<string, ?string>}
 */
final class RemonteeDesChamps
{
    public const EFFACE = '[effacé]';

    /** Colonne qui suit une autre, écrite avec elle par MC-04. */
    public const SUIT = ['email_status' => 'email', 'person_key' => 'email', 'website_method' => 'website', 'city_name' => 'city'];

    /** @var array<string, list<stdClass>> « entite.id » => lignes, la plus récente d'abord */
    private array $lignes = [];

    /**
     * @param  list<stdClass>  $historique  lignes de journal des fiches concernées, tous lots
     * @param  list<string>  $lots  lots annulés, celui en cours compris
     * @param  list<int>  $ecartees  transmissions opposées ou effacées
     */
    public function __construct(array $historique, private readonly array $lots, private readonly array $ecartees)
    {
        usort($historique, static fn (stdClass $a, stdClass $b): int => (int) $b->id <=> (int) $a->id);
        foreach ($historique as $j) {
            $this->lignes[$j->entite . '.' . $j->entite_id][] = $j;
        }
    }

    /**
     * @param  bool  $jusquALaCreation  faux : la valeur posée à la création de la fiche est gardée
     * @return ?Remontee `null` : la fiche ne porte pas une valeur écartée, rien n'est à remettre
     */
    public function pour(string $entite, stdClass $fiche, string $champ, bool $jusquALaCreation = true): ?array
    {
        $suivent = array_keys(self::SUIT, $champ, true);
        $etat = ['valeur' => self::texte($fiche->{$champ} ?? null), 'origine' => OriginesDesChamps::decoder($fiche->field_origins)[$champ] ?? null, 'date' => null, 'suivent' => []];
        $vide = ['valeur' => null, 'origine' => null, 'date' => null, 'suivent' => array_fill_keys(array_diff($suivent, ['city_name']), null)]; // la commune affichée n'est jamais vidée d'office
        $remonte = false;
        foreach ($this->lignes($entite, (int) $fiche->id) as $j) {
            if ($etat['origine'] !== AppliquerEnrichissement::ORIGINE || $etat['valeur'] === null) {
                break;
            }
            $creation = $j->geste === 'fiche_creee';
            if (! $creation && (! self::ecrit($j) || $j->champ !== $champ)) {
                continue;
            }
            // Journal effacé : on ne sait plus quelle valeur c'était. Au premier pas, rien ne bouge ; ensuite, la valeur qu'on allait remettre
            // vient de là : elle ne revient pas.
            $connue = $creation ? JournalEnrichissement::porte($j->valeur_apres, $champ, $etat['valeur']) : ($j->valeur_apres === self::EFFACE ? null : self::texte($j->valeur_apres) === $etat['valeur']);
            if ($connue === false || ($connue === null && ! $remonte)) {
                continue;
            }
            if (! $this->ecartee($j) || ($creation && ! $jusquALaCreation)) {
                break;
            }
            $remonte = true;
            if ($creation || $j->valeur_avant === self::EFFACE) {
                $etat = $vide;

                continue;
            }
            [$origine, $date] = JournalEnrichissement::lireOrigine($j->origine_avant);
            $etat = ['valeur' => self::texte($j->valeur_avant), 'origine' => $origine, 'date' => $date, 'suivent' => $this->suivantes($j, $suivent) + $etat['suivent'], 'brute' => $j->valeur_avant];
        }
        if (! $remonte) {
            return null;
        }

        // La valeur telle qu'elle était, espaces et chaîne vide compris.
        return ['valeur' => $etat['brute'] ?? $etat['valeur'], 'origine' => $etat['origine'], 'date' => $etat['date'], 'suivent' => $etat['suivent']];
    }

    /**
     * Quelqu'un a-t-il changé, depuis sa création, une fiche créée par un lot annulé ? Ce que les lots annulés ont écrit ne compte pas.
     *
     * @param  stdClass  $creation  sa ligne `fiche_creee`
     * @param  list<string>  $protegees  origines d'une saisie humaine
     */
    public function corrigeeDepuis(string $entite, stdClass $fiche, stdClass $creation, array $protegees): bool
    {
        $origines = OriginesDesChamps::decoder($fiche->field_origins);
        $posees = JournalEnrichissement::empreintes($creation->valeur_apres);
        $ecrits = array_filter($this->lignes($entite, (int) $fiche->id), static fn (stdClass $j): bool => self::ecrit($j) && ! isset(self::SUIT[$j->champ]));
        foreach (array_unique([...array_keys($origines), ...array_keys($posees ?? []), ...array_column($ecrits, 'champ')]) as $champ) {
            $r = $this->pour($entite, $fiche, $champ, false);
            if (in_array($r === null ? ($origines[$champ] ?? null) : $r['origine'], $protegees, true)) {
                return true;
            }
            if ($posees === null || (! isset($posees[$champ]) && ! in_array($champ, array_column($ecrits, 'champ'), true))) {
                continue;
            }
            $valeur = self::texte($r === null ? ($fiche->{$champ} ?? null) : $r['valeur']);
            if ($valeur === null ? isset($posees[$champ]) : JournalEnrichissement::porte($creation->valeur_apres, $champ, $valeur) !== true) {
                return true;
            }
        }

        return false;
    }

    /** @return list<stdClass> la plus récente d'abord */
    public function lignes(string $entite, int $id): array
    {
        return $this->lignes[$entite . '.' . $id] ?? [];
    }

    public static function ecrit(stdClass $j): bool
    {
        return in_array($j->geste, ['champ_rempli', 'champ_remplace'], true);
    }

    public static function texte(mixed $v): ?string
    {
        $v = $v === null ? '' : rtrim((string) $v);

        return $v === '' ? null : $v;
    }

    private function ecartee(stdClass $j): bool
    {
        return in_array($j->lot_id, $this->lots, true) || in_array((int) $j->enrichissement_id, $this->ecartees, true);
    }

    /**
     * Les colonnes écrites avec celle-ci, telles qu'elles étaient.
     *
     * @param  list<string>  $colonnes
     * @return array<string, ?string>
     */
    private function suivantes(stdClass $meneuse, array $colonnes): array
    {
        $avant = [];
        foreach ($this->lignes($meneuse->entite, (int) $meneuse->entite_id) as $j) {
            if (self::ecrit($j) && $j->enrichissement_id === $meneuse->enrichissement_id && in_array($j->champ, $colonnes, true)) {
                $avant[$j->champ] = $j->valeur_avant === self::EFFACE ? null : $j->valeur_avant;
            }
        }

        return $avant;
    }
}
