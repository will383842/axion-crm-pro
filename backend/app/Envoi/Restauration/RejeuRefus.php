<?php

namespace App\Envoi\Restauration;

use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Sequence\Evenement;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Remet en base une ligne de refus du journal. Idempotent. Lève si le refus ne peut pas être remis : l'appelant en fait un trou. */
final class RejeuRefus
{
    public function __construct(private readonly OpposerAdresse $opposer) {}

    /**
     * @param  array<string, mixed>  $l
     * @return bool vrai si la base a changé
     */
    public function rejouer(string $table, array $l): bool
    {
        $f = fn (): bool => match ($table) {
            'envoi_oppositions' => $this->stop($l),
            // `reason` : l'opposition d'une personne déjà effacée est une seconde ligne pour la même adresse.
            'opt_out' => $this->ajouterSiAbsente($table, $l, ['scope', 'email_hash', 'phone', 'phone_hash', 'reason']),
            'email_suppressions' => $this->suppression($l),
            'rgpd_requests' => $this->demande($l),
            'personnes' => $this->personne($l),
            'envoi_inscriptions' => DB::table($table)->where('workspace_id', $l['workspace_id'])->where('id', $l['id'])->where('statut', 'active')
                ->update(array_intersect_key($l, ['statut' => 1, 'motif_arret' => 1, 'arretee_le' => 1])) > 0,
            'envoi_inscriptions_evenements' => $this->evenement($l),
            // L'identifiant d'origine (UUID) est gardé quand la table en a un : relancer n'ajoute rien, et l'ordre des dates reste le vrai.
            'entreprises_ne_pas_demarcher', 'envoi_oppositions_linkedin' => DB::table($table)->insertOrIgnore($l) > 0,
            default => DB::table($table)->insertOrIgnore(array_diff_key($l, ['id' => 1, 'import_id' => 1])) > 0, // l'import lui-même peut avoir disparu
        };

        return isset($l['workspace_id']) ? WorkspaceContext::run((string) $l['workspace_id'], $f) : $f();
    }

    /**
     * Adresse déjà en liste : seul son motif peut avoir été aggravé.
     *
     * @param  array<string, mixed>  $l
     */
    private function suppression(array $l): bool
    {
        if (DB::table('email_suppressions')->insertOrIgnore(array_diff_key($l, ['id' => 1])) > 0) {
            return true;
        }
        $connue = DB::table('email_suppressions')->where('scope', $l['scope'])->where('email_hash', $l['email_hash'])->first(['id', 'reason']);
        $motif = $connue === null ? null : ListeSuppression::raisonLaPlusGrave((string) $connue->reason, (string) $l['reason']);

        return $connue !== null && $motif !== $connue->reason && DB::table('email_suppressions')->where('id', $connue->id)->update(['reason' => $motif]) > 0;
    }

    /** @param  array<string, mixed>  $l */
    private function stop(array $l): bool
    {
        [$ws, $empreinte] = [(string) $l['workspace_id'], trim((string) $l['empreinte_adresse'])];
        $connue = DB::table('envoi_oppositions')->where('workspace_id', $ws)->where('empreinte_adresse', $empreinte)->exists();
        $this->opposer->executer($ws, $empreinte, (string) $l['canal']); // avec tous ses effets

        return ! $connue;
    }

    /**
     * @param  array<string, mixed>  $l
     * @param  list<string>  $cles
     */
    private function ajouterSiAbsente(string $table, array $l, array $cles): bool
    {
        return ! DB::table($table)->where(array_intersect_key($l, array_flip($cles)))->exists() && DB::table($table)->insert(array_diff_key($l, ['id' => 1]));
    }

