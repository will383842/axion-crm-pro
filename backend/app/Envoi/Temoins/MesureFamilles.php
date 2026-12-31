<?php

namespace App\Envoi\Temoins;

use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Jusqu'à quel jour (Paris) chaque FAMILLE de messagerie reste-t-elle mesurée ? Une famille l'est si TOUS ses témoins inscrits sont bons :
 *  - lecture automatique : lecture prouvée ({@see ReleveTemoins::PREUVE}) avec le dernier accès posé à l'empreinte du témoin inscrit,
 *    d'aujourd'hui ou d'hier, ET essai livré à ce témoin depuis J-3 ;
 *  - lecture humaine : le dernier constat humain (par jour puis numéro) date de J-3 au plus, « inbox » et authentification alignée.
 * Au moindre doute (témoin manquant, ligne absente), pas de date : la famille est à arrêter.
 *
 * TROIS lectures, bornées à quatre jours, sans rien déchiffrer : le coût ne dépend ni du destinataire ni de la taille du journal.
 */
final class MesureFamilles
{
    /** Essai livré et constat humain valent jusqu'à J+3 inclus. */
    private const VALIDITE = 3;

    public const ESSAI_LIVRE = 'temoins_essai_livre';

    /** @return array<string, ?string> famille => dernier jour valable (jamais passé), ou null : pas mesurée */
    public function dernierJourValable(string $ws, DateTimeImmutable $maintenant): array
    {
        $aujourdhui = JourEnvoi::de($maintenant);
        $depuis = $aujourdhui->modify('-' . self::VALIDITE . ' days')->format('Y-m-d');
        $jusqua = $aujourdhui->format('Y-m-d');

        [$journal, $journees, $temoins] = WorkspaceContext::run($ws, fn (): array => [
            DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->whereIn('commande', [ReleveTemoins::PREUVE, self::ESSAI_LIVRE])
                ->whereBetween('jour', [$depuis, $jusqua])->selectRaw("commande, jour, details::jsonb ->> 'acces' AS acces, details::jsonb ->> 'cle' AS cle")->get(),
            DB::table('envoi_temoins_journees')->where('workspace_id', $ws)->whereBetween('jour', [$depuis, $jusqua])
                ->where('auteur', '<>', ReleveTemoins::AUTEUR)->orderByDesc('jour')->orderByDesc('id')->get(['jour', 'fournisseur', 'reception', 'auth_alignee']),
            DB::select('SELECT t.fournisseur, t.empreinte, a.id AS acces FROM envoi_temoins t
                LEFT JOIN LATERAL (SELECT id FROM envoi_temoins_acces WHERE workspace_id = t.workspace_id AND fournisseur = t.fournisseur
                AND empreinte_temoin = t.empreinte ORDER BY id DESC LIMIT 1) a ON true WHERE t.workspace_id = ?', [$ws]),
        ]);

        $lectures = $livres = [];
        foreach ($journal as $ligne) {
            $l = (array) $ligne;
            if ($l['commande'] === ReleveTemoins::PREUVE) {
                $lectures[(string) $l['acces']] = max(substr((string) $l['jour'], 0, 10), $lectures[(string) $l['acces']] ?? '');
            } else {
                $livres[substr((string) $l['cle'], 0, PreuveDomaine::LONGUEUR_CLE_TEMOIN)] = true; // quel que soit le domaine
            }
        }
        $inscrits = $constats = [];
        foreach ($temoins as $t) {
            $t = (array) $t;
            $inscrits[(string) $t['fournisseur']] = $t;
        }
        foreach ($journees as $c) {
            $c = (array) $c;
            $constats[(string) $c['fournisseur']] ??= $c; // le plus récent d'abord (jour puis numéro)
        }

        $familles = [];
        foreach (HotesTemoins::LISTE as $f => $fiche) {
            $t = $inscrits[$f] ?? null;
            $jour = match (true) {
                $t === null => null,
                HotesTemoins::lectureHumaine($f) => self::constat($constats[$f] ?? null),
                default => self::automatique($t, $livres, $lectures, $aujourdhui),
            };
            $famille = $fiche['pause'];
            $retenu = array_key_exists($famille, $familles) ? ($familles[$famille] === null || $jour === null ? null : min($familles[$famille], $jour)) : $jour;
            $familles[$famille] = $retenu !== null && $retenu >= $jusqua ? $retenu : null;
        }

        return $familles;
    }

    /** Vrai si la famille du destinataire doit être retenue ; fournisseur inconnu : dès qu'UNE famille n'est pas mesurée. */
    public function retient(string $ws, string $famille, DateTimeImmutable $maintenant): bool
    {
        $familles = $this->dernierJourValable($ws, $maintenant);

        return $famille === Fournisseur::INCONNU ? in_array(null, $familles, true) : ($familles[$famille] ?? null) === null;
    }

    /** Un essai a-t-il été livré CE jour-là à la boîte du témoin inscrit MAINTENANT chez ce fournisseur ? */
    public function essaiLivreLe(string $ws, string $fournisseur, string $jour): bool
    {
        return WorkspaceContext::run($ws, function () use ($ws, $fournisseur, $jour): bool {
            $empreinte = DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', $fournisseur)->value('empreinte');

            return $empreinte !== null && DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', self::ESSAI_LIVRE)
                ->where('jour', $jour)->whereRaw("left(details::jsonb ->> 'cle', ?) = ?", [PreuveDomaine::LONGUEUR_CLE_TEMOIN, self::cle($jour, (string) $empreinte)])->exists();
        });
    }

    /** Le début de la clé de l'essai ({@see PreuveDomaine::cle()}), sans le domaine. */
    private static function cle(string $jour, string $empreinte): string
    {
        return 'temoin-' . $jour . '-' . substr($empreinte, 0, 32);
    }

    private static function plus(string $jour, int $jours): string
    {
        return (new DateTimeImmutable(substr($jour, 0, 10)))->modify("+{$jours} days")->format('Y-m-d');
    }

    /** @param  ?array<array-key, mixed>  $dernier */
    private static function constat(?array $dernier): ?string
    {
        return $dernier !== null && $dernier['reception'] === 'inbox' && (bool) $dernier['auth_alignee'] ? self::plus((string) $dernier['jour'], self::VALIDITE) : null;
    }

    /**
     * @param  array<array-key, mixed>  $t  témoin inscrit et son dernier accès
     * @param  array<string, true>  $livres  clés d'essai livrées
     * @param  array<string, string>  $lectures  numéro d'accès => dernier jour de lecture prouvée
     */
    private static function automatique(array $t, array $livres, array $lectures, DateTimeImmutable $aujourdhui): ?string
    {
        $lu = $lectures[(string) $t['acces']] ?? null; // sans accès, aucune preuve : la clé vide n'existe pas
        if ($lu === null) {
            return null;
        }
        for ($recul = 0; $recul <= self::VALIDITE; $recul++) {
            $jour = $aujourdhui->modify("-{$recul} days")->format('Y-m-d');
            if (isset($livres[self::cle($jour, (string) $t['empreinte'])])) {
                return min(self::plus($jour, self::VALIDITE), self::plus($lu, 1));
            }
        }

        return null;
    }
}
