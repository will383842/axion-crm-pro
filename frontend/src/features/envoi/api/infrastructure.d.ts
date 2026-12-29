/**
 * Types du contrat d'API d'Envoi, zone « infrastructure ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/infrastructure.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/envoi/boites": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Boîtes d'envoi */
        get: operations["listerBoites"];
        put?: never;
        /**
         * Ajouter une boîte (propriétaire, code de confirmation)
         * @description Au seul ajout, le propriétaire saisit le mot de passe de la boîte (jamais
         *     journalisé, jamais relu) avec le code reçu par `POST /envoi/boites/ajout/code`.
         *     La boîte naît en pause (`suspension_manuelle`). Tant que le serveur n'est pas
         *     branché (lot F3-B1), la route répond encore 501 `serveur_reel_requis`.
         */
        post: operations["ajouterBoite"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/{id}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Fiche d'une boîte */
        get: operations["lireBoite"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/{id}/acces-imap": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        /**
         * Poser l'accès de relève (IMAP) d'une boîte
         * @description Permission requise, `workspaces.manage` (403 sinon). ÉCRITURE SEULE : le mot de passe est chiffré,
         *     jamais relu, jamais renvoyé ni journalisé ; aucune connexion IMAP n'est ouverte. Hôte de la liste
         *     fermée, port 993. Boîte d'un autre espace : 404.
         */
        put: operations["poserAccesImapBoite"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/{id}/reactiver": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Réactiver une boîte suspendue
         * @description Permission requise, `workspaces.manage` (403 sinon). Refusée (409) tant
         *     qu'une pause de frein ou une pause automatique est active.
         *     ENV-L4B : en-tête `X-Code-Confirmation` exigé (code de double authentification, à usage unique) ; 403 `double_auth_requise`,
         *     `confirmation_requise` ou `confirmation_refusee`, 429 `trop_d_essais`.
         */
        post: operations["reactiverBoite"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/{id}/reglages": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        /** Enregistrer la signature et le mode absence d'une boîte */
        put: operations["enregistrerReglagesBoite"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/{id}/suspendre": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Suspendre une boîte
         * @description Permission requise, `users.manage` (403 sinon).
         */
        post: operations["suspendreBoite"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/adresses": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Adresses d'envoi, une ligne par boîte (lecture seule)
         * @description Onglet « Adresses d'envoi » : domaine, palier, envoyés sur la limite, plaintes, rebonds durs, état et motif.
         *     « Reculer » passe par `/envoi/chauffe/{id}/reculer` (avec `chauffe_id`), « Mettre en pause » par `/envoi/boites/{id}/suspendre`.
         *     Il n'existe aucune route pour monter. Plaintes et refus sont comptés par domaine.
         */
        get: operations["listerAdressesEnvoi"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/ajout/code": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Demander le code de confirmation de l'ajout d'une boîte
         * @description Corps sans secret. Le code est envoyé au propriétaire ; il expire et ne sert qu'une fois,
         *     pour cette demande exacte. Au plus 3 codes en 15 minutes. `409 domaine_inconnu` si le domaine
         *     de l'adresse est absent des domaines de l'espace ; `503 transport_courriel_non_sur` si le
         *     courriel du code ne peut pas partir par un transport sûr.
         */
        post: operations["demanderCodeAjoutBoite"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/boites/test-connexion": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Tester la connexion d'une boîte avant de l'ajouter (non disponible au palier 0)
         * @description Au palier 0, l'ajout se fait par commande locale, la route répond 501.
         */
        post: operations["testerConnexionBoite"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/chauffe": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Chauffe des domaines et des adresses IP (montée en douceur par palier) */
        get: operations["lireChauffe"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/chauffe/{id}/pause": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Mettre un domaine en pause
         * @description Propriétaire seul. Seul `domaine:<nom>` est accepté : une adresse IP n'a pas de pause propre (422).
         *     Le geste est idempotent : un domaine déjà en pause reste en pause. La levée n'a pas de route ici.
         */
        post: operations["pauserChauffe"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/chauffe/{id}/reculer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Reculer une ressource d'un palier
         * @description `id` est l'identifiant opaque d'une ressource de chauffe (ex. `domaine:<ref>`),
         *     pas l'identifiant d'une boîte. Impossible en P1 (409). Un second recul le même
         *     jour ne recule pas une seconde fois. Il n'existe aucune route pour avancer.
         */
        post: operations["reculerChauffe"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/configuration": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Configuration versionnée (courante et prête) */
        get: operations["lireConfiguration"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/configuration/appliquer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Appliquer la version prête (fermé, 409 au palier 0, l'Applicateur n'est jamais appelé)
         * @description Seul geste qui changerait le vrai serveur ; reste fermé tant qu'un ADR de K17 ne l'ouvre pas. Propriétaire seul.
         */
        post: operations["appliquerConfiguration"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/configuration/versions/{numero}/revenir": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Revenir à une version précédente (fermé, 409 au palier 0, l'Applicateur n'est jamais appelé)
         * @description Même raison que `appliquer`. Propriétaire seul.
         */
        post: operations["revenirConfiguration"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/domaines": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Domaines d'envoi */
        get: operations["listerDomaines"];
        put?: never;
        /**
         * Ajouter un domaine (rend les enregistrements DNS à publier à la main)
         * @description R15 — propriétaire seul (403 sinon). Enregistre le domaine avec son flux ; n'écrit RIEN dans un DNS.
         *     Le nom est normalisé (minuscules, IDN en punycode) ; une adresse IP, un domaine interne ou réservé
         *     (`localhost`, `.local`, `.internal`, `.invalid`, `.test`, `.example`…) ou un nom trop long donne 422.
         *     Rejouer le même domaine ne crée pas de doublon : 200 avec le domaine existant (201 à la création).
         */
        post: operations["ajouterDomaine"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/domaines/{id}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Fiche d'un domaine sur 30 jours */
        get: operations["lireDomaine"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/domaines/{id}/dkim": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Clés de signature DKIM d'un domaine et enregistrements DNS à copier
         * @description EM-14 — `users.manage`. Lecture en base seule : aucun appel réseau. Ne contient jamais de clé privée : elle reste sur le serveur d'envoi.
         *     `disponible` est faux tant qu'aucun serveur d'envoi n'est configuré ; `message` dit alors pourquoi, en clair.
         */
        get: operations["lireDkim"];
        put?: never;
        /**
         * Demander au serveur d'envoi de créer une clé DKIM
         * @description EM-14 — propriétaire seul (403 sinon), jamais par jeton d'API. En-tête `X-Code-Confirmation` exigé : code à usage unique demandé par
         *     `POST /envoi/domaines/{id}/dkim/code`, lié à cet espace, ce domaine, cette clé et ce sélecteur (403 `code_requis` ou `code_refuse`).
         *     La clé privée est créée sur le serveur d'envoi et n'en sort jamais. Une clé existante n'est jamais remplacée (409 `cle_deja_presente`).
         *     Autres 409 : `dkim_non_disponible`, `domaine_non_autorise`, `selecteur_invalide`. 503 `serveur_injoignable` : refaire la demande, la clé
         *     déjà créée est retrouvée. Une nouvelle clé, ou une demande restée sans réponse, retire le feu vert ; un essai à blanc ne compte ensuite
         *     que s'il a commencé après la déclaration de mise en service (`manuel.dkim_secours_publie`). 10 demandes en 10 minutes (429 au-delà).
         */
        post: operations["creerCleDkim"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/domaines/{id}/dkim/code": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Envoyer au propriétaire le code qui confirme la création d'une clé
         * @description EM-14 — propriétaire seul, jamais par jeton d'API. Même code que les autres réglages d'envoi : 10 minutes, 5 essais, 3 codes par quart
         *     d'heure pour tout l'espace (429 `code_trop_frequent`). 409 si la création n'est pas disponible ou si la clé existe déjà, 503 si le courriel ne part pas.
         */
        post: operations["demanderCodeDkim"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/domaines/{id}/dmarc": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * DMARC progressif — poser un RAPPEL (la politique se change dans le DNS, par un humain)
         * @description R15 — propriétaire seul. Enregistre un rappel ; ne publie rien (`applique` vaut toujours faux).
         */
        post: operations["avancerDmarc"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/domaines/{id}/dns/verifier": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Vérifier les enregistrements DNS
         * @description R15 — propriétaire seul. Lit en base le dernier résultat du contrôle DNS (écrit par la tâche planifiée `envoi:controle-dns`) : aucun appel réseau dans la requête. Limitée à 6 appels par minute et par compte (429 au-delà).
         *     N'interroge que les domaines de l'espace courant : domaine d'un autre espace ou inconnu = 404.
         */
        post: operations["verifierDns"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/listes-noires": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Présence des domaines et adresses IP sur les listes noires */
        get: operations["listerListesNoires"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/mise-en-route": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Mise en route de l'envoi, étape par étape (lecture seule, sans réseau) */
        get: operations["lireMiseEnRoute"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/serveurs": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Serveurs et adresses IP */
        get: operations["listerServeurs"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/serveurs/{id}/adresses-ip": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Ajouter une adresse IP (prépare une version « prête » de configuration, n'applique rien)
         * @description R15 — propriétaire seul. Le paquet est généré et validé, une version `prete` est notée (empreinte seulement) ;
         *     l'adresse n'est ni conservée ni renvoyée. Serveur ou domaine d'un autre espace = 404 ; flux différent de celui du domaine = 422.
         */
        post: operations["ajouterAdresseIp"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/serveurs/{id}/sante": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Santé d'un serveur d'envoi, file et paliers de chauffe de ses adresses IP */
        get: operations["lireSanteServeur"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/serveurs/{id}/test": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Lancer le test du serveur (fermé au palier 0, 409 « envoi fermé », aucun envoi)
         * @description R15 — propriétaire seul. Serveur d'un autre espace = 404 ; sinon 409 `envoi_ferme`, sans rien envoyer.
         */
        post: operations["lancerTestServeur"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
}
export type webhooks = Record<string, never>;
export interface components {
    schemas: {
        /** @description Accès de relève d'une boîte. Écriture seule ; le mot de passe n'est jamais relu. */
        AccesImapBoite: {
            /** @enum {string} */
            hote: "imap.gmail.com" | "imap.mail.yahoo.com" | "imap.orange.fr" | "imap.mail.ovh.net" | "ssl0.ovh.net" | "imap.zoho.com" | "imappro.zoho.com" | "imap.zoho.eu" | "imappro.zoho.eu" | "mail.infomaniak.com";
            /** Format: email */
            identifiant: string;
            /** @enum {integer} */
            port: 993;
            /** Format: password */
            secret: string;
        };
        AdresseEnvoi: {
            adresse: string;
            /** @description Identifiant de la ressource de chauffe à reculer (`domaine:<nom>`). */
            chauffe_id: string;
            domaine: string;
            envoyes_aujourdhui: number;
            /** @enum {string} */
            etat: "active" | "en_pause" | "bloquee" | "marquee_spam";
            id: components["schemas"]["Identifiant"];
            limite_envoi: number;
            motif: string | null;
            palier: components["schemas"]["PalierChauffe"];
            peut_pauser: boolean;
            peut_reculer: boolean;
            plaintes_7j: number;
            rebonds_durs_7j: number;
        };
        AdresseIp: {
            /** @description Adresse IP. En démo, plages de documentation seulement (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24). */
            adresse: string;
            domaine_id: components["schemas"]["Identifiant"];
            envoyes_aujourdhui: number;
            flux: components["schemas"]["FluxEnvoi"];
            statut: components["schemas"]["StatutBoite"];
        };
        /** @description Demande d'ajout, avec le mot de passe (au seul ajout) et le code de confirmation. */
        AjoutBoite: components["schemas"]["DemandeAjoutBoite"] & {
            code: string;
            /** Format: password */
            secret: string;
        };
        BoiteAjoutee: {
            /** @enum {string} */
            etat: "en_pause";
            id: components["schemas"]["Identifiant"];
            /** @enum {string} */
            pause_motif: "suspension_manuelle";
        };
        /**
         * @description Boîte d'envoi. Elle n'a plus de chauffe propre : la montée en douceur se
         *     lit par domaine et par adresse IP (`GET /envoi/chauffe`). Jamais d'identifiants
         *     chiffrés, d'hôte ni de port dans la liste ni dans la fiche.
         */
        BoiteResume: {
            /** Format: email */
            adresse: string;
            /** @description Identifiant du domaine de la boîte ; nul si ce domaine n'est pas enregistré dans l'espace. */
            domaine_id: components["schemas"]["Identifiant"] | null;
            envoyes_aujourdhui: number;
            etat: components["schemas"]["EtatFeu"];
            id: components["schemas"]["Identifiant"];
            nom_affiche: string;
            /** @description Limite réellement appliquée aujourd'hui par la porte d'envoi. */
            quota_jour: number;
            reponses_7j: number;
            statut: components["schemas"]["StatutBoite"];
            /** @description Boîte suspendue en base (le geste possible est alors « Réactiver »). */
            suspendue?: boolean;
            /** @description Refus (durs et mous) sur 7 jours, en pourcentage ; nul tant qu'il n'est pas mesurable (aucun envoi, ou source des refus mous absente). */
            taux_refus: number | null;
        };
        /** @description Position d'un domaine dans la montée en douceur. */
        Chauffe: {
            jours_effectifs: number;
            palier: components["schemas"]["PalierChauffe"];
            /** @description Date jusqu'à laquelle le palier est tenu (frein, pause manuelle ou inactivité), sinon nul. */
            tenu_jusqu_au: string | null;
            total_palier: number;
        };
        /** @enum {string} */
        ClassementReponse: "interesse" | "pas_maintenant" | "question" | "refus" | "stop" | "absence" | "a_rattacher";
        CleDkim: {
            demandee_le: components["schemas"]["Horodatage"];
            /** @description Enregistrement DNS à copier ; nul tant que la clé n'est pas reçue. */
            enregistrement: components["schemas"]["EnregistrementDkim"] | null;
            /**
             * @description sans_reponse : demande partie sans réponse valable, à refaire.
             * @enum {string}
             */
            etat: "creee" | "sans_reponse";
            role: components["schemas"]["RoleDkim"];
            selecteur: string;
        };
        ClesDkim: {
            cles: components["schemas"]["CleDkim"][];
            /** @description Vrai si une clé peut être demandée maintenant. */
            disponible: boolean;
            /** @description Phrase à afficher quand la création n'est pas disponible ; vide sinon. */
            message: string;
            /** @enum {string|null} */
            raison: "serveur_non_configure" | "envoi_eteint" | "code_non_disponible" | null;
        };
        Configuration: {
            /** @description Nulle tant qu'aucune version n'a été appliquée. */
            courante: components["schemas"]["VersionConfiguration"] | null;
            historique: components["schemas"]["VersionConfiguration"][];
            prete: components["schemas"]["VersionConfiguration"] | null;
        };
        /** @description Demande d'ajout d'une boîte, sans le mot de passe. */
        DemandeAjoutBoite: {
            /** Format: email */
            adresse: string;
            /** @enum {string} */
            chiffrement: "tls" | "starttls";
            hote: string;
            port: number;
            utilisateur: string;
        };
        DemandeDkim: {
            role: components["schemas"]["RoleDkim"];
        };
        DomaineResume: {
            /**
             * @description Adaptateur d'envoi du domaine (lecture seule, changé par commande locale).
             * @enum {string}
             */
            adaptateur?: "faux" | "kumo" | "smtp";
            ajoute_le: components["schemas"]["Horodatage"];
            boites: number;
            chauffe: components["schemas"]["Chauffe"] | null;
            /** @description Politique DMARC publiée ; nulle tant qu'elle n'est pas connue. */
            dmarc: components["schemas"]["PolitiqueDmarc"] | null;
            /** @description DMARC progressif — politique plus stricte que celle lue ; nulle si elle est inconnue ou déjà la plus stricte. */
            dmarc_prochaine_etape: {
                /** @description Rappel noté par le propriétaire ; nul sans rappel. La politique se change à la main, dans le DNS. */
                le: components["schemas"]["Horodatage"] | null;
                politique: components["schemas"]["PolitiqueDmarc"];
            } | null;
            etat: components["schemas"]["EtatFeu"];
            id: components["schemas"]["Identifiant"];
            listes_noires: number;
            /** @description Faux : aucun contrôle concluant, le domaine n'est donc pas dit « propre ». */
            listes_noires_controlees?: boolean;
            nom: string;
        };
        EnregistrementDkim: {
            /** @description La même valeur coupée en morceaux de 255 caractères au plus, pour les hébergeurs qui le demandent. */
            chaines: string[];
            nom: string;
            /** @constant */
            type: "TXT";
            valeur: string;
        };
        EnregistrementDns: {
            /** @enum {string} */
            etat: "ok" | "absent" | "different";
            nom: string;
            /**
             * @description Ce que l'enregistrement sert à faire.
             * @enum {string}
             */
            role: "spf" | "dkim" | "dmarc" | "ptr" | "mta_sts" | "helo" | "tls_rpt" | "bounce_mx" | "bounce_spf";
            /** @enum {string} */
            type: "A" | "AAAA" | "TXT" | "CNAME" | "MX" | "PTR";
            valeur: string;
        };
        Erreur: {
            details?: {
                [key: string]: string[];
            };
            /** @description Code machine stable (ex. `non_trouve`, `validation`, `envois_arretes`). */
            error: string;
            /** @description Phrase en français, au vouvoiement, affichable telle quelle. */
            message: string;
        };
        EtapeMiseEnRoute: {
            /** @enum {string} */
            code: "domaine" | "dns" | "signature" | "boite" | "serveur" | "chauffe" | "test";
            detail: string;
            /** @enum {string} */
            etat: "pret" | "a_faire" | "a_verifier";
            lien: {
                libelle: string;
                vers: string;
            } | null;
            que_faire: string | null;
            titre: string;
        };
        /**
         * @description Feu de santé (vert bon, ambre attention, rouge arrêté, bleu en montée, gris inconnu).
         * @enum {string}
         */
        EtatFeu: "vert" | "ambre" | "rouge" | "bleu" | "gris";
        EvenementEnvoi: {
            /** Format: email */
            adresse: string;
            boite_id: components["schemas"]["Identifiant"];
            campagne_id: components["schemas"]["Identifiant"];
            code_serveur: string | null;
            destinataire_id: components["schemas"]["Identifiant"] | null;
            id: components["schemas"]["Identifiant"];
            /** @description Explication en français (code serveur traduit). */
            libelle: string | null;
            survenu_le: components["schemas"]["Horodatage"];
            type: components["schemas"]["TypeEvenementEnvoi"];
        };
        /**
         * @description Ce que donnerait un STOP étendu à toute l'organisation, avant de le demander. Présent dans le détail d'une réponse, et dans la
         *     liste pour une réponse traitée classée « stop ».
         */
        ExtensionStop: {
            /**
             * @description `enregistree` : un STOP sans date de fin vaut déjà pour cette entreprise. `entreprise_inconnue` (aucune entreprise certaine,
             *     ou plusieurs possibles) et `sans_siren` : l'extension est impossible. `inconnu` : l'état n'a pas pu être lu.
             * @enum {string}
             */
            etat: "possible" | "enregistree" | "entreprise_inconnue" | "sans_siren" | "inconnu";
            /** @description L'entreprise est exclue des campagnes aujourd'hui (STOP ou liste du site). Nul si l'état est `inconnu`. */
            exclue: boolean | null;
            /** @description Entreprise visée (fiche gardée après une fusion). */
            organisation: string | null;
        };
        /** @enum {string} */
        FluxEnvoi: "prospection" | "lettre";
        /** @description Le terme qui limite le budget du jour. */
        GoulotChauffe: {
            libelle: string;
            ressource_id: string | null;
            terme: components["schemas"]["TermeGoulot"];
        };
        /**
         * Format: date-time
         * @description Date et heure ISO 8601 (UTC).
         */
        Horodatage: string;
        /**
         * @description Identifiant stable, opaque.
         * @example cmp-01
         */
        Identifiant: string;
        JourActivite: {
            envoyes: number;
            /** Format: date */
            jour: string;
            plaintes: number;
            rebonds_durs: number;
            rebonds_mous: number;
            remis: number;
            reponses: number;
        };
        ListeNoire: {
            element: string;
            /** @description Adresse de la demande de retrait de la liste (vide si l'élément est propre). */
            lien_retrait: string | null;
            liste: string;
            present: boolean;
            /** @description Fiche « que faire » en français (vide si l'élément est propre). */
            que_faire: string | null;
            verifie_le: components["schemas"]["Horodatage"];
        };
        MiseEnRoute: {
            domaine_id: string | null;
            domaines: {
                id: string;
                nom: string;
            }[];
            envois_reels_actifs: boolean;
            etapes: components["schemas"]["EtapeMiseEnRoute"][];
            resume: {
                a_faire: number;
                a_verifier: number;
                prets: number;
            };
        };
        /** @description Pendant l'absence, la boîte n'envoie plus et les réponses automatiques sont mises de côté. */
        ModeAbsence: {
            actif: boolean;
            jusqu_au: string | null;
            message: string | null;
        };
        /**
         * @description Palier de la montée en douceur (P1 le plus bas, P8 le plus haut).
         * @enum {string}
         */
        PalierChauffe: "P1" | "P2" | "P3" | "P4" | "P5" | "P6" | "P7" | "P8";
        PalierTable: {
            jours_max: number;
            jours_min: number;
            palier: components["schemas"]["PalierChauffe"];
            total_jour: number;
        };
        /** @enum {string} */
        PolitiqueDmarc: "none" | "quarantine" | "reject";
        ReglagesBoite: {
            mode_absence: components["schemas"]["ModeAbsence"];
            signature: string;
        };
        ReponseResume: {
            boite_id: components["schemas"]["Identifiant"];
            campagne_id: components["schemas"]["Identifiant"] | null;
            /** @description Nom de la campagne à laquelle la personne répond ; nul si elle est inconnue ou s'il y en a plusieurs. */
            campagne_nom?: string | null;
            classement: components["schemas"]["ClassementReponse"];
            /** Format: email */
            de: string;
            destinataire_id: components["schemas"]["Identifiant"] | null;
            extension_stop?: components["schemas"]["ExtensionStop"];
            extrait: string;
            id: components["schemas"]["Identifiant"];
            nom: string | null;
            objet: string;
            organisation: string | null;
            prenom: string | null;
            recue_le: components["schemas"]["Horodatage"];
            suggestion: {
                classement: components["schemas"]["ClassementReponse"];
                confiance: number;
            };
            traitee: boolean;
        };
        RessourceChauffe: {
            /** @description Vrai si la ressource est en pause (domaine seulement ; une IP n'a pas de pause propre). */
            en_pause?: boolean;
            envoyes_aujourdhui: number;
            /** @description Identifiant opaque (ex. `domaine:<ref>`). */
            id: string;
            jours_avant_palier_suivant: number | null;
            jours_effectifs: number;
            libelle: string;
            motif_pause?: string | null;
            motif_tenue: ("frein" | "manuel" | "inactivite") | null;
            palier: components["schemas"]["PalierChauffe"];
            peut_pauser?: boolean;
            peut_reculer: boolean;
            /** @description Plaintes sur 7 jours glissants (domaine seulement ; nul pour une adresse IP, non mesurée). */
            plaintes_7j?: number | null;
            /** @description Rebonds durs sur 7 jours glissants (domaine seulement ; nul pour une adresse IP). */
            rebonds_durs_7j?: number | null;
            tenu_jusqu_au: string | null;
            total_palier: number;
            /** @enum {string} */
            type: "ip" | "domaine";
        };
        /** @enum {string} */
        RoleDkim: "principal" | "secours";
        SanteServeur: {
            /** @description Messages en attente d'envoi sur ce serveur (nul si non mesuré). */
            en_file: number | null;
            /** @description Nul si non mesuré. */
            en_ligne_depuis_jours: number | null;
            /** @description Paliers de chauffe des adresses IP en montée. */
            paliers: {
                adresse: string;
                jour: number;
                plafond_aujourdhui: number;
                sur: number;
            }[];
            serveur_id: components["schemas"]["Identifiant"];
            /** @description Dernier test du serveur (nul s'il n'est pas conservé). */
            test: {
                etapes: {
                    libelle: string;
                    ok: boolean;
                }[];
                fait_le: components["schemas"]["Horodatage"];
            } | null;
        };
        ServeurResume: {
            adresses_ip: components["schemas"]["AdresseIp"][];
            etat: components["schemas"]["EtatFeu"];
            id: components["schemas"]["Identifiant"];
            nom: string;
            /** @description Version de configuration appliquée ; nulle si aucune n'a été appliquée. */
            version_configuration: number | null;
        };
        /**
         * @description Statut d'une boîte ou d'une adresse IP ; `inconnu` (ajouté de façon compatible) quand la santé n'est pas mesurable.
         * @enum {string}
         */
        StatutBoite: "prete" | "ralentie" | "en_chauffe" | "suspendue" | "inconnu";
        /** @enum {string} */
        StatutCampagne: "brouillon" | "a_valider" | "programmee" | "en_cours" | "en_pause" | "terminee" | "arretee";
        /** @enum {string} */
        TermeGoulot: "courbe_ip" | "courbe_domaine" | "plafond_boites" | "plafond_serveur" | "capacite_reponse";
        /** @description Valeur de chaque terme du budget (nul si le terme ne s'applique pas). */
        TermesChauffe: {
            capacite_reponse: number | null;
            courbe_domaine: number | null;
            courbe_ip: number | null;
            plafond_boites: number | null;
            plafond_serveur: number | null;
        };
        /** @enum {string} */
        TypeEvenementEnvoi: "remis" | "rebond_dur" | "rebond_mou" | "plainte" | "desinscription" | "reponse";
        VersionConfiguration: {
            appliquee_le: components["schemas"]["Horodatage"] | null;
            changements: {
                libelle: string;
                /** @enum {string} */
                sorte: "ajout" | "retrait" | "modification";
            }[];
            creee_le: components["schemas"]["Horodatage"];
            /** @description Empreinte SHA-256 du paquet (jamais son contenu). */
            empreinte?: string;
            numero: number;
            /** @description Qui a appliqué la version (prénom, ou « Système »). */
            par: string | null;
            /** @enum {string} */
            resultat: "prete" | "appliquee" | "remplacee" | "retour_automatique" | "invalide" | "retour_arriere" | "derive_refusee" | "incertaine";
        };
    };
    responses: {
        /** @description Boîte après le geste. */
        Boite: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["BoiteResume"];
            };
        };
        /** @description Configuration versionnée. */
        Configuration: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Configuration"];
            };
        };
        /** @description Erreur, avec un message en français. */
        Erreur: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Erreur"];
            };
        };
    };
    parameters: {
        Identifiant: components["schemas"]["Identifiant"];
    };
    requestBodies: never;
    headers: never;
    pathItems: never;
}
export type $defs = Record<string, never>;
export interface operations {
    listerBoites: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Boîtes. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["BoiteResume"][];
                        /** @description Envois possibles aujourd'hui, toutes limites comprises, et ce qui les borne. */
                        volume_jour?: {
                            /** @enum {string} */
                            limite: "boites" | "budget" | "plafond" | "arret";
                            possibles: number;
                        };
                    };
                };
            };
            403: components["responses"]["Erreur"];
        };
    };
    ajouterBoite: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["AjoutBoite"];
            };
        };
        responses: {
            /** @description Boîte créée, en pause. */
            201: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["BoiteAjoutee"];
                };
            };
            403: components["responses"]["Erreur"];
            /** @description Code invalide (faux, expiré, consommé, 5 essais, demande différente) ou boîte existante. */
            409: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
            422: components["responses"]["Erreur"];
            501: components["responses"]["Erreur"];
        };
    };
    lireBoite: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Boîte, 30 jours d'activité et derniers refus. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        boite: components["schemas"]["BoiteResume"];
                        derniers_refus: components["schemas"]["EvenementEnvoi"][];
                        jours: components["schemas"]["JourActivite"][];
                        reglages: components["schemas"]["ReglagesBoite"];
                        reponses: components["schemas"]["ReponseResume"][];
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    poserAccesImapBoite: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["AccesImapBoite"];
            };
        };
        responses: {
            /** @description Accès posé (la dernière ligne fait foi). */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @enum {string} */
                        acces: "pose";
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    reactiverBoite: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Boite"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    enregistrerReglagesBoite: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["ReglagesBoite"];
            };
        };
        responses: {
            /** @description Réglages enregistrés. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ReglagesBoite"];
                };
            };
            404: components["responses"]["Erreur"];
            501: components["responses"]["Erreur"];
        };
    };
    suspendreBoite: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Boite"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    listerAdressesEnvoi: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Une ligne par boîte de l'espace courant. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["AdresseEnvoi"][];
                    };
                };
            };
            403: components["responses"]["Erreur"];
        };
    };
    demanderCodeAjoutBoite: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["DemandeAjoutBoite"];
            };
        };
        responses: {
            /** @description Code envoyé. */
            202: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** Format: date-time */
                        expire_le: string;
                    };
                };
            };
            403: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
            503: components["responses"]["Erreur"];
        };
    };
    testerConnexionBoite: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    /** Format: email */
                    adresse: string;
                    domaine_id: components["schemas"]["Identifiant"];
                };
            };
        };
        responses: {
            /** @description Résultat du test, étape par étape. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        etapes: {
                            libelle: string;
                            ok: boolean;
                        }[];
                        reussi: boolean;
                    };
                };
            };
            501: components["responses"]["Erreur"];
        };
    };
    lireChauffe: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Budget du jour, goulot, ressources en chauffe et table des paliers. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Nombre d'envois permis aujourd'hui, tous termes confondus. */
                        budget_du_jour: number;
                        goulot: components["schemas"]["GoulotChauffe"];
                        /** Format: date */
                        jour: string;
                        paliers: components["schemas"]["PalierTable"][];
                        /** @description Plafond d'envois par boîte et par jour (150 en V0). */
                        plafond_boite: number;
                        ressources: components["schemas"]["RessourceChauffe"][];
                        termes: components["schemas"]["TermesChauffe"];
                    };
                };
            };
            403: components["responses"]["Erreur"];
        };
    };
    pauserChauffe: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: string;
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description La ressource après la mise en pause. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["RessourceChauffe"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    reculerChauffe: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: string;
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description La ressource après le recul. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["RessourceChauffe"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    lireConfiguration: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Configuration"];
        };
    };
    appliquerConfiguration: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            403: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    revenirConfiguration: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                numero: number;
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            403: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    listerDomaines: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Domaines. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["DomaineResume"][];
                        dmarc?: {
                            /** @description Politique lue, pas encore « reject ». */
                            a_durcir: number;
                            inconnus: number;
                        };
                        /** @description Date d'expiration de chaque domaine (identifiant du domaine -> date). */
                        expirations: {
                            [key: string]: components["schemas"]["Horodatage"];
                        };
                        /**
                         * @description Garde anti-dispersion : nombre de domaines utilisés et limite
                         *     (trois domaines par serveur d'envoi). Au-delà, l'ajout est refusé.
                         */
                        garde_dispersion: {
                            limite: number;
                            utilises: number;
                        };
                    };
                };
            };
        };
    };
    ajouterDomaine: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    /** @enum {string} */
                    flux: "prospection" | "lettre" | "reseau";
                    nom: string;
                };
            };
        };
        responses: {
            /** @description Domaine déjà enregistré (rejeu) et enregistrements à publier. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        dns: components["schemas"]["EnregistrementDns"][];
                        domaine: components["schemas"]["DomaineResume"];
                    };
                };
            };
            /** @description Domaine et enregistrements à créer. */
            201: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        dns: components["schemas"]["EnregistrementDns"][];
                        domaine: components["schemas"]["DomaineResume"];
                    };
                };
            };
            403: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    lireDomaine: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Domaine, DNS, 30 jours, listes noires. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Journée du domaine, avec les limites de la porte d'envoi. */
                        aujourdhui: {
                            en_pause: boolean;
                            envoyes: number;
                            quota: number;
                        };
                        /** @description Campagnes programmées, en cours ou en pause qui partent de ce domaine. */
                        campagnes: {
                            id: components["schemas"]["Identifiant"];
                            nom: string;
                            public: string;
                            /** @description Sans boîte choisie : premier domaine prêt. */
                            repli: boolean;
                            statut: components["schemas"]["StatutCampagne"];
                        }[];
                        dns: components["schemas"]["EnregistrementDns"][];
                        /** @description Dernier contrôle DNS planifié ; nul s'il n'a jamais eu lieu. */
                        dns_controle_le?: components["schemas"]["Horodatage"] | null;
                        domaine: components["schemas"]["DomaineResume"];
                        /** @description Nul si la date d'expiration n'est pas conservée. */
                        expire_le: components["schemas"]["Horodatage"] | null;
                        jours: components["schemas"]["JourActivite"][];
                        listes_noires: components["schemas"]["ListeNoire"][];
                    };
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    lireDkim: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Clés du domaine. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ClesDkim"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    creerCleDkim: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["DemandeDkim"];
            };
        };
        responses: {
            /** @description Clé créée ; état complet du domaine. */
            201: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ClesDkim"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
            503: components["responses"]["Erreur"];
        };
    };
    demanderCodeDkim: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["DemandeDkim"];
            };
        };
        responses: {
            /** @description Code envoyé. */
            202: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @constant */
                        envoye: true;
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
            503: components["responses"]["Erreur"];
        };
    };
    avancerDmarc: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    politique: components["schemas"]["PolitiqueDmarc"];
                    rappel_le?: components["schemas"]["Horodatage"];
                };
            };
        };
        responses: {
            /** @description Rappel enregistré. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @constant */
                        applique: false;
                        domaine: components["schemas"]["DomaineResume"];
                        message: string;
                        rappel: {
                            politique: components["schemas"]["PolitiqueDmarc"];
                            rappel_le: components["schemas"]["Horodatage"] | null;
                        };
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    verifierDns: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description État de chaque enregistrement. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /**
                         * @description État du dernier contrôle : jamais (jamais contrôlé), perime (plus de 48 h), incomplet (un enregistrement non contrôlé), ko (point bloquant).
                         * @enum {string}
                         */
                        controle: "ok" | "ko" | "jamais" | "perime" | "incomplet";
                        /** Format: date-time */
                        controle_le: string | null;
                        dns: components["schemas"]["EnregistrementDns"][];
                        message: string;
                        pause: boolean;
                        /** @description Vrai seulement si tous les enregistrements du plan ont été contrôlés, sans point bloquant en échec, il y a moins de 48 h. */
                        pret: boolean;
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    listerListesNoires: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Une ligne par liste et par élément surveillé. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ListeNoire"][];
                    };
                };
            };
        };
    };
    lireMiseEnRoute: {
        parameters: {
            query?: {
                domaine_id?: string;
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Les sept étapes pour le domaine choisi. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["MiseEnRoute"];
                };
            };
            401: components["responses"]["Erreur"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    listerServeurs: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Serveurs. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ServeurResume"][];
                    };
                };
            };
        };
    };
    ajouterAdresseIp: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    adresse: string;
                    domaine_id: components["schemas"]["Identifiant"];
                    flux: components["schemas"]["FluxEnvoi"];
                };
            };
        };
        responses: {
            200: components["responses"]["Configuration"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    lireSanteServeur: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Santé du serveur. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["SanteServeur"];
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    lancerTestServeur: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
}
