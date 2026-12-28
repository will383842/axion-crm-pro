<?php

namespace App\Envoi\Resultats;

use App\Envoi\Chauffe\DepotChauffe;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Lecture des résultats d'envoi (lot R04). Les ENVOYÉS viennent de `envoi_chauffe_jours` (le volume réel, comme les freins). Les retours
 * (réponses, rebonds, plaintes, désinscriptions) sont rattachés à leur boîte par le calcul partagé avec la fiche de campagne
 * (`FaitsCampagnes`), datés du jour où ils sont arrivés.
 *
 * Définition UNIQUE (écran, contrat) : remis = envoyés − rebonds durs − rebonds mous, jamais négatif ; le taux de réponse se calcule
 * sur les envoyés. Les compteurs de retours sans boîte, sous la pseudo-boîte `(retours)`, ne gardent que ce qui n'a été rattaché à
 * aucun message de campagne. Les compteurs d'IP ne sont jamais lus. Aucun frein ni aucune alerte ne lit cette classe. Lecture seule.
 */
final class DepotResultats
{
    public const PARS_CHAUFFE = ['boite', 'domaine'];

    /** Genres de `FaitsCampagnes` repris dans une ligne de résultat. */
    private const GENRES = ['rebond_dur' => 'd', 'rebond_mou' => 'm', 'plainte' => 'p', 'reponse' => 'r', 'interesse' => 'i', 'desinscription' => 's'];

    private const ZERO = ['e' => 0, 'd' => 0, 'm' => 0, 'p' => 0, 'r' => 0, 'i' => 0, 's' => 0];

    /** @var array<string, list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>> une lecture par espace et par requête */
    private array $faits = [];

    /** @return list<array<string, mixed>> lignes de résultat, une par groupe, bornes de jour incluses */
    public function parChauffe(string $ws, string $par, string $du, string $au): array
    {
        /** @var list<object{cle: string, e: int, d: int, p: int, r: int}> $lignes */
        $lignes = WorkspaceContext::run($ws, fn () => DB::select(
            "SELECT boite AS cle, SUM(envoyes)::int AS e, SUM(rebonds_durs)::int AS d, SUM(plaintes)::int AS p, SUM(reponses)::int AS r
             FROM envoi_chauffe_jours WHERE workspace_id = ? AND ressource_type = 'domaine' AND jour BETWEEN ? AND ?
             GROUP BY 1",
            [$ws, $du, $au],
        ));
        $boites = [];
        foreach ($lignes as $l) {
            $boites[(string) $l->cle] = ['e' => (int) $l->e, 'd' => (int) $l->d, 'p' => (int) $l->p, 'r' => (int) $l->r] + self::ZERO;
        }

        $this->faits[$ws] ??= (new FaitsCampagnes)->deLEspace($ws);
        $periode = array_values(array_filter($this->faits[$ws], static fn (array $f): bool => $f['jour'] !== null && $f['jour'] >= $du && $f['jour'] <= $au));
        $rattaches = self::ZERO;
        foreach (FaitsCampagnes::sommer($periode, 'boite') as $boite => $genres) {
            foreach (self::GENRES as $genre => $k) {
                if (($n = $genres[$genre] ?? 0) > 0) {
                    $boites[$boite] ??= self::ZERO;
                    $boites[$boite][$k] += $n;
                    $rattaches[$k] += $n;
                }
            }
        }
        // Ce qui est rattaché à une boîte quitte la pseudo-boîte : jamais compté deux fois.
        if (isset($boites[DepotChauffe::BOITE_RETOURS])) {
            foreach (['d', 'p', 'r'] as $k) {
                $boites[DepotChauffe::BOITE_RETOURS][$k] = max(0, $boites[DepotChauffe::BOITE_RETOURS][$k] - $rattaches[$k]);
            }
            if (array_sum($boites[DepotChauffe::BOITE_RETOURS]) === 0) {
                unset($boites[DepotChauffe::BOITE_RETOURS]);
            }
        }

        /** @var array<string, string> $adresses */
        $adresses = WorkspaceContext::run($ws, fn (): array => DB::table('envoi_boites')->where('workspace_id', $ws)->pluck('adresse', 'id')->all());
        $groupes = [];
        foreach ($boites as $boite => $n) {
            $boite = (string) $boite;
            $adresse = $adresses[$boite] ?? $boite;
            $cle = $par === 'domaine' && str_contains($adresse, '@') ? explode('@', mb_strtolower($adresse))[1] : $boite;
            foreach ($n as $k => $v) {
                $groupes[$cle]['n'][$k] = ($groupes[$cle]['n'][$k] ?? 0) + $v;
            }
            $groupes[$cle]['libelle'] = $par === 'boite' ? ($adresses[$boite] ?? null) : null;
        }
        ksort($groupes, SORT_STRING);
        $sortie = [];
        foreach ($groupes as $cle => $g) {
            $sortie[] = self::ligne((string) $cle, $g['n'], $g['libelle']);
        }

        return $sortie;
    }

