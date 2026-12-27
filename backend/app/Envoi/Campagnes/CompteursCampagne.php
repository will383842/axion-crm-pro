<?php

namespace App\Envoi\Campagnes;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Compteurs réels d'une campagne (lot L6-A, cahier L5-L6 § 6). LECTURE SEULE : aucune écriture, aucune migration.
 *
 * Population = les inscriptions de `envoi_campagnes.sequence_id`, tous statuts. UNE SEULE instruction SQL (CTE) par appel : instantané
 * cohérent. Filtre d'espace explicite sur CHAQUE table (la RLS ne protège pas le propriétaire). Toutes les clés « inscription » sont des
 * comptes DISTINCTS d'inscriptions : aucun double comptage ; `issues` range chaque inscription dans UNE seule case. « Ouverts » : `null`,
 * aucun suivi d'ouverture n'existe (`suivi_ouvertures` faux). Rattachement d'un retour à un message : les trois formes de
 * `RecepteurRetoursSequence` (`id_injection`, `id_injection_serveur`, clé `seq-<inscription>-<étape>` du registre local), recopiées en SQL.
 */
final class CompteursCampagne
{
    public const MOTIFS_OPPOSITION = ['opposition', 'garde:opposition', 'stop'];

    /** Colonnes entières de l'agrégat `g` (0 quand la campagne n'a aucune inscription). */
    private const CLES = ['inscrits', 'actives', 'envoyes', 'touches', 'refuses', 'reponses', 'rebonds_durs', 'rebonds_mous', 'oppositions', 'desinscriptions', 'reponses_interessees', 'arretes_entreprise', 'arretes_campagne',
        'i_opposition', 'i_rebond_dur', 'i_reponse', 'i_rebond_mou', 'i_arretee_autre', 'i_terminee', 'i_active'];

