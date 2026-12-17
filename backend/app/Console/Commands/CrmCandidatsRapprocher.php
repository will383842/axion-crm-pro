<?php

namespace App\Console\Commands;

use App\Crm\Doublons\RapprochementCandidats;
use App\Crm\Taxonomy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * V2-35 — propose le rapprochement des anciens candidats de même adresse e-mail. À BLANC PAR DÉFAUT : sans
 * `--appliquer`, rien n'est écrit. Avec `--appliquer`, seules des PROPOSITIONS en attente sont écrites, jamais
 * une fusion. La sortie donne des comptes, jamais une adresse.
 */
class CrmCandidatsRapprocher extends Command
{
    protected $signature = 'crm:candidats-rapprocher'
        . ' {--a-blanc : Compte sans rien écrire (comportement par défaut)}'
        . ' {--appliquer : Écrit les propositions}'
        . ' {--avant=' . RapprochementCandidats::DATE_LIMITE . ' : Date limite d\'arrivée du plus ancien candidat (AAAA-MM-JJ)}';

    protected $description = 'Propose le rapprochement des anciens candidats de même empreinte e-mail (à blanc par défaut, jamais de fusion)';

    public function handle(RapprochementCandidats $service): int
    {
        if ((bool) $this->option('a-blanc') && (bool) $this->option('appliquer')) {
            $this->error('--a-blanc et --appliquer sont contradictoires : choisir l\'un des deux.');

            return self::FAILURE;
        }
        $avant = (string) $this->option('avant');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $avant);
        if ($date === false || $date->format('Y-m-d') !== $avant) {
            $this->error('--avant doit être une date AAAA-MM-JJ.');

            return self::FAILURE;
        }

        $workspaceId = DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            $this->error('Espace vivier introuvable.');

            return self::FAILURE;
        }

        $bilan = $service->proposer((string) $workspaceId, (bool) $this->option('appliquer'), $avant);
        $this->info(sprintf(
            '%d groupe(s), %d paire(s) à proposer, %d proposition(s) créée(s)%s.',
            $bilan['groupes'],
            $bilan['paires'],
            $bilan['creees'],
            $this->option('appliquer') ? '' : ' (à blanc : rien écrit)',
        ));

        return self::SUCCESS;
    }
}