    /**
     * Totaux de la période : la somme des lignes « par boîte » (retours non rattachés compris).
     *
     * @return array<string, mixed>
     */
    public function totaux(string $ws, string $du, string $au): array
    {
        $lignes = $this->parChauffe($ws, 'boite', $du, $au);
        $n = self::ZERO;
        foreach (['e' => 'envoyes', 'd' => 'rebonds_durs', 'm' => 'rebonds_mous', 'p' => 'plaintes', 'r' => 'reponses', 'i' => 'reponses_interessees', 's' => 'desinscriptions'] as $k => $champ) {
            $n[$k] = (int) array_sum(array_column($lignes, $champ));
        }

        // Taux de réponse : les réponses aux messages partis DANS la période, jamais celles reçues pour des messages plus anciens.
        $reponses = 0;
        foreach ($this->faits[$ws] ?? [] as $f) {
            $reponses += $f['genre'] === 'reponse' && $f['parti'] !== null && $f['parti'] >= $du && $f['parti'] <= $au ? $f['n'] : 0;
        }

        return self::ligne('total', $n, 'Total') + ['taux_reponse' => $n['e'] === 0 ? null : min(100.0, round(100 * $reponses / $n['e'], 1))];
    }

    /** @return array<string, array{remis: int, rebonds: int, reponses: int}> par jour (Y-m-d) */
    public function parJour(string $ws, string $du, string $au): array
    {
        /** @var list<object{jour: string, e: int, d: int, r: int}> $lignes */
        $lignes = WorkspaceContext::run($ws, fn () => DB::select(
            "SELECT jour::text AS jour, SUM(envoyes)::int AS e, SUM(rebonds_durs)::int AS d, SUM(reponses)::int AS r
             FROM envoi_chauffe_jours WHERE workspace_id = ? AND ressource_type = 'domaine' AND jour BETWEEN ? AND ?
             GROUP BY jour",
            [$ws, $du, $au],
        ));
        $v = [];
        foreach ($lignes as $l) {
            $v[(string) $l->jour] = ['remis' => max(0, (int) $l->e - (int) $l->d), 'rebonds' => (int) $l->d, 'reponses' => (int) $l->r];
        }

        return $v;
    }

    /**
     * @param  array<string, int>  $n
     * @return array<string, mixed>
     */
    private static function ligne(string $cle, array $n, ?string $libelle = null): array
    {
        return [
            'cle' => $cle,
            'libelle' => $libelle ?? ($cle === DepotChauffe::BOITE_RETOURS ? 'Autres retours (sans boîte connue, ou répétés)' : $cle),
            'envoyes' => $n['e'],
            'remis' => max(0, $n['e'] - $n['d'] - $n['m']),
            'rebonds_durs' => $n['d'],
            'rebonds_mous' => $n['m'],
            'plaintes' => $n['p'],
            'desinscriptions' => $n['s'],
            'reponses' => $n['r'],
            'reponses_interessees' => $n['i'],
        ];
    }
}
