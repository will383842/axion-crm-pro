<?php

namespace App\Envoi\Imap;

use App\Envoi\Sequence\RegistreInjectionsSequence;
use App\Support\AuditLogger;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Inscriptions rattachées à l'injection d'un retour (exact : injection -> messages -> inscriptions). Aucune adresse lue. */
final class InscriptionsDuRetour
{
    /** Réponses remontées au plus dans une conversation. Au-delà, ou en boucle : {@see ConversationCoupee}, jamais « aucune inscription » (un refus s'y perdrait) ; seul {@see self::aOpposer()} rend ce qu'il a trouvé. */
    public const CHAINE_MAX = 200;

    /**
     * C1-2 — lecture des DEUX formes d'identifiant pendant la transition (cahier C1, §1.5). Un identifiant rattache les
     * messages où : (1) `id_injection` le porte (nouvelle forme, ou VERP Kumo ancien) ; (2) `id_injection_serveur` le porte ;
     * (3) s'il s'agit d'un UUID du registre local dont la clé est `seq-<inscription>-<étape>` : le message de cette
     * inscription et de cette étape (ancienne forme : le serveur seul était écrit dans `envoi_messages`).
     * Branches 2 et 3 à retirer dans un lot ultérieur, pas ici. Filtre d'espace explicite (la RLS est contournée en propriétaire).
     *
     * Un message parti en RÉPONSE à la personne (clé `reponse-<N>-…`) n'a pas d'inscription : on remonte au message auquel la réponse N
     * répondait, jusqu'à la séquence. Sans cela, un refus de la première adresse serait oublié au deuxième échange.
     *
     * @return list<string>
     *
     * @throws ConversationCoupee
     */
    public function pour(string $workspaceId, string $id): array
    {
        return $this->de($workspaceId, $this->entieres($workspaceId, [$id])[$id]['origine']);
    }

