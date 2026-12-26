<?php

namespace App\Envoi\Reponses;

use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\DemandeValidation;
use App\Envoi\Imap\RecepteurRetoursSequence;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\Sequence\FenetreHoraire;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Messages retenus par un filtre anti-spam, à valider À LA MAIN. Tant que personne n'a tranché, l'inscription reste « active » mais le
 * séquenceur la saute : l'attente est la ligne sans décision, pas un nouveau statut.
 *
 * INTERDIT : rien ici n'ouvre le lien, ne remplit un code ou un captcha, ni ne télécharge. Une personne l'ouvre dans son navigateur.
 */
final class ValidationsExpediteur
{
    public const MOTIF_ABANDON = 'validation_abandonnee';

    /** SQL (événement `e`) : à traiter comme une réponse. Une demande de validation n'en est une que si l'opérateur l'a dit. */
    public const SQL_REPONSE = "(e.classe <> 'validation_demandee' OR EXISTS (SELECT 1 FROM envoi_validations v WHERE v.workspace_id = e.workspace_id AND v.evenement_id = e.id AND v.decision = 'reponse'))";

    private const LISTE_MAX = 200;

    /** @param  list<string>  $inscriptions  celles du message retenu (une au plus en pratique) */
    public static function enregistrer(string $ws, RetourDetecte $retour, array $inscriptions): void
    {
        $evenement = DB::table('envoi_evenements')->where('workspace_id', $ws)->where('empreinte_message', $retour->cle)->orderBy('id')->value('id');
        if ($evenement === null || $retour->validation === null) {
            return;
        }
        // Déjà en attente pour cette inscription (index unique) : une seule ligne à traiter.
        DB::table('envoi_validations')->insertOrIgnore([
            'workspace_id' => $ws, 'evenement_id' => $evenement, 'inscription_id' => $inscriptions[0] ?? null, 'filtre' => $retour->validation['filtre'],
            'lien_chiffre' => $retour->validation['lien'] === null ? null : Crypt::encryptString($retour->validation['lien']),
        ]);
    }

    /** Pour `whereNotExists` : une demande sans décision vise l'inscription de cette colonne. */
    public static function attenteDe(string $colonne): Closure
    {
        return static fn (Builder $q) => $q->selectRaw('1')->from('envoi_validations as v')->whereColumn('v.inscription_id', $colonne)->whereNull('v.decision');
    }

    /** La demande qui retient cette inscription, ou null. */
    public static function enAttente(string $ws, string $inscription): ?int
    {
        $id = WorkspaceContext::run($ws, fn () => DB::table('envoi_validations')->where('workspace_id', $ws)->where('inscription_id', $inscription)->whereNull('decision')->value('id'));

        return $id === null ? null : (int) $id;
    }

    /** @return list<array<string, mixed>> les plus récentes d'abord ; une personne arrêtée DEPUIS la demande (STOP, réponse) n'est plus à valider */
    public function lister(string $ws): array
    {
        return WorkspaceContext::run($ws, function () use ($ws): array {
            $lignes = DB::select(
                "SELECT v.id, v.filtre, v.lien_chiffre, e.recu_le, e.empreinte_destinataire, c.denomination, r.extrait_chiffre,
                        COALESCE((SELECT b.adresse FROM envoi_boites b WHERE b.workspace_id = v.workspace_id AND (b.id::text = e.boite OR b.adresse = e.boite) ORDER BY b.cree_le LIMIT 1), e.boite) AS boite
                   FROM envoi_validations v
                   JOIN envoi_evenements e ON e.workspace_id = v.workspace_id AND e.id = v.evenement_id
                   LEFT JOIN envoi_inscriptions i ON i.workspace_id = v.workspace_id AND i.id = v.inscription_id
                   LEFT JOIN companies c ON c.workspace_id = v.workspace_id AND c.id = i.entreprise_id AND c.deleted_at IS NULL
                   LEFT JOIN envoi_reponses r ON r.workspace_id = v.workspace_id AND r.evenement_id = v.evenement_id AND r.conserver_jusqu_au >= current_date
                  WHERE v.workspace_id = ? AND v.decision IS NULL AND (i.statut IS DISTINCT FROM 'arretee' OR COALESCE(i.arretee_le, '-infinity') < e.cree_le)
                  ORDER BY e.recu_le DESC, v.id DESC LIMIT " . self::LISTE_MAX,
                [$ws],
            );
            $adresses = AdresseParEmpreinteCrm::trouverLot($ws, array_values(array_unique(array_map(static fn ($l): string => trim((string) $l->empreinte_destinataire), $lignes))));

            return array_values(array_map(static function ($l) use ($adresses): array {
                $lien = DemandeValidation::lienSur((string) self::clair($l->lien_chiffre)); // recontrôlé avant d'être montré

                return [
                    'id' => (int) $l->id, 'entreprise' => $l->denomination, 'adresse' => $adresses[trim((string) $l->empreinte_destinataire)] ?? null, 'boite' => (string) $l->boite,
                    'recue_le' => (new DateTimeImmutable((string) $l->recu_le))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                    'filtre' => (string) $l->filtre, 'lien' => $lien, 'domaine' => $lien === null ? null : strtolower((string) parse_url($lien, PHP_URL_HOST)),
                    'texte' => self::clair($l->extrait_chiffre),
                ];
            }, $lignes));
        });
    }

