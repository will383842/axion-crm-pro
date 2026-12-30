<?php

namespace App\Envoi\Resultats;

use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Activité réelle des boîtes d'envoi (recette m4) : départs, refus, plaintes et réponses par boîte et par jour de Paris. LECTURE SEULE.
 *
 * Départs : `envoi_chauffe_jours`, écrit à chaque message accepté quel que soit le serveur (la source des freins) ; `envoi_injections_smtp`, qui ne
 * connaît que les boîtes en SMTP direct, ne sert que si elle en sait plus (le plus grand des deux, jamais la somme).
 * Refus et plaintes : retours rattachés à un message, relevés dans une boîte ou rendus par la passerelle, comptés une fois par message, un refus définitif
 * l'emportant sur un temporaire. Réponses : relevées dans la boîte. Les freins ont leur propre lecture (`DepotChauffe`) : rien ici ne les change.
 */
final class ActiviteBoites
{
    public const JOURS = 30;

    /** Retours rattachés à un message : `b` boîte, `m` message, `t` type. Filtre d'espace sur chaque table. */
    private const RETOURS = <<<'SQL'
        ev AS (
            SELECT id_injection::text AS inj, CASE classe WHEN 'hostile' THEN 'plainte' ELSE classe END AS t, recu_le, code_dsn FROM envoi_evenements
                WHERE workspace_id = :ws AND statut = 'rattache' AND classe IN ('rebond_dur', 'rebond_mou', 'hostile') AND recu_le >= :depuis
            UNION ALL
            SELECT id_injection, type, recu_le, NULL FROM envoi_evenements_serveur
                WHERE workspace_id = :ws AND type IN ('rebond_dur', 'rebond_mou') AND recu_le >= :depuis
        ),
        lies AS (
            SELECT i.boite_id AS b, m.id::text AS m, ev.t, ev.recu_le, ev.code_dsn, i.id AS ins FROM ev
                JOIN envoi_messages m ON m.workspace_id = :ws AND (m.id_injection = ev.inj OR m.id_injection_serveur = ev.inj)
                JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.id = m.inscription_id
            UNION ALL
            SELECT s.boite_id, ev.inj, ev.t, ev.recu_le, ev.code_dsn, NULL FROM ev
                JOIN envoi_injections_smtp s ON s.workspace_id = :ws AND s.id_injection::text = ev.inj
                WHERE NOT EXISTS (SELECT 1 FROM envoi_messages m WHERE m.workspace_id = :ws AND (m.id_injection = ev.inj OR m.id_injection_serveur = ev.inj))
        ),
        refus AS (
            SELECT DISTINCT ON (b, m, t = 'plainte') b, m, t, recu_le, code_dsn, ins FROM lies WHERE b IS NOT NULL
            ORDER BY b, m, t = 'plainte', (t = 'rebond_dur') DESC, (code_dsn IS NOT NULL) DESC, recu_le
        )
        SQL;

    /**
     * Les 30 jours (forme `JourActivite`) de chaque boîte qui a une activité ; les autres boîtes sont absentes.
     *
     * @return array<string, list<array<string, int|string>>> identifiant de boîte => jours, du plus ancien à aujourd'hui
     */
    public function parBoite(string $ws, ?DateTimeImmutable $aujourdhui = null): array
    {
        $fin = $aujourdhui ?? JourEnvoi::de();
        $debut = $fin->modify('-' . (self::JOURS - 1) . ' days');
        $lignes = $this->lire($ws, $debut, <<<'SQL'
            , mesures AS (
                SELECT b, jour, GREATEST(max(n) FILTER (WHERE src = 'chauffe'), max(n) FILTER (WHERE src = 'smtp')) AS envoyes, 0 AS dur, 0 AS mou, 0 AS plainte, 0 AS reponse FROM (
                    SELECT 'chauffe' AS src, b.id AS b, c.jour, SUM(c.envoyes) AS n FROM envoi_chauffe_jours c JOIN envoi_boites b ON b.workspace_id = :ws AND b.id::text = c.boite
                        WHERE c.workspace_id = :ws AND c.ressource_type = 'domaine' AND c.jour >= (:depuis AT TIME ZONE 'Europe/Paris')::date GROUP BY 2, 3
                    UNION ALL
                    SELECT 'smtp', boite_id, (cree_le AT TIME ZONE 'Europe/Paris')::date, count(*) FROM envoi_injections_smtp
                        WHERE workspace_id = :ws AND etat = 'accepte' AND cree_le >= :depuis GROUP BY 2, 3
                ) x GROUP BY 1, 2
                UNION ALL
                SELECT b, (recu_le AT TIME ZONE 'Europe/Paris')::date, 0, (t = 'rebond_dur')::int, (t = 'rebond_mou')::int, (t = 'plainte')::int, 0 FROM refus
                UNION ALL
                SELECT b.id, (e.recu_le AT TIME ZONE 'Europe/Paris')::date, 0, 0, 0, 0, 1 FROM envoi_evenements e
                    JOIN envoi_boites b ON b.workspace_id = :ws AND e.boite IN (b.id::text, b.adresse)
                    WHERE e.workspace_id = :ws AND e.classe = 'reponse_humaine' AND e.recu_le >= :depuis
            )
            SELECT b, jour, SUM(envoyes)::int AS e, SUM(dur)::int AS d, SUM(mou)::int AS m, SUM(plainte)::int AS p, SUM(reponse)::int AS r FROM mesures GROUP BY 1, 2
            SQL);
        $parJour = [];
        foreach ($lignes as $l) {
            $parJour[(string) $l->b][(string) $l->jour] = $l;
        }
        $sortie = [];
        foreach ($parJour as $b => $jours) {
            for ($j = $debut; $j <= $fin; $j = $j->modify('+1 day')) {
                $l = $jours[$j->format('Y-m-d')] ?? null;
                $sortie[$b][] = self::jour($j->format('Y-m-d'), (int) ($l->e ?? 0), (int) ($l->d ?? 0), (int) ($l->m ?? 0), (int) ($l->p ?? 0), (int) ($l->r ?? 0));
            }
        }

        return $sortie;
    }

