<?php

namespace App\Crm\Fiche;

use App\Envoi\Reponses\ValidationsExpediteur;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lot 3 F3 — chronologie unifiée d'UNE personne (clé `person_key`), paginée par curseur, en lecture seule.
 *
 * Ordre total : (instant, genre/univers, id) décroissant. L'instant est comparé en microsecondes depuis l'époque
 * (jamais la chaîne : D29-008). Une requête par source et par page, fusion en mémoire sur au plus `par_page + 1` lignes
 * chacune. Aucun texte ne sort : ni corps, ni objet, ni extrait, ni compte rendu, ni note (champs chiffrés non sélectionnés) ;
 * le texte passera par `LectureTexte` (F4). Le vivier n'est lu que si l'appelant en donne l'identifiant (appartenance vérifiée avant).
 */
final class ChronologieContact
{
    public const PAR_PAGE_MAX = 100;

    /**
     * @return array{data: list<array<string, mixed>>, suivant: string|null}
     *
     * @throws InvalidArgumentException curseur illisible
     */
    public function page(?string $business, ?string $vivier, string $personKey, ?string $avant, int $parPage): array
    {
        $curseur = $avant === null ? null : self::decoder($avant);
        $parPage = max(1, min(self::PAR_PAGE_MAX, $parPage));
        // Personne mise à l'écart ou dont l'effacement est demandé (dans l'un des espaces lus) : fil VIDÉ, jamais un 404/403
        // qui révélerait l'état (même réponse qu'une personne sans historique). Rien n'est supprimé.
        foreach (array_filter([$business, $vivier]) as $espace) {
            if (WorkspaceContext::run($espace, fn (): bool => $this->ecartee($espace, $personKey))) {
                return ['data' => [], 'suivant' => null];
            }
        }
        $lignes = $business === null ? [] : WorkspaceContext::run($business, fn (): array => $this->business($business, $personKey, $curseur, $parPage + 1));
        if ($vivier !== null) {
            $lignes = array_merge($lignes, WorkspaceContext::run($vivier, fn (): array => $this->activites($vivier, 'vivier', $personKey, [], $curseur, $parPage + 1)));
        }
        // Même ordre que le SQL : instant, puis « genre/univers » et id comparés en octets (collation C), tous décroissants.
        usort($lignes, static fn (array $a, array $b): int => ($b['t'] <=> $a['t']) ?: (strcmp($b['ordre'], $a['ordre']) ?: strcmp($b['k'], $a['k'])));
        $suite = count($lignes) > $parPage;
        $lignes = array_slice($lignes, 0, $parPage);
        $dernier = $lignes === [] ? null : $lignes[array_key_last($lignes)];

        return [
            'data' => array_map(static fn (array $l): array => $l['entree'], $lignes),
            'suivant' => $suite && $dernier !== null ? self::encoder([$dernier['t'], $dernier['ordre'], $dernier['k']]) : null,
        ];
    }

    private function ecartee(string $ws, string $personKey): bool
    {
        return DB::selectOne("SELECT 1 AS x FROM contacts WHERE workspace_id = ? AND person_key = ? AND metadata ?? 'mis_a_l_ecart_le' LIMIT 1", [$ws, $personKey]) !== null;
    }

