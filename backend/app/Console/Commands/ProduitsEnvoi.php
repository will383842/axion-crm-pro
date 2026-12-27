<?php

namespace App\Console\Commands;

use App\Socle\Produits\ProduitsEspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chemin du workflow manuel `envoi-produit.yml` : lit, active ou suspend le produit « envoi » de l'espace des entreprises.
 *
 * La sortie finit dans un journal PUBLIC : l'état du produit, puis « éteint » ou « refusé » pour chaque réglage. Rien d'autre
 * (ni identifiant, ni message d'erreur). Activer exige les deux réglages à `false` EXACTEMENT ; ils sont relus après.
 * L'écriture reste celle de `produits:activer` et `produits:suspendre`.
 */
class ProduitsEnvoi extends Command
{
    private const REGLAGES = ['envoi réel' => 'envoi.reel_actif', 'relève des réponses' => 'envoi.releve_actif'];

    private const ATTENDU = ['activer' => 'actif', 'suspendre' => 'suspendu'];

    protected $signature = 'produits:envoi {action=etat : etat, activer ou suspendre}';

    protected $description = 'Lit, active ou suspend le produit Envoi de l\'espace des entreprises (sortie publiable)';

    public function handle(): int
    {
        try {
            return $this->executer((string) $this->argument('action'));
        } catch (Throwable $e) {
            Log::error('produits.envoi : échec.', ['exception' => $e::class]);

            return $this->refuser();
        }
    }

    private function executer(string $action): int
    {
        if ($action !== 'etat' && ! isset(self::ATTENDU[$action])) {
            return $this->refuser();
        }
        $espaces = DB::table('workspaces')->whereNull('deleted_at')
            ->where('slug', (string) config('crm.ingest.business_workspace'))->pluck('id');
        if ($espaces->count() !== 1) {
            return $this->refuser();
        }
        $ws = (string) $espaces->first();

        $reussi = true;
        if (isset(self::ATTENDU[$action]) && ($action !== 'activer' || $this->tousEteints())) {
            $reussi = $this->callSilently('produits:' . $action, ['espace' => $ws, 'produit' => 'envoi']) === self::SUCCESS;
        }

        $etat = ProduitsEspace::etat($ws, 'envoi');
        $this->line('produit envoi : ' . $etat);
        foreach (self::REGLAGES as $libelle => $cle) {
            $this->line($libelle . ' : ' . (config($cle) === false ? 'éteint' : 'refusé'));
        }
        if (! $reussi) {
            return $this->refuser();
        }

        return $this->tousEteints() && $etat === (self::ATTENDU[$action] ?? $etat) ? self::SUCCESS : self::FAILURE;
    }

    private function tousEteints(): bool
    {
        foreach (self::REGLAGES as $cle) {
            if (config($cle) !== false) {
                return false;
            }
        }

        return true;
    }

    private function refuser(): int
    {
        $this->line('refusé');

        return self::FAILURE;
    }
}
