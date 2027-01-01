<?php

namespace Tests\Support;

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\JourEnvoi;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\HotesTemoins;
use App\Envoi\Temoins\MesureFamilles;
use App\Envoi\Temoins\PreuveDomaine;
use App\Envoi\Temoins\ReleveTemoins;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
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
                $adresse = 'temoin' . array_search($f, array_keys(HotesTemoins::LISTE), true) . '@example.test';
                DB::table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => EmpreinteTemoin::pourDecision($adresse), 'fournisseur' => $f]);
                foreach ([0, 1, 2] as $recul) {
                    self::journee($ws, $f, $recul);
                }
            }
            DB::statement("INSERT INTO envoi_attestations_serveur_reel (workspace_id, geste, auteur, motif, le) VALUES (?, 'atteste', 'test', 'Serveur fictif de test', now() - interval '1 hour')", [$ws]);
        });
        self::prouverLectures($ws);
        app(DepotPreuves::class)->ajouter($ws, 'manuel.arrivee_boite', 'Preuve de test, réf. exemple-01', 'test');
    }

    /** Preuve de lecture (celle qu'écrit la relève) pour le dernier accès de chaque témoin en lecture automatique, `$recul` jours plus tôt. */
    public static function prouverLectures(string $ws, int $recul = 0, ?DateTimeImmutable $le = null): void
    {
        $jour = JourEnvoi::de($le)->modify((-$recul) . ' days');
        foreach (app(DepotAccesTemoins::class)->listerAvecPannes($ws)['acces'] as $a) {
            if (! HotesTemoins::lectureHumaine($a->fournisseur)) {
                (new DepotSocleDb)->journaliser($ws, ReleveTemoins::PREUVE, ReleveTemoins::AUTEUR, ['acces' => $a->numero, 'fournisseur' => $a->fournisseur], $jour);
            }
        }
    }

    /** Les témoins inscrits par un test reçoivent l'empreinte de la boîte dont l'accès est déposé, et ces accès sont prouvés lus. */
    public static function lierEtProuver(string $ws): void
    {
        foreach (app(DepotAccesTemoins::class)->listerAvecPannes($ws)['acces'] as $a) {
            WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', $a->fournisseur)->update(['empreinte' => $a->empreinteTemoin]));
        }
        self::prouverLectures($ws);
    }

    /**
     * Préparation des tests qui envoient mode témoins éteint sans éprouver le frein « famille non mesurée » : six témoins inscrits, tous mesurés
     * le jour `$le` (accès fictif jamais déchiffré, lecture prouvée, essai livré, constat Microsoft).
     */
    public static function famillesMesurees(string $ws, DateTimeImmutable $le): void
    {
        $jour = JourEnvoi::de($le);
        $recul = (int) $jour->diff(JourEnvoi::de())->format('%r%a');
        foreach (array_keys(HotesTemoins::LISTE) as $f) {
            self::essaiLivre($ws, $f, $recul);
            if (HotesTemoins::lectureHumaine($f)) {
                self::journee($ws, $f, $recul);

                continue;
            }
            $acces = (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_acces')->where('workspace_id', $ws)->where('fournisseur', $f)->max('id')
                ?? DB::table('envoi_temoins_acces')->insertGetId([
                    'workspace_id' => $ws, 'fournisseur' => $f, 'hote' => HotesTemoins::pour($f)['hote'], 'identifiant_chiffre' => 'x',
                    'empreinte_temoin' => DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', $f)->value('empreinte'),
                ]));
            (new DepotSocleDb)->journaliser($ws, ReleveTemoins::PREUVE, ReleveTemoins::AUTEUR, ['acces' => $acces, 'fournisseur' => $f], $jour);
        }
    }

    /** La ligne qu'écrit le tirage pour un essai livré au témoin INSCRIT de ce fournisseur (inscrit ici au besoin), `$recul` jours plus tôt. */
    public static function essaiLivre(string $ws, string $fournisseur, int $recul = 0): void
    {
        $empreinte = WorkspaceContext::run($ws, function () use ($ws, $fournisseur): string {
            $deja = DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', $fournisseur)->value('empreinte');
            if ($deja !== null) {
                return (string) $deja;
            }
            $empreinte = hash('sha256', 'temoin-de-test-' . $fournisseur);
            DB::table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => $empreinte, 'fournisseur' => $fournisseur]);

            return $empreinte;
        });
        $jour = JourEnvoi::de()->modify(sprintf('%+d days', -$recul));
        (new DepotSocleDb)->journaliser($ws, 'temoins_essai_livre', 'tirage', ['cle' => 'temoin-' . $jour->format('Y-m-d') . '-' . substr($empreinte, 0, 32)], $jour);
    }

    /** @param  array<string, mixed>  $valeurs  ce que la saisie change par rapport à une journée verte */
    public static function journee(string $ws, string $fournisseur, int $recul = 0, array $valeurs = []): void
    {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_journees')->insert($valeurs + ['workspace_id' => $ws, 'jour' => JourEnvoi::de()->modify(sprintf('%+d days', -$recul))->format('Y-m-d'), 'fournisseur' => $fournisseur,
            'reception' => 'inbox', 'auth_alignee' => true, 'bouton_vu' => true, 'post_effectif' => true, 'auteur' => 'test']));
    }

    /** La preuve aux témoins d'un domaine : son essai livré aux six témoins (inscrits ici au besoin) le jour `$le`. */
    public static function domaineProuve(string $ws, string $domaine, ?DateTimeImmutable $le = null): void
    {
        $jour = JourEnvoi::de($le);
        foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $f) {
            $empreinte = WorkspaceContext::run($ws, function () use ($ws, $f): string {
                $deja = DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', $f)->value('empreinte');
                if ($deja !== null) {
                    return (string) $deja;
                }
                DB::table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => hash('sha256', 'temoin-de-test-' . $f), 'fournisseur' => $f]);

                return hash('sha256', 'temoin-de-test-' . $f);
            });
            (new DepotSocleDb)->journaliser($ws, MesureFamilles::ESSAI_LIVRE, 'tirage', ['cle' => PreuveDomaine::cle($jour->format('Y-m-d'), $empreinte, $domaine)], $jour);
        }
    }
}