    /**
     * Demande RGPD : la même (espace, type, adresse, instant) prend le statut noté, sinon elle est recréée. Une demande refusée ou expirée ne bloque pas.
     *
     * @param  array<string, mixed>  $l
     */
    private function demande(array $l): bool
    {
        $cles = array_intersect_key($l, ['workspace_id' => 1, 'type' => 1, 'subject_email' => 1, 'requested_at' => 1]);
        $connue = DB::table('rgpd_requests')->where($cles)->first(['id', 'status']);
        if ($connue === null) {
            return $this->ajouterSiAbsente('rgpd_requests', $l, array_keys($cles));
        }

        return $connue->status !== $l['status'] && DB::table('rgpd_requests')->where('id', $connue->id)->update(['status' => $l['status']]) > 0;
    }

    /**
     * Personne mise à l'écart. Retrouvée par son empreinte, jamais par son seul identifiant (une restauration le redonne à une autre). Personne née
     * après la sauvegarde : son refus est inscrit dans la liste générale, plus large, pour valoir même si elle est recréée.
     *
     * @param  array<string, mixed>  $l
     */
    private function personne(array $l): bool
    {
        if ($l['opposition_at'] === null) {
            return false;
        }
        $hash = $l['email_hash'] === null ? null : trim((string) $l['email_hash']);
        $q = DB::table('personnes')->where('workspace_id', $l['workspace_id'])->where($hash === null ? ['id' => $l['id'], 'email_hash' => null] : ['email_hash' => $hash]);
        if ($q->clone()->exists()) {
            // Effacée avant la sauvegarde, opposée après : la date était déjà posée, seul le motif dit le refus.
            if ($l['opposition_motif'] === MiseAEcart::MOTIF_OPPOSEE_EFFACEE && $q->clone()->where('opposition_motif', MiseAEcart::MOTIF_EFFACEMENT)->update(['opposition_motif' => $l['opposition_motif']]) > 0) {
                return true;
            }

            return $q->whereNull('opposition_at')->update(['opposition_at' => $l['opposition_at'], 'opposition_motif' => $l['opposition_motif']]) > 0;
        }
        if ($hash === null) {
            return false; // ni adresse ni fiche : rien ne peut lui être envoyé
        }

        return $this->ajouterSiAbsente('opt_out', ['scope' => 'business', 'email_hash' => $hash, 'source' => 'restauration', 'reason' => 'gdpr_art21', 'created_at' => $l['opposition_at']], ['scope', 'email_hash']);
    }

    /**
     * Trace d'arrêt (STOP, refus, rebond, réponse). Inscription née après la sauvegarde : la trace ne peut plus s'y rattacher, son effet est posé
     * dans les registres (l'adresse ; et l'entreprise si l'arrêt valait pour elle).
     *
     * @param  array<string, mixed>  $l
     */
    private function evenement(array $l): bool
    {
        $ws = (string) $l['workspace_id'];
        if (DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $l['inscription_id'])->exists()) {
            return DB::table('envoi_inscriptions_evenements')->insertOrIgnore($l) > 0;
        }
        $empreinte = trim((string) $l['empreinte_adresse']);
        $neuve = ! DB::table('email_suppressions')->where('scope', 'business')->where('email_hash', $empreinte)->exists();
        if ($neuve) {
            ListeSuppression::inscrireEmpreinte($empreinte, $l['evenement'] === Evenement::REBOND_DUR ? ListeSuppression::REBOND_DUR : ListeSuppression::MANUEL, 'restauration');
        }
        if (in_array($l['evenement'], Evenement::PROPAGENT_A_L_ENTREPRISE, true)) {
            // Lecture consciente de `deleted_at` : une fiche à la corbeille porte le même refus.
            $entreprise = DB::table('companies')->where('workspace_id', $ws)->where('id', $l['entreprise_id'])->first(['siren', 'deleted_at']);
            if ($entreprise !== null) {
                $siren = trim((string) $entreprise->siren);
                if ($siren === '') {
                    throw new RuntimeException('Entreprise sans SIREN : son arrêt ne peut pas être remis.');
                }

                return (new RegistreOppositionManuel)->inscrire($ws, 'organisation', $siren, 'Réponse ou refus reçu après la sauvegarde restaurée', 'systeme')['creee'] || $neuve;
            }
        }

        return $neuve;
    }
}
