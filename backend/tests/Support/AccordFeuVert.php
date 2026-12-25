<?php

namespace Tests\Support;

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\JourEnvoi;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\HotesTemoins;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Test seulement : une décision « accorde » (ou « retire ») consignée, pour les tests qui sortent du mode témoins sans éprouver le feu vert. */
final class AccordFeuVert
{
    public static function poser(string $ws, string $decision = 'accorde'): int
    {
        return (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_feu_vert_decisions')->insertGetId([
            'workspace_id' => $ws, 'decision' => $decision, 'auteur' => 'test', 'motif' => 'Décision fictive de test.', 'empreinte_liste' => 'test',
        ]));
    }

    /** Préparation des tests qui ont besoin du mode témoins éteint sans éprouver la commande : feu vert accordé, puis sortie par le dépôt. */
    public static function sortirDesTemoins(string $ws): int
    {
        $decision = self::poser($ws);
        (new DepotSocleDb)->eteindreTemoins($ws, 'test', $decision);

        return $decision;
    }

    /** Les points « témoins » du feu vert, vraiment verts : six témoins, trois journées, relève branchée, arrivée prouvée après l'attestation. */
    public static function temoinsVerts(string $ws): void
    {
        config(['envoi.temoins_releve_actif' => true, 'envoi.cle_empreinte' => 'cle-de-test-seulement']);
        foreach (array_keys(HotesTemoins::LISTE) as $i => $f) {
            app(DepotAccesTemoins::class)->poser($ws, $f, 'temoin' . $i . '@example.test', 'mot-de-passe-de-test-' . $i);
        }
        WorkspaceContext::run($ws, function () use ($ws): void {
            foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $i => $f) {
                DB::table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => str_repeat(dechex($i + 1), 64), 'fournisseur' => $f]);
                foreach ([0, 1, 2] as $recul) {
                    self::journee($ws, $f, $recul);
                }
            }
            DB::statement("INSERT INTO envoi_attestations_serveur_reel (workspace_id, geste, auteur, motif, le) VALUES (?, 'atteste', 'test', 'Serveur fictif de test', now() - interval '1 hour')", [$ws]);
        });
        app(DepotPreuves::class)->ajouter($ws, 'manuel.arrivee_boite', 'Preuve de test, réf. exemple-01', 'test');
    }

    /** @param  array<string, mixed>  $valeurs  ce que la saisie change par rapport à une journée verte */
    public static function journee(string $ws, string $fournisseur, int $recul = 0, array $valeurs = []): void
    {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_journees')->insert($valeurs + ['workspace_id' => $ws, 'jour' => JourEnvoi::de()->modify("-{$recul} days")->format('Y-m-d'), 'fournisseur' => $fournisseur,
            'reception' => 'inbox', 'auth_alignee' => true, 'bouton_vu' => true, 'post_effectif' => true, 'auteur' => 'test']));
    }
}