    /**
     * @param  array{0: int, 1: string, 2: int|string}|null  $curseur
     * @return list<array<string, mixed>>
     */
    private function business(string $ws, string $personKey, ?array $curseur, int $limite): array
    {
        // Les contacts retirés (corbeille) restent dans le fil : leur historique ne disparaît pas, mais les lignes qui
        // les concernent portent `contact_retire` (lecture consciente de `deleted_at`, utilisée pour ce drapeau).
        $fiches = DB::table('contacts')->where('workspace_id', $ws)->where('person_key', $personKey)->select(['id', 'deleted_at'])->get();
        $contacts = array_values($fiches->map(fn ($c): int => (int) $c->id)->all());
        $retires = array_values($fiches->filter(fn ($c): bool => $c->deleted_at !== null)->map(fn ($c): int => (int) $c->id)->all());
        $personnes = array_values(DB::table('personnes')->where('workspace_id', $ws)->where('person_key', $personKey)->pluck('id')->map(fn ($v): int => (int) $v)->all());
        $lignes = $this->activites($ws, 'business', $personKey, $contacts, $curseur, $limite, $retires);
        if ($contacts === [] && $personnes === []) {
            return $lignes;
        }
        $morceaux = [];
        $params = [];
        if ($contacts !== []) {
            $morceaux[] = 'i.contact_id IN (' . implode(',', array_fill(0, count($contacts), '?')) . ')';
            array_push($params, ...$contacts);
        }
        if ($personnes !== []) {
            $morceaux[] = 'i.personne_id IN (' . implode(',', array_fill(0, count($personnes), '?')) . ')';
            array_push($params, ...$personnes);
        }
        $pop = implode(' OR ', $morceaux);
        $parFiche = $contacts === [] ? 'false' : 'f.contact_id IN (' . implode(',', array_fill(0, count($contacts), '?')) . ')';

        $envois = "SELECT 'envoi' AS genre, CASE WHEN m.id IS NOT NULL THEN 'm-' || m.id::text ELSE 'i-' || i.id::text END AS k, COALESCE(m.maj_le, i.arretee_le, i.inscrite_le) AS quand,
                CASE WHEN m.statut = 'envoye' THEN 'parti' WHEN m.statut = 'refuse' THEN 'refuse' WHEN i.statut <> 'active' THEN 'annule' ELSE 'en_file' END AS etat,
                COALESCE(ca.nom, sq.nom) AS titre, COALESCE(ca.nom, sq.nom) AS campagne, NULL::bigint AS reponse_id, false AS texte, {$this->retire('i.contact_id', $retires)} AS retire
            FROM envoi_inscriptions i
            LEFT JOIN envoi_sequences sq ON sq.workspace_id = i.workspace_id AND sq.id = i.sequence_id
            LEFT JOIN envoi_campagnes ca ON ca.workspace_id = i.workspace_id AND ca.id = sq.campagne_id
            LEFT JOIN envoi_messages m ON m.workspace_id = i.workspace_id AND m.inscription_id = i.id
            WHERE i.workspace_id = ? AND ({$pop})";
        $evenements = "SELECT CASE WHEN x.evenement = 'rebond_dur' THEN 'rebond' ELSE 'opposition' END AS genre, x.id::text AS k, x.recu_le AS quand,
                x.evenement AS etat, x.evenement AS titre, NULL::text AS campagne, NULL::bigint AS reponse_id, false AS texte, {$this->retire('i.contact_id', $retires)} AS retire
            FROM envoi_inscriptions_evenements x
            JOIN envoi_inscriptions i ON i.workspace_id = x.workspace_id AND i.id = x.inscription_id
            WHERE x.workspace_id = ? AND x.evenement <> 'reponse' AND ({$pop})";
        $reponses = "WITH inj AS (SELECT DISTINCT m.id_injection FROM envoi_messages m
                    JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
                    WHERE m.workspace_id = ? AND m.id_injection IS NOT NULL AND ({$pop}))
            SELECT 'reponse' AS genre, r.id::text AS k, r.recue_le AS quand,
                CASE WHEN c.geste = 'annulation' THEN COALESCE(s.classement, 'a_rattacher') ELSE COALESCE(c.classement, 'a_rattacher') END AS etat,
                'Réponse' AS titre, NULL::text AS campagne, r.id AS reponse_id,
                (r.extrait_chiffre IS NOT NULL AND (r.conserver_jusqu_au IS NULL OR r.conserver_jusqu_au >= current_date)) AS texte,
                {$this->retire('f.contact_id', $retires)} AS retire
            FROM envoi_reponses r
            JOIN envoi_evenements e ON e.id = r.evenement_id AND e.workspace_id = r.workspace_id
            LEFT JOIN LATERAL (SELECT t.id_injection FROM envoi_rattachements t WHERE t.workspace_id = r.workspace_id AND t.evenement_id = e.id ORDER BY t.id DESC LIMIT 1) t ON true
            LEFT JOIN LATERAL (SELECT contact_id FROM envoi_reponses_classements WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste = 'fiche' ORDER BY id DESC LIMIT 1) f ON true
            LEFT JOIN LATERAL (SELECT geste, classement FROM envoi_reponses_classements WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste IN ('classement', 'annulation') ORDER BY id DESC LIMIT 1) c ON true
            LEFT JOIN LATERAL (SELECT classement FROM envoi_reponses_classements WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste = 'classement' AND auteur = 'classificateur' ORDER BY id DESC LIMIT 1) s ON true
            WHERE r.workspace_id = ? AND " . ValidationsExpediteur::SQL_REPONSE . "
              AND ((e.id_injection IS NOT NULL AND e.id_injection::text IN (SELECT id_injection FROM inj))
                   OR (t.id_injection IS NOT NULL AND t.id_injection::text IN (SELECT id_injection FROM inj))
                   OR ({$parFiche}))";

