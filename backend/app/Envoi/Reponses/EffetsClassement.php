<?php

namespace App\Envoi\Reponses;

use App\Crm\Doublons\FusionFiches;
use App\Envoi\Imap\InscriptionsDuRetour;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ReportAbsence;
use Illuminate\Support\Facades\DB;

/**
 * RR-5A — effets d'un classement HUMAIN : arrêt de la séquence (par `Inscriptions::evenement`, jamais d'UPDATE direct)
 * puis tâche CRM (`activities`, `kind = 'task'`, tâche système `user_id NULL`). Ajout seul : rien n'est supprimé,
 * aucune opposition levée, aucune inscription rouverte. Rejouable (tâche en `insertOrIgnore` sur `external_ref`).
 * À appeler DANS la transaction du classement et sous le `WorkspaceContext` de l'espace. Ni adresse ni extrait écrits.
 *
 * « absence » : `ReportAbsence` (RR-4C) repousse de 7 jours la relance des inscriptions actives visées ; aucun arrêt, aucune tâche.
 */
/**
 * @phpstan-type LigneEffets object{id: int|string, evenement_id: int|string, empreinte_expediteur: string}
 */
final class EffetsClassement
{
    /** ESCALADE 3 : délai de la tâche « pas maintenant ». */
    public const JOURS_PAS_MAINTENANT = 90;

    private const FUSEAU = 'Europe/Paris';

    private const ARRETENT = ['interesse', 'question', 'pas_maintenant', 'refus'];

    public function __construct(private readonly ?Inscriptions $inscriptions = null) {}

