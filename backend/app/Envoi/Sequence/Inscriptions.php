<?php

namespace App\Envoi\Sequence;

use App\Support\ListeSuppression;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Inscription (version FIGÉE du message) et arrêts. N'efface jamais rien : une inscription arrêtée reste en base. */
final class Inscriptions
{
    public function __construct(private readonly LecteurFiche $fiches) {}

    /** @return string identifiant de l'inscription (existante si déjà inscrite) */
    public function inscrire(string $ws, string $sequenceId, int $contactId, DateTimeImmutable $maintenant): string
    {
        $seq = DB::table('envoi_sequences')->where('workspace_id', $ws)->where('id', $sequenceId)->first();
        if ($seq === null) {
            throw new InvalidArgumentException('Séquence inconnue dans cet espace.');
        }
        $etapes = DB::table('envoi_sequence_etapes')->where('workspace_id', $ws)->where('sequence_id', $sequenceId)
            ->orderBy('rang')->get(['rang', 'delai_jours_ouvres', 'sujet', 'corps']);
        $n = $etapes->count();
        if ($n < 1 || $n > 3) {
            throw new InvalidArgumentException('Une séquence compte de 1 à 3 étapes.');
        }
        $fiche = $this->fiches->lire($ws, $contactId) ?? throw new InvalidArgumentException('Fiche introuvable ou sans adresse.');

        $figee = [
            'fenetre' => ['debut' => (int) $seq->fenetre_debut, 'fin' => (int) $seq->fenetre_fin],
            'etapes' => $etapes->map(fn ($e): array => [
                'rang' => (int) $e->rang, 'delai_jours_ouvres' => (int) $e->delai_jours_ouvres,
                'sujet' => (string) $e->sujet, 'corps' => (string) $e->corps,
            ])->all(),
        ];
        $fenetre = new FenetreHoraire((int) $seq->fenetre_debut, (int) $seq->fenetre_fin);
        $premier = $figee['etapes'][0]['delai_jours_ouvres'];

        DB::table('envoi_inscriptions')->insertOrIgnore([
            'workspace_id' => $ws, 'sequence_id' => $sequenceId, 'contact_id' => $contactId,
            'entreprise_id' => $fiche->entrepriseId,
            'empreinte_adresse' => ListeSuppression::empreinte($fiche->email),
            'prochaine_echeance' => $fenetre->echeance($maintenant, $premier)->format('c'),
            'version_figee' => json_encode($figee, JSON_THROW_ON_ERROR),
        ]);

        $id = DB::table('envoi_inscriptions')->where('workspace_id', $ws)
            ->where('sequence_id', $sequenceId)->where('contact_id', $contactId)->value('id');
        if ($id === null) { // ligne ignorée par l'index « une inscription active par adresse » (P2-B)
            throw new InvalidArgumentException('Adresse déjà inscrite à une séquence active dans cet espace.');
        }

        return (string) $id;
    }

    /** Arrêt de l'inscription (+ de toute l'adresse pour stop/opposition/rebond dur, + de toute l'entreprise pour réponse/opposition). Retourne le nombre d'inscriptions arrêtées. */
    public function evenement(string $ws, string $inscriptionId, string $evenement, DateTimeImmutable $maintenant): int
    {
        if (! in_array($evenement, Evenement::TOUS, true)) {
            throw new InvalidArgumentException("Événement inconnu : {$evenement}.");
        }

        return DB::transaction(function () use ($ws, $inscriptionId, $evenement, $maintenant): int {
            $ins = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $inscriptionId)->lockForUpdate()->first();
            if ($ins === null) {
                return 0;
            }
            // La trace d'abord : elle subsiste même si l'inscription est déjà « terminee » (statut inchangé).
            self::tracer($ws, $ins, $evenement, $maintenant);
            $n = $this->arreter($ws, [$inscriptionId], $evenement, $maintenant);
            if (in_array($evenement, Evenement::VALENT_POUR_L_ADRESSE, true)) {
                // Ajout seulement : les autres inscriptions de la MÊME adresse passent « arretee » (rien n'est effacé).
                $memeAdresse = array_values(DB::table('envoi_inscriptions')->where('workspace_id', $ws)
                    ->where('empreinte_adresse', $ins->empreinte_adresse)->where('statut', 'active')
                    ->where('id', '<>', $inscriptionId)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($v): string => (string) $v)->all());
                $n += $this->arreter($ws, $memeAdresse, Evenement::MOTIF_ADRESSE, $maintenant);
            }
            // Sans entreprise (apporteur du réseau), « même entreprise » deviendrait « sans entreprise » : tout le réseau serait arrêté.
            if ($ins->entreprise_id !== null && in_array($evenement, Evenement::PROPAGENT_A_L_ENTREPRISE, true)) {
                $autres = array_values(DB::table('envoi_inscriptions')->where('workspace_id', $ws)
                    ->where('entreprise_id', $ins->entreprise_id)->where('statut', 'active')
                    ->where('id', '<>', $inscriptionId)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($v): string => (string) $v)->all());
                $n += $this->arreter($ws, $autres, Evenement::MOTIF_ENTREPRISE, $maintenant);
            }

            return $n;
        });
    }

    /**
     * Arrête les inscriptions actives des collègues (motif « entreprise »), sans trace d'événement : ils n'ont rien écrit.
     *
     * @param  list<int>  $entreprises
     */
    public function arreterCollegues(string $ws, array $entreprises, DateTimeImmutable $maintenant): int
    {
        return DB::transaction(fn (): int => $this->arreter($ws, array_values(DB::table('envoi_inscriptions')->where('workspace_id', $ws)
            ->whereIn('entreprise_id', $entreprises)->where('statut', 'active')->orderBy('id')->lockForUpdate()->pluck('id')
            ->map(fn ($v): string => (string) $v)->all()), Evenement::MOTIF_ENTREPRISE, $maintenant));
    }

    /** Ajout seul, idempotent (une ligne par inscription et par événement). */
    public static function tracer(string $ws, \stdClass $ins, string $evenement, DateTimeImmutable $maintenant): void
    {
        if ($ins->entreprise_id === null) {
            return; // apporteur du réseau : la trace exige une entreprise ; `arretee` et le registre d'opposition suffisent à l'adresse
        }
        DB::table('envoi_inscriptions_evenements')->insertOrIgnore([
            'workspace_id' => $ws, 'inscription_id' => $ins->id, 'entreprise_id' => $ins->entreprise_id,
            'empreinte_adresse' => $ins->empreinte_adresse, 'evenement' => $evenement, 'recu_le' => $maintenant->format('c'),
        ]);
    }

    /** @param  list<string>  $ids */
    private function arreter(string $ws, array $ids, string $motif, DateTimeImmutable $maintenant): int
    {
        if ($ids === []) {
            return 0;
        }

        return DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('id', $ids)->where('statut', 'active')
            ->update(['statut' => 'arretee', 'motif_arret' => $motif, 'arretee_le' => $maintenant->format('c')]);
    }
}
