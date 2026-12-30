<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Les passages d'une campagne (sa famille), « combien de nouvelles entreprises » et son journal en phrases simples. LECTURE SEULE.
 * « Nouvelles » : celles que la préparation retiendrait aujourd'hui sur la cible de CETTE campagne, par la sélection réelle
 * (`SelectionDestinataires`), le même « déjà reçu » (`FiltresPreparation`) et la même exigence d'adresse vérifiée : aucune règle recopiée, rien n'est inscrit.
 */
final class SuiviFamille
{
    private const PASSAGES_MAX = 50;

    private const JOURNAL_MAX = 100;

    public function __construct(private readonly SelectionDestinataires $selection = new SelectionDestinataires, private readonly float $budgetSecondes = 8.0) {}

    /** @return list<array{id: string, nom: string, statut: string, cree_le: string, retenus: int, partis: int, courant: bool}> du premier au dernier */
    public function passages(string $ws, string $id): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): array {
            $lignes = DB::select(
                'SELECT m.id, m.nom, m.statut, m.cree_le FROM envoi_campagnes c JOIN envoi_campagnes m ON m.workspace_id = c.workspace_id
                    AND (m.id = COALESCE(c.famille_id, c.id) OR m.famille_id = COALESCE(c.famille_id, c.id))
                  WHERE c.workspace_id = ? AND c.id = ? ORDER BY m.cree_le DESC, (m.famille_id IS NULL), m.id LIMIT ?',
                [$ws, $id, self::PASSAGES_MAX],
            );
            $lignes = array_values(array_reverse($lignes));
            $lignes !== [] || throw CampagneRefusee::introuvable();
            $n = (new CompteursCampagne)->pourListe($ws, array_map(static fn (\stdClass $l): string => (string) $l->id, $lignes));

            return array_map(static fn (\stdClass $l): array => [
                'id' => (string) $l->id, 'nom' => (string) $l->nom, 'statut' => (string) $l->statut, 'cree_le' => self::date((string) $l->cree_le),
                'retenus' => (int) $n[(string) $l->id]['inscrits'], 'partis' => (int) $n[(string) $l->id]['touches'], 'courant' => (string) $l->id === $id,
            ], $lignes);
        });
    }

    /**
     * @return array{nombre: int, complet: bool, depuis: string} `complet` faux : le compte s'est arrêté à temps, il y en a au moins autant
     *
     * @throws SelectionRefusee la cible ne peut pas être lue
     */
    public function nouveaux(string $ws, string $id): array
    {
        $prep = WorkspaceContext::run($ws, fn () => DB::selectOne(
            'SELECT m.etat, m.cree_le, e.sujet, e.corps FROM envoi_campagnes c LEFT JOIN envoi_campagnes_materialisations m ON m.workspace_id = c.workspace_id AND m.campagne_id = c.id
                LEFT JOIN envoi_sequence_etapes e ON e.workspace_id = c.workspace_id AND e.sequence_id = c.sequence_id AND e.rang = 1
              WHERE c.workspace_id = ? AND c.id = ?',
            [$ws, $id],
        )) ?? throw CampagneRefusee::introuvable();
        if ($prep->etat !== 'terminee') {
            throw CampagneRefusee::preparationNonTerminee();
        }
        $message = Sequenceur::empreinteMessage((string) $prep->sujet, (string) $prep->corps); // la copie garde les messages : le même contrôle « déjà reçu » l'attend
        [$servies, $apres, $debut] = [[], 0, microtime(true)];
        do {
            $lot = $this->selection->lot($ws, $id, 'entreprises', $apres);
            $restants = $lot->destinataires === [] ? [] : FiltresPreparation::sansDejaRecus($ws, $message, $lot->destinataires);
            $servies += array_fill_keys(array_column($this->joignables($ws, $restants), 'empreinte'), true); // une adresse portée par deux fiches ne compte qu'une fois
            $apres = $lot->curseurSuivant;
        } while ($apres !== null && microtime(true) - $debut < $this->budgetSecondes);

        return ['nombre' => count($servies), 'complet' => $apres === null, 'depuis' => self::date((string) $prep->cree_le)];
    }

    /**
     * @param  list<Destinataire>  $destinataires
     * @return list<Destinataire> ceux dont une adresse est vérifiée
     */
    private function joignables(string $ws, array $destinataires): array
    {
        if ($destinataires === []) {
            return [];
        }

        return WorkspaceContext::run($ws, function () use ($ws, $destinataires): array {
            $refus = (new LecteurFicheDb)->sansVerification($ws, PremierJoignable::contacts($destinataires));

            return PremierJoignable::parmi($destinataires, static fn (array $essayes): array => array_intersect_key($refus, array_flip(array_column($essayes, 'contactId'))))[0];
        });
    }

    /** @return list<array{le: string, phrase: string}> le plus récent d'abord */
    public function journal(string $ws, string $id): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): array {
            DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $id)->exists() || throw CampagneRefusee::introuvable();
            $lignes = DB::table('envoi_campagnes_journal')->where('workspace_id', $ws)->where('campagne_id', $id)->orderByDesc('id')->limit(self::JOURNAL_MAX)->get(['transition', 'auteur', 'motif', 'cree_le']);
            $cible = CibleFigee::lire($ws, $id);
            $comptes = $lignes->pluck('auteur')->filter(static fn ($a): bool => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $a) === 1)->unique()->values()->all();
            $noms = $comptes === [] ? [] : DB::table('users')->whereIn('id', $comptes)->pluck('name', 'id')->all();
            $sortie = $lignes->map(static function (\stdClass $l) use ($noms): array {
                $auteur = (string) $l->auteur;
                $qui = $noms[$auteur] ?? (preg_match('/^[0-9a-f-]{36}$/i', $auteur) === 1 ? 'Un compte supprimé' : $auteur);

                return ['le' => self::date((string) $l->cree_le), 'phrase' => self::phrase((string) $l->transition, (string) $qui, (string) $l->motif)];
            })->all();
            if ($cible !== null) {
                $sortie[] = ['le' => $cible['cree_le'], 'phrase' => self::phraseCible($cible)];
            }
            usort($sortie, static fn (array $a, array $b): int => strtotime($b['le']) <=> strtotime($a['le']));

            return $sortie;
        });
    }

    private static function phrase(string $transition, string $qui, string $motif): string
    {
        $frein = FreinsCampagne::lire($motif);
        if ($frein !== null) {
            return $frein['message'];
        }

        return $qui . ' ' . match ($transition) {
            'brouillon>a_valider' => 'a demandé la validation.',
            'a_valider>brouillon' => 'a remis la campagne en brouillon.',
            'a_valider>programmee' => 'a validé la campagne.',
            'programmee>a_valider' => 'a annulé la validation.',
            'programmee>en_cours' => 'a lancé la campagne.',
            'en_cours>en_pause' => 'a mis la campagne en pause.',
            'en_pause>en_cours' => 'a repris la campagne.',
            'en_cours>terminee', 'en_pause>terminee' => 'a terminé la campagne.',
            default => 'a arrêté la campagne.',
        };
    }

    /** @param  array<string, mixed>  $c */
    private static function phraseCible(array $c): string
    {
        $quoi = ['audience' => 'le segment', 'liste' => 'la liste', 'etiquette' => 'l’étiquette', 'carnet' => 'la fiche', 'tous' => 'tout le carnet'][$c['type']] ?? 'le public';
        $taille = $c['membres'] === null ? '' : ', ' . $c['membres'] . ($c['membres'] > 1 ? ' lignes' : ' ligne');

        return 'Préparation commencée sur ' . $quoi . ' « ' . $c['nom'] . ' »' . $taille . '. Délai entre deux campagnes : ' . $c['delai_entreprise_jours']
            . ' jours par entreprise, ' . $c['delai_personne_jours'] . ' jours par personne.';
    }

    private static function date(string $brut): string
    {
        return (new \DateTimeImmutable($brut))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
