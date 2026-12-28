<?php

namespace App\Console\Commands;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Rgpd\PreuveNumeros;
use App\Jobs\FermerNumerosJob;
use App\Support\CodeErreurSql;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chaque jour : relance {@see FermerNumerosJob}, rejouable, pour les oppositions générales reçues du site ces derniers jours dont rien ne prouve que les
 * numéros ont été fermés ({@see PreuveNumeros}). Elle rattrape une tâche que la file avait acceptée, puis perdue. Ne supprime rien.
 * Sortie et journal : des nombres et des numéros d'activité, jamais une adresse ni un numéro de téléphone.
 */
class CrmOppositionsReprendreNumeros extends Command
{
    public const SIGNATURE_PLANIFIEE = 'crm:oppositions:reprendre-numeros';

    /** Avant, la tâche a peut-être encore des essais à faire ({@see FermerNumerosJob::backoff()}). */
    private const ATTENTE_HEURES = 2;

    /** Lues au plus : bien au-delà de ce qui est relancé, pour que les cas sans suite ne cachent pas les autres. */
    private const LUES = 5000;

    protected $signature = self::SIGNATURE_PLANIFIEE . '
        {--jours=7 : Oppositions reçues depuis ce nombre de jours (30 au plus)}
        {--limite=200 : Tâches relancées au plus par passage (1000 au plus)}
        {--a-blanc : Compte sans rien relancer}';

    protected $description = 'Relance la fermeture des numéros des oppositions générales du site restées sans preuve';

    public function handle(): int
    {
        $jours = min(30, max(1, (int) $this->option('jours')));
        $limite = min(1000, max(1, (int) $this->option('limite')));
        try {
            EmpreinteTelephone::exigerCle(); // absente, chaque tâche échouerait
            $espace = (string) DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace'))->whereNull('deleted_at')->value('id');

            return WorkspaceContext::run($espace, fn (): int => $this->reprendre($espace, $jours, $limite));
        } catch (Throwable $e) { // jamais le message : celui d'une erreur SQL cite ses valeurs
            Log::error('crm.oppositions.reprendre_numeros en échec', ['exception' => $e::class, 'sqlstate' => CodeErreurSql::de($e)]);
            $this->error('Reprise des numéros en échec : ' . $e::class . '.');

            return self::FAILURE;
        }
    }

    private function reprendre(string $espace, int $jours, int $limite): int
    {
        $aBlanc = (bool) $this->option('a-blanc');
        $reprises = $plusOpposees = 0;
        $sansAdresse = [];
        $reste = false;
        foreach (PreuveNumeros::manquantes($espace, now()->subDays($jours), now()->subHours(self::ATTENTE_HEURES), self::LUES) as $ligne) {
            if ($reste = $reprises >= $limite) {
                break;
            }
            ['adresse' => $adresse, 'connue' => $connue] = PreuveNumeros::adresse($espace, $ligne);
            if ($adresse === null) {
                $connue ? $plusOpposees++ : $sansAdresse[] = $ligne->id;

                continue;
            }
            $aBlanc || dispatch((new FermerNumerosJob($adresse))->pourEspace($espace)->pourTrace($ligne->id));
            $reprises++;
        }

        $this->info($reprises . ($aBlanc ? ' à reprendre' : ' reprise(s)') . ", {$plusOpposees} plus opposée(s), " . count($sansAdresse) . ' sans adresse retrouvée' . ($reste ? ' ; limite atteinte, la suite au prochain passage' : '') . '.');
        if ($sansAdresse !== []) {
            Log::error('crm.oppositions.numeros_sans_adresse : numéros non fermés, à regarder à la main', ['activites' => array_slice($sansAdresse, 0, 50), 'nombre' => count($sansAdresse)]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
