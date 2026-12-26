<?php

namespace App\Envoi\Restauration;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\Sante\SondeSante;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use App\Envoi\Serveur\ServeurEnvoiKumo;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sortie du cercle fermé après un rattrapage : sans feu vert, la reprise est refusée (la file du serveur peut contenir des messages à de vrais
 * destinataires, que la base restaurée a oubliés), et le feu vert exige des messages reçus par les témoins. Un humain atteste que cette file est
 * vide ; tout ce qui peut l'être est vérifié ; au moindre doute, refus.
 *
 * N'ouvre QUE les essais aux témoins : le serveur est repris, mais le REGISTRE LOCAL reste en pause, et lui seul arrête déjà tout message ordinaire
 * ({@see ServeurEnvoiKumo::injecter()}). Il n'est levé que par `envoi:reprendre`, donc par un feu vert.
 */
final class ReouvertureTemoins
{
    /** Un message au serveur depuis plus longtemps n'y est plus : KumoMTA abandonne après 7 jours (`max_age` par défaut), plus un jour de marge. */
    public const FILE_MAX_JOURS = 8;

    public function __construct(
        private readonly PorteEnvoiReelle $porte,
        private readonly ListeFeuVert $liste,
        private readonly DepotSocle $depot,
        private readonly RegistreInjections $registre,
        private readonly JournalCommandes $journal,
        private readonly CommandeurServeur $commandeur,
        private readonly SondeSante $sonde,
    ) {}

