<?php

namespace App\Envoi\Imap;

use App\Envoi\Sequence\RegistreInjectionsSequence;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Inscriptions rattachées à l'injection d'un retour (exact : injection -> messages -> inscriptions). Aucune adresse lue. */
final class InscriptionsDuRetour
{
    /** Réponses remontées au plus dans une conversation. Au-delà, ou en boucle : exception, jamais « aucune inscription » (un refus s'y perdrait). */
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
     */
    public function pour(string $workspaceId, string $id): array
    {
        return $this->de($workspaceId, $this->remonter($workspaceId, [$id])[$id]['origine']);
    }

    /**
     * Toutes les réponses reçues avant celle-ci dans la conversation, de la plus récente à la première, rattachements à la main compris.
     *
     * @return list<int>
     */
    public function maillons(string $workspaceId, string $id): array
    {
        return $this->remonter($workspaceId, [$id])[$id]['reponses'];
    }

    /**
     * Ce qu'un refus reçu en réponse à cette injection ferme, en plus de qui l'a écrit : les inscriptions d'origine et toutes les adresses de la
     * conversation. S'arrête à un message rattaché À LA MAIN : au-delà, c'est peut-être une autre personne, qui n'a rien refusé.
     *
     * @return array{inscriptions: list<string>, adresses: list<string>, suite: bool} `suite` : ce message répond à l'une de NOS réponses
     */
    public function aOpposer(string $workspaceId, string $id): array
    {
        ['origine' => $origine, 'reponses' => $reponses] = $this->remonter($workspaceId, [$id], parRattachement: false)[$id];
        $inscriptions = $this->de($workspaceId, $origine);
        $adresses = DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)->whereIn('id', $inscriptions)->pluck('empreinte_adresse')->all();
        foreach (DB::table('envoi_reponses as r')->join('envoi_evenements as e', fn ($j) => $j->on('e.id', '=', 'r.evenement_id')->on('e.workspace_id', '=', 'r.workspace_id'))
            ->where('r.workspace_id', $workspaceId)->whereIn('r.id', $reponses)->get(['e.empreinte_expediteur', 'e.empreinte_destinataire']) as $e) {
            array_push($adresses, $e->empreinte_expediteur, $e->empreinte_destinataire);
        }

        return ['inscriptions' => $inscriptions, 'adresses' => array_values(array_unique(array_filter(array_map(static fn (mixed $a): string => trim((string) $a), $adresses)))), 'suite' => $reponses !== []];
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
     * `pour`, pour plusieurs identifiants du registre (des UUID en minuscules) en trois requêtes, plus deux par échange remonté. Mêmes branches.
     *
     * @param  list<string>  $ids
     * @return array<string, list<string>> identifiant => inscriptions, absent s'il n'en a pas
     */
    public function pourLot(string $workspaceId, array $ids): array
    {
        $origines = array_column($this->remonter($workspaceId, $ids), 'origine');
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
     * L'injection de séquence dont chacune est la suite, elle-même si elle n'est pas une réponse, et les réponses reçues en chemin. Toutes les
     * chaînes avancent ensemble.
     *
     * @param  list<string>  $ids
     * @param  bool  $parRattachement  passe aussi par les rattachements faits à la main ; sinon, la chaîne finit là, sans origine
     * @return array<string, array{origine: string, reponses: list<int>}> par identifiant demandé
     */
    private function remonter(string $workspaceId, array $ids, bool $parRattachement = true): array
    {
        $origines = array_combine($ids, $ids);
        $chemin = array_fill_keys($ids, []);
        for ($n = 0; ; $n++) {
            $uuids = array_values(array_unique(array_filter($origines, static fn (string $i): bool => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $i) === 1)));
            $reponses = []; // injection => réponse à laquelle ce message répondait
            foreach ($uuids === [] ? [] : DB::table('envoi_injections_locales')->where('workspace_id', $workspaceId)->whereIn('id_injection', $uuids)->pluck('cle_idempotence', 'id_injection') as $injection => $cle) {
                if (preg_match('/^reponse-(\d+)-/', (string) $cle, $m) === 1) {
                    $reponses[(string) $injection] = (int) $m[1];
                }
            }
            if ($reponses === []) {
                return array_combine($ids, array_map(static fn (string $i): array => ['origine' => $origines[$i], 'reponses' => $chemin[$i]], $ids));
            }
            if ($n >= self::CHAINE_MAX) {
                throw new RuntimeException('Conversation trop longue ou en boucle : origine introuvable.');
            }
            $avant = DB::table('envoi_reponses as r')->join('envoi_evenements as e', fn ($j) => $j->on('e.id', '=', 'r.evenement_id')->on('e.workspace_id', '=', 'r.workspace_id'))
                ->where('r.workspace_id', $workspaceId)->whereIn('r.id', array_values($reponses))
                ->selectRaw($parRattachement ? 'r.id, COALESCE(e.id_injection, (SELECT t.id_injection FROM envoi_rattachements t WHERE t.workspace_id = e.workspace_id AND t.evenement_id = e.id ORDER BY t.id DESC LIMIT 1)) AS injection'
                    : 'r.id, e.id_injection AS injection')->pluck('injection', 'id');
            foreach ($origines as $demande => $i) {
                $reponse = $reponses[strtolower($i)] ?? null;
                if ($reponse !== null) {
                    $chemin[$demande][] = $reponse;
                    $origines[$demande] = (string) ($avant[$reponse] ?? ''); // réponse sans message d'origine : fin de la chaîne
                }
            }
        }
    }
}
