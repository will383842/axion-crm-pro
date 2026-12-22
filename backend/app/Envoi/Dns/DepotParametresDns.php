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
    /** Rôle => point « présent » et enregistrement du plan portant la valeur attendue. */
    private const ROLES = ['spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC', 'bounce_mx' => 'MX rebonds'];

    /** Rôle => codes des points de contrôle (voir ControleurDns). */
    private const POINTS = [
        'spf' => ['spf_present', 'spf_unique', 'spf_se_termine_par_all', 'spf_10_resolutions_max', 'spf_autorise_ip'],
        'dkim' => ['dkim_present', 'dkim_cle_publique', 'dkim_cle_2048'],
        'dmarc' => ['dmarc_present', 'dmarc_unique', 'dmarc_politique', 'dmarc_rua'],
        'bounce_mx' => ['bounce_mx_present'],
    ];

    /**
     * Écrit (ajoute ou met à jour) une ligne par rôle. `valeur_lue` : première valeur lue par le contrôle, tronquée.
     *
     * @param  array<string, string>  $lues  rôle => valeur lue
     */
    public function ecrire(string $ws, ConfigurationDomaine $c, RapportControle $rapport, array $lues, DateTimeImmutable $quand): void
    {
        $plan = [];
        foreach (PlanDns::enregistrements($c) as $e) {
            $plan[$e->role] = strtr($e->valeurModele, ['{IP_ENVOI}' => $c->ip]);
        }
        $points = $rapport->enTableau();
        WorkspaceContext::run($ws, function () use ($ws, $c, $plan, $points, $lues, $quand): void {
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
        });
    }

    /**
     * Dernier résultat connu (code du point => statut), ou null si le domaine n'a jamais été contrôlé par la tâche planifiée.
     *
     * @return ?array<string, string>
     */
    public function pointsDe(string $ws, string $domaine): ?array
    {
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines_parametres_dns')->where('workspace_id', $ws)->where('domaine', $domaine)->whereNotNull('controle_le')->pluck('points'));
        if ($lignes->isEmpty()) {
            return null;
        }
        $tous = [];
        foreach ($lignes as $json) {
            $tous += (array) json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR);
        }

        return array_map('strval', $tous);
    }
}
