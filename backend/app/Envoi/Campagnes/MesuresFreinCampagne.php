<?php

namespace App\Envoi\Campagnes;

use Illuminate\Support\Facades\DB;

/**
 * Frein par campagne : la mesure. LECTURE SEULE. UNE SEULE instruction par lot : statut, version, début de période et comptes sont lus
 * dans le même instantané (la version sert de garde à l'écriture). Filtre d'espace sur CHAQUE table.
 *
 * Période jugée : depuis le lancement, ou depuis la dernière reprise qui suit une pause DU FREIN (une pause humaine ne remet rien à zéro).
 * Les personnes sont numérotées par premier message (rebonds : premier message tout court, dans la période ; oppositions et plaintes :
 * premier message reçu dans la période). Un signal antérieur au début de la période a déjà été jugé : il ne recompte pas.
 * `ecart_*` = plus petit nombre de rangs couvrant autant de signaux que le seuil.
 */
class MesuresFreinCampagne
{
    public const LOT = 20;

    public const DELAI_MS = 15000;

    /**
     * @param  list<string>  $ids
     * @return array<string, array{statut: string, version: int, personnes_premier: int, personnes_recues: int, ecart_rebonds: ?int, ecart_oppositions: ?int, ecart_plaintes: ?int}>
     */
    public function mesurer(string $ws, array $ids): array
    {
        $lignes = DB::transaction(function () use ($ws, $ids): array {
            $avant = (string) DB::selectOne("SELECT current_setting('statement_timeout') AS v")->v;
            DB::statement("SET LOCAL statement_timeout = '" . self::DELAI_MS . "'");
            $r = CompteursCampagne::lire($ws, ...CompteursCampagne::preparer($ws, $ids, self::sql()));
            // La portée est la transaction : sans cela, le délai resterait posé sur une transaction englobante.
            DB::select("SELECT set_config('statement_timeout', ?, true)", [$avant]);

            return $r;
        });
        $entier = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $sortie = [];
        foreach ($lignes as $l) {
            $sortie[(string) $l->cid] = [
                'statut' => (string) $l->statut, 'version' => (int) $l->version,
                'personnes_premier' => (int) $l->personnes_premier, 'personnes_recues' => (int) $l->personnes_recues,
                'ecart_rebonds' => $entier($l->ecart_rebonds), 'ecart_oppositions' => $entier($l->ecart_oppositions), 'ecart_plaintes' => $entier($l->ecart_plaintes),
            ];
        }

        return $sortie;
    }

    private static function sql(): string
    {
        $motifs = "'" . implode("', '", CompteursCampagne::MOTIFS_OPPOSITION) . "'";
        $dur = FreinsCampagne::REBONDS_SEUIL - 1;
        $opp = FreinsCampagne::OPPOSITIONS_SEUIL - 1;
        $pla = FreinsCampagne::PLAINTES_SEUIL - 1;
        $ecart = static fn (string $table, string $genre, int $pas): string => "SELECT cid, min(rang - precedent + 1) AS ecart FROM (
                SELECT r.cid, r.rang, lag(r.rang, {$pas}) OVER (PARTITION BY r.cid ORDER BY r.rang) AS precedent
                FROM {$table} r JOIN touche t ON t.iid = r.iid AND t.genre = '{$genre}'
            ) x GROUP BY cid";

        return CompteursCampagne::sqlDebut() . ",
        per AS (
            SELECT c.id AS cid, c.statut, c.version, COALESCE(
                (SELECT j.cree_le FROM (
                    SELECT id, transition, cree_le, lag(motif) OVER (ORDER BY id) AS precedent
                    FROM envoi_campagnes_journal WHERE workspace_id = :ws AND campagne_id = c.id
                ) j WHERE j.transition = 'en_pause>en_cours' AND j.precedent LIKE '" . FreinsCampagne::PREFIXE . "%' ORDER BY j.id DESC LIMIT 1),
                (SELECT cree_le FROM envoi_campagnes_journal WHERE workspace_id = :ws AND campagne_id = c.id AND transition = 'programmee>en_cours' ORDER BY id DESC LIMIT 1),
                '-infinity'::timestamptz) AS debut
            FROM envoi_campagnes c WHERE c.workspace_id = :ws AND c.id = ANY (:ids)
        ),
        vus AS (
            SELECT ins.cid, msg.iid, per.debut, min(msg.maj_le) AS premier, min(msg.maj_le) FILTER (WHERE msg.maj_le >= per.debut) AS recu
            FROM msg JOIN ins ON ins.id = msg.iid JOIN per ON per.cid = ins.cid
            WHERE msg.statut = 'envoye' GROUP BY ins.cid, msg.iid, per.debut
        ),
        tr AS (
            SELECT t.inscription_id AS iid, t.evenement, t.recu_le FROM ins
                JOIN envoi_inscriptions_evenements t ON t.workspace_id = :ws AND t.inscription_id = ins.id
        ),
        -- Sans entreprise (réseau), aucune trace d'inscription n'existe : motif d'arrêt, ou registre des oppositions après le premier message.
        res AS (
            SELECT vus.iid, vus.premier, i.motif_arret, i.arretee_le, i.empreinte_adresse FROM vus
                JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.id = vus.iid AND i.entreprise_id IS NULL
        ),
        sig AS (
            SELECT iid, 'dur' AS genre, le FROM lie WHERE classe = 'rebond_dur'
            UNION ALL SELECT iid, 'dur', recu_le FROM tr WHERE evenement = 'rebond_dur'
            UNION ALL SELECT iid, 'opp', recu_le FROM tr WHERE evenement IN ('stop', 'opposition')
            UNION ALL SELECT iid, 'opp', le FROM lie WHERE classe = 'desinscription'
            UNION ALL SELECT iid, 'opp', COALESCE(arretee_le, premier) FROM res WHERE motif_arret IN ({$motifs})
            UNION ALL SELECT res.iid, 'opp', o.enregistree_le FROM res
                JOIN envoi_oppositions o ON o.workspace_id = :ws AND o.empreinte_adresse = res.empreinte_adresse AND o.enregistree_le >= res.premier
            UNION ALL SELECT iid, 'pla', le FROM lie WHERE classe = 'hostile'
        ),
        touche AS (
            SELECT DISTINCT sig.iid, sig.genre FROM sig JOIN vus ON vus.iid = sig.iid WHERE sig.le >= vus.debut
        ),
        rp AS (
            SELECT cid, iid, row_number() OVER (PARTITION BY cid ORDER BY premier, iid) AS rang FROM vus WHERE premier >= debut
        ),
        rr AS (
            SELECT cid, iid, row_number() OVER (PARTITION BY cid ORDER BY recu, iid) AS rang FROM vus WHERE recu IS NOT NULL
        ),
        ed AS ({$ecart('rp', 'dur', $dur)}),
        eo AS ({$ecart('rr', 'opp', $opp)}),
        ep AS ({$ecart('rr', 'pla', $pla)})
        SELECT per.cid, per.statut, per.version,
            (SELECT count(*) FROM rp WHERE rp.cid = per.cid) AS personnes_premier,
            (SELECT count(*) FROM rr WHERE rr.cid = per.cid) AS personnes_recues,
            ed.ecart AS ecart_rebonds, eo.ecart AS ecart_oppositions, ep.ecart AS ecart_plaintes
        FROM per LEFT JOIN ed ON ed.cid = per.cid LEFT JOIN eo ON eo.cid = per.cid LEFT JOIN ep ON ep.cid = per.cid";
    }
}
