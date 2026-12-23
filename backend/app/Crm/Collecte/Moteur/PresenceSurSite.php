<?php

namespace App\Crm\Collecte\Moteur;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * V3-10 — présence des commerciaux collectés sur les sites. `voir` note la dernière vue. APRÈS un passage COMPLET seulement
 * (l'appelant en juge) : `manquantes` donne les fiches non revues, dont l'appelant RELIT la page (hors transaction) ; `marquer`
 * date « plus sur le site » celles dont toutes les pages sont confirmées supprimées. Rien n'est supprimé, écarté ni vidé : seule une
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
     * Fiches non revues (pas encore marquées) et leurs pages sur ce site. `chute` : trop de disparitions d'un coup, rien n'est à relire.
     *
     * @param  list<string>  $pages  URL (normalisées comme à l'ingestion) qui ont répondu pendant ce passage
     * @return array{fiches: array<string, list<string>>, chute: bool}
     */
    public static function manquantes(string $espace, string $site, string $passage, array $pages): array
    {
        ['avant' => $avant, 'manquantes' => $manquantes] = WorkspaceContext::run($espace, fn (): array => self::etat($espace, $site, $passage, $pages));
        $n = count($manquantes);
        $max = (int) config('collecte.repassage_chute_max_pct', 30);

        return ['fiches' => $manquantes, 'chute' => ($n > 2 && $n * 100 > $avant * $max) || ($n >= 2 && $n === $avant)];
    }

    /**
     * @param  list<string>  $pages  URL qui ont répondu pendant ce passage, relecture comprise
     * @param  list<string>  $supprimees  URL confirmées supprimées (404, 410) à la relecture
     * @return array{disparues: int, revenues: int}
     */
    public static function marquer(string $espace, string $site, string $passage, array $pages, array $supprimees): array
    {
        return WorkspaceContext::run($espace, fn (): array => DB::transaction(function () use ($espace, $site, $passage, $pages, $supprimees): array {
            // Même verrou que l'ingestion : une fiche ne change pas pendant le marquage.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerciaux_collectes:' . $espace]);
            ['presentes' => $presentes, 'manquantes' => $manquantes] = self::etat($espace, $site, $passage, $pages);
            foreach ($presentes as $id => $etaitDisparue) {
                if ($etaitDisparue) {
                    self::voir($espace, $id, $site, $passage, false);
                }
                DB::table('commerciaux_collectes')->where('id', $id)->whereNotNull('absente_depuis')->update(['absente_depuis' => null]);
            }
            $revenues = DB::table('commerciaux_collectes_vues')->where('workspace_id', $espace)->where('site_id', $site)->where('revenue_passage_id', $passage)->count();

            // Seulement les fiches dont TOUTES les pages sont confirmées supprimées.
            $disparues = array_keys(array_filter($manquantes, static fn (array $urls): bool => $urls !== [] && array_diff($urls, $supprimees) === []));
            foreach ($disparues as $id) {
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

            return ['disparues' => count($disparues), 'revenues' => $revenues];
        }));
    }

    /**
     * Lecture seule. `avant` : fiches connues avant ce passage ; `presentes` : fiche => était-elle marquée ; `manquantes` : fiche => ses pages.
     *
     * @param  list<string>  $pages
     * @return array{avant: int, presentes: array<string, bool>, manquantes: array<string, list<string>>}
     */
    private static function etat(string $espace, string $site, string $passage, array $pages): array
    {
        $fiches = DB::table('commerciaux_collectes as c')->where('c.workspace_id', $espace)
            ->whereNull('c.fusionnee_dans')->whereNull('c.oppose_le')->whereNull('c.efface_le')
            ->where(fn ($q) => $q->where('c.site_id', $site)->orWhereExists(fn ($s) => $s->from('commerciaux_collectes_sources as s')
                ->whereColumn('s.commercial_id', 'c.id')->where('s.workspace_id', $espace)->where('s.site_id', $site)))
            ->get(['c.id', 'c.site_id', 'c.url']);
        $vues = DB::table('commerciaux_collectes_vues')->where('workspace_id', $espace)->where('site_id', $site)->get()->keyBy('commercial_id');
        $sources = DB::table('commerciaux_collectes_sources')->where('workspace_id', $espace)->where('site_id', $site)->get(['commercial_id', 'url'])->groupBy('commercial_id');
        $lues = array_flip($pages);

        $avant = 0;
        $presentes = [];
        $manquantes = [];
        foreach ($fiches as $f) {
            $vue = $vues->get($f->id);
            $urls = $sources->get($f->id)?->pluck('url')->all() ?? [];
            if ($f->site_id === $site) {
                $urls[] = $f->url;
            }
            // La page répond encore (même sans coordonnée lisible) : on ne conclut pas à une disparition.
            if (($vue !== null && $vue->passage_id === $passage) || array_intersect_key(array_flip($urls), $lues) !== []) {
                $presentes[(string) $f->id] = $vue?->disparue_le !== null;
                $avant += $vue?->premier_passage_id === $passage ? 0 : 1;
            } elseif ($vue === null || $vue->disparue_le === null) {
                $avant++;
                $manquantes[(string) $f->id] = array_values(array_unique($urls));
            }
        }

        return ['avant' => $avant, 'presentes' => $presentes, 'manquantes' => $manquantes];
    }
}
