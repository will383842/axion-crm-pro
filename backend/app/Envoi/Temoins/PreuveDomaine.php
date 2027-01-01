<?php

namespace App\Envoi\Temoins;

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Preuve aux témoins, PAR DOMAINE d'envoi : l'essai parti de ce domaine est confirmé arrivé chez le témoin inscrit de CHACUN des six
 * fournisseurs, ce jour ou les trois précédents. Au moindre manque : pas de preuve, et le domaine n'écrit à aucun vrai destinataire
 * (lu par l'aiguilleur). La preuve est la ligne que le tirage écrit pour un essai livré ({@see MesureFamilles::ESSAI_LIVRE}), dont la clé
 * porte le domaine. Une arrivée en indésirables reste jugée par la pause du domaine.
 */
final class PreuveDomaine
{
    /** Comme la mesure des familles : un essai livré vaut jusqu'à J+3 inclus. */
    public const VALIDITE = 3;

    /** Partie de la clé d'essai commune à tous les domaines : un essai par témoin et par jour. */
    public const LONGUEUR_CLE_TEMOIN = 50;

    public static function cle(string $jour, string $empreinteTemoin, string $domaine): string
    {
        return 'temoin-' . $jour . '-' . substr($empreinteTemoin, 0, 32) . '-' . substr(hash('sha256', mb_strtolower($domaine)), 0, 16);
    }

    public function fraiche(string $ws, string $domaine, ?DateTimeImmutable $maintenant = null): bool
    {
        $aujourdhui = JourEnvoi::de($maintenant);

        return WorkspaceContext::run($ws, function () use ($ws, $domaine, $aujourdhui): bool {
            $temoins = DB::table('envoi_temoins')->where('workspace_id', $ws)->whereIn('fournisseur', DepotSocleDb::FOURNISSEURS_TEMOINS)->pluck('empreinte', 'fournisseur');
            if ($temoins->count() < count(DepotSocleDb::FOURNISSEURS_TEMOINS)) {
                return false;
            }
            $livres = DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', MesureFamilles::ESSAI_LIVRE)
                ->whereBetween('jour', [$aujourdhui->modify('-' . self::VALIDITE . ' days')->format('Y-m-d'), $aujourdhui->format('Y-m-d')])
                ->selectRaw("jour, details::jsonb ->> 'cle' AS cle")->get()->map(fn ($l): string => (string) ((array) $l)['cle'])->flip();
            foreach ($temoins as $empreinte) {
                $recu = false;
                for ($recul = 0; $recul <= self::VALIDITE && ! $recu; $recul++) {
                    $recu = $livres->has(self::cle($aujourdhui->modify("-{$recul} days")->format('Y-m-d'), (string) $empreinte, $domaine));
                }
                if (! $recu) {
                    return false;
                }
            }

            return true;
        });
    }
}
