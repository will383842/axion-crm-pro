<?php

namespace App\Crm\Collecte;

use App\Socle\Alertes\Alerte;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * V2-16 — alertes des robots de collecte, évaluées APRÈS CHAQUE PASSAGE RÉEL clos ou mis en pause (jamais pendant).
 *
 *   1. « 0 fiche sur 3 passages » : les 3 derniers passages réels menés au bout d'un site n'ont lu aucune fiche.
 *      UNE alerte à la troisième, aucune de plus tant que la série dure (une fiche lue remet le compte à zéro).
 *   2. « refus » : le site refuse la lecture (403, 429, défi), y compris pendant la relecture des fiches manquantes ; ou, sur un passage d'au moins 10 requêtes, plus d'un cinquième des pages ont été refusées (403, 429, défi).
 *   3. « recette à réparer » : la détection de casse a arrêté le passage (`arrete_recette_cassee`). Une alerte par passage.
 *
 * Le canal est l'alerte du socle (cloche + e-mail, `App\Socle\Alertes\Alerte`) ; rien d'autre ne part, aucun envoi à une
 * personne collectée. Le texte ne cite que le domaine du site et des nombres : aucune donnée personnelle.
 * Une panne d'alerte ne casse jamais le passage : tout est rattrapé.
 */
final class AlertesCollecte
{
    public const SERIE_VIDE = 3;

    public const SEUIL_REFUS = 0.20;

    public const MIN_REQUETES = 10;

    /** Le site refuse : le passage s'arrête au PREMIER, la part des refus ne peut donc pas atteindre le seuil. */
    private const REFUS_FRANCS = ['http_403', 'http_429', 'defi'];

    /** Passage mené au bout, mais refus du site à la relecture des fiches manquantes : le motif porte ce préfixe. */
    private const REFUS_RELECTURE = 'disparitions_non_marquees:relecture_';

    /** Issues d'un passage mené jusqu'à sa fin (ni en cours, ni en pause, ni arrêté à la main). */
    private const MENES_AU_BOUT = ['reussi', 'echec', 'arrete_plafond_jour', 'arrete_plafond_passage', 'arrete_refus_site', 'arrete_recette_cassee'];

    /** @var Closure(string, string): bool */
    private Closure $envoyer;

    /** @param  (Closure(string, string): bool)|null  $envoyer  (titre, corps) ; défaut : l'alerte du socle */
    public function __construct(?Closure $envoyer = null)
    {
        $this->envoyer = $envoyer ?? static fn (string $titre, string $corps): bool => app(Alerte::class)->envoyer($titre, $corps, 'crm', 'attention');
    }

    /** @return list<string> les titres des alertes émises (vide : rien à signaler) */
    public function apresPassage(string $espace, string $passageId): array
    {
        try {
            $p = DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passageId)->first();
            // `pause` : un gros site s'arrête au temps et peut ne jamais être repris ; ses refus se jugent à chaque arrêt.
            if ($p === null || $p->mode !== 'reel' || $p->site_id === null || ! in_array($p->issue, [...self::MENES_AU_BOUT, 'pause'], true)) {
                return [];
            }
            $domaine = (string) (DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $p->site_id)->value('domaine') ?? 'site inconnu');
            $compteurs = self::compteurs($p->compteurs);
            $emises = [];

            if ($p->issue === 'arrete_recette_cassee') {
                $emises[] = $this->emettre('Collecte : recette à réparer — ' . $domaine, 'Le passage s\'est arrêté : la recette ne lit plus ce site comme avant (motif : ' . ($p->motif_arret ?? 'inconnu') . '). Rien n\'a été ingéré de la dernière tranche. Réparation : fiche du site, onglet Recette, « Réparer avec Claude ».');
            }
            $requetes = $compteurs['requetes'] ?? 0;
            $refus = $compteurs['refus'] ?? 0;
            $motif = (string) $p->motif_arret;
            $refusFranc = match (true) {
                $p->issue === 'arrete_refus_site' => $motif,
                str_starts_with($motif, self::REFUS_RELECTURE) => substr($motif, strlen(self::REFUS_RELECTURE)),
                default => '',
            };
            if (in_array($refusFranc, self::REFUS_FRANCS, true)) {
                $emises[] = $this->emettre('Collecte : le site refuse la lecture — ' . $domaine, 'La lecture s\'est arrêtée (motif : ' . $refusFranc . '). Ralentir ou suspendre ce site.');
            } elseif ($requetes >= self::MIN_REQUETES && $refus / $requetes > self::SEUIL_REFUS && Cache::add('collecte:alerte-refus:' . $passageId, 1, 30 * 86400)) {
                $emises[] = $this->emettre('Collecte : refus > 20 % — ' . $domaine, $refus . ' pages refusées sur ' . $requetes . ' requêtes. Le site se ferme à la collecte : ralentir ou suspendre ce site.');
            }
            if ($p->issue !== 'pause' && $this->serieVide($espace, (string) $p->site_id, $passageId) === self::SERIE_VIDE) {
                $emises[] = $this->emettre('Collecte : 0 fiche sur 3 passages — ' . $domaine, 'Les trois derniers passages réels n\'ont lu aucune fiche. Vérifier le site et la recette.');
            }

            return $emises;
        } catch (\Throwable) {
            return []; // une panne d'alerte ne casse jamais le passage
        }
    }

    /** Longueur de la série de passages vides qui se termine à ce passage (0 si ce passage a lu des fiches ou n'est pas le dernier). */
    private function serieVide(string $espace, string $site, string $passageId): int
    {
        $derniers = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)->where('mode', 'reel')
            ->whereIn('issue', self::MENES_AU_BOUT)->orderByDesc('debut_le')->orderByDesc('id')->limit(self::SERIE_VIDE + 1)->get(['id', 'issue', 'compteurs']);
        if ($derniers->isEmpty() || (string) $derniers->first()->id !== $passageId) {
            return 0;
        }
        $serie = 0;
        foreach ($derniers as $d) {
            if (! in_array($d->issue, ['reussi', 'echec'], true) || (self::compteurs($d->compteurs)['fiches'] ?? 0) > 0) {
                break;
            }
            $serie++;
        }

        return $serie;
    }

    private function emettre(string $titre, string $corps): string
    {
        ($this->envoyer)($titre, $corps); // journal toujours ; cloche et e-mail selon le réglage des alertes

        return $titre;
    }

    /** @return array<string, int> */
    private static function compteurs(mixed $brut): array
    {
        $a = is_string($brut) ? json_decode($brut, true) : (is_array($brut) ? $brut : []);

        return array_map('intval', array_filter(is_array($a) ? $a : [], 'is_numeric'));
    }
}
