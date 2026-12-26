<?php

namespace App\Console\Commands;

use App\Crm\Campagnes\Segments;
use App\Envoi\Chauffe\LeveePauses;
use App\Socle\Espace\FonctionsEspace;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Règle le segment « entreprises » d'UN espace : sur le serveur seulement, journalisé, jamais par une route.
 * `ouvrir` REFUSE tant que les apporteurs du réseau ne peuvent pas être écartés (voir `EntrepriseOrdinaire`).
 */
class EnvoiSegmentEntreprises extends Command
{
    protected $signature = 'envoi:segment-entreprises {workspace : identifiant du workspace} {action : ouvrir ou fermer} {--auteur= : qui demande (obligatoire)} {--motif= : pourquoi, 10 à 500 caractères, sans adresse (obligatoire)}';

    protected $description = 'Ouvre ou ferme le segment « entreprises » d\'un workspace (local, journalisé, jamais par API)';

    public function handle(): int
    {
        $ws = strtolower((string) $this->argument('workspace')); // la RLS compare du texte
        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            $this->error('Workspace inconnu ou identifiant invalide. Rien n’est changé.');

            return self::FAILURE;
        }
        $action = (string) $this->argument('action');
        if ($action === 'ouvrir') {
            $this->error('Ouverture refusée : le CRM ne sait pas encore reconnaître l’adresse des apporteurs du réseau, qui ne doivent jamais être prospectés. Rien n’est changé.');

            return self::FAILURE;
        }
        if ($action !== 'fermer') {
            $this->error('Action inconnue : ouvrir ou fermer. Rien n’est changé.');

            return self::FAILURE;
        }
        try {
            [$auteur, $motif] = LeveePauses::valider((string) $this->option('auteur'), (string) $this->option('motif'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est changé.');

            return self::FAILURE;
        }
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $auteur, $motif): void {
            FonctionsEspace::regler($ws, Segments::ENTREPRISES, false);
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'segment_entreprises_fermer', 'auteur' => $auteur,
                'details' => json_encode(['motif' => $motif], JSON_THROW_ON_ERROR)]);
        }));
        $this->info('Segment « entreprises » FERMÉ (journalisé). Les inscriptions attendent, sans être arrêtées.');

        return self::SUCCESS;
    }
}
