<?php

namespace App\Envoi\Dns;

use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Paramètres DNS attendus et dernier résultat de contrôle, en base (RLS par espace). Ne fait AUCUN appel réseau ;
 * `ecrire()` n'est appelé que par la tâche planifiée. Aucune suppression.
 */
final class DepotParametresDns
{
    /** Rôle => libellé de l'enregistrement du plan (porte la valeur attendue). TOUS les rôles du plan sont stockés. */
    public const ROLES = [
        'spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC', 'helo' => 'nom du HELO', 'ptr' => 'PTR = HELO = A',
        'mta_sts' => 'MTA-STS', 'tls_rpt' => 'TLS-RPT', 'bounce_mx' => 'MX rebonds', 'bounce_spf' => 'SPF rebonds',
    ];

    /** Rôle => codes des points de contrôle (voir ControleurDns) ; le premier dit « présent ». Leur union = PlanDns::codesPointsDeControle(). */
    public const POINTS = [
        'spf' => ['spf_present', 'spf_unique', 'spf_se_termine_par_all', 'spf_10_resolutions_max', 'spf_autorise_ip'],
        'dkim' => ['dkim_present', 'dkim_cle_publique', 'dkim_cle_2048'],
        'dmarc' => ['dmarc_present', 'dmarc_unique', 'dmarc_politique', 'dmarc_rua'],
        'helo' => ['helo_a_vers_ip', 'helo_est_un_nom'],
        'ptr' => ['ptr_existe', 'ptr_egal_helo'],
        'mta_sts' => ['mta_sts_enregistrement', 'mta_sts_politique', 'mta_sts_mode_testing'],
        'tls_rpt' => ['tls_rpt'],
        'bounce_mx' => ['bounce_mx_present'],
        'bounce_spf' => ['bounce_spf_autorise_ip'],
    ];

    /**
     * Écrit (ajoute ou met à jour) une ligne par rôle. `valeur_lue` : première valeur lue par le contrôle, tronquée.
     *
     * @param  array<string, string>  $lues  rôle => valeur lue (rapport->valeursLues)
     */
    public function ecrire(string $ws, ConfigurationDomaine $c, RapportControle $rapport, array $lues, DateTimeImmutable $quand): void
    {
        $plan = [];
        foreach (PlanDns::enregistrements($c) as $e) {
            $plan[$e->role] = strtr($e->valeurModele, ['{IP_ENVOI}' => $c->ip]);
        }
        $points = $rapport->enTableau();
        // Une seule transaction : le dernier état est écrit EN ENTIER (tous les rôles) ou pas du tout.
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $c, $plan, $points, $lues, $quand): void {
            foreach (self::ROLES as $role => $libelle) {
                $statuts = array_intersect_key($points, array_flip(self::POINTS[$role]));
                $conforme = $statuts !== [] && ! in_array('ko', $statuts, true);
                DB::statement(
                    'INSERT INTO envoi_domaines_parametres_dns (workspace_id, domaine, role, valeur_attendue, selecteur_dkim, valeur_lue, conforme, points, controle_le)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON CONFLICT (workspace_id, domaine, role) DO UPDATE SET valeur_attendue = EXCLUDED.valeur_attendue, selecteur_dkim = EXCLUDED.selecteur_dkim,
                        valeur_lue = EXCLUDED.valeur_lue, conforme = EXCLUDED.conforme, points = EXCLUDED.points, controle_le = EXCLUDED.controle_le',
                    [$ws, $c->domaine, $role, $plan[$libelle] ?? '', $role === 'dkim' ? $c->selecteur : null, isset($lues[$role]) ? mb_substr($lues[$role], 0, 2000) : null,
                        $conforme ? 'true' : 'false', json_encode($statuts, JSON_THROW_ON_ERROR), $quand->format('Y-m-d H:i:sP')],
                );
            }
        }));
    }

    /**
     * Dernier résultat connu : code du point => statut, date du contrôle (la plus ancienne des lignes) et nombre de rôles
     * contrôlés ; null si le domaine n'a jamais été contrôlé par la tâche planifiée. Aucune péremption ici : l'appelant juge.
     *
     * @return ?array{points: array<string, string>, controle_le: DateTimeImmutable, roles: int}
     */
    public function dernierResultat(string $ws, string $domaine): ?array
    {
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines_parametres_dns')->where('workspace_id', $ws)->where('domaine', $domaine)->whereNotNull('controle_le')->get(['points', 'controle_le']));
        if ($lignes->isEmpty()) {
            return null;
        }
        $tous = [];
        $plusAncien = null;
        foreach ($lignes as $l) {
            $tous += (array) json_decode((string) $l->points, true, 8, JSON_THROW_ON_ERROR);
            $d = new DateTimeImmutable((string) $l->controle_le);
            $plusAncien = $plusAncien === null || $d < $plusAncien ? $d : $plusAncien;
        }

        if ($plusAncien === null) {
            return null;
        }

        return ['points' => array_map('strval', $tous), 'controle_le' => $plusAncien, 'roles' => $lignes->count()];
    }
}
