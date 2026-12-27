<?php

namespace App\Crm\Collecte;

use App\Crm\EspaceProspection;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * V1-23 — UNE LIGNE `collecte_passages` PAR PASSAGE D'UNE COMMANDE DE COLLECTE EXISTANTE.
 *
 * Il suffit d'écrire `use JournaliseLaCommande;` dans la commande : le trait enveloppe `execute()` (le corps de
 * `handle()` n'est pas touché). Il réutilise le mécanisme de V1-21/V1-22 : même table, mêmes compteurs sans donnée
 * personnelle (`compteursSansDonneePersonnelle`), même registre fermé (`RegistreCollectes`, le système est celui
 * de la signature de la commande), même battement de l'exécuteur.
 *
 * Différence voulue avec `JournaliseLePassage::journaliserLePassage()` : la collecte ne tourne PAS dans le
 * contexte d'espace de ce trait (ce serait un changement de comportement) ; le passage s'ouvre avant, se clôt après,
 * chacun dans son propre `WorkspaceContext::run`.
 *
 * - UNE panne de journalisation (base, cache, espace introuvable…) est signalée (`report`) et JAMAIS propagée : la
 *   collecte, son code de sortie et son exception restent ceux d'avant. L'écriture est isolée dans une
 *   SAVEPOINT pour ne pas empoisonner une transaction englobante.
 * - Issue : code de sortie 0 = « reussi » (« arrete_manuel » si la commande a appelé `noterArretSurSignal()`) ; autre code = « echec » (motif « code de sortie N ») ; exception =
 *   « echec » (motif = CLASSE de l'exception, jamais son message), puis l'exception repart.
 * - Mode « essai » pour un `--dry-run`, ou si la commande a une option `--apply` / `--appliquer` non donnée (essai à blanc par
 *   défaut) ; sinon « reel ». Déclencheur : « commande ».
 * - Espace : `--workspace` s'il existe, sinon l'espace de prospection ; sans espace, pas de ligne (la colonne est
 *   obligatoire) et la collecte part normalement.
 * - Compteurs : `code_sortie`, `duree_ms`, plus ceux que la commande ajoute par `noterCompteurs()` (clés techniques,
 *   valeurs numériques seulement).
 */
trait JournaliseLaCommande
{
    use JournaliseLePassage;

    /** @var array<string, mixed> */
    private array $compteursDeLaCommande = [];

    private bool $passageArreteSurSignal = false;

    /** La commande a fini proprement AVANT la fin, sur un signal : le passage n'est pas « reussi ». */
    protected function noterArretSurSignal(): void
    {
        $this->passageArreteSurSignal = true;
    }

    /** @param array<string, mixed> $compteurs compteurs à garder au passage en cours (le dernier mot reste au filtre du journal) */
    protected function noterCompteurs(array $compteurs): void
    {
        $this->compteursDeLaCommande = array_merge($this->compteursDeLaCommande, $compteurs);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->compteursDeLaCommande = [];
        $debut = hrtime(true);
        $passage = $this->ouvrirLePassageDeLaCommande($input);

        try {
            $code = (int) parent::execute($input, $output);
        } catch (Throwable $e) {
            $this->fermerLePassageDeLaCommande($passage, 'echec', 'exception ' . class_basename($e), null, $debut);

            throw $e;
        }

        [$issue, $motif] = match (true) {
            $code !== 0 => ['echec', 'code de sortie ' . $code],
            // `arret_demande` : le motif que l'écran dit déjà par l'état « Arrêté à la main ».
            $this->passageArreteSurSignal => ['arrete_manuel', 'arret_demande'],
            default => ['reussi', null],
        };
        $this->fermerLePassageDeLaCommande($passage, $issue, $motif, $code, $debut);
        $this->passageArreteSurSignal = false; // la même instance peut resservir (tests, `Artisan::call`)

        return $code;
    }

    /** @return array{id: string, espace: string}|null */
    private function ouvrirLePassageDeLaCommande(InputInterface $input): ?array
    {
        try {
            $systeme = RegistreCollectes::systemeDeLaCommande((string) $this->getName());
            if ($systeme === null) {
                return null;
            }
            $designation = $input->hasOption('workspace') ? $input->getOption('workspace') : null;
            $espace = EspaceProspection::resoudre(is_string($designation) ? $designation : null);
            if ($espace === null) {
                return null;
            }
            $this->systemeDuPassage = $systeme;
            $id = (string) Str::uuid();
            $mode = $this->passageEnEssai($input) ? 'essai' : 'reel';
            self::ecritureIsolee($espace, fn () => DB::table('collecte_passages')->insert([
                'id' => $id,
                'workspace_id' => $espace,
                'systeme' => $systeme,
                'mode' => $mode,
                'declencheur' => 'commande',
            ]));
            $this->battementDuPassage();

            return ['id' => $id, 'espace' => $espace];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @param array{id: string, espace: string}|null $passage */
    private function fermerLePassageDeLaCommande(?array $passage, string $issue, ?string $motif, ?int $code, int $debut): void
    {
        if ($passage === null) {
            return;
        }
        try {
            $compteurs = $this->compteursDeLaCommande;
            $compteurs['duree_ms'] = (int) ((hrtime(true) - $debut) / 1_000_000);
            if ($code !== null) {
                $compteurs['code_sortie'] = $code;
            }
            self::ecritureIsolee($passage['espace'], fn () => DB::table('collecte_passages')->where('id', $passage['id'])->update([
                'fin_le' => DB::raw('GREATEST(now(), debut_le)'),
                'issue' => $issue,
                'compteurs' => json_encode(self::compteursSansDonneePersonnelle($compteurs), JSON_FORCE_OBJECT),
                'motif_arret' => $motif,
            ]));
            $this->battementDuPassage();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Écrit dans l'espace donné. Sous une transaction englobante, un SAVEPOINT isole l'échec : sans lui, une
     * erreur d'écriture du journal avorterait la transaction de l'appelant (PostgreSQL 25P02) et ferait échouer
     * la collecte. Sans transaction englobante, l'écriture seule est déjà isolée.
     */
    private static function ecritureIsolee(string $espace, callable $ecriture): void
    {
        WorkspaceContext::run($espace, fn () => self::ecritureSousSavepoint($ecriture));
    }

    private function passageEnEssai(InputInterface $input): bool
    {
        if ($input->hasOption('dry-run') && (bool) $input->getOption('dry-run')) {
            return true;
        }

        foreach (['apply', 'appliquer'] as $option) {
            if ($input->hasOption($option) && ! (bool) $input->getOption($option)) {
                return true;
            }
        }

        return false;
    }
}