    /**
     * `pour`, sans échouer : conversation coupée, les inscriptions de l'adresse qui a écrit, et le cas est journalisé. Pour arrêter ou repousser des relances, jamais pour permettre d'écrire.
     *
     * @return list<string>
     */
    public function pourOuAdresse(string $workspaceId, string $id, string $adresse, string $motif): array
    {
        try {
            return $this->pour($workspaceId, $id);
        } catch (ConversationCoupee) {
            self::noterCoupure($workspaceId, $id, $motif);

            return array_values(DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)->where('empreinte_adresse', ListeSuppression::empreinte($adresse))->orderBy('id')->pluck('id')->map(static fn ($v): string => (string) $v)->all());
        }
    }

    /** Ni adresse ni empreinte : l'injection et le nombre d'adresses suffisent à retrouver le cas. */
    public static function noterCoupure(string $workspaceId, string $id, string $motif, int $opposees = 0): void
    {
        Log::warning('envoi.conversation_coupee : trop longue ou en boucle, son origine est inconnue.', ['workspace_id' => $workspaceId, 'id_injection' => $id, 'motif' => $motif]);
        AuditLogger::log('envoi.conversation_coupee', ['workspace_id' => $workspaceId, 'resource_type' => 'envoi_injection', 'resource_id' => $id, 'motif' => $motif, 'adresses_opposees' => $opposees]);
    }

    /**
     * Toutes les réponses reçues avant celle-ci dans la conversation, de la plus récente à la première, rattachements à la main compris.
     *
     * @return list<int>
     *
     * @throws ConversationCoupee
     */
    public function maillons(string $workspaceId, string $id): array
    {
        return $this->entieres($workspaceId, [$id])[$id]['reponses'];
    }

    /**
     * Ce qu'un refus reçu en réponse à cette injection ferme, en plus de qui l'a écrit : les inscriptions d'origine et toutes les adresses de la
     * conversation. S'arrête à un message rattaché À LA MAIN : au-delà, c'est peut-être une autre personne, qui n'a rien refusé.
     * Conversation coupée : n'échoue pas (le refus serait perdu). `adresses` porte celles des réponses déjà remontées, `inscriptions` est vide ; l'appelant journalise.
     *
     * @return array{inscriptions: list<string>, adresses: list<string>, suite: bool, coupee: bool} `suite` : ce message répond à l'une de NOS réponses
     */
    public function aOpposer(string $workspaceId, string $id): array
    {
        ['origine' => $origine, 'reponses' => $reponses, 'coupee' => $coupee] = $this->remonter($workspaceId, [$id], parRattachement: false)[$id];
        $inscriptions = $coupee ? [] : $this->de($workspaceId, $origine);
        $adresses = DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)->whereIn('id', $inscriptions)->pluck('empreinte_adresse')->all();
        foreach (DB::table('envoi_reponses as r')->join('envoi_evenements as e', fn ($j) => $j->on('e.id', '=', 'r.evenement_id')->on('e.workspace_id', '=', 'r.workspace_id'))
            ->where('r.workspace_id', $workspaceId)->whereIn('r.id', $reponses)->get(['e.empreinte_expediteur', 'e.empreinte_destinataire']) as $e) {
            array_push($adresses, $e->empreinte_expediteur, $e->empreinte_destinataire);
        }
        $adresses = array_values(array_unique(array_filter(array_map(static fn (mixed $a): string => trim((string) $a), $adresses))));

        return ['inscriptions' => $inscriptions, 'adresses' => $adresses, 'suite' => $reponses !== [], 'coupee' => $coupee];
    }

    /** @return list<string> */
    private function de(string $workspaceId, string $id): array
    {
        $cle = null;
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1) {
            $nomCle = DB::table('envoi_injections_locales')->where('workspace_id', $workspaceId)->where('id_injection', strtolower($id))->value('cle_idempotence');
            $cle = is_string($nomCle) ? RegistreInjectionsSequence::inscriptionDeCle($nomCle) : null;
        }

        $ids = DB::table('envoi_messages')->where('workspace_id', $workspaceId)
            ->where(function ($q) use ($id, $cle): void {
                $q->where('id_injection', $id)->orWhere('id_injection_serveur', $id);
                if ($cle !== null) {
                    $q->orWhere(fn ($r) => $r->where('inscription_id', $cle[0])->where('etape', $cle[1]));
                }
            })
            ->orderBy('inscription_id')->distinct()->pluck('inscription_id')->map(fn ($v): string => (string) $v)->all();

        return array_values($ids);
    }

    /**
     * `pour`, pour plusieurs identifiants du registre (des UUID en minuscules) en quatre requêtes. Mêmes branches.
     *
     * @param  list<string>  $ids
     * @return array<string, list<string>> identifiant => inscriptions, absent s'il n'en a pas
     *
     * @throws ConversationCoupee
     */
    public function pourLot(string $workspaceId, array $ids): array
    {
        $origines = array_column($this->entieres($workspaceId, $ids), 'origine');
        $origines = $ids === [] ? [] : array_combine($ids, $origines);
        $demandes = $ids;
        $ids = array_values(array_unique($origines));
        $noms = DB::table('envoi_injections_locales')->where('workspace_id', $workspaceId)->whereIn('id_injection', $ids)->pluck('cle_idempotence', 'id_injection');
        $cles = array_map(static fn (string $id): array => RegistreInjectionsSequence::inscriptionDeCle((string) ($noms[$id] ?? '')) ?? ['NULL', 'NULL'], $ids);
        $sortie = [];
        foreach (DB::select(
            'SELECT DISTINCT v.id, m.inscription_id FROM unnest(?::text[], ?::uuid[], ?::int[]) AS v(id, inscription, etape)
               JOIN envoi_messages m ON m.workspace_id = ?
                AND (m.id_injection = v.id OR m.id_injection_serveur = v.id OR (m.inscription_id = v.inscription AND m.etape = v.etape))
              ORDER BY v.id, m.inscription_id',
            ['{' . implode(',', $ids) . '}', '{' . implode(',', array_column($cles, 0)) . '}', '{' . implode(',', array_column($cles, 1)) . '}', $workspaceId],
        ) as $m) {
            $sortie[(string) $m->id][] = (string) $m->inscription_id;
        }

        return array_filter(array_combine($demandes, array_map(static fn (string $id): array => $sortie[$origines[$id]] ?? [], $demandes)));
    }

    /**
     * `remonter`, ou rien : une seule chaîne coupée fait échouer le tout.
     *
     * @param  list<string>  $ids
     * @return array<string, array{origine: string, reponses: list<int>, coupee: bool}>
     *
     * @throws ConversationCoupee
     */
    private function entieres(string $workspaceId, array $ids): array
    {
        $chaines = $this->remonter($workspaceId, $ids);

        return in_array(true, array_column($chaines, 'coupee'), true) ? throw new ConversationCoupee : $chaines;
    }

    /**
     * L'injection de séquence dont chacune est la suite, elle-même si elle n'est pas une réponse, et les réponses reçues en chemin. UNE requête pour
     * toutes les chaînes : chaque maillon n'est lu qu'une fois, même partagé.
     *
     * @param  list<string>  $ids
     * @param  bool  $parRattachement  passe aussi par les rattachements faits à la main ; sinon, la chaîne finit là, sans origine
     * @return array<string, array{origine: string, reponses: list<int>, coupee: bool}> par identifiant demandé ; `coupee` : trop longue ou en boucle, `origine` ne dit alors rien
     */
    private function remonter(string $workspaceId, array $ids, bool $parRattachement = true): array
    {
        $uuids = array_values(array_unique(array_filter($ids, static fn (string $i): bool => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $i) === 1)));
        $avant = $parRattachement ? 'COALESCE(e.id_injection, (SELECT t.id_injection FROM envoi_rattachements t WHERE t.workspace_id = e.workspace_id AND t.evenement_id = e.id ORDER BY t.id DESC LIMIT 1))' : 'e.id_injection';
        // Un maillon : notre message, la réponse à laquelle il répondait, et le message auquel elle répondait (null : fin de la chaîne). Des sous-requêtes et non
        // une jointure (dont la RLS fausse l'estimation), et `OFFSET 0` pour comparer une colonne et non un `substring`, que la RLS interdit à l'index : chaque
        // lecture part d'une clé primaire. Sinon, toutes les réponses de la base sont relues à chaque maillon.
        $maillon = static fn (string $injection): string => "(SELECT l.id_injection AS injection, n.reponse, (SELECT {$avant} FROM envoi_evenements e
                WHERE e.workspace_id = :ws AND e.id = (SELECT r.evenement_id FROM envoi_reponses r WHERE r.workspace_id = :ws AND r.id = n.reponse)) AS avant
            FROM envoi_injections_locales l CROSS JOIN LATERAL (SELECT substring(l.cle_idempotence FROM '^reponse-([0-9]{1,18})-')::bigint AS reponse OFFSET 0) n
            WHERE l.workspace_id = :ws AND l.id_injection = {$injection} AND n.reponse IS NOT NULL LIMIT 1) m";
        $maillons = []; // injection => [réponse, injection d'avant]
        // `UNION` écarte un maillon déjà lu : une boucle s'arrête. La limite couvre CHAINE_MAX + 1 niveaux de toutes les chaînes, lues niveau par niveau.
        foreach ($uuids === [] ? [] : DB::select('WITH RECURSIVE chaine AS (
                SELECT m.* FROM unnest(CAST(:ids AS uuid[])) AS d(id) CROSS JOIN LATERAL ' . $maillon('d.id') . '
                UNION SELECT m.* FROM chaine c CROSS JOIN LATERAL ' . $maillon('c.avant') . '
            ) SELECT injection, reponse, avant FROM chaine LIMIT :max', ['ws' => $workspaceId, 'ids' => '{' . implode(',', $uuids) . '}', 'max' => count($uuids) * (self::CHAINE_MAX + 1)]) as $m) {
            $maillons[(string) $m->injection] = [(int) $m->reponse, (string) $m->avant];
        }
        $chaines = [];
        foreach ($ids as $id) {
            [$origine, $vus] = [$id, []];
            while (($m = $maillons[strtolower($origine)] ?? null) !== null && count($vus) < self::CHAINE_MAX && ! isset($vus[strtolower($origine)])) {
                $vus[strtolower($origine)] = $m[0];
                $origine = $m[1];
            }
            $chaines[$id] = ['origine' => $origine, 'reponses' => array_values($vus), 'coupee' => $m !== null];
        }

        return $chaines;
    }
}