        return array_merge(
            $lignes,
            $this->lire($envois, [$ws, ...$params], 'business', $curseur, $limite),
            $this->lire($evenements, [$ws, ...$params], 'business', $curseur, $limite),
            $this->lire($reponses, [$ws, ...$params, $ws, ...$contacts], 'business', $curseur, $limite),
        );
    }

    /**
     * Appels, notes, tâches et changements d'état de la personne (clé, ou contact de même clé pour le business).
     *
     * @param  list<int>  $contacts
     * @param  array{0: int, 1: string, 2: int|string}|null  $curseur
     * @param  list<int>  $retires  contacts à la corbeille (drapeau `contact_retire`)
     * @return list<array<string, mixed>>
     */
    private function activites(string $ws, string $univers, string $personKey, array $contacts, ?array $curseur, int $limite, array $retires = []): array
    {
        $cible = 'a.person_key = ?';
        $params = [$ws, $personKey];
        if ($contacts !== []) {
            $cible .= ' OR a.contact_id IN (' . implode(',', array_fill(0, count($contacts), '?')) . ')';
            array_push($params, ...$contacts);
        }
        $sql = "SELECT CASE a.kind WHEN 'call' THEN 'appel' WHEN 'note' THEN 'note' WHEN 'task' THEN 'tache' ELSE 'etat' END AS genre,
                a.id::text AS k, COALESCE(CASE WHEN a.kind = 'task' THEN a.due_at END, a.occurred_at, a.created_at) AS quand,
                CASE WHEN a.kind = 'task' THEN CASE WHEN a.done_at IS NULL THEN 'a_faire' ELSE 'fait' END END AS etat,
                CASE a.kind WHEN 'call' THEN 'Appel' WHEN 'note' THEN 'Note' ELSE a.title END AS titre,
                NULL::text AS campagne, NULL::bigint AS reponse_id,
                (a.kind IN ('call', 'note') AND COALESCE(a.content, '') <> '') AS texte,
                {$this->retire('a.contact_id', $retires)} AS retire
            FROM activities a
            WHERE a.workspace_id = ? AND a.kind IN ('call', 'note', 'task', 'stage_changed', 'contact_pris') AND a.payload ->> 'annule_le' IS NULL AND ({$cible})";

        return $this->lire($sql, $params, $univers, $curseur, $limite);
    }

    /**
     * @param  array{0: int, 1: string, 2: int|string}|null  $curseur
     * @param  list<mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function lire(string $source, array $params, string $univers, ?array $curseur, int $limite): array
    {
        $apres = '';
        if ($curseur !== null) {
            // Strictement après le curseur dans l'ordre (instant, genre/univers, id) ; id comparé en texte « C » des deux côtés.
            $apres = ' WHERE q.t < ? OR (q.t = ? AND (q.ordre < ? COLLATE "C" OR (q.ordre = ? AND q.k::text COLLATE "C" < ? COLLATE "C")))';
            array_push($params, $curseur[0], $curseur[0], $curseur[1], $curseur[1], (string) $curseur[2]);
        }
        $sql = "SELECT * FROM (SELECT g.*, (extract(epoch FROM g.quand) * 1000000)::bigint AS t, (g.genre || '/{$univers}') COLLATE \"C\" AS ordre
                FROM ({$source}) g) q{$apres} ORDER BY q.t DESC, q.ordre DESC, q.k COLLATE \"C\" DESC LIMIT " . (int) $limite;
        $sortie = [];
        foreach (DB::select($sql, $params) as $l) {
            $entree = array_filter([
                'id' => (string) $l->k,
                'genre' => (string) $l->genre,
                'univers' => $univers,
                'le' => Carbon::createFromTimestampUTC(intdiv((int) $l->t, 1_000_000))->format('Y-m-d\TH:i:s\Z'),
                'titre' => $l->titre,
                'etat' => $l->etat,
                'campagne' => $l->campagne,
                'reponse_id' => $l->reponse_id === null ? null : (int) $l->reponse_id,
            ], static fn ($v): bool => $v !== null);
            $entree['texte_disponible'] = in_array($l->texte, [true, 't', 'true', 1, '1'], true);
            $entree['contact_retire'] = in_array($l->retire, [true, 't', 'true', 1, '1'], true);
            $sortie[] = ['t' => (int) $l->t, 'ordre' => (string) $l->ordre, 'k' => (string) $l->k, 'entree' => $entree];
        }

        return $sortie;
    }

    /**
     * Fragment SQL « cette colonne désigne un contact à la corbeille » (entiers seulement : aucune valeur externe).
     *
     * @param  list<int>  $retires
     */
    private function retire(string $colonne, array $retires): string
    {
        return $retires === [] ? 'false' : "COALESCE({$colonne} IN (" . implode(',', array_map('intval', $retires)) . '), false)';
    }

    /** @param  array{0: int, 1: string, 2: string}  $cle */
    private static function encoder(array $cle): string
    {
        return rtrim(strtr(base64_encode(json_encode($cle, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{0: int, 1: string, 2: string} */
    private static function decoder(string $avant): array
    {
        $j = json_decode((string) base64_decode(strtr($avant, '-_', '+/'), true), true);
        if (! is_array($j) || count($j) !== 3 || ! is_int($j[0] ?? null) || ! is_string($j[1] ?? null) || ! is_string($j[2] ?? null)
            || preg_match('#^[a-z]+/(business|vivier)$#', $j[1]) !== 1 || preg_match('/^([mi]-)?[0-9a-f-]{1,40}$/', $j[2]) !== 1) {
            throw new InvalidArgumentException('Curseur illisible.');
        }

        return [$j[0], $j[1], $j[2]];
    }
}
