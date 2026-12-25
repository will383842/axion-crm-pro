<?php

namespace App\Services\Rgpd;

use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Models\RgpdRequest;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use stdClass;

/**
 * Portabilité RGPD art. 20 — export JSON structuré + chiffré.
 * Exporte toutes les données détenues sur un sujet (par email), produit un fichier chiffré
 * AES-256 sur le disque local, remis contre un jeton de POSSESSION
 * valable jusqu'à son expiration — voir le commentaire de `retrieve()` (B15-012)
 * pour ce que ce jeton fait, et ne fait pas.
 */
class GdprPortabilityService
{
    /**
     * Les types de demande que CET export solde. L'article 15 (`access`) et
     * l'article 20 (`portability`) rendent le meme inventaire — l'en-tete de
     * cette classe le dit depuis le commit ad7ae55 — et il n'y a donc qu'une
     * seule archive a produire pour les deux.
     *
     * La constante existe pour qu'`export()` et le point d'entree
     * (`RgpdRequestsController::process`) ne puissent pas diverger en silence :
     * un type route vers cet export mais absent d'ici recevrait un jeton que
     * `retrieve()` ne retrouverait jamais.
     */
    public const TYPES_AVEC_EXPORT = ['access', 'portability'];

    private const VALIDITE_JOURS = 7;

