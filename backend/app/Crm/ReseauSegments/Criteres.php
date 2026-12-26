<?php

namespace App\Crm\ReseauSegments;

use App\Support\EspaceApporteur\VoisinsDepartements;
use Illuminate\Validation\ValidationException;

/**
 * V2-36c (K-quater) — REGISTRE des critères de segment des apporteurs : nom => libellé, type, source, expression SQL.
 * Ajouter un critère = ajouter une entrée (l'écran se construit sur `GET /crm/reseau-segments/criteres`).
 *
 * `a` = `reseau_apporteurs`, `i` = `reseau_apporteurs_indicateurs`. `periode` : l'expression reçoit (du, au) en paramètres.
 * `indicateurs` : un apporteur sans indicateurs reçus n'est JAMAIS retenu (inconnu n'est pas zéro).
 * G16 : ventes, cooptations, date, département, état du contrat. L'usage de l'espace est interdit (`INTERDITS`).
 */
final class Criteres
{
    private const VENTES = "FROM jsonb_array_elements(i.ventes) v WHERE (v->>'jour')::date BETWEEN ?::date AND ?::date";

    private const CA = "(SELECT COALESCE(SUM((v->>'ca_centimes')::bigint), 0) " . self::VENTES . ')';

    public const REGISTRE = [
        'ca_periode' => ['libelle' => 'CA HT sur la période (€)', 'type' => 'intervalle', 'source' => 'indicateurs.ventes', 'sql' => self::CA . ' / 100.0', 'periode' => true, 'indicateurs' => true],
        'nombre_ventes' => ['libelle' => 'Nombre de ventes sur la période', 'type' => 'intervalle', 'source' => 'indicateurs.ventes', 'sql' => "(SELECT COALESCE(SUM((v->>'nombre')::bigint), 0) " . self::VENTES . ')', 'periode' => true, 'indicateurs' => true],
        'actif' => ['libelle' => 'Actif (au moins 1 € HT sur la période)', 'type' => 'booleen', 'source' => 'indicateurs.ventes', 'sql' => self::CA . ' >= 100', 'periode' => true, 'indicateurs' => true],
        'cooptations' => ['libelle' => 'Nombre de cooptations', 'type' => 'intervalle', 'source' => 'indicateurs.cooptations', 'sql' => 'i.cooptations', 'periode' => false, 'indicateurs' => true],
        'contresignature' => ['libelle' => 'Date de contresignature', 'type' => 'dates', 'source' => 'apporteurs.contrat_signe_le', 'sql' => 'a.contrat_signe_le', 'periode' => false, 'indicateurs' => false],
        'departement' => ['libelle' => 'Département', 'type' => 'liste', 'source' => 'indicateurs.departement', 'sql' => 'i.departement', 'periode' => false, 'indicateurs' => true],
        'etat_contrat' => ['libelle' => 'État du contrat', 'type' => 'liste', 'source' => 'apporteurs.statut', 'sql' => 'a.statut', 'periode' => false, 'indicateurs' => false],
    ];

    /** Motifs d'usage de l'espace : ni un nom de critère ni une source ne les porte. */
    private const INTERDITS = '/connexion|usage|visite|ouverture|clic|inactivit|derniere_activite|consultation|session/i';

    public static function estInterdit(string $texte): bool
    {
        return preg_match(self::INTERDITS, $texte) === 1;
    }

