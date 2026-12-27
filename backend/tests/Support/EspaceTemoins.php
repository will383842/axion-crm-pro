<?php

namespace Tests\Support;

use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\JourEnvoi;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Espace prêt à écrire à ses témoins : tous les points du feu vert vraiment verts, SAUF ceux que seules les journées de témoins prouvent, et
 * aucune décision. Vraie chaîne (passerelle, aiguilleur, adaptateur Kumo, client signé) ; seule la passerelle distante est simulée.
 */
final class EspaceTemoins
{
    public const DOMAINE_FIN = '.example.test';

    /** Points laissés rouges (ordre alphabétique) : la liste est écrite ici, jamais lue dans le code éprouvé. */
    public const NON_PROUVES = ['manuel.arrivee_boite', 'manuel.bouton_desabonner', 'manuel.delais_rebonds', 'manuel.homme_mort', 'manuel.rapports_dmarc', 'manuel.textes_rebonds'];

    /** Réglages du processus, interrupteurs ouverts EN MÉMOIRE seulement, et horloge figée ({@see self::heureFigee()}). */
    public static function reglages(string $pki): void
    {
        file_put_contents($pki, "-----BEGIN FAKE-----\n-----END FAKE-----\n");
        config([
            'crm.ingest.replay_store' => 'array',
            'envoi.reel_actif' => true, 'envoi.k1_actif' => true, 'envoi.releve_actif' => true, 'envoi.temoins_releve_actif' => true, 'envoi.sante.actif' => true,
            'envoi.cle_empreinte' => 'cle-de-test-seulement', 'envoi.cle_desinscription' => str_repeat('a', 40), 'envoi.desinscription_hote' => 'app',
            'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
            'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'], 'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
            'envoi.serveur.ca_path' => $pki, 'envoi.serveur.client_cert_path' => $pki, 'envoi.serveur.client_key_path' => $pki,
        ]);
        app()->instance(ResolveurHote::class, new class implements ResolveurHote
        {
            public function resoudre(string $hote): array
            {
                return ['93.184.216.34'];
            }
        });
        app()->bind(ResolveurFournisseur::class, fn () => new ResolveurEnMemoire);
        Carbon::setTestNow(self::heureFigee(CarbonImmutable::now('Europe/Paris')));
        Http::preventStrayRequests();
    }

    /**
     * L'heure figée de ces essais : dans la plage d'envoi, et jamais AVANT l'heure réelle. La base garde l'heure réelle : un contrôle daté par
     * elle paraîtrait sinon venir du futur et serait refusé. Avant midi : midi ; de midi à 17 h : l'heure réelle ; ensuite : midi le LENDEMAIN.
     */
    public static function heureFigee(CarbonImmutable $reel): CarbonImmutable
    {
        return match (true) {
            $reel->hour < 12 => $reel->setTime(12, 0),
            $reel->hour < 17 => $reel,
            default => $reel->addDay()->setTime(12, 0),
        };
    }

    /**
     * @param  Closure(Request, string): array{0: int, 1: array<string, mixed>}|null  $reponse  (requête, destinataire) => statut et corps ; par défaut, tout est accepté
     * @param  (Closure(Request, array<string, mixed>): (array{0: int, 1: array<string, mixed>}|null))|null  $autre  réponse aux autres appels (commandes, santé)
     */
    public static function serveur(Closure $reponse, ?Closure $autre = null): void
    {
        Http::fake(['*' => function (Request $r, array $options = []) use ($reponse, $autre) {
            $ws = $r->header('X-Envoi-Workspace')[0];
            $envoi = str_ends_with($r->url(), SignatureEnvoi::CHEMIN_INJECTIONS);
            $c = (array) json_decode($r->body(), true);
            [$statut, $donnees] = ($envoi ? $reponse($r, (string) $c['rcpt_to']) : ($autre === null ? null : $autre($r, $options)))
                ?? ($envoi ? [202, ['id_injection' => $c['id_injection'], 'etat' => 'en_file']] : [200, ['commande_id' => $c['commande_id'] ?? '', 'statut' => 'ok']]);
            $corps = json_encode($donnees + ['workspace_id' => $ws], JSON_THROW_ON_ERROR);
            $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, $statut, $corps));

            return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
        }]);
    }

    public static function domaine(string $ws): string
    {
        return 'et-' . substr($ws, 0, 8) . self::DOMAINE_FIN;
    }

    public static function adresse(string $fournisseur): string
    {
        return 'temoin-' . str_replace('_', '-', $fournisseur) . '@boites.example.test';
    }

    /** Sur la connexion par défaut du moment (validé pour de bon, ou dans la transaction du test). */
    /** @param list<string> $sansAcces fournisseurs dont le témoin est inscrit sans accès */
    public static function creer(bool $lecturesProuvees = true, array $sansAcces = []): string
    {
        $ws = (string) Str::uuid();
        $domaine = self::domaine($ws);
        DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Et', 'slug' => 'zz-et-' . substr($ws, 0, 8), 'is_active' => true, 'settings' => json_encode(['produits' => ['envoi' => 'actif']]), 'created_at' => now(), 'updated_at' => now()]);
        WorkspaceContext::run($ws, function () use ($ws, $domaine): void {
            app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
                'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
            DB::table('envoi_drapeaux')->insert(['workspace_id' => $ws]);
            DB::table('envoi_essais_blanc')->insert(['workspace_id' => $ws, 'auteur' => 'test', 'debut' => now()->subHour(), 'fin' => now()->subMinutes(30), 'reussi' => true, 'etapes' => '[]']);
            $ip = (string) Str::uuid();
            DB::table('envoi_ips')->insert(['id' => $ip, 'workspace_id' => $ws, 'ref' => '192.0.2.10', 'flux' => 'prospection', 'auteur' => 'test']);
            DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
            DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $domaine, 'kumo', 'test']);
            DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@' . $domaine, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
            DB::table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
            DB::statement("INSERT INTO envoi_attestations_serveur_reel (workspace_id, geste, auteur, motif, le) VALUES (?, 'atteste', 'test', 'Serveur fictif de test', now() - interval '1 hour')", [$ws]);
        });
        foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $f) {
            (new DepotSocleDb)->ajouterTemoin($ws, self::adresse($f), $f, '', 'test');
            if (! in_array($f, $sansAcces, true)) {
                app(DepotAccesTemoins::class)->poser($ws, $f, self::adresse($f), 'mot-de-passe-de-test');
            }
        }
        if ($lecturesProuvees) {
            AccordFeuVert::prouverLectures($ws);
        }
        foreach (array_diff(CatalogueManuels::codesManuels(), self::NON_PROUVES) as $code) {
            self::prouver($ws, $code);
        }
        self::routine($ws);

        return $ws;
    }

    public static function prouver(string $ws, string $code): void
    {
        app(DepotPreuves::class)->ajouter($ws, $code, 'Preuve de test, réf. exemple-01', 'test');
    }

    /** Contrôles du jour (DNS, listes, freins), datés de maintenant pour la base et pour PHP. */
    public static function routine(string $ws): void
    {
        $le = max(now()->getTimestamp(), time());
        $le = CarbonImmutable::createFromTimestamp($le, 'Europe/Paris')->format('c');
        WorkspaceContext::run($ws, function () use ($ws, $le): void {
            DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => self::domaine($ws), 'controle_le' => $le, 'pret' => true, 'pause' => false]);
            DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'domaine', 'ressource' => self::domaine($ws), 'statut' => 'non_liste', 'zone' => 'z.example.test', 'pause' => false, 'controle_le' => $le]);
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'evaluation_freins', 'auteur' => 'freins', 'details' => '{}', 'jour' => JourEnvoi::de()->format('Y-m-d')]);
        });
    }

    /** Retire pour de bon un espace validé hors transaction (données fictives créées par {@see self::creer()}), déclencheurs suspendus pour cette session. */
    public static function retirer(string $ws): void
    {
        $o = DB::connection('pgsql_owner');
        $o->unprepared('SET session_replication_role = replica');
        try {
            foreach ($o->select("SELECT DISTINCT c.table_name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name WHERE c.table_schema = 'public' AND c.column_name = 'workspace_id' AND t.table_type = 'BASE TABLE'") as $t) {
                $o->table((string) $t->table_name)->where('workspace_id', $ws)->delete();
            }
            $o->table('workspaces')->where('id', $ws)->delete();
            $o->table('envoi_sante_battement')->delete(); // global, une ligne : posé par ces tests
            $o->table('envoi_compteur_global')->where('jour', JourEnvoi::de()->format('Y-m-d'))->delete();
        } finally {
            $o->unprepared('SET session_replication_role = DEFAULT');
        }
    }
}
