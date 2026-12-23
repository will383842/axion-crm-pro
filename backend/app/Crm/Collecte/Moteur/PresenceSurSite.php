<?php

namespace App\Crm\Collecte\Moteur;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * V3-10 — présence des commerciaux collectés sur les sites. `voir` note la dernière vue ; `marquer`, APRÈS un passage COMPLET
 * seulement (l'appelant en juge), dit quelles fiches ne sont plus sur le site. Rien n'est supprimé, écarté ni vidé : seule une
 * date est posée, et retirée si la fiche revient. Une fiche opposée, effacée ou rattachée n'est pas touchée.
 */
final class PresenceSurSite
{
    public static function voir(string $espace, string $commercial, string $site, ?string $passage, bool $nouvelle): void
    {
        DB::statement(
            'INSERT INTO commerciaux_collectes_vues AS v (workspace_id, commercial_id, site_id, vue_le, passage_id, premier_passage_id)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (workspace_id, commercial_id, site_id) DO UPDATE SET vue_le = excluded.vue_le, passage_id = excluded.passage_id,
                 revenue_passage_id = CASE WHEN v.disparue_le IS NULL THEN v.revenue_passage_id ELSE excluded.passage_id END, disparue_le = NULL',
            [$espace, $commercial, $site, now()->toIso8601String(), $passage, $nouvelle ? $passage : null],
        );
    }

    /**
     * @param  list<string>  $pages  URL (normalisées comme à l'ingestion) qui ont répondu pendant ce passage
     * @return array{disparues: int, revenues: int, chute_anormale: int}
     */
    public static function marquer(string $espace, string $site, string $passage, array $pages): array
    {
        return WorkspaceContext::run($espace, fn (): array => DB::transaction(function () use ($espace, $site, $passage, $pages): array {
            // Même verrou que l'ingestion : une fiche ne change pas pendant le marquage.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerciaux_collectes:' . $espace]);
            $fiches = DB::table('commerciaux_collectes as c')->where('c.workspace_id', $espace)
                ->whereNull('c.fusionnee_dans')->whereNull('c.oppose_le')->whereNull('c.efface_le')
                ->where(fn ($q) => $q->where('c.site_id', $site)->orWhereExists(fn ($s) => $s->from('commerciaux_collectes_sources as s')
                    ->whereColumn('s.commercial_id', 'c.id')->where('s.workspace_id', $espace)->where('s.site_id', $site)))
                ->get(['c.id', 'c.site_id', 'c.url']);
            $vues = DB::table('commerciaux_collectes_vues')->where('workspace_id', $espace)->where('site_id', $site)->get()->keyBy('commercial_id');
            $sources = DB::table('commerciaux_collectes_sources')->where('workspace_id', $espace)->where('site_id', $site)->get(['commercial_id', 'url'])->groupBy('commercial_id');
            $presentes = array_flip($pages);

            $avant = 0;
            $manquantes = [];
            foreach ($fiches as $f) {
                $vue = $vues->get($f->id);
                $urls = $sources->get($f->id)?->pluck('url')->all() ?? [];
                if ($f->site_id === $site) {
                    $urls[] = $f->url;
                }
                // La page répond encore (même sans coordonnée lisible) : on ne conclut pas à une disparition.
                $la = ($vue !== null && $vue->passage_id === $passage) || array_intersect_key(array_flip($urls), $presentes) !== [];
                if ($la) {
                    if ($vue?->disparue_le !== null) {
                        self::voir($espace, $f->id, $site, $passage, false);
                    }
                    DB::table('commerciaux_collectes')->where('id', $f->id)->whereNotNull('absente_depuis')->update(['absente_depuis' => null]);
                    $avant += $vue?->premier_passage_id === $passage ? 0 : 1;
                } elseif ($vue === null || $vue->disparue_le === null) {
                    $avant++;
                    $manquantes[] = (string) $f->id;
                }
            }
            $revenues = DB::table('commerciaux_collectes_vues')->where('workspace_id', $espace)->where('site_id', $site)->where('revenue_passage_id', $passage)->count();

            $n = count($manquantes);
            $max = (int) config('collecte.repassage_chute_max_pct', 30);
            if (($n > 2 && $n * 100 > $avant * $max) || ($n >= 2 && $n === $avant)) {
                return ['disparues' => 0, 'revenues' => $revenues, 'chute_anormale' => 1];
            }
            foreach ($manquantes as $id) {
                DB::statement(
                    'INSERT INTO commerciaux_collectes_vues (workspace_id, commercial_id, site_id, disparue_le) VALUES (?, ?, ?, ?)
                     ON CONFLICT (workspace_id, commercial_id, site_id) DO UPDATE SET disparue_le = excluded.disparue_le',
                    [$espace, $id, $site, now()->toIso8601String()],
                );
                // La fiche n'est « plus sur le site » que si AUCUN de ses sites ne la montre encore.
                DB::update(
                    'UPDATE commerciaux_collectes c SET absente_depuis = ? WHERE c.workspace_id = ? AND c.id = ? AND c.absente_depuis IS NULL
                     AND NOT EXISTS (
                         SELECT 1 FROM (SELECT c.site_id AS site_id UNION SELECT s.site_id FROM commerciaux_collectes_sources s WHERE s.workspace_id = c.workspace_id AND s.commercial_id = c.id) l
                         WHERE NOT EXISTS (SELECT 1 FROM commerciaux_collectes_vues v WHERE v.workspace_id = c.workspace_id AND v.commercial_id = c.id AND v.site_id = l.site_id AND v.disparue_le IS NOT NULL))',
                    [now()->toIso8601String(), $espace, $id],
                );
            }

            return ['disparues' => $n, 'revenues' => $revenues, 'chute_anormale' => 0];
        }));
    }
}