    /**
     * « C'est validé » : les relances reprennent, comptées depuis maintenant (la personne vient seulement de recevoir le message). « Abandonner » :
     * l'inscription s'arrête, sans opposition. « C'est une réponse de la personne » : même chemin qu'une réponse humaine reçue (séquence arrêtée, comme
     * celles de l'entreprise), et le message entre dans la file des réponses, où il se classe. Une inscription déjà arrêtée ou finie n'est jamais rouverte. Rejouer le même geste ne fait rien.
     *
     * @param  'valide'|'abandonne'|'reponse'  $decision
     * @return ?bool les relances sont-elles reparties ; null : demande inconnue dans cet espace
     *
     * @throws DomainException déjà tranchée dans l'autre sens
     */
    public function decider(string $ws, int $id, string $decision, string $auteur): ?bool
    {
        return WorkspaceContext::run($ws, fn (): ?bool => DB::transaction(function () use ($ws, $id, $decision, $auteur): ?bool {
            $v = DB::table('envoi_validations')->where('workspace_id', $ws)->where('id', $id)->lockForUpdate()->first();
            if ($v === null) {
                return null;
            }
            if (! in_array($v->decision, [null, $decision], true)) {
                throw new DomainException('deja_tranchee');
            }
            $active = fn () => DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $v->inscription_id)->where('statut', 'active');
            $ins = $active()->lockForUpdate()->first();
            if ($v->decision !== null) {
                return $ins !== null && $decision === 'valide'; // rejeu
            }
            if ($ins !== null && $decision === 'abandonne') {
                $active()->update(['statut' => 'arretee', 'motif_arret' => self::MOTIF_ABANDON, 'arretee_le' => now()]);
            } elseif ($decision === 'reponse') {
                $e = DB::table('envoi_evenements')->where('workspace_id', $ws)->where('id', $v->evenement_id)->first(['id_injection', 'empreinte_message', 'empreinte_destinataire']);
                if ($e !== null) {
                    $adresse = AdresseParEmpreinteCrm::trouver($ws, trim((string) $e->empreinte_destinataire)) ?? '';
                    RecepteurRetoursSequence::parDefaut()->recevoir($ws, new RetourDetecte(ClasseRetour::ReponseHumaine, (string) $e->id_injection, $adresse, null, (string) $e->empreinte_message));
                }
            } elseif ($ins !== null) {
                $figee = json_decode((string) $ins->version_figee, true);
                $reprise = (new FenetreHoraire((int) ($figee['fenetre']['debut'] ?? 9), (int) ($figee['fenetre']['fin'] ?? 17)))
                    ->echeance(DateTimeImmutable::createFromInterface(now()), max(1, (int) ($figee['etapes'][(int) $ins->etape_courante - 1]['delai_jours_ouvres'] ?? 1)));
                $active()->update(['prochaine_echeance' => max($reprise, new DateTimeImmutable((string) $ins->prochaine_echeance))->format('c')]);
            }
            DB::table('envoi_validations')->where('workspace_id', $ws)->where('id', $id)->update(['decision' => $decision, 'decidee_par' => $auteur, 'decidee_le' => now()]);
            AuditLogger::log('envoi.validation.' . $decision, ['workspace_id' => $ws, 'actor_user_id' => $auteur, 'resource_type' => 'envoi_validation', 'resource_id' => $id]);

            return $ins !== null && $decision === 'valide';
        }));
    }

    /** Illisible (clé changée, valeur abîmée) : null, la liste s'affiche quand même. */
    private static function clair(?string $chiffre): ?string
    {
        try {
            return $chiffre === null ? null : Crypt::decryptString($chiffre);
        } catch (DecryptException) {
            return null;
        }
    }
}
