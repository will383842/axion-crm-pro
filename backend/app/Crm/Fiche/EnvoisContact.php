<?php

namespace App\Crm\Fiche;

use App\Envoi\Reponses\ValidationsExpediteur;
use App\Models\Contact;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lot 3 F2 — envois et réponses d'UNE personne (clé `person_key`), en lecture seule, sans route.
 *
 * La fiche LIT : rien n'est recopié, rien n'est stocké. Aucun texte ne sort d'ici (ni corps de message, ni objet,
 * ni extrait, ni adresse) : les champs chiffrés des réponses ne sont même pas sélectionnés ; le texte passera
 * plus tard par `LectureTexte`, journalisée.
 *
 * Population : tous les contacts de même `person_key` (même supprimés en douceur, donc mis à l'écart) ET la
 * personne de même `person_key` (inscriptions de population `personnes`, `contact_id` NULL).
 * Une réponse est rattachée par l'un des TROIS chemins : l'id d'injection de l'événement, le dernier
 * rattachement manuel de l'événement, le geste « fiche » (dernier). La jointure injection compare en TEXTE
 * (`envoi_messages.id_injection` est TEXT, `envoi_evenements.id_injection` UUID) : le cast est posé du côté UUID.
 */
final class EnvoisContact
{
    /** Garde-fou de volume : la chronologie paginée (F3) lira au-delà. */
    public const LIMITE = 200;

    /** @return array{envois: list<array<string, mixed>>, reponses: list<array<string, mixed>>} */
    public function pour(string $ws, string $personKey): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $personKey): array {
            // `withTrashed` : une personne mise à l'écart (corbeille douce) garde son historique d'envois, la fiche doit le montrer.
            $contacts = array_values(Contact::withTrashed()->where('workspace_id', $ws)->where('person_key', $personKey)->pluck('id')->map(fn ($v): int => (int) $v)->all());
            $personnes = array_values(DB::table('personnes')->where('workspace_id', $ws)->where('person_key', $personKey)->pluck('id')->map(fn ($v): int => (int) $v)->all());
            if ($contacts === [] && $personnes === []) {
                return ['envois' => [], 'reponses' => []];
            }

            return ['envois' => $this->envois($ws, $contacts, $personnes), 'reponses' => $this->reponses($ws, $contacts, $personnes)];
        });
    }

    /**
     * @param  list<int>  $contacts
     * @param  list<int>  $personnes
     * @return list<array<string, mixed>>
     */
    private function envois(string $ws, array $contacts, array $personnes): array
    {
        [$cond, $params] = self::population('i', $contacts, $personnes);
        $lignes = DB::select(
            "SELECT i.id AS inscription_id, i.statut AS ins_statut, i.etape_courante, i.repli_generique, i.inscrite_le, i.arretee_le,
                    COALESCE(ca.nom, sq.nom) AS campagne, m.etape, m.statut AS msg_statut, m.cree_le, m.maj_le
             FROM envoi_inscriptions i
             LEFT JOIN envoi_sequences sq ON sq.workspace_id = i.workspace_id AND sq.id = i.sequence_id
             LEFT JOIN envoi_campagnes ca ON ca.workspace_id = i.workspace_id AND ca.id = sq.campagne_id
             LEFT JOIN envoi_messages m ON m.workspace_id = i.workspace_id AND m.inscription_id = i.id
             WHERE i.workspace_id = ? AND ({$cond})
             ORDER BY COALESCE(m.maj_le, i.inscrite_le) DESC, i.id, m.etape LIMIT " . self::LIMITE,
            [$ws, ...$params],
        );
        $sortie = [];
        foreach ($lignes as $l) {
            $arretee = $l->ins_statut !== 'active';
            $etat = match (true) {
                $l->msg_statut === 'envoye' => 'parti',
                $l->msg_statut === 'refuse' => 'refuse',
                $arretee => 'annule',   // réservé/reporté puis arrêté, ou arrêté sans message : rien ne partira
                default => 'en_file',
            };
            $date = $l->msg_statut === null ? ($l->arretee_le ?? $l->inscrite_le) : $l->maj_le;
            $sortie[] = [
                'inscription_id' => (string) $l->inscription_id,
                'campagne' => $l->campagne,
                'etape' => (int) ($l->etape ?? $l->etape_courante),
                'etat' => $etat,
                'date' => Carbon::parse((string) $date)->utc()->toIso8601String(),
                'dernier_recours' => self::vrai($l->repli_generique),
            ];
        }

        return $sortie;
    }

    /**
     * @param  list<int>  $contacts
     * @param  list<int>  $personnes
     * @return list<array<string, mixed>>
     */
    private function reponses(string $ws, array $contacts, array $personnes): array
    {
        [$cond, $params] = self::population('i', $contacts, $personnes);
        $parFiche = $contacts === [] ? 'false' : 'f.contact_id IN (' . implode(',', array_fill(0, count($contacts), '?')) . ')';
        $paramsFiche = $contacts;
        $sql = "WITH inj AS (
                    SELECT DISTINCT m.id_injection
                    FROM envoi_messages m
                    JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
                    WHERE m.workspace_id = ? AND m.id_injection IS NOT NULL AND ({$cond})
                )
                SELECT r.id, r.recue_le,
                       CASE WHEN c.geste = 'annulation' THEN COALESCE(s.classement, 'a_rattacher') ELSE COALESCE(c.classement, 'a_rattacher') END AS classement
                FROM envoi_reponses r
                JOIN envoi_evenements e ON e.id = r.evenement_id AND e.workspace_id = r.workspace_id
                LEFT JOIN LATERAL (SELECT t.id_injection FROM envoi_rattachements t
                                   WHERE t.workspace_id = r.workspace_id AND t.evenement_id = e.id ORDER BY t.id DESC LIMIT 1) t ON true
                LEFT JOIN LATERAL (SELECT contact_id FROM envoi_reponses_classements
                                   WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste = 'fiche' ORDER BY id DESC LIMIT 1) f ON true
                LEFT JOIN LATERAL (SELECT geste, classement FROM envoi_reponses_classements
                                   WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste IN ('classement', 'annulation') ORDER BY id DESC LIMIT 1) c ON true
                LEFT JOIN LATERAL (SELECT classement FROM envoi_reponses_classements
                                   WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste = 'classement' AND auteur = 'classificateur' ORDER BY id DESC LIMIT 1) s ON true
                WHERE r.workspace_id = ? AND " . ValidationsExpediteur::SQL_REPONSE . "
                  AND ((e.id_injection IS NOT NULL AND e.id_injection::text IN (SELECT id_injection FROM inj))
                       OR (t.id_injection IS NOT NULL AND t.id_injection::text IN (SELECT id_injection FROM inj))
                       OR ({$parFiche}))
                ORDER BY r.recue_le DESC, r.id DESC LIMIT " . self::LIMITE;
        $sortie = [];
        foreach (DB::select($sql, [$ws, ...$params, $ws, ...$paramsFiche]) as $l) {
            $sortie[] = [
                'id' => (int) $l->id,
                'recue_le' => Carbon::parse((string) $l->recue_le)->utc()->toIso8601String(),
                'classement' => (string) $l->classement,
            ];
        }

        return $sortie;
    }

    /**
     * Condition SQL « inscription de cette personne » (contacts ET/OU personne), avec ses paramètres.
     *
     * @param  list<int>  $contacts
     * @param  list<int>  $personnes
     * @return array{0: string, 1: list<int>}
     */
    private static function population(string $alias, array $contacts, array $personnes): array
    {
        $morceaux = [];
        $params = [];
        if ($contacts !== []) {
            $morceaux[] = "{$alias}.contact_id IN (" . implode(',', array_fill(0, count($contacts), '?')) . ')';
            array_push($params, ...$contacts);
        }
        if ($personnes !== []) {
            $morceaux[] = "{$alias}.personne_id IN (" . implode(',', array_fill(0, count($personnes), '?')) . ')';
            array_push($params, ...$personnes);
        }

        return [implode(' OR ', $morceaux), $params];
    }

    private static function vrai(mixed $v): bool
    {
        return in_array($v, [true, 't', 'true', 1, '1'], true);
    }
}
