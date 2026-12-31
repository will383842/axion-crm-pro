<?php

namespace App\Console\Commands;

use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Comptage de la liste « à ne pas démarcher », par espace, en LECTURE SEULE.
 *
 * La sortie part chiffrée (atelier `liaison-pose.yml`) : des nombres et des dates, jamais un SIREN ni le nom d'un espace.
 * « reçues » = lignes de la liste du site (`origine` = `site`) ; les lignes d'un STOP (ou d'avant cette colonne) sont à part.
 */
class CrmNePasDemarcherCompter extends Command
{
    protected $signature = 'crm:ne-pas-demarcher:compter';

    protected $description = 'Liste « à ne pas démarcher » : nombres par espace — lecture seule';

    public function handle(): int
    {
        $commercial = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $autres = 0;

        // L'espace commercial d'abord, toujours : les autres n'ont qu'un rang.
        $espaces = DB::table('workspaces')->whereNull('deleted_at')->orderByRaw('(slug = ?) DESC', [$commercial])
            ->orderBy('created_at')->orderBy('id')->get(['id', 'slug']);

        foreach ($espaces as $espace) {
            $nom = $espace->slug === $commercial ? 'espace commercial' : 'autre espace ' . ++$autres;

            // La table est cloisonnée : sans le contexte de l'espace, le rôle applicatif lirait zéro ligne.
            $mesure = WorkspaceContext::run((string) $espace->id, fn () => DB::table('entreprises_ne_pas_demarcher')
                ->where('workspace_id', $espace->id)
                ->selectRaw("count(*) FILTER (WHERE origine = 'site') AS recues,
                    count(DISTINCT siren) FILTER (WHERE origine = 'site') AS entreprises,
                    max(recu_le) FILTER (WHERE origine = 'site') AS derniere,
                    count(*) FILTER (WHERE origine <> 'site') AS stop")
                ->first());

            $derniere = $mesure?->derniere === null ? 'aucune' : Carbon::parse((string) $mesure->derniere)->utc()->format('Y-m-d');
            $this->line("{$nom} : lignes reçues : " . (int) $mesure?->recues);
            $this->line("{$nom} : entreprises distinctes : " . (int) $mesure?->entreprises);
            $this->line("{$nom} : dernière réception : {$derniere}");
            $this->line("{$nom} : lignes issues d'un STOP : " . (int) $mesure?->stop);
        }

        return self::SUCCESS;
    }
}