    /**
     * Fabrique le dossier et pose l'empreinte de son lien sur la demande ; l'ancien lien, s'il y en a un, cesse de marcher. Le statut de la demande
     * appartient à l'appelant. Lève si le dossier n'est pas écrit : à jouer dans une transaction.
     *
     * Avec un espace courant (la console), le dossier ne lit que cet espace.
     *
     * @param  ?RgpdRequest  $demande  null : la plus ancienne demande encore ouverte de cette adresse
     * @return array{token: string, expires_at: string, size: int}
     */
    public function export(string $subjectEmail, ?RgpdRequest $demande = null): array
    {
        $email = strtolower(trim($subjectEmail));
        $espace = WorkspaceContext::current();
        $ici = static fn (Builder $q): Builder => $espace === null ? $q : $q->where('workspace_id', $espace);

        // 🔴 CET EXPORT NE COUVRAIT QUE QUATRE TABLES SUR TRENTE ET UNE.
        //
        // L'article 15 donne droit a TOUTES les donnees detenues sur une
        // personne, pas a celles qu'il est commode de rassembler. Manquaient
        // notamment sa timeline, sa fiche candidat, sa fiche journaliste ou
        // praticien, et ses courriels echanges - c'est-a-dire l'essentiel de ce
        // que le CRM sait d'elle. Mesure le 2026-08-19 (audit 360, B15-003).
        //
        // INVARIANT QU'ON SE DONNE ICI : *ce qu'on sait EFFACER, on doit savoir
        // l'EXPORTER*. Les deux services se repondent desormais table pour table
        // (cf. GdprErasureService). Si l'un apprend une table, l'autre aussi -
        // sinon on effacerait une donnee qu'on aurait refuse de montrer.
        // Lot L4-C : les personnes de cette adresse, par l'adresse OU par son
        // empreinte (une fiche nee d'un desabonnement ne porte pas l'adresse en
        // clair). Meme regle que `GdprErasureService::personnesDe()`.
        $personnes = static fn () => $ici(DB::table('personnes'))->where(function ($q) use ($email): void {
            $q->where('email', $email)->orWhere('email_hash', hash('sha256', mb_strtolower(trim($email))));
        });

        $clesPersonne = array_values(array_filter(array_unique(array_merge(
            $ici(DB::table('contacts'))->where('email', $email)->pluck('person_key')->all(),
            $ici(DB::table('candidates'))->where('email', $email)->pluck('person_key')->all(),
            $personnes()->pluck('person_key')->all(),
        ))));

        $portant = EffacementCoordonneesFiches::fichesPortantPartout($email, $espace);
        $fiches = array_values(array_map('intval', $ici(DB::table('contacts'))->where('email', $email)->pluck('id')->all()));

        // Contacts transmis par les apporteurs (décision du 24/12/2026) : l'espace courant seulement, et jamais ce qui est à une autre personne.
        $transmissions = new TransmissionsDuDemandeur;
        $dAutrui = $espace === null ? [] : $transmissions->propositionsDAutrui($espace, $fiches, $email);

        $motif = DonneesDeTiers::motif($email);

        $data = [
            'subject' => $email,
            'exported' => now()->toIso8601String(),
            'contacts' => $ici(DB::table('contacts'))->where('email', $email)->get()->toArray(),
            // N12 (03/10/2026) — D'OÙ VIENNENT SES DONNÉES (art. 15.1.g) : la
            // personne apportée par un tiers a le droit de connaître la
            // source. La réserve « lecture owner » vaut contre les comptes du
            // CRM, jamais contre elle. Origine, version de l'information
            // reçue et date de réception ; pas la référence opaque du tiers
            // (son identifiant interne, qui ne lui apprend rien).
            'provenances_tiers' => DB::table('contacts_provenances_tiers')
                ->whereIn('contact_id', $fiches)
                ->orderBy('id')
                ->get(['origine', 'information_tiers_version', 'recu_le'])
                ->toArray(),
            // N13 (relecture sécurité #316) : les valeurs qu'un tiers a
            // proposées pour SES fiches personnes — en attente, acceptées,
            // refusées — et, pour une acceptation, la valeur remplacée. Ni le
            // compte qui a décidé (un salarié : un tiers pour elle), ni la
            // référence opaque du tiers.
            'propositions_champs' => DB::table('propositions_champs')
                ->where('entite', 'personne')
                ->whereIn('entite_id', $fiches)
                ->whereNotIn('id', $dAutrui)
                ->orderBy('id')
                ->get(['champ', 'valeur_actuelle', 'valeur_proposee', 'valeur_remplacee', 'origine', 'statut', 'created_at', 'decidee_le', 'effacee_le'])
                ->toArray(),
            // Reçues, corrigées, appliquées ou non, avec ce que le journal en garde. `a_verifier` : trouvées, mais peut-être à quelqu'un d'autre ;
            // rien n'en est montré, un humain regarde.
            'transmissions_apporteurs' => ($espace === null ? ['a_verifier' => 0, 'lignes' => []] : $transmissions->copie($espace, $email))
                + ['perimetre' => $espace === null ? 'aucun_espace' : 'espace_courant'],
            'candidates' => $ici(DB::table('candidates'))->where('email', $email)->get()->toArray(),
            // 2026-09-29 (PR #255) : l'effacement atteint désormais les fiches
            // d'ORGANISATION qui portent l'adresse (e-mail générique, canaux) ;
            // ce qu'on sait effacer, on sait l'exporter.
            // Ses valeurs et leur emplacement SEULEMENT : l'e-mail générique ou
            // le standard d'une fiche trouvée par ses canaux sont ceux d'un
            // TIERS (art. 15 § 4, relecture S1).
            // Espace par espace, dans son contexte (relecture E3) : sans
            // contexte, sous le rôle de production, la RLS rendait une liste
            // VIDE sans le dire. `fiches_organisation_perimetre` avoue ce que
            // le reste de l'export n'a pas pu voir.
            'fiches_organisation' => $portant['fiches'],
            'fiches_organisation_perimetre' => $portant['perimetre'],
            // Lot L4-C — la personne connue par la lettre ou le guide, et ses
            // abonnements (statut, version et date du consentement recopiés du
            // site, qui garde la preuve).
            'personnes' => $personnes()->get()->toArray(),
            // Contrat v3 de l'origine : l'archive des origines au-delà de 50
            // (lecture seule) fait partie de ce qu'on sait d'elle, y compris
            // `commentaire_ref` (empreinte) : l'article 15 inclut les éléments
            // masqués (ADR I5), avec leur marqueur `masque_le`. Ajout seul : rien de l'existant n'est retiré.
            'personne_origines_archive' => DB::table('personne_origines_archive')
                ->whereIn('personne_id', $personnes()->select('id'))
                ->orderBy('id')
                ->get(['personne_id', 'cle', 'origine', 'archive_le', 'masque_le'])
                ->toArray(),
            'abonnements' => DB::table('abonnements')
                ->whereIn('personne_id', $personnes()->select('id'))
                ->get()
                ->toArray(),
            'email_validations' => DB::table('email_validations')->where('email', $email)->get()->toArray(),
            // Ni le collègue qui a traité la demande, ni l'empreinte du lien : ils ne disent rien d'elle.
            'rgpd_requests' => $ici(DB::table('rgpd_requests'))->where('subject_email', $email)
                ->get(['id', 'type', 'status', 'subject_email', 'requested_at', 'processed_at', 'metadata'])
                ->map(static fn (object $l): mixed => DonneesDeTiers::masquer((array) $l, $email))->all(),
            'magic_links_history' => DB::table('magic_links')->where('email', $email)->get(['id', 'expires_at', 'consumed_at', 'created_at'])->toArray(),

            // La timeline : c'est la que vit l'essentiel de ce que le CRM sait
            // d'une personne. Meme selection que l'effacement - par cle stable ET
            // par contenu, car une activite nee de la collecte peut porter
            // l'adresse sans porter la cle.
            // La recherche par contenu ramène aussi les adresses voisines et les lignes d'autrui : `DonneesDeTiers` tranche.
            'activities' => $ici(DB::table('activities'))
                ->where(function ($q) use ($clesPersonne, $fiches, $motif) {
                    if ($clesPersonne !== []) {
                        $q->orWhereIn('person_key', $clesPersonne);
                    }
                    if ($fiches !== []) {
                        $q->orWhereIn('contact_id', $fiches);
                    }
                    $q->orWhereRaw('payload::text ILIKE ?', [$motif])
                        ->orWhereRaw("coalesce(content, '') ILIKE ?", [$motif])
                        ->orWhereRaw("coalesce(title, '') ILIKE ?", [$motif]);
                })
                ->get()->map(static fn (stdClass $l): ?array => DonneesDeTiers::activite($l, $email, $clesPersonne, $fiches))->filter()->values()->all(),

            'journalists' => $ici(DB::table('journalists'))->where('email', $email)->get()->toArray(),
            'media_contacts' => $ici(DB::table('media'))->where('email', $email)->get()->toArray(),

            // Donnee de l'article 9 (sante) : elle est detenue, elle doit donc
            // etre communiquee a la personne qui la demande.
            'health_practitioners' => $ici(DB::table('health_practitioners'))->where('email', $email)->get()->toArray(),

            'email_messages' => DB::table('email_messages')
                // Cette table ne porte pas d'espace : c'est son fil qui le dit.
                ->when($espace !== null, fn (Builder $q) => $q->whereIn('thread_id', DB::table('email_threads')->where('workspace_id', $espace)->select('id')))
                ->where(function ($q) use ($email, $motif) {
                    $q->whereRaw('lower(from_address::text) = ?', [$email])
                        ->orWhereRaw('to_addresses::text ILIKE ?', [$motif]);
                })
                ->get()->map(static fn (stdClass $l): ?array => DonneesDeTiers::courriel($l, $email))->filter()->values()->all(),

            // 🔴 LE VERDICT DE DELIVRABILITE — LE JUMEAU OUBLIE (B10-004).
            //
            // `email_validations` etait exportee ET effacee ;
            // `email_verification_logs` ne l'etait NI l'une NI l'autre. Les deux
            // portent la meme chose : son adresse, un statut, un score, et la
            // reponse brute du fournisseur (`raw_response`). C'est le patron
            // A-011 dans sa forme la plus pure - un correctif pose sur une
            // table, jamais porte sur sa jumelle. Mesure le 2026-08-20.
            'email_verification_logs' => $ici(DB::table('email_verification_logs'))
                ->whereRaw('lower(email::text) = ?', [$email])
                ->get(['status', 'score', 'provider', 'raw_response', 'verified_at'])->toArray(),

            // Les NOTIFICATIONS internes qui la nomment. L'effacement les
            // supprime (`body ILIKE '%adresse%'`) : par l'invariant que ce
            // service se donne - « ce qu'on sait effacer, on doit savoir
            // l'exporter » - il faut donc savoir les montrer.
            // On ne rend QUE le contenu : `user_id` designe un TIERS
            // (l'operateur destinataire), dont l'identifiant n'a rien a faire
            // dans l'export d'une autre personne.
            'notifications' => $ici(DB::table('notifications'))
                ->whereRaw('body ILIKE ?', [$motif])
                ->get(['type', 'title', 'body', 'created_at'])
                ->filter(static fn (stdClass $l): bool => DonneesDeTiers::cite($l->body, $email))
                ->map(static fn (stdClass $l): mixed => DonneesDeTiers::masquer((array) $l, $email))->values()->all(),

            // ── LES QUATRE REGISTRES D'OPPOSITION ────────────────────────────
            //
            // Ils ne sont PAS effaces - les effacer rendrait la personne
            // joignable a la prochaine collecte, exactement l'inverse de ce
            // qu'elle demande. Mais ils la CONCERNENT : elle a le droit de
            // savoir qu'elle y figure, pourquoi, et depuis quand. Seul
            // `opt_out` etait exporte avant le 2026-08-20 ; les trois autres ne
            // figuraient dans AUCUN des deux services (B10-004).
            //
            // 🔴 On n'exporte JAMAIS l'empreinte. Elle n'apprendrait rien a la
            // personne - c'est le hachage de sa propre adresse - et la publier
            // affaiblirait la seule protection qui subsiste apres un
            // effacement. Un test verifie qu'aucune empreinte ne fuit ici.

            // 1. OPPOSITION : une volonte exprimee.
            'oppositions' => DB::table('opt_out')
                ->where('email_hash', hash('sha256', $email))
                ->get(['scope', 'source', 'created_at'])->toArray(),

            // 2. SUPPRESSION TECHNIQUE : un fait constate (rebond, plainte).
            // Le motif compte pour elle : « plainte » et « rebond dur » ne
            // disent pas la meme chose de ce qui s'est passe.
            'suppressions_techniques' => DB::table('email_suppressions')
                ->where('email_hash', hash('sha256', $email))
                ->get(['scope', 'reason', 'source', 'occurrences', 'first_seen_at', 'last_seen_at'])->toArray(),

            // 3. DESABONNEMENT : son propre geste, sur un lien d'envoi.
            'desabonnements' => $ici(DB::table('unsubscribes'))
                ->whereRaw('lower(email::text) = ?', [$email])
                ->get(['source', 'reason', 'unsubscribed_at'])->toArray(),

            // 4. « NE PAS APPELER » : liste souvent importee de l'exterieur -
            // raison de plus pour qu'elle puisse la consulter.
            'listes_ne_pas_appeler' => DB::table('dnc_entries')
                ->whereRaw('lower(email::text) = ?', [$email])
                ->get(['email', 'phone', 'created_at'])->toArray(),

            // ── SON COMPTE DU CRM, ET CE QUI Y MENE (B10-004) ────────────────
            //
            // Trois tables restaient hors des DEUX services : `users`,
            // `invitations`, `password_reset_tokens`. Elles portent des
            // personnes IDENTIFIEES — les utilisateurs du CRM et les gens
            // qu'on a invites. L'effacement les traite desormais (par
            // ANONYMISATION pour `users` : le catalogue interdit la
            // suppression, cf. GdprErasureService) ; par l'invariant que ce
            // service se donne, il faut donc savoir les MONTRER.
            //
            // 🔴 AUCUN SECRET D'AUTHENTIFICATION NE SORT D'ICI :
            // ni `password_hash`, ni `totp_secret`, ni `totp_recovery_codes`,
            // ni `remember_token`, ni le `token_hash` de l'invitation, ni le
            // `token` de reinitialisation. Ils n'apprendraient rien a la
            // personne, et les deposer dans un fichier remis a distance
            // fabriquerait la fuite que cet export pretend prevenir. Un test
            // cherche chacune de ces valeurs dans tout le JSON.
            'comptes_crm' => DB::table('users')
                ->where('email', $email)
                ->get([
                    'id', 'email', 'name', 'locale', 'timezone', 'avatar_url',
                    'email_verified_at', 'first_login_completed_at',
                    'last_login_at', 'last_login_ip', 'last_login_user_agent',
                    'totp_enabled_at', 'created_at', 'updated_at', 'deleted_at',
                ])->toArray(),

            // On ne rend PAS `invited_by` ni `accepted_by` : identifiants de
            // TIERS (celui qui a invite), meme raison que `notifications.user_id`.
            'invitations_recues' => $ici(DB::table('invitations'))
                ->where('email', $email)
                ->get(['workspace_id', 'role_slug', 'expires_at', 'accepted_at', 'revoked_at', 'created_at'])
                ->toArray(),

            // Du jeton de reinitialisation on ne rend que le FAIT et la date :
            // le jeton lui-meme ouvre un compte.
            'reinitialisations_mot_de_passe' => DB::table('password_reset_tokens')
                ->where('email', $email)
                ->get(['created_at'])->toArray(),

            // Les SESSIONS ouvertes de son compte gardent son IP et son
            // navigateur. L'effacement les supprime — l'invariant impose donc
            // de savoir les montrer. On ne rend ni `id` (qui EST le jeton de
            // session du pilote `database`) ni `payload` (etat serialise, sans
            // valeur pour elle et porteur du meme jeton).
            'sessions_ouvertes' => $ici(DB::table('sessions'))
                ->whereIn('user_id', DB::table('users')->where('email', $email)->select('id'))
                ->get(['workspace_id', 'ip_address', 'user_agent', 'last_activity'])->toArray(),

            // Les SIGNAUX transmis au site a son sujet (opposition, effacement).
            // La table les conserve comme preuve de transmission ; la personne
            // a le droit de savoir que le signal est parti, et quand.
            'signaux_envoyes_au_site' => DB::table('crm_outbound_events')
                // MC-08 : une transmission d'apporteur porte les empreintes de la personne dans `payload`, même transmise sans adresse.
                ->where(fn ($q) => $q->where('email_hash', hash('sha256', $email))->orWhereRaw("payload ->> 'personne_email_hash' = ?", [hash('sha256', $email)])
                    ->orWhereRaw("jsonb_exists(payload -> 'personne_empreintes', ?)", [hash('sha256', $email)]))
                ->get(['event_type', 'scope', 'status', 'sent_at', 'created_at'])->toArray(),
        ];

        // Un texte mal encodé ne fait pas échouer tout le dossier ; tout autre défaut lève, et la demande reste ouverte.
        $chiffre = Crypt::encryptString(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

        // B14-002 : le jeton n'ouvre que la demande qui porte son empreinte, pour les types de `TYPES_AVEC_EXPORT`.
        // Les autres demandes de la même personne ne bougent pas : personne ne les a traitées.
        $demande ??= RgpdRequest::query()->where('subject_email', $email)->whereIn('type', self::TYPES_AVEC_EXPORT)->whereNull('processed_at')->orderBy('id')->first();
        $jeton = JetonDossier::emettre((string) ($demande->workspace_id ?? $espace), (int) $demande?->id);
        $empreinte = hash('sha256', $jeton);
        $echeance = now()->addDays(self::VALIDITE_JOURS);
        $demande?->update(['export_token' => $empreinte, 'export_expires_at' => $echeance]);

        // L'écriture en dernier : un disque plein annule la ligne ci-dessus avec la transaction de l'appelant.
        if (! Storage::disk('local')->put(self::chemin($empreinte), $chiffre)) {
            throw new RuntimeException('Dossier RGPD non écrit sur le disque.');
        }

        return ['token' => $jeton, 'expires_at' => $echeance->toIso8601String(), 'size' => strlen($chiffre)];
    }

    /** Le fichier porte l'EMPREINTE du jeton, jamais le jeton : lister le dossier ne donne aucun lien. */
    private static function chemin(string $empreinte): string
    {
        return "gdpr-exports/{$empreinte}.enc";
    }

    /**
     * 🔴 B15-012 — L'EN-TETE DE CETTE CLASSE ANNONÇAIT UN JETON « one-shot ».
     * IL NE L'A JAMAIS ÉTÉ.
     *
     * Mesure du 2026-08-22 : cette méthode retrouve la ligne par
     * `export_token` haché, rend le déchiffré, et n'écrit RIEN — pas de nullage
     * du jeton, pas de date de consommation, pas de suppression de
     * `gdpr-exports/{empreinte}.enc`. Le lien est donc rejouable pendant les
     * 7 jours de `export_expires_at` (posés à `export()`).
     *
     * Ce n'est pas un oubli, c'est le modèle assumé ailleurs : `routes/api.php`
     * (bloc « PORTABILITÉ RGPD ») écrit noir sur blanc que la sécurité repose
     * sur la POSSESSION du secret — 48 caractères (~285 bits) dans un jeton signé, stocké haché,
     * 404 sur jeton inconnu, throttle posé — et sur son expiration. Et la
     * relecture est NÉCESSAIRE à la personne : double-clic, prefetch du
     * navigateur, reprise d'un téléchargement interrompu. Consommer au premier
     * appel transformerait ces trois gestes ordinaires en 404 sur l'archive
     * qu'elle n'a pas fini de récupérer.
     *
     * On a donc aligné l'ANNONCE sur la MESURE, et pas l'inverse. Passer
     * réellement en usage unique — ou en fenêtre de rejeu courte, via une
     * colonne `export_consumed_at` — est un arbitrage produit : il change ce
     * que reçoit la personne concernée, et il n'appartient pas à ce fichier.
     * La garde `JetonExportNonPersisteTest` vérifie que l'annonce et le geste
     * ne peuvent plus diverger en silence.
     */
    public function retrieve(string $token): ?string
    {
        $lu = JetonDossier::verifier($token);
        if ($lu === null) {
            return null;
        }

        return WorkspaceContext::run($lu['espace'], static function () use ($lu, $token): ?string {
            $demande = DB::table('rgpd_requests')->where('workspace_id', $lu['espace'])->where('id', $lu['demande'])
                ->whereIn('type', self::TYPES_AVEC_EXPORT)->where('export_expires_at', '>', now())
                ->first(['export_token']);
            $empreinte = hash('sha256', $token);
            if ($demande === null || ! hash_equals((string) $demande->export_token, $empreinte)) {
                return null;
            }
            $chiffre = Storage::disk('local')->get(self::chemin($empreinte));

            return $chiffre === null ? null : Crypt::decryptString($chiffre);
        });
    }
}