    /**
     * Traduit les critères saisis en conditions SQL. Tout ce qui n'est pas au registre est refusé (422).
     *
     * @param  array<mixed>  $criteres
     * @param  array{du: string, au: string}|null  $periode
     * @return array{conditions: list<string>, parametres: list<int|float|string>}
     */
    public static function conditions(array $criteres, ?array $periode): array
    {
        $conditions = [];
        $parametres = [];
        foreach ($criteres as $nom => $valeur) {
            $nom = (string) $nom;
            $critere = self::REGISTRE[$nom] ?? self::refuser($nom, self::estInterdit($nom) ? 'Critère interdit : l’usage de l’espace ne sert jamais à cibler.' : 'Critère inconnu.');
            if ($critere['periode'] && $periode === null) {
                self::refuser($nom, 'Une période (du, au) est demandée.');
            }
            $dates = $critere['periode'] ? [$periode['du'], $periode['au']] : [];
            if ($critere['indicateurs']) {
                $conditions[] = 'i.apporteur_id IS NOT NULL';
            }
            $sql = $critere['sql'];
            if ($critere['type'] === 'booleen') {
                if (! is_bool($valeur)) {
                    self::refuser($nom, 'Oui ou non est attendu.');
                }
                $conditions[] = $valeur ? "($sql)" : "NOT ($sql)";
                array_push($parametres, ...$dates);
            } elseif ($critere['type'] === 'liste') {
                if (! is_array($valeur) || ! array_is_list($valeur) || $valeur === [] || count($valeur) > 120
                    || array_filter($valeur, fn ($v) => ! is_string($v) || preg_match('/^[0-9A-Za-z_]{1,20}$/', $v) !== 1) !== []) {
                    self::refuser($nom, 'Une liste de valeurs est attendue.');
                }
                $nom === 'departement' && $valeur = self::departements($valeur);
                $conditions[] = "$sql IN (" . implode(',', array_fill(0, count($valeur), '?')) . ')';
                array_push($parametres, ...$valeur);
            } else {
                [$bas, $haut] = $critere['type'] === 'dates' ? ['du', 'au'] : ['min', 'max'];
                if (! is_array($valeur) || $valeur === [] || array_diff(array_keys($valeur), [$bas, $haut]) !== []) {
                    self::refuser($nom, "Bornes attendues : $bas, $haut.");
                }
                // Un champ laissé vide arrive à null : sans ce refus, le segment s'élargirait à tous.
                if (! isset($valeur[$bas]) && ! isset($valeur[$haut])) {
                    self::refuser($nom, "Au moins une borne est attendue : $bas, $haut.");
                }
                foreach ([$bas => '>=', $haut => '<='] as $cle => $operateur) {
                    if (! isset($valeur[$cle])) {
                        continue;
                    }
                    $borne = $valeur[$cle];
                    $valide = $critere['type'] === 'dates' ? self::estUneDate($borne) : (is_int($borne) || is_float($borne)) && $borne >= 0;
                    if (! $valide) {
                        self::refuser($nom, 'Borne invalide.');
                    }
                    $conditions[] = "$sql $operateur ?";
                    array_push($parametres, ...$dates, ...[$borne]);
                }
                if (isset($valeur[$bas], $valeur[$haut]) && $valeur[$bas] > $valeur[$haut]) {
                    self::refuser($nom, 'La borne basse dépasse la borne haute.');
                }
            }
        }

        return ['conditions' => $conditions, 'parametres' => $parametres];
    }

    /**
     * Les codes tels que le site les envoie (« 1 » vaut « 01 », « 2a » vaut « 2A »). Un code qui n'existe pas rendrait « 0 apporteur » : refusé.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    private static function departements(array $codes): array
    {
        $lus = array_map(static fn (string $c): string => str_pad(strtoupper($c), 2, '0', STR_PAD_LEFT), $codes);
        // 975 est accepté à la réception des indicateurs, sans être un département voisin d'un autre.
        $inconnus = array_filter($codes, static fn (string $c, int $i): bool => $lus[$i] !== '975' && ! VoisinsDepartements::connu($lus[$i]), ARRAY_FILTER_USE_BOTH);
        if ($inconnus !== []) {
            self::refuser('departement', (count($inconnus) > 1 ? 'Départements inconnus : ' : 'Département inconnu : ') . implode(', ', $inconnus) . '. Exemples : 38, 2A, 971.');
        }

        return $lus;
    }

    public static function estUneDate(mixed $v): bool
    {
        if (! is_string($v)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $date !== false && $date->format('Y-m-d') === $v;
    }

    private static function refuser(string $nom, string $motif): never
    {
        throw ValidationException::withMessages(['criteres.' . mb_substr($nom, 0, 40) => $motif]);
    }
}