    /**
     * @param  bool  $attestee  l'humain atteste que la file du serveur est vide ; faux : vérifie seulement, rien n'est changé
     * @return array{ouvert: bool, motifs: list<string>, file_mesuree: bool} motifs du refus, sans donnée personnelle ; vides et non ouvert : il ne manque que l'attestation
     */
    public function executer(string $ws, string $auteur, string $motif, bool $attestee): array
    {
        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [Rattrapage::VERROU])->ok) {
            return self::refus('un rattrapage ou une autre réouverture est en cours : attendre sa fin');
        }
        try {
            return $this->sousVerrou($ws, $auteur, $motif, $attestee);
        } catch (Throwable $e) { // classe seulement : un message d'exception peut porter une valeur
            Log::error('envoi.reouverture_temoins : vérification impossible, rien n’est ouvert.', ['workspace_id' => $ws, 'erreur' => $e::class]);

            return self::refus('vérification impossible (' . class_basename($e) . ')');
        } finally {
            try {
                DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [Rattrapage::VERROU]);
            } catch (Throwable) {
                // connexion perdue : le verrou l'est aussi
            }
        }
    }

    /** @return array{ouvert: bool, motifs: list<string>, file_mesuree: bool} */
    private function sousVerrou(string $ws, string $auteur, string $motif, bool $attestee): array
    {
        $ferme = $this->porte->motifFermeture(); // rattrapage non terminé, date de reprise à venir, interrupteur éteint
        if ($ferme !== null) {
            return self::refus($ferme);
        }
        if (! $this->journal->rattrape($ws)) {
            return self::refus('aucun rattrapage dans cet espace : envoi:reprendre suffit');
        }
        if (! $this->registre->enPause($ws)) {
            return self::refus('rien n’est en pause dans cet espace');
        }
        if ($this->registre->ouvertAuxTemoins($ws)) {
            return ['ouvert' => true, 'motifs' => [], 'file_mesuree' => false]; // rejouée : rien n'est renvoyé
        }
        $repere = $this->registre->repere($ws); // avant toute vérification : un arrêt demandé depuis gagne
        $motifs = $this->motifsLocaux($ws);
        $sources = WorkspaceContext::run($ws, fn (): array => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->orderBy('source')->pluck('source')->map(strval(...))->all());
        if (count($sources) !== 1) {
            return ['ouvert' => false, 'motifs' => [...$motifs, 'il faut exactement un serveur d’envoi actif (envoi:serveur)'], 'file_mesuree' => false];
        }
        $source = $sources[0];
        $age = null;
        try {
            $age = $this->sonde->mesurer($ws, $source)->ageFileSecondes;
            if ($age !== null && $age > 0) {
                $motifs[] = "le serveur d’envoi dit que sa file n’est pas vide (plus vieux message : {$age} s)";
            }
        } catch (Throwable $e) {
            $motifs[] = 'le serveur d’envoi ne répond pas, ou sa réponse n’est pas reconnue (' . class_basename($e) . ')';
        }
        if ($motifs !== [] || ! $attestee) {
            return ['ouvert' => false, 'motifs' => $motifs, 'file_mesuree' => $age !== null];
        }
        $this->depot->journaliser($ws, JournalCommandes::FILE_ATTESTEE, $auteur, ['motif' => $motif, 'source' => $source, 'file_age_s' => $age]);

        return $this->reprendreServeur($ws, $source, $repere, $auteur) + ['file_mesuree' => $age !== null];
    }

    /**
     * L'intention est écrite SANS repère : le rejoueur ne la renverra donc jamais. Renvoyée par lui, elle lèverait aussi la pause du registre.
     *
     * @return array{ouvert: bool, motifs: list<string>}
     */
    private function reprendreServeur(string $ws, string $source, int $repere, string $auteur): array
    {
        $raison = 'un arrêt a été demandé entre-temps';
        if ($this->registre->arretDepuis($ws, $repere)) {
            return ['ouvert' => false, 'motifs' => [$raison]];
        }
        try {
            $this->commandeur->commander($ws, $source, (string) Str::uuid(), 'reprise');
            if ($this->journal->rouvrirAuxTemoins($ws, $source, $repere, $auteur)) {
                return ['ouvert' => true, 'motifs' => []];
            }
            $raison .= ', ou l’ordre des dernières commandes au serveur est inconnu : relancer dans deux minutes';
        } catch (Throwable $e) {
            $raison = 'le serveur d’envoi n’a pas confirmé sa reprise (' . class_basename($e) . ')';
        }

        return ['ouvert' => false, 'motifs' => [$raison, $this->refermer($ws, $source)]];
    }

    /** La reprise a pu être appliquée : une pause est renvoyée. Sans réponse, son intention reste au journal et le rejoueur la renvoie. */
    private function refermer(string $ws, string $source): string
    {
        try {
            $this->registre->fixerPause($ws, true);
            $this->commandeur->commander($ws, $source, (string) Str::uuid(), 'pause');

            return 'le serveur a été remis en pause';
        } catch (Throwable $e) {
            Log::critical('envoi.reouverture_temoins : pause du serveur non confirmée après un échec ; aucun message ne part du CRM.', ['workspace_id' => $ws, 'erreur' => $e::class]);

            return 'la pause renvoyée au serveur n’est pas confirmée ; aucun message ne part du CRM';
        }
    }

    /** @return list<string> */
    private function motifsLocaux(string $ws): array
    {
        $points = array_values(array_diff($this->liste->motifsDeNePasEcrireAuxTemoins($ws), ['auto.batterie_fraiche'])); // contrôlée à l'envoi
        $motifs = in_array('arret_general', $points, true) ? ['« Tout arrêter » est armé : lancer d’abord envoi:reprendre, qui le lève et laisse le serveur en pause'] : [];
        $points = array_diff($points, ['arret_general']);
        if ($points !== []) {
            $motifs[] = 'à corriger avant d’écrire aux témoins : ' . implode(', ', $points);
        }
        $enRoute = $this->depot->injectionsSansIssue($ws);
        if ($enRoute > 0) {
            $motifs[] = "{$enRoute} envoi(s) commencé(s) sans issue connue : attendre une heure";
        }
        $remis = $this->remisSansIssue($ws);
        if ($remis > 0) {
            $motifs[] = "{$remis} message(s) remis au serveur depuis moins de " . self::FILE_MAX_JOURS . ' jours, hors essais, sans livraison ni rebond définitif connus : ils peuvent être encore en file';
        }

        return $motifs;
    }

    /** Messages ordinaires acceptés, ou d'issue incertaine, dont aucun événement du serveur ne dit la fin. Un essai n'est allé qu'à un témoin. */
    private function remisSansIssue(string $ws): int
    {
        return WorkspaceContext::run($ws, fn (): int => (int) DB::selectOne(
            "SELECT count(*) AS n FROM envoi_journal_commandes j
             WHERE j.workspace_id = ? AND j.commande = 'injection_issue' AND j.statut IN ('acceptee', 'a_verifier') AND j.jour >= ?
               AND NOT EXISTS (SELECT 1 FROM envoi_journal_commandes r WHERE r.workspace_id = j.workspace_id AND r.commande = 'injection' AND r.cle_idempotence = j.cle_idempotence AND r.details::jsonb ->> 'essai' = 'temoin')
               AND NOT EXISTS (
                   SELECT 1 FROM envoi_injections_locales l
                   JOIN envoi_evenements_serveur e ON e.workspace_id = l.workspace_id AND e.id_injection = l.id_injection::text AND e.type IN ('livre', 'rebond_dur')
                   WHERE l.workspace_id = j.workspace_id AND split_part(l.cle_idempotence, '~', 1) = split_part(j.cle_idempotence, '~', 1))",
            [$ws, JourEnvoi::de()->modify('-' . self::FILE_MAX_JOURS . ' days')->format('Y-m-d')],
        )->n);
    }

    /** @return array{ouvert: bool, motifs: list<string>, file_mesuree: bool} */
    private static function refus(string $motif): array
    {
        return ['ouvert' => false, 'motifs' => [$motif], 'file_mesuree' => false];
    }
}