    public const SQL = <<<'SQL'
        WITH camp AS (
            SELECT c.id AS cid, c.sequence_id AS sid FROM envoi_campagnes c WHERE c.workspace_id = :ws AND c.id = ANY (:ids)
        ),
        ins AS (
            SELECT camp.cid, i.id, i.statut, i.motif_arret
            FROM camp JOIN envoi_inscriptions i ON i.workspace_id = :ws AND i.sequence_id = camp.sid
        ),
        msg AS (
            SELECT ins.id AS iid, m.etape, m.statut, m.id_injection, m.id_injection_serveur, m.maj_le
            FROM ins JOIN envoi_messages m ON m.workspace_id = :ws AND m.inscription_id = ins.id
        ),
        srv AS MATERIALIZED (
            SELECT id_injection, type, recu_le FROM envoi_evenements_serveur WHERE workspace_id = :ws AND type IN ('rebond_dur', 'rebond_mou')
        ),
        lie AS (
            SELECT msg.iid, e.classe, e.recu_le AS le, e.code_dsn AS code FROM msg
                JOIN envoi_evenements e ON e.workspace_id = :ws AND e.statut = 'rattache' AND e.id_injection::text = msg.id_injection
            UNION ALL
            SELECT msg.iid, e.classe, e.recu_le AS le, e.code_dsn AS code FROM msg
                JOIN envoi_evenements e ON e.workspace_id = :ws AND e.statut = 'rattache' AND e.id_injection::text = msg.id_injection_serveur
            UNION ALL
            SELECT msg.iid, e.classe, e.recu_le AS le, e.code_dsn AS code FROM msg
                JOIN envoi_injections_locales l ON l.workspace_id = :ws AND l.cle_idempotence = 'seq-' || msg.iid::text || '-' || msg.etape::text
                JOIN envoi_evenements e ON e.workspace_id = :ws AND e.statut = 'rattache' AND e.id_injection = l.id_injection
            UNION ALL
            -- Rebonds rendus par la passerelle (`TirageEvenements`) : même identifiant que le message, aucune relève.
            SELECT msg.iid, v.type, v.recu_le, NULL FROM srv v JOIN msg ON msg.id_injection = v.id_injection
            UNION ALL
            SELECT msg.iid, v.type, v.recu_le, NULL FROM srv v JOIN msg ON msg.id_injection_serveur = v.id_injection
        ),
        rc AS (
            -- Lot 3 F6 : réponses dont le classement COURANT est « interesse » (règle `annulation` de ServiceReponses::BASE : une annulation
            -- revient à la suggestion du classificateur). On part des réponses (peu nombreuses) et on remonte vers les messages de la page.
            SELECT r.evenement_id AS eid
            FROM envoi_reponses r
                JOIN LATERAL (SELECT geste, classement FROM envoi_reponses_classements
                              WHERE workspace_id = :ws AND reponse_id = r.id AND geste IN ('classement', 'annulation') ORDER BY id DESC LIMIT 1) c ON true
                LEFT JOIN LATERAL (SELECT classement FROM envoi_reponses_classements
                              WHERE workspace_id = :ws AND reponse_id = r.id AND geste = 'classement' AND auteur = 'classificateur' ORDER BY id DESC LIMIT 1) s ON true
            WHERE r.workspace_id = :ws AND CASE WHEN c.geste = 'annulation' THEN COALESCE(s.classement, 'a_rattacher') ELSE c.classement END = 'interesse'
        ),
        ri AS (
            SELECT msg.iid FROM rc JOIN envoi_evenements e ON e.workspace_id = :ws AND e.id = rc.eid AND e.statut = 'rattache'
                JOIN msg ON msg.id_injection = e.id_injection::text
            UNION
            SELECT msg.iid FROM rc JOIN envoi_evenements e ON e.workspace_id = :ws AND e.id = rc.eid AND e.statut = 'rattache'
                JOIN msg ON msg.id_injection_serveur = e.id_injection::text
            UNION
            SELECT msg.iid FROM rc JOIN envoi_evenements e ON e.workspace_id = :ws AND e.id = rc.eid AND e.statut = 'rattache'
                JOIN envoi_injections_locales l ON l.workspace_id = :ws AND l.id_injection = e.id_injection
                JOIN msg ON l.cle_idempotence = 'seq-' || msg.iid::text || '-' || msg.etape::text
        ),
        mc AS (
            SELECT iid, count(*) FILTER (WHERE statut = 'envoye') AS env, count(*) FILTER (WHERE statut = 'refuse') AS ref,
                max(etape) FILTER (WHERE statut = 'envoye') AS etape, max(maj_le) FILTER (WHERE statut = 'envoye') AS le
            FROM msg GROUP BY iid
        ),
        lc AS (
            SELECT iid, bool_or(classe = 'rebond_dur') AS dur, bool_or(classe = 'rebond_mou') AS mou, bool_or(classe = 'desinscription') AS des,
                bool_or(classe = 'hostile') AS pla, max(le) AS le, max(code) AS code
            FROM lie GROUP BY iid
        ),
        tr AS (
            SELECT t.inscription_id AS iid, bool_or(t.evenement = 'reponse') AS rep, bool_or(t.evenement IN ('stop', 'opposition')) AS opp, bool_or(t.evenement = 'rebond_dur') AS dur,
                max(t.recu_le) AS le
            FROM ins JOIN envoi_inscriptions_evenements t ON t.workspace_id = :ws AND t.inscription_id = ins.id GROUP BY t.inscription_id
        ),
        f AS (
            SELECT ins.cid, ins.id AS iid, ins.statut, ins.motif_arret,
                COALESCE(mc.etape, 0) AS etape, GREATEST(mc.le, lc.le, tr.le) AS le, lc.code, COALESCE(lc.pla, false) AS pla,
                COALESCE(mc.env, 0) AS env, COALESCE(mc.ref, 0) AS ref,
                COALESCE(tr.rep, false) AS rep,
                (ri.iid IS NOT NULL) AS inter,
                (COALESCE(tr.dur, false) OR COALESCE(lc.dur, false)) AS dur,
                COALESCE(lc.mou, false) AS mou,
                (COALESCE(tr.opp, false) OR COALESCE(lc.des, false) OR COALESCE(ins.motif_arret IN ('opposition', 'garde:opposition', 'stop'), false)) AS opp
            FROM ins LEFT JOIN mc ON mc.iid = ins.id LEFT JOIN lc ON lc.iid = ins.id LEFT JOIN tr ON tr.iid = ins.id LEFT JOIN ri ON ri.iid = ins.id
        ),
        g AS (
            SELECT cid,
                count(*) AS inscrits,
                count(*) FILTER (WHERE statut = 'active') AS actives,
                COALESCE(sum(env), 0) AS envoyes,
                count(*) FILTER (WHERE env > 0) AS touches,
                COALESCE(sum(ref), 0) AS refuses,
                count(*) FILTER (WHERE rep) AS reponses,
                count(*) FILTER (WHERE inter) AS reponses_interessees,
                count(*) FILTER (WHERE dur) AS rebonds_durs,
                count(*) FILTER (WHERE mou AND NOT dur) AS rebonds_mous,
                count(*) FILTER (WHERE opp) AS oppositions,
                count(*) FILTER (WHERE opp AND env > 0) AS desinscriptions,
                count(*) FILTER (WHERE motif_arret = 'entreprise_arretee') AS arretes_entreprise,
                count(*) FILTER (WHERE motif_arret IN ('campagne_arretee', 'campagne_terminee')) AS arretes_campagne,
                count(*) FILTER (WHERE opp) AS i_opposition,
                count(*) FILTER (WHERE NOT opp AND dur) AS i_rebond_dur,
                count(*) FILTER (WHERE NOT opp AND NOT dur AND rep) AS i_reponse,
                count(*) FILTER (WHERE NOT opp AND NOT dur AND NOT rep AND mou) AS i_rebond_mou,
                count(*) FILTER (WHERE NOT opp AND NOT dur AND NOT rep AND NOT mou AND statut = 'arretee') AS i_arretee_autre,
                count(*) FILTER (WHERE NOT opp AND NOT dur AND NOT rep AND NOT mou AND statut = 'terminee') AS i_terminee,
                count(*) FILTER (WHERE NOT opp AND NOT dur AND NOT rep AND NOT mou AND statut = 'active') AS i_active
            FROM f GROUP BY cid
        )
        SELECT camp.cid AS campagne_id, g.*, mat.etat AS prep_etat, mat.motif AS prep_motif, mat.compteurs->>'inscrits' AS prep_inscrits,
            mat.compteurs->>'membres' AS prep_membres, mat.compteurs->>'retenus' AS prep_retenus, mat.compteurs->>'deja_recu' AS prep_deja_recu,
        mat.compteurs->>'adresse_a_verifier' AS prep_a_verifier,
            mat.compteurs->>'retenus_repli_generique' AS prep_repli_retenus, mat.compteurs->>'repli_generique_plafond' AS prep_repli_ecartes
        FROM camp LEFT JOIN g ON g.cid = camp.cid
            LEFT JOIN envoi_campagnes_materialisations mat ON mat.campagne_id = camp.cid AND mat.workspace_id = :ws
        SQL;

