<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\SequenceServeurPerdue;
use App\Envoi\Serveur\TirageEvenements;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tire les événements de chaque serveur d'envoi actif (ENV-L1-EVT). Inerte tant que ENVOI_REEL_ACTIF et ENVOI_K1_ACTIF ne
 * sont pas tous deux vrais ; n'envoie aucun message. `--reprendre` relève, après vérification humaine, un tirage arrêté.
 */
class EnvoiTirerEvenements extends Command
{
    protected $signature = 'envoi:tirer-evenements
        {workspace? : identifiant du workspace (tous les espaces si absent)}
        {--reprendre= : source dont le tirage arrêté est à relancer (workspace obligatoire ; ne lève pas « Tout arrêter »)}';

    protected $description = 'Tire les événements du serveur d’envoi (livrés, rebonds, reports)';

    public function handle(TirageEvenements $tirage, ClientServeurEnvoiHmac $client, ToutArreter $arret, Alerte $alerte): int
    {
        $ws = $this->argument('workspace') === null ? null : (string) $this->argument('workspace');
        $reprendre = $this->option('reprendre');
        if ($reprendre !== null) {
            return $this->reprendre($ws, (string) $reprendre);
        }
        if (config('envoi.reel_actif') !== true || config('envoi.k1_actif') !== true) {
            $this->info('Tirage éteint (ENVOI_REEL_ACTIF et ENVOI_K1_ACTIF).');

            return self::SUCCESS;
        }
        // Échec fermé : sans clé d'empreinte, rien n'est tiré (le curseur n'avance pas, rien n'est perdu).
        if (strlen((string) config('envoi.cle_empreinte_personnes')) < CoffreClesPersonnes::CLE_EMPREINTE_MIN) {
            $alerte->envoyer('Tirage des événements arrêté', 'ENVOI_CLE_EMPREINTE_PERSONNES absente ou trop courte.', 'envoi', 'critique');
            $this->error('ENVOI_CLE_EMPREINTE_PERSONNES absente ou trop courte : aucun tirage.');

            return self::FAILURE;
        }
        $total = 0;
        $echecs = 0;
        foreach ($ws !== null ? [$ws] : $this->tousLesEspaces() as $espace) {
            foreach ($this->sources($espace) as $source) {
                try {
                    try {
                        $total += $tirage->tirer($espace, $source);
                    } catch (SequenceServeurPerdue $e) {
                        $echecs++;
                        $alerte->envoyer('Événements du serveur d’envoi perdus : envois arrêtés', "Source {$source} : {$e->motif}.", 'envoi', 'critique');
                        // Arrêter AVANT de bloquer le tirage : si l'arrêt échoue, le passage suivant le retente.
                        $arret->armer($espace, 'envoi:tirer-evenements');
                        $client->arreterTirage($espace, $source, $e->motif);
                    }
                } catch (\Throwable $e) {
                    $echecs++;
                    // Jamais le message de l'exception (il peut porter du SQL et des valeurs) : la classe seulement.
                    Log::error('[ENVOI] tirage des événements en échec.', ['workspace' => $espace, 'source' => $source, 'exception' => $e::class]);
                    if ($client->tirageArrete($espace, $source)) { // vient d'être arrêté (les arrêtés sont écartés avant)
                        $alerte->envoyer('Tirage des événements arrêté', "Source {$source} : désynchronisation (époque ou curseur). Vérifier puis relancer avec --reprendre.", 'envoi', 'critique');
                    }
                }
            }
        }
        $this->info($total . ' événement(s) nouveau(x).');

        return $echecs > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function reprendre(?string $ws, string $source): int
    {
        if ($ws === null) {
            $this->error('--reprendre exige le workspace.');

            return self::FAILURE;
        }
        $n = WorkspaceContext::run($ws, fn (): int => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)
            ->whereNotNull('tirage_bloque_le')->update(['tirage_bloque_le' => null, 'tirage_bloque_motif' => null, 'epoque_passerelle' => null]));
        Log::warning('[ENVOI] tirage des événements relancé à la main.', ['workspace' => $ws, 'source' => $source, 'relance' => $n > 0]);
        $this->info($n > 0 ? 'Tirage relancé : la prochaine passe repart du début de ce que le serveur garde.' : 'Aucun tirage arrêté pour cette source.');

        return self::SUCCESS;
    }

    /** @return list<string> sources actives dont le tirage n'est pas arrêté */
    private function sources(string $ws): array
    {
        return WorkspaceContext::run($ws, fn (): array => array_values(array_map('strval', DB::table('envoi_serveurs')
            ->where('workspace_id', $ws)->where('actif', true)->whereNull('tirage_bloque_le')->orderBy('source')->pluck('source')->all())));
    }

    /** @return list<string> */
    private function tousLesEspaces(): array
    {
        return WorkspaceContext::runWithoutScope(
            'envoi:tirer-evenements : parcourt tous les espaces (lecture des identifiants seulement)',
            fn (): array => array_values(array_map('strval', DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all())),
        );
    }
}
