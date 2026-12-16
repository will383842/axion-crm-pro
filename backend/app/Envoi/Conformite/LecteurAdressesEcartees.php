<?php

namespace App\Envoi\Conformite;

use App\Support\MasquageCoordonnees;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lecture SEULE des adresses écartées de l'envoi, pour les fiches d'UN espace : rebond définitif, plainte, STOP
 * (désinscription par le lien) et opposition (article 21, liste de refus, opposition posée sur la personne ou demande RGPD d'opposition non rejetée). Rien n'est écrit ni supprimé.
 *
 * `email_suppressions` et `opt_out` sont des tables sans espace : le cloisonnement vient de la jointure avec les
 * fiches (`contacts`) de l'espace courant, par empreinte d'adresse (même calcul que `ListeSuppression::empreinte`).
 * Les STOP du lien (`envoi_oppositions`) sont déjà propres à l'espace. Aucune empreinte ne sort.
 */
final class LecteurAdressesEcartees
{
    public const MOTIFS = ['rebond_definitif', 'plainte', 'stop', 'opposition'];

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function page(string $workspaceId, ?string $motif, ?string $recherche, int $page, int $parPage, bool $voirAdresses): array
    {
        $recherche = $recherche === null ? null : mb_strtolower(trim($recherche));
        $filtres = ['ws' => $workspaceId];
        if ($motif !== null) {
            $filtres['motif'] = $motif;
        }
        $ou = '';
        if ($recherche !== null && $recherche !== '') {
            // Chercher par adresse sans le droit de la voir ferait de la recherche un oracle : aucun résultat.
            $ou = $voirAdresses ? ' AND lower(c.email::text) LIKE :q' : ' AND false';
            if ($voirAdresses) {
                $filtres['q'] = '%' . addcslashes($recherche, '%_\\') . '%';
            }
        }
        $sql = $this->sql($ou, $motif !== null);
        $liaisons = $filtres + ['ws2' => $workspaceId, 'ws3' => $workspaceId, 'ws4' => $workspaceId];

        $total = (int) (DB::selectOne("SELECT count(*) AS n FROM ({$sql}) t", $liaisons)->n ?? 0);
        $lignes = DB::select("{$sql} ORDER BY quand DESC, contact_id DESC LIMIT :lim OFFSET :off", $liaisons + ['lim' => $parPage, 'off' => ($page - 1) * $parPage]);

        $data = [];
        foreach ($lignes as $l) {
            $email = (string) $l->email;
            $data[] = [
                'id' => $l->contact_id . ':' . $l->motif,
                'contact_id' => (int) $l->contact_id,
                'company_id' => (int) $l->company_id,
                'entreprise' => $l->denomination === null ? null : (string) $l->denomination,
                'adresse' => $voirAdresses ? $email : null,
                'adresse_masquee' => (string) MasquageCoordonnees::email($email),
                'motif' => (string) $l->motif,
                'survenue_le' => Carbon::parse((string) $l->quand)->toIso8601String(),
            ];
        }

        return ['data' => $data, 'total' => $total];
    }

    /** @return array<string, int> nombre de fiches écartées par motif (tous motifs présents) */
    public function resume(string $workspaceId): array
    {
        $res = array_fill_keys(self::MOTIFS, 0);
        foreach (DB::select("SELECT motif, count(*) AS n FROM ({$this->sql('', false)}) t GROUP BY motif", ['ws' => $workspaceId, 'ws2' => $workspaceId, 'ws3' => $workspaceId, 'ws4' => $workspaceId]) as $r) {
            $res[(string) $r->motif] = (int) $r->n;
        }

        return $res;
    }

    private function sql(string $ou, bool $filtreMotif): string
    {
        return <<<SQL
            WITH ecartes AS (
                SELECT COALESCE(s.email_hash, empreinte_adresse_sql(s.email::text)) AS h,
                       CASE s.reason WHEN 'hard_bounce' THEN 'rebond_definitif' ELSE 'plainte' END AS motif,
                       s.last_seen_at AS quand
                  FROM email_suppressions s
                 WHERE s.scope = 'business' AND s.reason IN ('hard_bounce', 'complaint')
                UNION ALL
                SELECT COALESCE(o.email_hash, empreinte_adresse_sql(o.email::text)),
                       CASE WHEN o.reason = 'gdpr_art21' THEN 'opposition' ELSE 'stop' END,
                       o.created_at
                  FROM opt_out o
                 WHERE o.scope = 'business' AND (o.email_hash IS NOT NULL OR o.email IS NOT NULL)
                UNION ALL
                SELECT l.empreinte_adresse, 'stop', e.enregistree_le
                  FROM envoi_oppositions e
                  JOIN envoi_liens_desinscription l ON l.workspace_id = e.workspace_id AND l.id = e.lien_id
                 WHERE e.workspace_id = :ws2::uuid
                UNION ALL
                SELECT COALESCE(p.email_hash, empreinte_adresse_sql(p.email::text)), 'opposition', p.opposition_at
                  FROM personnes p
                 WHERE p.workspace_id = :ws3::uuid AND p.opposition_at IS NOT NULL AND (p.email_hash IS NOT NULL OR p.email IS NOT NULL)
                UNION ALL
                SELECT empreinte_adresse_sql(r.subject_email::text), 'opposition', r.requested_at
                  FROM rgpd_requests r
                 WHERE r.workspace_id = :ws4::uuid AND r.type = 'opposition' AND r.status IN ('pending', 'processing', 'done')
            )
            SELECT c.id AS contact_id, c.company_id, co.denomination, c.email, x.motif, max(x.quand) AS quand
              FROM ecartes x
              JOIN contacts c ON c.workspace_id = :ws::uuid AND c.deleted_at IS NULL AND c.email IS NOT NULL
                             AND empreinte_adresse_sql(c.email::text) = x.h
              LEFT JOIN companies co ON co.id = c.company_id
             WHERE true {$this->motifSql($filtreMotif)}{$ou}
             GROUP BY c.id, c.company_id, co.denomination, c.email, x.motif
            SQL;
    }

    private function motifSql(bool $actif): string
    {
        return $actif ? ' AND x.motif = :motif' : '';
    }
}