    /** @return array<string, mixed> une campagne ; toutes clés présentes ; zéros si la campagne n'a pas de séquence */
    public function pour(string $ws, string $campagneId): array
    {
        return $this->pourListe($ws, [$campagneId])[$campagneId] ?? self::zeros();
    }

    /**
     * `$avecInteressees` (lot 3 F6) ajoute `reponses_interessees` et `desinscriptions` (personnes opposées CONTACTÉES par la campagne) ; sans lui la forme de `pour()` reste figée. Même instruction dans les deux cas.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> une requête pour toute une page
     */
    public function pourListe(string $ws, array $ids, bool $avecInteressees = false): array
    {
        $sortie = [];
        foreach ($ids as $id) {
            $sortie[$id] = self::zeros($avecInteressees);
        }
        $valides = array_values(array_unique(array_filter($ids, fn ($i) => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $i) === 1)));
        if ($valides === []) {
            return $sortie;
        }
        foreach (self::lire($ws, ...self::preparer($ws, $valides)) as $l) {
            foreach ($ids as $id) {
                if (strcasecmp($id, (string) $l->campagne_id) === 0) {
                    $sortie[$id] = self::exposer($l, $avecInteressees);
                }
            }
        }

        return $sortie;
    }

    /**
     * Joue UNE instruction sur la population de campagnes (compteurs, liste des destinataires).
     *
     * @param  list<string>  $liaisons
     * @return list<\stdClass>
     */
    public static function lire(string $ws, string $sql, array $liaisons): array
    {
        // Sous le rôle applicatif, la politique RLS rend les estimations du planificateur aveugles (1 ligne attendue) : il choisit alors des boucles
        // imbriquées sur des milliers de lignes (minutes). Pour CETTE instruction seulement (portée de transaction), on lui retire les boucles imbriquées :
        // jointures par hachage, linéaires en lignes de la population, identiques dans les deux rôles.
        return WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($sql, $liaisons): array {
            // `jit` coupé aussi : sous RLS le coût estimé dépasse `jit_above_cost` et la compilation JIT ajoute ~1 s à une requête de ~90 ms.
            DB::select("SELECT set_config('enable_nestloop', 'off', true), set_config('jit', 'off', true)");
            try {
                return array_values(DB::select($sql, $liaisons));
            } finally {
                DB::select("SELECT set_config('enable_nestloop', 'on', true), set_config('jit', 'on', true)");
            }
        }));
    }

    /** La même définition, une ligne par inscription (CTE `f`), pour la liste des destinataires : compteurs et liste ne peuvent pas diverger. */
    public static function sqlParInscription(): string
    {
        return rtrim((string) strstr(self::SQL, "\ng AS (", true), " \n,");
    }

    /** Le début de la même définition (population, messages, retours rattachés : CTE `camp` à `lie`), pour le frein par campagne. */
    public static function sqlDebut(): string
    {
        return rtrim((string) strstr(self::SQL, "\nrc AS (", true), " \n,");
    }

    /**
     * Le SQL à placeholders positionnels et ses liaisons, dans l'ordre : l'espace sur CHAQUE table (index utilisables), puis les identifiants.
     *
     * @param  list<string>  $ids
     * @param  array<string, string>  $textes  autres valeurs de `$requete` (`:nom`), liées comme du texte
     * @return array{0: string, 1: list<string>}
     */
    public static function preparer(string $ws, array $ids, string $requete = self::SQL, array $textes = []): array
    {
        $liaisons = [];
        $sql = preg_replace_callback('/(?<!:):(' . implode('|', ['ws', 'ids', ...array_keys($textes)]) . ')\b/', function (array $m) use (&$liaisons, $ws, $ids, $textes): string {
            if (isset($textes[$m[1]])) {
                $liaisons[] = $textes[$m[1]];

                return '?::text';
            }
            $liaisons[] = $m[1] === 'ws' ? $ws : '{' . implode(',', $ids) . '}';

            return $m[1] === 'ws' ? '?::uuid' : '?::uuid[]';
        }, $requete);

        return [(string) $sql, $liaisons];
    }

    /** @return array<string, mixed> */
    private static function zeros(bool $avecInteressees = false): array
    {
        $forme = self::forme(array_fill_keys(self::CLES, 0), null);

        return $avecInteressees ? [...$forme, 'reponses_interessees' => 0, 'desinscriptions' => 0] : $forme;
    }

    /** @return array<string, mixed> */
    private static function exposer(\stdClass $l, bool $avecInteressees = false): array
    {
        $preparation = $l->prep_etat === null ? null : ['etat' => $l->prep_etat, 'motif' => $l->prep_motif, 'inscrits' => (int) $l->prep_inscrits, 'membres' => (int) $l->prep_membres,
            // Compteurs du repli sur l'adresse générale (sous-comptes, jamais ajoutés aux autres) : retenus par le repli / écartés par son plafond du jour.
            'repli' => ['retenus' => (int) ($l->prep_repli_retenus ?? 0), 'ecartes_plafond' => (int) ($l->prep_repli_ecartes ?? 0)]];
        // Écartés car ils ont déjà reçu le premier message : la clé n'apparaît que s'il y en a.
        $dejaRecu = (int) ($l->prep_deja_recu ?? 0);
        if ($preparation !== null && $dejaRecu > 0) {
            $preparation['deja_recu'] = $dejaRecu;
        }
        $aVerifier = (int) ($l->prep_a_verifier ?? 0); // adresses jamais vérifiées ; même règle : clé absente s'il n'y en a pas
        if ($preparation !== null && $aVerifier > 0) {
            $preparation['adresse_a_verifier'] = $aVerifier;
        }
        $n = [];
        foreach (self::CLES as $k) {
            $n[$k] = (int) (((array) $l)[$k] ?? 0);
        }

        $forme = self::forme($n, $preparation, max((int) $l->prep_membres - (int) $l->prep_retenus, 0));

        return $avecInteressees ? [...$forme, 'reponses_interessees' => $n['reponses_interessees'] ?? 0, 'desinscriptions' => $n['desinscriptions'] ?? 0] : $forme;
    }

    /**
     * @param  array<string, int>  $n
     * @param  array<string, mixed>|null  $preparation
     * @return array<string, mixed>
     */
    private static function forme(array $n, ?array $preparation, int $exclus = 0): array
    {
        return [
            'inscrits' => $n['inscrits'], 'actives' => $n['actives'], 'envoyes' => $n['envoyes'], 'touches' => $n['touches'], 'refuses' => $n['refuses'],
            'ouverts' => null, 'suivi_ouvertures' => false,
            'reponses' => $n['reponses'], 'rebonds_durs' => $n['rebonds_durs'], 'rebonds_mous' => $n['rebonds_mous'], 'oppositions' => $n['oppositions'],
            'arretes_entreprise' => $n['arretes_entreprise'], 'arretes_campagne' => $n['arretes_campagne'],
            'exclus_preparation' => $exclus, 'preparation' => $preparation,
            'issues' => ['opposition' => $n['i_opposition'], 'rebond_dur' => $n['i_rebond_dur'], 'reponse' => $n['i_reponse'], 'rebond_mou' => $n['i_rebond_mou'],
                'arretee_autre' => $n['i_arretee_autre'], 'terminee' => $n['i_terminee'], 'active' => $n['i_active']],
            'taux_refus' => round($n['refuses'] / max($n['envoyes'] + $n['refuses'], 1), 4),
            // Une personne opposée avant d'être contactée n'est pas une désinscription de la campagne.
            'taux_desinscription' => round($n['desinscriptions'] / max($n['touches'], 1), 4),
        ];
    }
}
