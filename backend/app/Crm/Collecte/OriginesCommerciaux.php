<?php

namespace App\Crm\Collecte;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V2-04 (reste) — d'où vient chaque information d'un commercial collecté (`commerciaux_collectes_valeurs`).
 *
 * Chaque valeur vue est notée avec sa page, son passage et sa date, qu'elle soit retenue ou non ; une saisie à la main l'est aussi.
 * Une valeur antérieure au suivi n'a pas de ligne : elle est dite « manuelle » si la fiche a déjà été corrigée sur ce champ (seule une
 * correction remplaçait une valeur avant ce suivi), « inconnue » sinon. Jamais deviné au-delà.
 */
final class OriginesCommerciaux
{
    public const CHAMPS = ['nom', 'telephone', 'code_postal', 'departement', 'region'];

    private const SANS_PAGE = '00000000-0000-0000-0000-000000000000';

    /**
     * Note les valeurs non vides ; déjà notées pour la même page : seule la date de dernière vue avance.
     *
     * @param  array<string, mixed>  $valeurs
     * @param  array{source_id: string, passage_id: ?string}|null  $page  null : saisie à la main
     * @return array<string, int> champ → identifiant de la ligne
     */
    public static function noter(string $espace, string $fiche, array $valeurs, ?array $page, ?string $saisiPar = null): array
    {
        $ids = [];
        foreach (self::CHAMPS as $champ) {
            $valeur = $valeurs[$champ] ?? null;
            if (! is_string($valeur) || $valeur === '') {
                continue;
            }
            $ligne = DB::selectOne(
                'INSERT INTO commerciaux_collectes_valeurs AS v (workspace_id, commercial_id, champ, valeur, origine, source_id, passage_id, saisi_par)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (commercial_id, champ, origine, COALESCE(source_id, \'' . self::SANS_PAGE . '\'::uuid), md5(valeur))
                 DO UPDATE SET revu_le = GREATEST(v.revu_le, EXCLUDED.revu_le) RETURNING id',
                [$espace, $fiche, $champ, $valeur, $page === null ? 'manuelle' : 'collecte', $page['source_id'] ?? null, $page['passage_id'] ?? null, $page === null ? $saisiPar : null],
            );
            $ids[$champ] = (int) $ligne->id;
        }

        return $ids;
    }

    /**
     * Toutes les origines connues de ces fiches, et la date de leur dernière correction par champ.
     *
     * @param  list<string>  $fiches
     * @return array<string, array{valeurs: list<stdClass>, corrige_le: array<string, string>}>
     */
    public static function lire(string $espace, array $fiches): array
    {
        $valeurs = $corriges = array_fill_keys($fiches, []);
        $lignes = DB::table('commerciaux_collectes_valeurs as v')
            ->leftJoin('commerciaux_collectes_sources as s', 's.id', '=', 'v.source_id')
            ->leftJoin('collecte_sites as t', 't.id', '=', 's.site_id')
            ->leftJoin('collecte_passages as p', 'p.id', '=', 'v.passage_id')
            ->where('v.workspace_id', $espace)->whereIn('v.commercial_id', $fiches)->whereNotNull('v.valeur')
            ->orderBy('v.vu_le')->orderBy('v.id')
            ->get(['v.commercial_id', 'v.champ', 'v.valeur', 'v.origine', 't.domaine as site', 's.url', 'v.passage_id', 'p.debut_le as passage_le', 'v.vu_le', 'v.revu_le']);
        foreach ($lignes as $l) {
            $valeurs[(string) $l->commercial_id][] = $l;
        }
        $corrections = DB::table('commerciaux_collectes_historique')->where('workspace_id', $espace)->whereIn('commercial_id', $fiches)
            ->groupBy('commercial_id', 'champ')->get(['commercial_id', 'champ', DB::raw('max(remplace_le) as le')]);
        foreach ($corrections as $c) {
            $corriges[(string) $c->commercial_id][(string) $c->champ] = (string) $c->le;
        }

        $tout = [];
        foreach ($fiches as $id) {
            $tout[$id] = ['valeurs' => $valeurs[$id] ?? [], 'corrige_le' => $corriges[$id] ?? []];
        }

        return $tout;
    }

    /**
     * L'origine de la valeur ACTUELLE d'un champ : une saisie à la main passe avant toute collecte, puis la page qui l'a donnée en premier.
     *
     * @param  array{valeurs: list<stdClass>, corrige_le: array<string, string>}  $connues
     * @return array{origine: string, site: ?string, url: ?string, passage_id: ?string, passage_le: ?string, vu_le: ?string, revu_le: ?string}
     */
    public static function de(array $connues, string $champ, string $valeur): array
    {
        $collecte = null;
        foreach ($connues['valeurs'] as $l) {
            if ($l->champ !== $champ || mb_strtolower($l->valeur) !== mb_strtolower($valeur)) {
                continue;
            }
            if ($l->origine === 'manuelle') {
                return self::rendre($l);
            }
            $collecte ??= $l;
        }
        $le = $connues['corrige_le'][$champ] ?? null;
        // Corrigée AVANT le suivi, puis revue telle quelle par la collecte : elle reste une saisie à la main. Une valeur reprise d'une
        // proposition, elle, a été vue avant d'être écrite.
        if ($collecte !== null && ($le === null || strtotime($collecte->vu_le) <= strtotime($le))) {
            return self::rendre($collecte);
        }

        return ['origine' => $le === null ? 'inconnue' : 'manuelle', 'site' => null, 'url' => null, 'passage_id' => null, 'passage_le' => null, 'vu_le' => $le, 'revu_le' => $le];
    }

    /** @return array{origine: string, site: ?string, url: ?string, passage_id: ?string, passage_le: ?string, vu_le: ?string, revu_le: ?string} */
    public static function rendre(stdClass $l): array
    {
        return ['origine' => $l->origine, 'site' => $l->site, 'url' => $l->url, 'passage_id' => $l->passage_id, 'passage_le' => $l->passage_le, 'vu_le' => $l->vu_le, 'revu_le' => $l->revu_le];
    }

    /** La valeur actuelle de ce champ a-t-elle été saisie à la main ? Elle gagne alors toujours sur une collecte. */
    public static function estManuelle(string $espace, string $fiche, string $champ, string $valeur): bool
    {
        return self::de(self::lire($espace, [$fiche])[$fiche], $champ, $valeur)['origine'] === 'manuelle';
    }
}
