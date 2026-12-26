<?php

namespace App\Crm\Fiche;

use App\Crm\Rgpd\MiseAEcart;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Lot 3 F4 — lecture d'UN texte (réponse chiffrée, compte rendu d'appel ou note en clair) d'une personne, journalisée.
 *
 * Résultat : `['statut' => 200, 'corps' => …]` ou `['statut' => 404|410|503, 'raison' => …]`.
 * Le journal est écrit AVANT de rendre le texte ; s'il échoue, aucun texte ne sort (503). Un contact mis à l'écart reste
 * lisible (Q3) ; une personne effacée (motif `demande_effacement`, ou `opposition_puis_effacement` si elle s'était opposée avant) répond 410, mais seulement si le texte demandé est bien le sien (sinon 404 : on n'apprend rien sur une personne étrangère). Le texte n'est jamais écrit dans le journal.
 */
final class LectureTexte
{
    public const MOTIF_EFFACEMENT = 'demande_effacement';

    public function __construct(private readonly EnvoisContact $envois, private readonly JournalLectures $journal) {}

    /**
     * @param  list<string>  $espaces  espaces accessibles (business, puis vivier si membre)
     * @return array{statut: int, corps?: array<string, mixed>, raison?: string}
     */
    public function lire(array $espaces, string $utilisateur, string $ip, string $personKey, string $genre, int $id): array
    {
        // 1. Le texte doit appartenir à CETTE personne (sinon 404, identique pour un id étranger : rien n'est appris sur la personne).
        $trouve = null;
        foreach ($espaces as $ws) {
            if (WorkspaceContext::run($ws, fn (): bool => $this->appartient($ws, $personKey, $genre, $id))) {
                $trouve = $ws;
                break;
            }
        }
        if ($trouve === null) {
            return ['statut' => 404, 'raison' => 'introuvable'];
        }
        // 2. Personne effacée (dans n'importe quel espace accessible) : 410, avant tout déchiffrement.
        foreach ($espaces as $ws) {
            if (WorkspaceContext::run($ws, fn (): bool => $this->efface($ws, $personKey))) {
                return ['statut' => 410, 'raison' => 'efface'];
            }
        }
        $r = $genre === 'reponse' ? $this->reponse($trouve, $id) : $this->activite($trouve, $personKey, $genre, $id);
        if ($r === null) {
            return ['statut' => 404, 'raison' => 'introuvable'];
        }
        if (isset($r['statut'])) {
            return $r;
        }
        if (! $this->journal->consigner($trouve, $utilisateur, $personKey, $genre, $id, $ip)) {
            return ['statut' => 503, 'raison' => 'journal_indisponible'];
        }

        return ['statut' => 200, 'corps' => $r];
    }

    /** Le texte (réponse, appel ou note) est-il bien celui de cette personne dans cet espace ? À appeler sous le contexte d'espace. */
    private function appartient(string $ws, string $personKey, string $genre, int $id): bool
    {
        if ($genre === 'reponse') {
            return in_array($id, array_column($this->envois->pour($ws, $personKey)['reponses'], 'id'), true);
        }

        return DB::selectOne(
            'SELECT 1 AS x FROM activities a WHERE a.workspace_id = ? AND a.id = ? AND a.kind = ?
               AND (a.person_key = ? OR a.contact_id IN (SELECT id FROM contacts WHERE workspace_id = ? AND person_key = ?))',
            [$ws, $id, $genre === 'appel' ? 'call' : 'note', $personKey, $ws, $personKey],
        ) !== null;
    }

    private function efface(string $ws, string $personKey): bool
    {
        return DB::selectOne("SELECT 1 AS x FROM contacts WHERE workspace_id = ? AND person_key = ? AND metadata ->> 'motif' = ? LIMIT 1", [$ws, $personKey, self::MOTIF_EFFACEMENT]) !== null
            || DB::selectOne('SELECT 1 AS x FROM personnes WHERE workspace_id = ? AND person_key = ? AND opposition_motif IN (?, ?) LIMIT 1', [$ws, $personKey, ...MiseAEcart::MOTIFS_EFFACEE]) !== null;
    }

    /** @return array<string, mixed>|null  null = pas dans cet espace ; `statut` présent = refus */
    private function reponse(string $ws, int $id): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): ?array {
            $l = DB::selectOne('SELECT objet_chiffre, extrait_chiffre, recue_le, conserver_jusqu_au FROM envoi_reponses WHERE workspace_id = ? AND id = ?', [$ws, $id]);
            if ($l === null) {
                return null;
            }
            if (($l->extrait_chiffre ?? '') === '' || ($l->conserver_jusqu_au !== null && (string) $l->conserver_jusqu_au < Carbon::today()->toDateString())) {
                return ['statut' => 410, 'raison' => 'texte_non_conserve'];
            }
            try {
                $objet = Crypt::decryptString((string) $l->objet_chiffre);
                $texte = Crypt::decryptString((string) $l->extrait_chiffre);
            } catch (DecryptException) {
                return ['statut' => 410, 'raison' => 'texte_non_conserve'];
            }

            return ['objet' => $objet, 'texte' => $texte, 'le' => Carbon::parse((string) $l->recue_le)->utc()->format('Y-m-d\TH:i:s\Z')];
        });
    }

    /** @return array<string, mixed>|null */
    private function activite(string $ws, string $personKey, string $genre, int $id): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $personKey, $genre, $id): ?array {
            $l = DB::selectOne(
                'SELECT a.content, COALESCE(a.occurred_at, a.created_at) AS quand FROM activities a
                 WHERE a.workspace_id = ? AND a.id = ? AND a.kind = ?
                   AND (a.person_key = ? OR a.contact_id IN (SELECT id FROM contacts WHERE workspace_id = ? AND person_key = ?))',
                [$ws, $id, $genre === 'appel' ? 'call' : 'note', $personKey, $ws, $personKey],
            );
            if ($l === null) {
                return null;
            }
            if ((string) ($l->content ?? '') === '') {
                return ['statut' => 410, 'raison' => 'texte_non_conserve'];
            }

            return ['texte' => (string) $l->content, 'le' => Carbon::parse((string) $l->quand)->utc()->format('Y-m-d\TH:i:s\Z')];
        });
    }
}
