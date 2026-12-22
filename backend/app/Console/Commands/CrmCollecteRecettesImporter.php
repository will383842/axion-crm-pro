<?php

namespace App\Console\Commands;

use App\Crm\Collecte\Recette\LecteurRecettesPrivees;
use App\Jobs\EssaiRecetteJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * V1-45 — importe des recettes depuis un JSON PRIVÉ (chemin passé en paramètre) et les essaie sur 5 fiches au plus.
 *
 * ESSAI À BLANC par défaut : rien n'est écrit en base (ni recette, ni passage, ni référence de remplissage) ; les fiches
 * ne vivent qu'en mémoire (même moteur que V1-41, `EssaiRecetteJob::essayer`). `--sans-reseau` : validation seule.
 * `--appliquer --espace=UUID` : ajoute (ajout seul) la version suivante des recettes VALIDES de sites DÉJÀ enregistrés.
 * Un site à clic (moteur navigateur) n'est pas essayé : il attend l'exécuteur (V2-17d).
 * Rien n'est jamais affiché des valeurs lues ni des sélecteurs : seulement domaine, issue et taux de remplissage.
 */
class CrmCollecteRecettesImporter extends Command
{
    protected $signature = 'crm:collecte:recettes-importer {chemin : JSON privé (hors dépôt)} {--appliquer : écrire les recettes valides} {--espace= : UUID de l\'espace (avec --appliquer)} {--sans-reseau : valider sans essayer}';

    protected $description = 'Importe des recettes de collecte depuis un JSON privé ; essai à blanc sur 5 fiches (sans écriture) par défaut';

    public function handle(LecteurRecettesPrivees $lecteur): int
    {
        $appliquer = (bool) $this->option('appliquer');
        $espace = (string) $this->option('espace');
        if ($appliquer && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $espace) !== 1) {
            $this->error('--appliquer demande --espace=UUID.');

            return self::INVALID;
        }
        try {
            $entrees = $lecteur->lire((string) $this->argument('chemin'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($appliquer ? 'MODE ÉCRITURE (versions ajoutées).' : 'ESSAI À BLANC : aucune écriture.');
        $invalides = 0;
        foreach ($entrees as $i => $e) {
            $nom = $e['domaine'] !== '' ? $e['domaine'] : '#' . ($i + 1);
            $erreurs = $lecteur->erreurs($e);
            if ($erreurs !== []) {
                $invalides++;
                $this->warn("{$nom} : INVALIDE");
                foreach ($erreurs as $m) {
                    $this->line('  - ' . $m);
                }

                continue;
            }
            $this->line("{$nom} : " . $this->essai($e));
            if ($appliquer) {
                $this->line('  ' . $this->ecrire($espace, $e));
            }
        }
        $this->info(count($entrees) . ' entrée(s), ' . $invalides . ' invalide(s).');

        return $invalides === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param array{domaine: string, clic_autorise: bool, recette: array<string, mixed>} $e */
    private function essai(array $e): string
    {
        if (($e['recette']['moteur'] ?? null) === 'navigateur') {
            return 'valide ; clic en attente de l\'exécuteur (V2-17d), non essayé';
        }
        if ((bool) $this->option('sans-reseau')) {
            return 'valide ; essai non fait (--sans-reseau)';
        }
        $r = EssaiRecetteJob::essayer($e['domaine'], $e['recette'], EssaiRecetteJob::reglagesDuRythme((object) ['delai_ms' => 2000, 'concurrence' => 1, 'plafond_jour' => null]));

        return sprintf('valide ; essai %s, %d fiche(s) sur %d page(s), remplissage %s', $r['issue'], $r['fiches'], $r['pages'], json_encode($r['remplissage']));
    }

    /** @param array{domaine: string, clic_autorise: bool, recette: array<string, mixed>} $e */
    private function ecrire(string $espace, array $e): string
    {
        return DB::transaction(function () use ($espace, $e): string {
            $site = DB::table('collecte_sites')->where('workspace_id', $espace)->where('domaine', $e['domaine'])->lockForUpdate()->first(['id', 'statut', 'clic_autorise']);
            if ($site === null || $site->statut === 'archive') {
                return 'ignoré : site absent ou archivé (à enregistrer d\'abord)';
            }
            if ($e['clic_autorise'] && ! (bool) $site->clic_autorise) {
                return 'ignoré : le clic n\'est pas autorisé sur le site enregistré';
            }
            $json = json_encode($e['recette'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $parente = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site->id)->max('version');
            $version = ((int) $parente) + 1;
            DB::table('collecte_recettes')->insert([
                'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site->id, 'version' => $version,
                'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => $e['recette']['moteur'],
                'origine' => 'developpeur', 'version_parente' => $parente === null ? null : (int) $parente, 'auteur' => 'import-prive',
            ]);

            return "version {$version} ajoutée (brouillon)";
        });
    }
}
