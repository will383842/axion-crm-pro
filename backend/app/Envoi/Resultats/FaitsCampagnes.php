<?php

namespace App\Envoi\Resultats;

use App\Envoi\Campagnes\CompteursCampagne;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Le calcul UNIQUE des chiffres de campagne, partagé par la fiche (« Par boîte », « Par message », « Envoyés par jour ») et par l'écran
 * Résultats. LECTURE SEULE. Il part des mêmes définitions que `CompteursCampagne` (CTE `f`), et ajoute à chaque fait sa boîte, son
 * message (étape) et son jour de Paris. Aucun frein ni aucune alerte ne le lit (`MesuresFreinCampagne` et `DepotChauffe` ont leur lecture).
 *
 * Genres : `envoye` et `refus_envoi` comptent des messages ; les autres comptent des personnes (une fois par inscription).
 * Un retour est porté par le dernier message parti avant lui ; `parti` est le jour de Paris où ce message est parti.
 */
final class FaitsCampagnes
{
    private const SUITE = <<<'SQL'
        , signaux AS (
            SELECT iid, classe AS genre, le FROM lie WHERE classe IN ('rebond_dur', 'rebond_mou', 'hostile', 'desinscription')
            UNION ALL
            SELECT t.inscription_id, t.evenement, t.recu_le FROM ins
                JOIN envoi_inscriptions_evenements t ON t.workspace_id = :ws AND t.inscription_id = ins.id
                WHERE t.evenement IN ('reponse', 'rebond_dur', 'stop', 'opposition')
        ),
        dt AS (
            SELECT iid, min(le) FILTER (WHERE genre = 'reponse') AS rep, min(le) FILTER (WHERE genre = 'rebond_dur') AS dur,
                min(le) FILTER (WHERE genre = 'rebond_mou') AS mou, min(le) FILTER (WHERE genre = 'hostile') AS pla,
                min(le) FILTER (WHERE genre IN ('stop', 'opposition', 'desinscription')) AS opp
            FROM signaux GROUP BY iid
        ),
        retours AS (
            SELECT f.cid, f.iid, g.genre, g.le FROM f LEFT JOIN dt ON dt.iid = f.iid
                CROSS JOIN LATERAL (VALUES
                    ('reponse', f.rep, dt.rep),
                    ('interesse', f.inter, COALESCE(dt.rep, f.le)),
                    ('rebond_dur', f.dur, dt.dur),
                    ('rebond_mou', f.mou AND NOT f.dur, dt.mou),
                    ('plainte', f.pla, dt.pla),
                    ('desinscription', f.opp AND f.env > 0, COALESCE(dt.opp, f.le))
                ) AS g(genre, vrai, le)
            WHERE g.vrai
        ),
        faits AS (
            SELECT r.cid, r.iid, r.genre, r.le,
                COALESCE(max(m.etape) FILTER (WHERE m.maj_le <= r.le), max(m.etape), 1) AS etape,
                COALESCE(max(m.maj_le) FILTER (WHERE m.maj_le <= r.le), max(m.maj_le)) AS parti
            FROM retours r LEFT JOIN msg m ON m.iid = r.iid AND m.statut = 'envoye'
            GROUP BY r.cid, r.iid, r.genre, r.le
            UNION ALL
            SELECT ins.cid, ins.id, CASE WHEN m.statut = 'envoye' THEN 'envoye' ELSE 'refus_envoi' END, m.maj_le, m.etape, m.maj_le
            FROM msg m JOIN ins ON ins.id = m.iid WHERE m.statut IN ('envoye', 'refuse')
        )
        SELECT x.cid, i.boite_id, x.etape, x.genre, (x.le AT TIME ZONE 'Europe/Paris')::date AS jour, (x.parti AT TIME ZONE 'Europe/Paris')::date AS parti, count(*)::int AS n
        FROM faits x JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.id = x.iid
        GROUP BY 1, 2, 3, 4, 5, 6
        SQL;

    /**
     * @param  list<string>  $campagnes
     * @return list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>
     */
    public function lire(string $ws, array $campagnes): array
    {
        if ($campagnes === []) {
            return [];
        }
        $sql = CompteursCampagne::sqlParInscription() . self::SUITE;

        return array_map(static fn (\stdClass $l): array => [
            'campagne' => (string) $l->cid, 'boite' => $l->boite_id === null ? null : (string) $l->boite_id, 'etape' => (int) $l->etape,
            'genre' => (string) $l->genre, 'jour' => $l->jour === null ? null : (string) $l->jour, 'parti' => $l->parti === null ? null : (string) $l->parti, 'n' => (int) $l->n,
        ], CompteursCampagne::lire($ws, ...CompteursCampagne::preparer($ws, $campagnes, $sql)));
    }

    /**
     * Les campagnes de l'espace qui ont une séquence.
     *
     * @return list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>
     */
    public function deLEspace(string $ws): array
    {
        $ids = WorkspaceContext::run($ws, fn (): array => DB::table('envoi_campagnes')->where('workspace_id', $ws)->whereNotNull('sequence_id')->pluck('id')->all());

        return $this->lire($ws, array_values(array_map('strval', $ids)));
    }

    /**
     * Somme des faits par genre, pour chaque valeur de `$cle` ; les faits sans clé sont écartés.
     *
     * @param  list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>  $faits
     * @return array<string, array<string, int>>
     */
    public static function sommer(array $faits, string $cle): array
    {
        $sortie = [];
        foreach ($faits as $f) {
            if (($k = $f[$cle] ?? null) !== null) {
                $sortie[(string) $k][$f['genre']] = ($sortie[(string) $k][$f['genre']] ?? 0) + $f['n'];
            }
        }

        return $sortie;
    }
}
