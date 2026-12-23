<?php

namespace App\Console\Commands;

use App\Contracts\InseeClient;
use App\Crm\EspaceProspection;
use App\Crm\Insee\FusionFicheInsee;
use App\Crm\Insee\LigneFicheInsee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Récupère (DÉCOUVERTE SEULE, sans enrichissement) toutes les entreprises d'un
 * département via l'API INSEE Sirene, en sauvegardant au fil de l'eau (résilient
 * aux timeouts). L'enrichissement se lance séparément ensuite.
 *
 * Ex : `php artisan prospection:collect 38`            → tout l'Isère
 *      `php artisan prospection:collect 38 --limit=500`→ 500 premières
 *      `php artisan prospection:collect 38 --req-delay=150` → plan authentifié 500/min
 */
class ProspectionCollect extends Command
{
    protected $signature = 'prospection:collect '
        . '{department : code département (ex 38, 2A, 971)} '
        . '{--limit=0 : nombre max (0 = tout le département)} '
        . '{--workspace= : UUID du workspace cible (défaut = 1er)} '
        . '{--req-delay=2100 : ms entre requêtes INSEE (2100≈30/min plan public ; 150≈500/min plan authentifié)}';

    protected $description = 'Récupère toutes les entreprises d\'un département (découverte INSEE seule, sans enrichissement).';

    public function handle(InseeClient $insee): int
    {
        $dept = trim((string) $this->argument('department'));
        if ($dept === '') {
            $this->error('Département requis (ex : 38).');

            return self::FAILURE;
        }
        // Un code commune à 5 chiffres (ex. arrondissement de Paris 75101) déclenche une
        // collecte par COMMUNE — utile pour les zones trop denses à collecter en dépt entier
        // (Paris a dépassé la limite mémoire PHP en une seule passe).
        $isCommune = (bool) preg_match('/^\d{5}$/', $dept);
        $deptCode = $isCommune
            ? (str_starts_with($dept, '97') ? substr($dept, 0, 3) : substr($dept, 0, 2))
            : $dept;
        $limit = (int) $this->option('limit');
        $delay = (int) $this->option('req-delay');

        // Même résolution que `crm:referentiels:reclasser` (EspaceProspection) :
        // la collecte et le reclassement visent le MÊME espace.
        $workspaceId = $this->option('workspace') ?: EspaceProspection::parDefaut();
        if (! $workspaceId) {
            $this->error('Aucun workspace cible (--workspace=UUID).');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Récupération INSEE — département %s (limite %s) → workspace %s…',
            $dept,
            $limit > 0 ? $limit : 'tout',
            substr((string) $workspaceId, 0, 8),
        ));

        $count = 0;
        $start = microtime(true);
        /** @var list<array<string, mixed>&array{siren: string}> $buffer */
        $buffer = [];

        // Insertion par LOTS (upsert 500 lignes à la fois) — bien plus rapide que
        // ligne par ligne. Clé de conflit : (workspace_id, siren).
        $flush = function () use (&$buffer, $workspaceId): void {
            if ($buffer === []) {
                return;
            }
            // Une fiche protégée n'est pas touchée (`FichesProtegees`) ; pour les
            // autres, `FusionFicheInsee` dit ce qu'une donnée INSEE peut écrire
            // (jamais du vide, jamais une retouche, `metadata` fusionné).
            // `entity_nature` est posée à la CRÉATION seulement.
            $proteges = FusionFicheInsee::sirensProteges((string) $workspaceId, array_column($buffer, 'siren'));
            $lignes = array_values(array_filter($buffer, static fn (array $l): bool => ! isset($proteges[$l['siren']])));
            if ($lignes !== []) {
                DB::table('companies')->upsert($lignes, ['workspace_id', 'siren'], FusionFicheInsee::colonnesUpsert());
            }
            $buffer = [];
        };

        $criteria = $isCommune
            ? ['commune' => $dept, 'req_delay_ms' => $delay]
            : ['department' => $dept, 'req_delay_ms' => $delay];
        foreach ($insee->iterateByCriteria($criteria) as $data) {
            if ($data->siren === '') {
                continue;
            }
            // La ligne est construite par `LigneFicheInsee` : la mise à jour
            // mensuelle INSEE (lot N8) crée exactement la même.
            $buffer[] = LigneFicheInsee::depuis($data, (string) $workspaceId, $deptCode);
            $count++;

            if (count($buffer) >= 500) {
                $flush();
                if ($count % 5000 === 0) {
                    $elapsed = round(microtime(true) - $start);
                    $this->info("  … {$count} traitées — {$elapsed}s");
                }
            }
            if ($limit > 0 && $count >= $limit) {
                break;
            }
        }
        $flush();

        $elapsed = round(microtime(true) - $start);
        $this->info("✅ Terminé : {$count} entreprises pour le dépt {$dept} en {$elapsed}s.");
        $this->line('Enrichissement (emails/tél/dirigeants) à lancer séparément.');

        return self::SUCCESS;
    }
}
