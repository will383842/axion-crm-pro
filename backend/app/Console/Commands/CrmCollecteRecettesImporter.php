<?php

namespace App\Console\Commands;

use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Recette\LecteurRecettesPrivees;
use App\Jobs\EssaiRecetteJob;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * V1-45 — importe des recettes depuis un JSON PRIVÉ (chemin passé en paramètre) et les essaie sur 5 fiches au plus.
 *
 * ESSAI À BLANC par défaut : rien n'est écrit en base (ni recette, ni passage, ni référence de remplissage) ; les fiches
 * ne vivent qu'en mémoire (même moteur que V1-41, `EssaiRecetteJob::essayer`).
 * Aucun essai réseau sans `--espace=UUID` : seul un site DÉJÀ enregistré dans l'espace et non archivé est lu, avec SES
 * réglages (délai, plage, jours, plafond du jour), sous le verrou de lecture du site, et le compteur du jour est tenu.
 * `--sans-reseau` : validation seule. `--appliquer --espace=UUID` : ajoute (ajout seul) la version suivante des recettes
 * VALIDES de sites enregistrés, sous le contexte de l'espace (RLS), avec une ligne au journal d'audit ; une recette dont
 * l'essai vient d'échouer n'est écrite qu'avec `--meme-si-essai-casse`.
 * Un site à clic (moteur navigateur) n'est pas essayé : il attend l'exécuteur (V2-17d).
 * Rien n'est jamais affiché des valeurs lues ni des sélecteurs : seulement domaine, issue et taux de remplissage.
 */
class CrmCollecteRecettesImporter extends Command
{
    protected $signature = 'crm:collecte:recettes-importer {chemin : JSON privé (hors dépôt)} {--appliquer : écrire les recettes valides} {--espace= : UUID de l\'espace (obligatoire avec --appliquer ; sans lui, aucun essai réseau)} {--sans-reseau : valider sans essayer} {--meme-si-essai-casse : avec --appliquer, écrire aussi une recette dont l\'essai a échoué}';

    protected $description = 'Importe des recettes de collecte depuis un JSON privé ; essai à blanc sur 5 fiches (sans écriture) par défaut';

    public function handle(LecteurRecettesPrivees $lecteur, AuditHashChain $audit): int
    {
        $appliquer = (bool) $this->option('appliquer');
        $espace = (string) $this->option('espace');
        if (($appliquer || $espace !== '') && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $espace) !== 1) {
            $this->error('--appliquer demande --espace=UUID.');

            return self::INVALID;
        }
        $espace = strtolower($espace);
        // Lecture par le modèle (SoftDeletes appliqué : un espace supprimé est inconnu), jamais par DB::table.
        if ($espace !== '' && ! Workspace::query()->whereKey($espace)->exists()) {
            $this->error('Espace inconnu.');

            return self::INVALID;
        }
        try {
            $entrees = $lecteur->lire((string) $this->argument('chemin'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return $espace === '' ? $this->traiter($lecteur, $entrees, '', $audit) : WorkspaceContext::run($espace, fn (): int => $this->traiter($lecteur, $entrees, $espace, $audit));
    }

    /** @param list<array{domaine: string, clic_autorise: bool, recette: array<string, mixed>}> $entrees */
    private function traiter(LecteurRecettesPrivees $lecteur, array $entrees, string $espace, AuditHashChain $audit): int
    {
        $appliquer = (bool) $this->option('appliquer');
        $this->info($appliquer ? 'MODE ÉCRITURE (versions ajoutées).' : 'ESSAI À BLANC : aucune écriture.');
        $invalides = 0;
        foreach ($entrees as $i => $e) {
            $nom = $e['domaine'] !== '' ? $e['domaine'] : '#' . ($i + 1);
            $erreurs = $lecteur->erreursAffichables($e);
            if ($erreurs !== []) {
                $invalides++;
                $this->warn("{$nom} : INVALIDE");
                foreach ($erreurs as $m) {
                    $this->line('  - ' . $m);
                }

                continue;
            }
            [$texte, $casse] = $this->essai($e, $espace);
            $this->line("{$nom} : " . $texte);
            if ($appliquer) {
                $this->line('  ' . ($casse && ! (bool) $this->option('meme-si-essai-casse')
                    ? 'non écrit : l\'essai a échoué (--meme-si-essai-casse pour l\'écrire quand même en brouillon)'
                    : $this->ecrire($espace, $e, $audit)));
            }
        }
        $this->info(count($entrees) . ' entrée(s), ' . $invalides . ' invalide(s).');

        return $invalides === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{domaine: string, clic_autorise: bool, recette: array<string, mixed>}  $e
     * @return array{0: string, 1: bool} texte, et vrai si l'essai a échoué
     */
    private function essai(array $e, string $espace): array
    {
        if (($e['recette']['moteur'] ?? null) === 'navigateur') {
            return ['valide ; clic en attente de l\'exécuteur (V2-17d), non essayé', false];
        }
        if ((bool) $this->option('sans-reseau')) {
            return ['valide ; essai non fait (--sans-reseau)', false];
        }
        if ($espace === '') {
            return ['valide ; essai non fait (sans --espace, aucune lecture réseau)', false];
        }
        $site = DB::table('collecte_sites')->where('workspace_id', $espace)->where('domaine', $e['domaine'])->first();
        if ($site === null || $site->statut === 'archive') {
            return ['valide ; essai non fait (site absent ou archivé)', false];
        }
        $siteId = (string) $site->id;
        $faites = 0;
        try {
            $r = LecturesDuJour::sous($siteId, function () use ($e, $site, $siteId, $espace, &$faites): array {
                return EssaiRecetteJob::essayer($e['domaine'], $e['recette'], EssaiRecetteJob::reglagesDuRythme($site), LecturesDuJour::faits($espace, $siteId), null, null, (bool) $site->clic_autorise, $faites);
            });
        } catch (LockTimeoutException) {
            return ['valide ; essai non fait (une lecture est déjà en cours sur ce site)', false];
        } catch (Throwable) {
            return ['valide ; essai en échec (détail non affiché)', true];
        } finally {
            LecturesDuJour::compter((string) ($site->id ?? ''), $faites);
        }

        return [sprintf('valide ; essai %s, %d fiche(s) sur %d page(s), remplissage %s', $r['issue'], $r['fiches'], $r['pages'], json_encode($r['remplissage'])), $r['fiches'] === 0 && str_starts_with((string) $r['issue'], 'arrete')];
    }

    /** @param array{domaine: string, clic_autorise: bool, recette: array<string, mixed>} $e */
    private function ecrire(string $espace, array $e, AuditHashChain $audit): string
    {
        return DB::transaction(function () use ($espace, $e, $audit): string {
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
                'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => $e['recette']['moteur'] ?? 'http',
                'origine' => 'developpeur', 'version_parente' => $parente === null ? null : (int) $parente, 'auteur' => 'import-prive',
            ]);
            $audit->record([
                'workspace_id' => $espace,
                'user_id' => null,
                'method' => 'COLLECTE_RECETTE_IMPORT',
                'path' => 'collecte/sites/' . $site->id . '/recettes | version ' . $version,
                'status' => 201,
                'payload_hash' => hash('sha256', json_encode(['site' => $site->id, 'version' => $version, 'empreinte' => hash('sha256', $json)], JSON_THROW_ON_ERROR)),
            ]);

            return "version {$version} ajoutée (brouillon)";
        });
    }
}
