<?php

namespace App\Console\Commands;

use App\Crm\Volume\RequetesMesurees;
use App\Crm\Volume\VerrousVolume;
use App\Models\Contact;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * L8-12 — mesure (p50, p95, plan) la liste FERMÉE de `RequetesMesurees` sur l'espace `volume-fictif`.
 *
 * Mêmes verrous anti-production que `crm:volume-fictif` (`VerrousVolume`). Lecture seule : tout le jeu
 * de mesures tourne dans une transaction `SET TRANSACTION READ ONLY`, toujours annulée. C'est une MESURE,
 * pas un verdict : un dépassement de seuil ne fait pas échouer la commande.
 */
class CrmVolumeMesurer extends Command
{
    protected $signature = 'crm:volume-mesurer {--repetitions=20} {--sortie=storage/app/volume-mesures.json}';

    protected $description = 'Mesure la liste fermée de requêtes sur l\'espace volume-fictif (rapport JSON, lecture seule)';

    public function handle(): int
    {
        $repetitions = max(1, (int) $this->option('repetitions'));
        $ws = Workspace::query()->where('slug', 'volume-fictif')->value('id');
        $horsEspace = Contact::withoutGlobalScopes()->withTrashed()
            ->where('workspace_id', '!=', $ws ?? '00000000-0000-0000-0000-000000000000')
            ->limit(VerrousVolume::FICHES_HORS_ESPACE_MAX + 1)->count();
        $connexion = (string) config('database.default');
        $autorise = getenv('VOLUME_FICTIF_AUTORISE');
        $refus = VerrousVolume::refus(
            (string) config('app.env'),
            (bool) config('envoi.reel_actif'),
            (string) config("database.connections.{$connexion}.host"),
            $autorise === false ? null : (string) $autorise,
            $horsEspace,
        );
        if ($ws === null) {
            $refus[] = 'espace volume-fictif absent : lancer crm:volume-fictif d\'abord.';
        }
        if ($refus !== []) {
            foreach ($refus as $r) {
                $this->error($r);
            }

            return self::FAILURE;
        }

        // Statistiques à jour avant mesure (hors transaction de lecture seule).
        DB::statement('ANALYZE contacts, companies, activities, business_events');

        $rapport = ['genere_le' => now('UTC')->toIso8601String(), 'repetitions' => $repetitions, 'requetes' => []];
        DB::beginTransaction();
        try {
            DB::statement('SET TRANSACTION READ ONLY');
            DB::select("select set_config('app.current_workspace_id', ?, true)", [(string) $ws]);
            foreach (RequetesMesurees::requetes((string) $ws) as $nom => $requete) {
                $ms = [];
                for ($i = 0; $i < $repetitions; $i++) {
                    $debut = hrtime(true);
                    $requete->get();
                    $ms[] = (hrtime(true) - $debut) / 1e6;
                }
                $plan = array_map(
                    fn ($l) => (string) $l->{'QUERY PLAN'},
                    DB::select('EXPLAIN (ANALYZE, BUFFERS) ' . $requete->toSql(), $requete->getBindings()),
                );
                $rapport['requetes'][$nom] = [
                    'p50_ms' => self::percentile($ms, 50),
                    'p95_ms' => self::percentile($ms, 95),
                    'plan' => implode("\n", $plan),
                ];
            }
        } finally {
            DB::rollBack();
        }

        file_put_contents((string) $this->option('sortie'), json_encode($rapport, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->info('Rapport écrit : ' . $this->option('sortie'));

        return self::SUCCESS;
    }

    /** @param list<float> $valeurs */
    private static function percentile(array $valeurs, int $p): float
    {
        sort($valeurs);

        return round($valeurs[max(0, (int) ceil($p / 100 * count($valeurs)) - 1)], 3);
    }
}
