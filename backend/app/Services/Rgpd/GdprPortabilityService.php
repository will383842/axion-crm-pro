<?php

namespace App\Services\Rgpd;

use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Portabilité RGPD art. 20 — export JSON structuré + chiffré.
 * Exporte toutes les données détenues sur un sujet (par email), produit un ZIP chiffré
 * AES-256 stocké dans s3/local 7 jours, remis contre un jeton de POSSESSION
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

    public function export(string $subjectEmail): array
    {
        $email = strtolower(trim($subjectEmail));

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
        $personnes = static fn () => DB::table('personnes')->where(function ($q) use ($email): void {
            $q->where('email', $email)->orWhere('email_hash', hash('sha256', mb_strtolower(trim($email))));
        });

        $clesPersonne = array_values(array_filter(array_unique(array_merge(
            DB::table('contacts')->where('email', $email)->pluck('person_key')->all(),
            DB::table('candidates')->where('email', $email)->pluck('person_key')->all(),
            $personnes()->pluck('person_key')->all(),
        ))));

        $portant = EffacementCoordonneesFiches::fichesPortantPartout($email);

        // Contacts transmis par les apporteurs (décision du 24/12/2026) : l'espace courant seulement, et jamais ce qui est à une autre personne.
        $espace = WorkspaceContext::current();
        $transmissions = new TransmissionsDuDemandeur;
        $dAutrui = $espace === null ? [] : $transmissions->propositionsDAutrui($espace, array_values(array_map('intval', DB::table('contacts')->where('workspace_id', $espace)->where('email', $email)->pluck('id')->all())), $email);

        $data = [
            'subject' => $email,
            'exported' => now()->toIso8601String(),
            'contacts' => DB::table('contacts')->where('email', $email)->get()->toArray(),
            // N12 (03/10/2026) — D'OÙ VIENNENT SES DONNÉES (art. 15.1.g) : la
            // personne apportée par un tiers a le droit de connaître la
            // source. La réserve « lecture owner » vaut contre les comptes du
            // CRM, jamais contre elle. Origine, version de l'information
            // reçue et date de réception ; pas la référence opaque du tiers
            // (son identifiant interne, qui ne lui apprend rien).
            'provenances_tiers' => DB::table('contacts_provenances_tiers')
                ->whereIn('contact_id', DB::table('contacts')->where('email', $email)->select('id'))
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
                ->whereIn('entite_id', DB::table('contacts')->where('email', $email)->select('id'))
                ->whereNotIn('id', $dAutrui)
                ->orderBy('id')
                ->get(['champ', 'valeur_actuelle', 'valeur_proposee', 'valeur_remplacee', 'origine', 'statut', 'created_at', 'decidee_le', 'effacee_le'])
                ->toArray(),
            // Reçues, corrigées, appliquées ou non, avec ce que le journal en garde. `a_verifier` : trouvées, mais peut-être à quelqu'un d'autre ;
            // rien n'en est montré, un humain regarde.
            'transmissions_apporteurs' => ($espace === null ? ['a_verifier' => 0, 'lignes' => []] : $transmissions->copie($espace, $email))
                + ['perimetre' => $espace === null ? 'aucun_espace' : 'espace_courant'],
            'candidates' => DB::table('candidates')->where('email', $email)->get()->toArray(),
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
            'rgpd_requests' => DB::table('rgpd_requests')->where('subject_email', $email)->get()->toArray(),
            'magic_links_history' => DB::table('magic_links')->where('email', $email)->get(['id', 'expires_at', 'consumed_at', 'created_at'])->toArray(),

            // La timeline : c'est la que vit l'essentiel de ce que le CRM sait
            // d'une personne. Meme selection que l'effacement - par cle stable ET
            // par contenu, car une activite nee de la collecte peut porter
            // l'adresse sans porter la cle.
            'activities' => DB::table('activities')
                ->where(function ($q) use ($clesPersonne, $email) {
                    if ($clesPersonne !== []) {
                        $q->orWhereIn('person_key', $clesPersonne);
                    }
                    $q->orWhereRaw('payload::text ILIKE ?', ['%' . $email . '%'])
                        ->orWhereRaw("coalesce(content, '') ILIKE ?", ['%' . $email . '%'])
                        ->orWhereRaw("coalesce(title, '') ILIKE ?", ['%' . $email . '%']);
                })
                ->get()->toArray(),

            'journalists' => DB::table('journalists')->where('email', $email)->get()->toArray(),
            'media_contacts' => DB::table('media')->where('email', $email)->get()->toArray(),

            // Donnee de l'article 9 (sante) : elle est detenue, elle doit donc
            // etre communiquee a la personne qui la demande.
            'health_practitioners' => DB::table('health_practitioners')->where('email', $email)->get()->toArray(),

            'email_messages' => DB::table('email_messages')
                ->where(function ($q) use ($email) {
                    $q->whereRaw('lower(from_address::text) = ?', [$email])
                        ->orWhereRaw('to_addresses::text ILIKE ?', ['%' . $email . '%']);
                })
                ->get()->toArray(),

            // 🔴 LE VERDICT DE DELIVRABILITE — LE JUMEAU OUBLIE (B10-004).
            //
            // `email_validations` etait exportee ET effacee ;
            // `email_verification_logs` ne l'etait NI l'une NI l'autre. Les deux
            // portent la meme chose : son adresse, un statut, un score, et la
            // reponse brute du fournisseur (`raw_response`). C'est le patron
            // A-011 dans sa forme la plus pure - un correctif pose sur une
            // table, jamais porte sur sa jumelle. Mesure le 2026-08-20.
            'email_verification_logs' => DB::table('email_verification_logs')
                ->whereRaw('lower(email::text) = ?', [$email])
                ->get(['status', 'score', 'provider', 'raw_response', 'verified_at'])->toArray(),

            // Les NOTIFICATIONS internes qui la nomment. L'effacement les
            // supprime (`body ILIKE '%adresse%'`) : par l'invariant que ce
            // service se donne - « ce qu'on sait effacer, on doit savoir
            // l'exporter » - il faut donc savoir les montrer.
            // On ne rend QUE le contenu : `user_id` designe un TIERS
            // (l'operateur destinataire), dont l'identifiant n'a rien a faire
            // dans l'export d'une autre personne.
            'notifications' => DB::table('notifications')
                ->whereRaw('body ILIKE ?', ['%' . $email . '%'])
                ->get(['type', 'title', 'body', 'created_at'])->toArray(),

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
            'desabonnements' => DB::table('unsubscribes')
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
            'invitations_recues' => DB::table('invitations')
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
            'sessions_ouvertes' => DB::table('sessions')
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

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $encrypted = Crypt::encryptString($json);

        $token = Str::random(48);
        $path = "gdpr-exports/{$token}.enc";
        Storage::disk('local')->put($path, $encrypted);

        $expiresAt = now()->addDays(7);
        // 🔴 B14-002 — `->where('type', 'portability')` RENDAIT LE JETON MORT-NE
        // POUR L'ARTICLE 15.
        //
        // `retrieve()` retrouve l'archive par `rgpd_requests.export_token` : un
        // jeton qui n'a ete ecrit sur AUCUNE ligne n'ouvre rien. Tant que
        // `access` tombait dans le `default => ['noop' => true]` du controleur,
        // le defaut ne se voyait pas ; des que l'acces est cable sur cet export
        // — c'est le meme inventaire, et l'en-tete de ce service porte les deux
        // articles — il produirait un jeton que personne ne pourrait echanger.
        // Un lien de telechargement qui ne telecharge rien est la meme famille
        // de defaut que celle qu'on repare : une reponse qui promet plus qu'elle
        // ne fait.
        DB::table('rgpd_requests')->where('subject_email', $email)
            ->whereIn('type', self::TYPES_AVEC_EXPORT)
            ->whereNull('processed_at')
            ->update([
                'processed_at' => now(),
                'status' => 'done',
                'export_token' => hash('sha256', $token),
                'export_expires_at' => $expiresAt,
            ]);

        return ['token' => $token, 'expires_at' => $expiresAt->toIso8601String(), 'size' => strlen($encrypted)];
    }

    /**
     * 🔴 B15-012 — L'EN-TETE DE CETTE CLASSE ANNONÇAIT UN JETON « one-shot ».
     * IL NE L'A JAMAIS ÉTÉ.
     *
     * Mesure du 2026-08-22 : cette méthode retrouve la ligne par
     * `export_token` haché, rend le déchiffré, et n'écrit RIEN — pas de nullage
     * du jeton, pas de date de consommation, pas de suppression de
     * `gdpr-exports/{token}.enc`. Le lien est donc rejouable pendant les
     * 7 jours de `export_expires_at` (posés à `export()`).
     *
     * Ce n'est pas un oubli, c'est le modèle assumé ailleurs : `routes/api.php`
     * (bloc « PORTABILITÉ RGPD ») écrit noir sur blanc que la sécurité repose
     * sur la POSSESSION du secret — 48 caractères (~285 bits), stocké haché,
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
        $hash = hash('sha256', $token);
        $row = DB::table('rgpd_requests')
            ->where('export_token', $hash)
            ->where('export_expires_at', '>', now())
            ->first();
        if (! $row) {
            return null;
        }
        $path = "gdpr-exports/{$token}.enc";
        if (! Storage::disk('local')->exists($path)) {
            return null;
        }
        $encrypted = Storage::disk('local')->get($path);

        return Crypt::decryptString((string) $encrypted);
    }
}