    /**
     * @param  LigneEffets  $l  ligne de `ServiceReponses::BASE`
     * @return string|null titre de la tâche (créée ou déjà là), sinon null
     */
    public function appliquer(string $ws, object $l, string $classement, bool $creerTache): ?string
    {
        $ids = $this->inscriptionsVisees($ws, $l);
        if (in_array($classement, self::ARRETENT, true)) {
            $service = $this->inscriptions ?? new Inscriptions(new LecteurFicheDb);
            $maintenant = new \DateTimeImmutable('now');
            foreach ($ids as $id) {
                $service->evenement($ws, $id, Evenement::REPONSE, $maintenant);
            }
        }

        if ($classement === 'absence') {
            (new ReportAbsence)->reporter($ws, $ids, new \DateTimeImmutable('now'));
        }

        if ($classement === 'interesse') {
            // Avis aux responsables, APRÈS validation de la transaction du geste (RR-5B) ; l'auteur = dernier classement humain écrit.
            $auteur = DB::table('envoi_reponses_classements')->where('workspace_id', $ws)->where('reponse_id', $l->id)
                ->where('geste', 'classement')->where('auteur', 'humain')->orderByDesc('id')->value('auteur_id');
            AvisReponseInteressee::apres($ws, (int) $l->id, is_string($auteur) ? $auteur : null);
        }

        $tache = match ($classement) {
            'interesse' => $creerTache ? ['Rappeler : réponse intéressée', 'tache', 0] : null,
            'question' => $creerTache ? ['Répondre à la question reçue', 'tache', 0] : null,
            'pas_maintenant' => ['Recontacter (pas maintenant)', 'relance', self::JOURS_PAS_MAINTENANT],
            default => null,
        };
        if ($tache === null) {
            return null;
        }
        [$titre, $genre, $jours] = $tache;
        [$sujetType, $sujetId] = $this->sujet($ws, $l, $ids);
        $echeance = now()->setTimezone(self::FUSEAU)->startOfDay()->addDays($jours)->utc()->format('Y-m-d H:i:sP'); // avec décalage : la session SQL est en Europe/Paris

        DB::table('activities')->insertOrIgnore([
            'workspace_id' => $ws, 'user_id' => null, 'type' => 'task', 'kind' => 'task',
            'occurred_at' => now()->utc()->format('Y-m-d H:i:sP'), 'due_at' => $echeance, 'external_ref' => "envoi:reponse:{$l->id}:{$classement}",
            'subject_type' => $sujetType, 'subject_id' => $sujetId, 'title' => $titre, 'content' => null,
            'payload' => json_encode(['origine' => 'reponse', 'genre' => $genre, 'contexte' => 'Réponse n° ' . $l->id, 'reponse_id' => (int) $l->id], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return $titre;
    }

    /**
     * Inscriptions du retour (injection de l'événement, sinon rattachement), à défaut les inscriptions ACTIVES de l'espace
     * pour l'empreinte de l'expéditeur. `$activesSeulement` faux : tous statuts, car un STOP déjà posé a fermé l'inscription.
     *
     * @param  LigneEffets  $l
     * @return list<string>
     */
    private function inscriptionsVisees(string $ws, object $l, bool $activesSeulement = true): array
    {
        $injection = DB::table('envoi_evenements')->where('workspace_id', $ws)->where('id', $l->evenement_id)->value('id_injection')
            ?? DB::table('envoi_rattachements')->where('workspace_id', $ws)->where('evenement_id', $l->evenement_id)->orderByDesc('id')->value('id_injection');
        if (is_string($injection) && $injection !== '') {
            $ids = (new InscriptionsDuRetour)->pour($ws, $injection);
            if ($ids !== []) {
                return $ids;
            }
        }

        return array_values(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->when($activesSeulement, fn ($q) => $q->where('statut', 'active'))
            ->where('empreinte_adresse', $l->empreinte_expediteur)->orderBy('id')->pluck('id')->map(fn ($v): string => (string) $v)->all());
    }

    /**
     * Entreprises liées à la réponse, corbeille comprise : celle de la fiche (geste « fiche », la seule que l'écran nomme), sinon celles
     * des inscriptions visées. Une fiche fusionnée compte pour la fiche GARDÉE ; si celle-ci n'a pas de SIREN, celui de l'absorbée reste.
     *
     * @param  LigneEffets  $l
     * @return array<int, string> identifiant => SIREN, vide s'il manque
     */
    public function entreprises(string $ws, object $l): array
    {
        $fiche = DB::table('envoi_reponses_classements as g')
            ->join('contacts as c', fn ($j) => $j->on('c.id', '=', 'g.contact_id')->on('c.workspace_id', '=', 'g.workspace_id'))
            ->join('companies as o', fn ($j) => $j->on('o.id', '=', 'c.company_id')->on('o.workspace_id', '=', 'c.workspace_id'))
            ->where('g.workspace_id', $ws)->where('g.reponse_id', $l->id)->where('g.geste', 'fiche')->orderByDesc('g.id')->limit(1)->pluck('o.siren', 'o.id');
        $lignes = $fiche->isNotEmpty() ? $fiche : DB::table('envoi_inscriptions as i')
            ->join('companies as o', fn ($j) => $j->on('o.id', '=', 'i.entreprise_id')->on('o.workspace_id', '=', 'i.workspace_id'))
            ->where('i.workspace_id', $ws)->whereIn('i.id', $this->inscriptionsVisees($ws, $l, false))->distinct()->pluck('o.siren', 'o.id');

        $entreprises = [];
        foreach ($lignes as $id => $siren) {
            $garde = FusionFiches::gardeDe($ws, (int) $id)['garde'] ?? (int) $id;
            $sirenGarde = $garde === (int) $id ? $siren : FusionFiches::ancreDe($ws, $garde)['siren'];
            $entreprises[$garde] = trim((string) $sirenGarde) ?: (($entreprises[$garde] ?? '') ?: trim((string) $siren));
        }

        return $entreprises;
    }

    /**
     * Entreprise de la première inscription visée, sinon fiche liée (geste « fiche »), sinon aucun sujet. Après une fusion : la fiche
     * GARDÉE ; une personne restée sur la fiche absorbée (corbeille) laisse aussi la place à l'entreprise gardée.
     * Chaque jointure est filtrée par espace : l'entreprise ou la fiche d'un autre espace n'est jamais lue.
     *
     * @param  LigneEffets  $l
     * @param  list<string>  $ids
     * @return array{0: string|null, 1: int|null}
     */
    private function sujet(string $ws, object $l, array $ids): array
    {
        if ($ids !== []) {
            $entreprise = DB::table('envoi_inscriptions as i')
                ->join('companies as c', fn ($j) => $j->on('c.id', '=', 'i.entreprise_id')->on('c.workspace_id', '=', 'i.workspace_id'))
                ->where('i.workspace_id', $ws)->where('c.workspace_id', $ws)->whereIn('i.id', $ids)->orderBy('i.id')->value('c.id');
            if ($entreprise !== null) {
                return ['company', FusionFiches::gardeDe($ws, (int) $entreprise)['garde'] ?? (int) $entreprise];
            }
        }
        $contact = DB::table('envoi_reponses_classements as g')
            ->join('contacts as c', fn ($j) => $j->on('c.id', '=', 'g.contact_id')->on('c.workspace_id', '=', 'g.workspace_id'))
            ->where('g.workspace_id', $ws)->where('c.workspace_id', $ws)->where('g.reponse_id', $l->id)->where('g.geste', 'fiche')
            ->orderByDesc('g.id')->first(['c.id', 'c.company_id']);
        if ($contact === null) {
            return [null, null];
        }
        $garde = $contact->company_id === null ? null : FusionFiches::gardeDe($ws, (int) $contact->company_id);

        return $garde === null ? ['contact', (int) $contact->id] : ['company', $garde['garde']];
    }
}
