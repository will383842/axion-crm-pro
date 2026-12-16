<?php

namespace App\Crm\Collecte;

use App\Support\WorkspaceContext;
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
 * - Le `systeme` doit être une clé de `RegistreCollectes` (liste fermée). Chaque passage note aussi le contact
 *   de l'exécuteur au registre.
 * - Si la collecte lève une exception : issue « echec », motif réduit à la CLASSE de l'exception (jamais son
 *   message, qui pourrait citer une adresse), puis l'exception repart.
 */
trait JournaliseLePassage
{
    /**
     * @param  callable(array<string, mixed>): mixed  $collecte  reçoit le tableau des compteurs par référence
     * @return string identifiant du passage
     */
    protected function journaliserLePassage(string $espaceId, string $systeme, string $mode, string $declencheur, callable $collecte, ?string $dedupKey = null, ?string $version = null): string
    {
        RegistreCollectes::exiger($systeme);
        $id = (string) Str::uuid();
        WorkspaceContext::set($espaceId);
        DB::table('collecte_passages')->insert([
            'id' => $id,
            'workspace_id' => $espaceId,
            'systeme' => $systeme,
            'mode' => $mode,
            'declencheur' => $declencheur,
            'dedup_key' => $dedupKey,
        ]);
        RegistreCollectes::noterContact($systeme, $version);

        $compteurs = [];
        $issue = 'reussi';
        $motif = null;
        $erreur = null;
        try {
            $collecte($compteurs);
        } catch (Throwable $e) {
            $issue = 'echec';
            $motif = 'exception ' . class_basename($e);
            $erreur = $e;
        }

        WorkspaceContext::set($espaceId);
        DB::table('collecte_passages')->where('id', $id)->update([
            'fin_le' => DB::raw('GREATEST(now(), debut_le)'),
            'issue' => $issue,
            'compteurs' => json_encode(self::compteursSansDonneePersonnelle($compteurs), JSON_FORCE_OBJECT),
            'motif_arret' => $motif,
        ]);
        RegistreCollectes::noterContact($systeme, $version);

        if ($erreur !== null) {
            throw $erreur;
        }

        return $id;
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
