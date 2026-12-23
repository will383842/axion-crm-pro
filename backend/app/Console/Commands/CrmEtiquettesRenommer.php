<?php

namespace App\Console\Commands;

use Database\Seeders\GovernedTagsSeeder;
use Illuminate\Console\Command;

/**
 * Donne leur nom actuel aux étiquettes gouvernées déjà en base (un libellé
 * changé dans `GovernedTagsSeeder` ne renomme pas les lignes existantes).
 *
 * ESSAI PAR DÉFAUT : sans `--appliquer`, rien n'est écrit. Ne fait QUE
 * renommer : ni création, ni suppression, ni couleur, ni rattachement.
 *
 * Journaux publics : seuls s'affichent des libellés écrits dans ce dépôt et des
 * nombres. Un nom choisi par une personne est compté, jamais montré.
 */
class CrmEtiquettesRenommer extends Command
{
    protected $signature = 'crm:etiquettes:renommer
                            {--essai : Annonce sans rien écrire (comportement par défaut)}
                            {--appliquer : Écrit réellement}';

    protected $description = 'Renomme les étiquettes gouvernées restées à un ancien libellé officiel (essai par défaut)';

    public function handle(): int
    {
        $appliquer = (bool) $this->option('appliquer');
        if ($appliquer && (bool) $this->option('essai')) {
            $this->error('--essai et --appliquer sont contradictoires : choisir l\'un des deux.');

            return self::FAILURE;
        }

        $lignes = [];
        $personnalises = 0;
        $espaces = GovernedTagsSeeder::parEspace();
        foreach ($espaces as $workspaceId => $tags) {
            $bilan = GovernedTagsSeeder::dansEspace(
                $workspaceId,
                static fn (): array => GovernedTagsSeeder::renommer($workspaceId, $tags, $appliquer),
            );
            $lignes = [...$lignes, ...$bilan['renommages']];
            $personnalises += $bilan['personnalises'];
        }

        $this->line($appliquer ? 'APPLIQUÉ' : 'ESSAI — rien n\'a été écrit');
        foreach (array_count_values($lignes) as $ligne => $nombre) {
            $this->line("  {$ligne} : {$nombre}");
        }
        $this->line('Espaces examinés : ' . count($espaces));
        $this->line(($appliquer ? 'Étiquettes renommées : ' : 'Étiquettes à renommer : ') . count($lignes));
        $this->line("Noms personnalisés conservés : {$personnalises}");

        return self::SUCCESS;
    }
}
