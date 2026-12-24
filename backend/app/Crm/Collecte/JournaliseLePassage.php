<?php

namespace App\Crm\Collecte;

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * V1-21 — UNE LIGNE PAR PASSAGE dans `collecte_passages` (créée par V1-20).
 *
 * Usage, dans une commande de collecte :
 *
 *     use JournaliseLePassage;
 *     $this->journaliserLePassage($espaceId, 'presse', 'reel', 'commande', function (array &$compteurs) { ... });
 *
 * - Le passage naît « en_cours », puis reçoit sa fin, son issue et ses compteurs (UPDATE, jamais de DELETE).
 * - COMPTEURS SANS DONNÉE PERSONNELLE : seules les valeurs numériques sont gardées, sous des clés techniques
 *   (`^[a-z][a-z0-9_]{0,39}$`), 30 clés au plus. Tout le reste est écarté en silence (la base refuse en plus
 *   toute arobase et plus de 4 096 octets).
 * - Un compteur `code_sortie` autre que 0 : issue « echec », sans exception.
 * - Le `systeme` doit être une clé de `RegistreCollectes` (liste fermée). Chaque passage note aussi le contact
 *   de l'exécuteur au registre (début, fin, et `battementDuPassage()` à la demande) ; une panne de cette note
 *   est signalée (`report`) sans jamais bloquer la collecte ni masquer son exception.
 * - Une panne du journal (ouverture ou clôture) est signalée (`report`) sans bloquer la collecte, sans la faire
 *   échouer ni masquer son exception ; seul le refus de doublon `dedup_key` (23505) remonte.
 * - L'espace de travail précédent est restauré à la sortie (`WorkspaceContext::run`).
 * - Si la collecte lève une exception : issue « echec », motif réduit à la CLASSE de l'exception (jamais son
 *   message, qui pourrait citer une adresse), puis l'exception repart.
 */
trait JournaliseLePassage
{
    private ?string $systemeDuPassage = null;

    private ?string $versionDuPassage = null;

    /**
     * @param  callable(array<string, mixed>): mixed  $collecte  reçoit le tableau des compteurs par référence
     * @return string identifiant du passage
     */
    protected function journaliserLePassage(string $espaceId, string $systeme, string $mode, string $declencheur, callable $collecte, ?string $dedupKey = null, ?string $version = null): string
    {
        RegistreCollectes::exiger($systeme);
        $this->systemeDuPassage = $systeme;
        $this->versionDuPassage = $version;

        // L'espace de travail est posé pour le passage puis RESTAURÉ (même si la collecte lève une exception).
        return WorkspaceContext::run($espaceId, function () use ($espaceId, $systeme, $mode, $declencheur, $collecte, $dedupKey): string {
            $id = (string) Str::uuid();
            // Une panne du journal (hors refus de doublon) est signalée et n'empêche JAMAIS la collecte.
            $ouvert = false;

            try {
                self::ecritureSousSavepoint(fn () => DB::table('collecte_passages')->insert([
                    'id' => $id,
                    'workspace_id' => $espaceId,
                    'systeme' => $systeme,
                    'mode' => $mode,
                    'declencheur' => $declencheur,
                    'dedup_key' => $dedupKey,
                ]));
                $ouvert = true;
            } catch (Throwable $e) {
                if (self::estUnRefusDeDoublon($e)) {
                    throw $e; // le double clic doit rester refusé
                }
                report($e);
            }
            $this->battementDuPassage();

            $compteurs = [];
            $issue = 'reussi';
            $motif = null;
            $erreur = null;
            try {
                $collecte($compteurs);
                $motif = self::motifDuCodeDeSortie($compteurs);
                $issue = $motif === null ? 'reussi' : 'echec';
            } catch (Throwable $e) {
                $issue = 'echec';
                $motif = 'exception ' . class_basename($e);
                $erreur = $e;
            }

            if ($ouvert) {
                try {
                    WorkspaceContext::set($espaceId); // la collecte a pu changer d'espace : on y revient pour clore le passage
                    self::ecritureSousSavepoint(fn () => DB::table('collecte_passages')->where('id', $id)->update([
                        'fin_le' => DB::raw('GREATEST(now(), debut_le)'),
                        'issue' => $issue,
                        'compteurs' => json_encode(self::compteursSansDonneePersonnelle($compteurs), JSON_FORCE_OBJECT),
                        'motif_arret' => $motif,
                    ]));
                } catch (Throwable $e) {
                    report($e);
                }
                $this->battementDuPassage();
            }

            if ($erreur !== null) {
                throw $erreur;
            }

            return $id;
        });
    }

    /**
     * Exécute l'écriture du journal. Sous une transaction englobante, un SAVEPOINT isole l'échec : sans lui, une
     * erreur d'écriture du journal avorterait la transaction de l'appelant (PostgreSQL 25P02) et ferait échouer
     * la collecte. L'exception est relancée après le retour au SAVEPOINT (à l'appelant de décider).
     */
    private static function ecritureSousSavepoint(callable $ecriture): void
    {
        if (DB::transactionLevel() === 0) {
            $ecriture();

            return;
        }
        DB::unprepared('SAVEPOINT journal_collecte');
        try {
            $ecriture();
            DB::unprepared('RELEASE SAVEPOINT journal_collecte');
        } catch (Throwable $e) {
            DB::unprepared('ROLLBACK TO SAVEPOINT journal_collecte');

            throw $e;
        }
    }

    /** @param  array<string, mixed>  $compteurs */
    private static function motifDuCodeDeSortie(array $compteurs): ?string
    {
        $code = $compteurs['code_sortie'] ?? 0;

        return is_int($code) && $code !== 0 ? 'code de sortie ' . $code : null; // comme `JournaliseLaCommande`
    }

    private static function estUnRefusDeDoublon(Throwable $e): bool
    {
        return $e instanceof QueryException && (string) $e->getCode() === '23505';
    }

    /**
     * BATTEMENT pendant le passage : à appeler de temps en temps dans une collecte longue (plus de 15 minutes),
     * pour que l'exécuteur ne passe pas pour « arrêté ». Ne lève jamais : une panne du cache ne bloque pas la
     * collecte et ne masque pas son exception.
     */
    protected function battementDuPassage(): void
    {
        if ($this->systemeDuPassage === null) {
            return;
        }
        try {
            RegistreCollectes::battement($this->systemeDuPassage, $this->versionDuPassage);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<mixed>  $compteurs
     * @return array<string, int|float>
     */
    protected static function compteursSansDonneePersonnelle(array $compteurs): array
    {
        $propres = [];
        foreach ($compteurs as $cle => $valeur) {
            if (count($propres) >= 30) {
                break;
            }
            if (is_string($cle) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $cle) === 1 && (is_int($valeur) || (is_float($valeur) && is_finite($valeur)))) {
                $propres[$cle] = $valeur;
            }
        }

        return $propres;
    }
}