    /**
     * Somme de plusieurs boîtes (un domaine) ; liste vide si aucune n'a d'activité.
     *
     * @param  list<list<array<string, int|string>>>  $boites
     * @return list<array<string, int|string>>
     */
    public static function sommer(array $boites): array
    {
        $sortie = [];
        foreach ($boites as $jours) {
            foreach ($jours as $i => $j) {
                $a = $sortie[$i] ?? self::jour((string) $j['jour'], 0, 0, 0, 0, 0);
                $sortie[$i] = self::jour((string) $j['jour'], ...array_map(static fn (string $c): int => (int) $a[$c] + (int) $j[$c], ['envoyes', 'rebonds_durs', 'rebonds_mous', 'plaintes', 'reponses']));
            }
        }

        return array_values($sortie);
    }

    /**
     * Refus sur 7 jours en pourcentage, ou null sans envoi.
     *
     * @param  list<array<string, int|string>>  $jours
     */
    public static function tauxRefus7Jours(array $jours): ?float
    {
        $sept = array_slice($jours, -7);
        $envoyes = array_sum(array_column($sept, 'envoyes'));

        return $envoyes === 0 ? null : round(100 * (array_sum(array_column($sept, 'rebonds_durs')) + array_sum(array_column($sept, 'rebonds_mous'))) / $envoyes, 1);
    }

    /**
     * Derniers refus d'une boîte, avec la personne : jamais celles qui sont effacées ou en corbeille, ni une adresse changée depuis.
     *
     * @return list<\stdClass> `m`, `t`, `recu_le`, `code_dsn`, `ins`, `campagne_id`, `adresse`
     */
    public function derniersRefus(string $ws, string $boite, int $limite = 10): array
    {
        return $this->lire($ws, JourEnvoi::de()->modify('-' . (self::JOURS - 1) . ' days'), <<<'SQL'
            SELECT r.m, r.t, r.recu_le, r.code_dsn, r.ins, s.campagne_id, COALESCE(c.email, o.email_generic)::text AS adresse FROM refus r
                JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.id = r.ins
                JOIN envoi_sequences s ON s.workspace_id = :ws AND s.id = i.sequence_id AND s.campagne_id IS NOT NULL
                LEFT JOIN contacts c ON c.workspace_id = :ws AND c.id = i.contact_id AND c.deleted_at IS NULL AND empreinte_adresse_sql(c.email::text) = i.empreinte_adresse
                JOIN companies o ON o.workspace_id = :ws AND o.id = i.entreprise_id AND o.deleted_at IS NULL
                WHERE r.b = :boite AND r.t <> 'plainte'
                    AND ((c.id IS NOT NULL AND NOT i.repli_generique) OR (i.contact_id IS NULL AND i.repli_generique AND empreinte_adresse_sql(o.email_generic::text) = i.empreinte_adresse)) ORDER BY r.recu_le DESC, r.m LIMIT :limite
            SQL, ['boite' => $boite, 'limite' => $limite]);
    }

    /**
     * @param  array<string, string|int>  $valeurs
     * @return list<\stdClass>
     */
    private function lire(string $ws, DateTimeImmutable $depuis, string $suite, array $valeurs = []): array
    {
        $valeurs += ['ws' => $ws, 'depuis' => $depuis->format('Y-m-d H:i:sP')];
        $liaisons = [];
        $sql = (string) preg_replace_callback('/(?<!:):(ws|depuis|boite|limite)\b/', function (array $m) use (&$liaisons, $valeurs): string {
            $liaisons[] = $valeurs[$m[1]];

            return '?::' . ['ws' => 'uuid', 'depuis' => 'timestamptz', 'boite' => 'uuid', 'limite' => 'int'][$m[1]];
        }, 'WITH ' . self::RETOURS . "\n" . $suite);

        return WorkspaceContext::run($ws, fn (): array => array_values(DB::select($sql, $liaisons)));
    }

    /** @return array{jour: string, envoyes: int, remis: int, rebonds_durs: int, rebonds_mous: int, plaintes: int, reponses: int} */
    private static function jour(string $jour, int $envoyes, int $durs, int $mous, int $plaintes, int $reponses): array
    {
        return ['jour' => $jour, 'envoyes' => $envoyes, 'remis' => max(0, $envoyes - $durs - $mous), 'rebonds_durs' => $durs, 'rebonds_mous' => $mous, 'plaintes' => $plaintes, 'reponses' => $reponses];
    }
}
