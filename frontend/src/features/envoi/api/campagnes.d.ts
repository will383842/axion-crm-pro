/**
 * Types du contrat d'API d'Envoi, zone « campagnes ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/campagnes.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/envoi/campagnes": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Liste des campagnes */
        get: operations["listerCampagnes"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Fiche de suivi d'une campagne */
        get: operations["lireCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/arreter": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Arrêter une campagne (les inscriptions sont fermées, jamais supprimées)
         * @description Réservé au propriétaire. Une campagne programmée sans séquence ne peut pas être arrêtée (`sans_sequence`). Mêmes codes
         *     de refus 409 que `lancer` pour la concurrence et les clés ; arrêter n'est jamais bloqué par un frein.
         */
        post: operations["arreterCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/date": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Changer la date du prochain envoi */
        post: operations["changerDateCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/destinataires": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Destinataires et état par destinataire */
        get: operations["listerDestinatairesCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/destinataires/export": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Export CSV des destinataires (droits `data.export` et `contacts.view_pii` ; adresses et organisations opposées retirées) */
        get: operations["exporterDestinatairesCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/dupliquer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Dupliquer une campagne (brouillon) */
        post: operations["dupliquerCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/forcer-liens": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Forcer les motifs forçables du contrôle des liens pour un ensemble d'hôtes (tracé, ajout seul)
         * @description Réservé à l'opérateur plateforme (liste d'identifiants posée dans l'environnement), jamais par jeton d'API. En-tête
         *     `X-Code-Confirmation` exigé. 403 `operateur_requis`, `jeton_refuse`, `confirmation_requise` ou `confirmation_refusee`.
         *     Le forçage est lié au contenu de la campagne et à l'ensemble exact des hôtes ; les motifs non forçables restent bloquants.
         *     409, avant toute demande de code, si un hôte est retenu pour lui-même : `hote_suspendu` (liste noire), `lien_injoignable`
         *     (ne répond pas) ou `controle_en_attente` (pas encore de contrôle favorable récent). Rien n'est alors écrit.
         */
        post: operations["forcerLiensCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/journal": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Journal en phrases simples, le plus récent d’abord */
        get: operations["lireJournalCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/lancer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Lancer une campagne programmée (la préparation doit être terminée, ou en cours avec un calendrier plein ; rien ne part tant que l'envoi réel est fermé)
         * @description Réservé au propriétaire. Refus 409 (champ `error`) : `transition_refusee`, `sans_sequence`, `materialisation_en_cours`,
         *     `materialisation_bloquee`, `aucun_destinataire`, `frein_arret_general`, `frein_pause_automatique`, `reprise_refusee_base`,
         *     `concurrence`, `version_perimee`, `cle_reutilisee`. Aucun refus n'écrit quoi que ce soit.
         *     ENV-L4B : en-tête `X-Code-Confirmation` exigé (code de double authentification, à usage unique) ; 403 `double_auth_requise`,
         *     `confirmation_requise` ou `confirmation_refusee`, 429 `trop_d_essais`.
         */
        post: operations["lancerCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/liens": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Messages retenus par le contrôle des liens et autorisations passées (lecture seule)
         * @description Effectifs par message de la séquence et par ensemble d'hôtes, sans nommer personne. `hotes` est l'ensemble exact à renvoyer à
         *     `forcer-liens`. `peut_autoriser` : la personne connectée est propriétaire ET opérateur de la plateforme. En mode `avertir`,
         *     le contrôle des liens signale sans retenir, sauf un hôte suspendu (liste noire) ou un lien de désinscription injoignable. Une autorisation est sans effet tant que l'hôte n'est pas autorisé sur le serveur d'envoi (limites.json).
         */
        get: operations["lireLiensCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/nouveaux": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Combien d’entreprises la préparation retiendrait aujourd’hui (à la demande, rien n’est inscrit) */
        get: operations["compterNouvellesEntreprises"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/passages": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Les passages de la campagne (sa famille), du premier au dernier */
        get: operations["listerPassagesCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/pause": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Mettre en pause (rien n'est perdu) */
        post: operations["mettreCampagneEnPause"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/reprise": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Reprendre une campagne en pause
         * @description Même confirmation forte que `lancer` (en-tête `X-Code-Confirmation`, mêmes refus 403 et 429).
         */
        post: operations["reprendreCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/terminer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Terminer définitivement (relances comprises ; les réponses restent traitées) */
        post: operations["terminerCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/calendrier": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Calendrier des envois prévus et passés */
        get: operations["calendrierCampagnes"];
        put?: never;
        post?: never;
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
        AutorisationLiens: {
            /** @description Faux si la campagne a été réécrite depuis, ou si son auteur n'est plus opérateur. */
            en_vigueur: boolean;
            hotes: string[];
            id: number;
            le: components["schemas"]["Horodatage"];
            motif: string;
            par: string;
        };
        BilanCampagne: {
            /** @description Visés moins retenus ; les motifs en font la somme. */
            ecartes: number;
            motifs: {
                cle: string;
                libelle: string;
                nombre: number;
            }[];
            partis: number;
            /** @description La préparation avance encore. */
            provisoire: boolean;
            retenus: number;
            /** @description Fiches de la cible, une par entreprise. */
            vises: number;
        };
        /**
         * @description Campagne telle que le suivi la montre (R09). Par rapport à `CampagneResume` : `ab_objet` est retiré (pas de test A/B)
         *     et `etapes` va de 1 à 3. Au palier 0, `envoi_ferme` est vrai : « en_cours » n'existe pas, l'écran dit
         *     « programmée, envoi fermé ». Les compteurs restent à 0 tant que la campagne n'a pas de séquence.
         */
        CampagneSuivi: {
            /** @description Campagne programmée : fin du délai d'annulation de la validation ; « Lancer » attend jusque-là. Nul sinon, et dans la réponse des gestes. */
            annulable_jusqua?: components["schemas"]["Horodatage"] | null;
            /**
             * @description « Bloquée, pourquoi » (B8-A) : la première raison vraie, dans l'ordre fermé reglage_non_applique, preparation_bloquee,
             *     aucun_destinataire, segment_incomplet, frein_arret_general, frein_pause_automatique, domaine_non_regle, domaine_reserve_clients, sequence_en_pause, cible_indisponible, domaine_trop_recent, identite_incomplete, type_entreprises_ferme, reports_passerelle, envois_reportes. Nul hors des statuts
             *     programmee, en_cours et en_pause, et quand rien ne bloque. Le message ne contient ni adresse ni nom de personne.
             */
            blocage?: {
                /** @enum {string} */
                code: "reglage_non_applique" | "preparation_bloquee" | "aucun_destinataire" | "segment_incomplet" | "frein_arret_general" | "frein_pause_automatique" | "domaine_non_regle" | "domaine_reserve_clients" | "sequence_en_pause" | "cible_indisponible" | "domaine_trop_recent" | "identite_incomplete" | "type_entreprises_ferme" | "reports_passerelle" | "envois_reportes";
                message: string;
            } | null;
            boites: components["schemas"]["Identifiant"][];
            cible: components["schemas"]["CibleCampagne"];
            cree_le: components["schemas"]["Horodatage"];
            /**
             * @description Domaine d'envoi (liste et fiche ; absent des réponses aux gestes). `boites` : celui des boîtes choisies ; `sequence` : sans boîte
             *     choisie, celui déjà pris par la séquence ; `repli` : premier domaine prêt ; `reseau` : flux du réseau. Nom nul : indéterminé.
             */
            domaine?: {
                nom: string | null;
                /** @enum {string} */
                origine: "boites" | "sequence" | "repli" | "reseau";
            };
            /** @description Vrai tant que l'envoi réel est fermé (palier 0): aucune campagne ne part. */
            envoi_ferme: boolean;
            /** @description MESSAGES envoyés, relances comprises : ne se compare pas à `total`. */
            envoyes: number;
            etapes: number;
            /**
             * @description Pause posée par le frein par campagne (rebonds, oppositions, plaintes). Lu dans la dernière ligne du journal ; nul hors `en_pause`,
             *     après une pause humaine, et dans la réponse des gestes. Ni adresse ni nom de personne.
             */
            frein?: {
                /** @enum {string} */
                code: "rebonds_durs" | "oppositions" | "plaintes";
                le: components["schemas"]["Horodatage"];
                message: string;
            } | null;
            id: components["schemas"]["Identifiant"];
            nom: string;
            /** @description Nombre de pauses posées par le frein sur cette campagne (0 dans la réponse des gestes). */
            pauses_frein?: number;
            prochain_envoi_le: components["schemas"]["Horodatage"] | null;
            reponses: number;
            reponses_interessees: number;
            statut: components["schemas"]["StatutCampagne"];
            /** @description Personnes inscrites dans la séquence. */
            total: number;
            /** @description PERSONNES ayant reçu au moins un message ; se compare à `total`. */
            touches: number;
            /** @description Version de la campagne (verrou optimiste). */
            version: number;
        };
        CibleCampagne: {
            libelle: string;
            /** @description Identifiant de la liste ou de l'audience, ou nom de l'étiquette. */
            reference: string;
            total: number;
            type: components["schemas"]["TypeCible"];
        };
        CibleFigee: {
            calcule_le: string | null;
            /** Format: date-time */
            cree_le: string;
            delai_entreprise_jours: number;
            delai_personne_jours: number;
            membres: number | null;
            nom: string;
            /** @enum {string} */
            type: "liste" | "audience" | "etiquette" | "tous" | "carnet";
        };
        Destinataire: {
            /** @description Masquée (`p***@domaine`) sans le droit de voir les coordonnées ; vide si l'adresse de la fiche a changé depuis l'inscription. */
            adresse: string;
            campagne_id: components["schemas"]["Identifiant"];
            /** @description Code renvoyé par le serveur destinataire (ex. « 550 5.1.1 »). */
            code_serveur: string | null;
            /** @description Contact du CRM (adaptateur CRM Pro) ; nul pour le carnet d'Envoi seul. */
            contact_id: number | null;
            dernier_evenement_le: components["schemas"]["Horodatage"] | null;
            /** @description Dernier message de la séquence envoyé (0 = aucun). */
            etape: number;
            etat: components["schemas"]["EtatDestinataire"];
            id: components["schemas"]["Identifiant"];
            /** @description Code serveur traduit en français (ex. « Adresse inexistante »). */
            motif: string | null;
            nom: string | null;
            organisation: string | null;
            prenom: string | null;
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
        /** @enum {string} */
        EtatDestinataire: "a_envoyer" | "envoye" | "remis" | "rebond_mou" | "rebond_dur" | "a_repondu" | "desinscrit" | "plainte" | "exclu" | "relances_annulees";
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
         * Format: date-time
         * @description Date et heure ISO 8601 (UTC).
         */
        Horodatage: string;
        /**
         * @description Identifiant stable, opaque.
         * @example cmp-01
         */
        Identifiant: string;
        LiensCampagne: {
            /** @description La plus récente d'abord, 100 au plus. */
            autorisations: components["schemas"]["AutorisationLiens"][];
            maintenant: components["schemas"]["Horodatage"];
            /**
             * @description Mode RÉEL : toujours `bloquer` quand l'envoi réel est actif.
             * @enum {string}
             */
            mode: "avertir" | "bloquer";
            peut_autoriser: boolean;
            retenus: components["schemas"]["LiensRetenus"][];
            /** @description Un lien vers ce domaine reste refusé, même autorisé. */
            site_principal: string;
            /** @description Surveillance des listes noires allumée. Éteinte, un hôte suspendu ne peut pas être repris. */
            surveillance_active: boolean;
            total_retenus: number;
        };
        LiensRetenus: {
            autorisable: boolean;
            /** @description Une autorisation en vigueur couvre exactement ces hôtes. */
            autorise: boolean;
            etape: number;
            hotes: string[];
            messages: number;
            motifs: {
                /**
                 * @description Codes de `App\Envoi\Liens\MotifLien`, plus `autre`. `hote_suspendu`, `lien_injoignable` et `controle_en_attente` tiennent à
                 *     l'état de l'hôte : rien à corriger ni à autoriser. `champ_a_corriger` : un champ du message est mal écrit, sans rapport avec un lien.
                 * @enum {string}
                 */
                code: "premier_message" | "hors_domaine" | "site_principal" | "raccourcisseur" | "traqueur" | "liste_noire" | "illisible" | "variable" | "hote_suspendu" | "lien_injoignable" | "controle_en_attente" | "champ_a_corriger" | "autre";
                hote: string | null;
            }[];
            prochain_essai_le: components["schemas"]["Horodatage"];
            raison_refus: ("motif_interdit" | "site_principal" | "hotes_incertains" | "hote_suspendu" | "lien_injoignable" | "controle_en_attente") | null;
            retenu_depuis: components["schemas"]["Horodatage"];
        };
        LigneJournalCampagne: {
            le: components["schemas"]["Horodatage"];
            phrase: string;
        };
        NouvellesEntreprises: {
            /** @description Faux : le compte s'est arrêté à temps, il y en a au moins autant. */
            complet: boolean;
            depuis: components["schemas"]["Horodatage"];
            nombre: number;
        };
        Pagination: {
            page: number;
            pages: number;
            par_page: number;
            total: number;
        };
        PassageCampagne: {
            courant: boolean;
            cree_le: components["schemas"]["Horodatage"];
            id: components["schemas"]["Identifiant"];
            nom: string;
            partis: number;
            retenus: number;
            statut: components["schemas"]["StatutCampagne"];
        };
        /** @enum {string} */
        StatutCampagne: "brouillon" | "a_valider" | "programmee" | "en_cours" | "en_pause" | "terminee" | "arretee";
        /** @enum {string} */
        TypeCible: "liste" | "audience" | "etiquette" | "carnet" | "tous";
        /** @enum {string} */
        TypeEvenementEnvoi: "remis" | "rebond_dur" | "rebond_mou" | "plainte" | "desinscription" | "reponse";
    };
    responses: {
        /** @description Campagne après le geste. */
        Campagne: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["CampagneSuivi"];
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
        /**
         * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
         *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
         *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
         */
        CleIdempotence: string;
        Identifiant: components["schemas"]["Identifiant"];
        Page: number;
        ParPage: number;
        /** @description Recherche texte (insensible à la casse et aux accents). */
        Recherche: string;
    };
    requestBodies: never;
    headers: never;
    pathItems: never;
}
export type $defs = Record<string, never>;
export interface operations {
    listerCampagnes: {
        parameters: {
            query?: {
                page?: components["parameters"]["Page"];
                par_page?: components["parameters"]["ParPage"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
                statut?: components["schemas"]["StatutCampagne"];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Campagnes et compte par statut. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["CampagneSuivi"][];
                        /** @description Heure du serveur (sert à proposer « Demain 9:00 »). */
                        maintenant: components["schemas"]["Horodatage"];
                        meta: components["schemas"]["Pagination"];
                        par_statut: {
                            [key: string]: number;
                        };
                    };
                };
            };
        };
    };
    lireCampagne: {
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
            /** @description Campagne, séquence et fil des derniers événements. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Test A/B sur l'objet ; nul si la campagne n'en fait pas. Le critère est les réponses. */
                        ab: {
                            choix_automatique_le: components["schemas"]["Horodatage"] | null;
                            gagnant: ("A" | "B") | null;
                            versions: {
                                en_tete: boolean;
                                envoyes: number;
                                objet: string;
                                reponses: number;
                                taux_reponse: number;
                                /** @enum {string} */
                                version: "A" | "B";
                            }[];
                        } | null;
                        /** @description « Visés, Retenus, Partis, Écartés » ; nul tant que la préparation n'a rien compté. */
                        bilan?: components["schemas"]["BilanCampagne"] | null;
                        campagne: components["schemas"]["CampagneSuivi"];
                        /** @description La cible au début de la préparation ; nul si elle n'a pas été gardée. */
                        cible_figee?: components["schemas"]["CibleFigee"] | null;
                        /** @description Décompte des destinataires par état, et taux de la campagne. */
                        compteurs: {
                            /** @description Inscriptions fermées parce que la campagne est arrêtée ou terminée. */
                            arretes_campagne: number;
                            /** @description Entreprises dont la suite est arrêtée parce qu'un contact a répondu. */
                            arretes_entreprise: number;
                            /** @description Personnes CONTACTÉES par cette campagne puis désinscrites ou opposées ; `taux_desinscription` = desinscriptions / touches. */
                            desinscriptions: number;
                            desinscrits: number;
                            en_file: number;
                            /** @description Destinataires en pause (absence du bureau), reprise au retour. */
                            en_pause_absence: number;
                            /** @description Messages réellement envoyés (un par personne et par étape). */
                            envoyes: number;
                            exclus: number;
                            /** @description Destinataires écartés à la préparation (membres moins retenus ; = exclus). */
                            exclus_preparation: number;
                            /** @description Personnes inscrites à la séquence de la campagne (tous statuts). */
                            inscrits: number;
                            /** @description Chaque inscription dans UNE seule case ; la somme vaut `inscrits`. */
                            issues: {
                                active: number;
                                arretee_autre: number;
                                opposition: number;
                                rebond_dur: number;
                                rebond_mou: number;
                                reponse: number;
                                terminee: number;
                            };
                            limite_refus: number;
                            ont_repondu: number;
                            /** @description Personnes opposées ou désinscrites, contactées ou non (= desinscrits). */
                            oppositions: number;
                            /** @description Toujours nul : aucun suivi d'ouverture n'existe ; l'écran affiche « non suivi », jamais 0. */
                            ouverts: number | null;
                            partis: number;
                            rebonds_durs: number;
                            /** @description Hors personnes déjà comptées en rebond dur. */
                            rebonds_mous: number;
                            refuses: number;
                            /** @description Messages à l'adresse générale de l'entreprise. */
                            repli?: {
                                actif: boolean;
                                ecartes_plafond: number;
                                envoyes: number;
                                inscrits: number;
                                plafond_jour: number;
                                reponses: number;
                            };
                            /** @description Personnes ayant répondu (= ont_repondu). */
                            reponses: number;
                            taux_desinscription: number;
                            taux_refus: number;
                            /** @description Personnes ayant reçu au moins un message (= partis). */
                            touches: number;
                        };
                        derniers_evenements: components["schemas"]["EvenementEnvoi"][];
                        fin_prevue_le: components["schemas"]["Horodatage"] | null;
                        maintenant: components["schemas"]["Horodatage"];
                        par_boite: {
                            adresse: string;
                            boite_id: components["schemas"]["Identifiant"];
                            envoyes: number;
                            plaintes: number;
                            /** @description Durs et mous : mêmes chiffres que l'écran Résultats. */
                            rebonds: number;
                            /** @description Messages refusés à l'envoi. */
                            refus: number;
                            reponses: number;
                        }[];
                        par_jour: {
                            envoyes: number;
                            /** Format: date */
                            jour: string;
                        }[];
                        /** @description Préparation (matérialisation) de la campagne ; nul si elle n'a pas démarré. */
                        preparation: {
                            /** @description Écartés de la préparation car leur adresse n'a jamais été vérifiée ; une nouvelle préparation les reprend une fois vérifiées (absent : aucun). */
                            adresse_a_verifier?: number;
                            /** @description Vrai : la liste, le segment ou l'étiquette de la campagne a été supprimé, plus personne n'est ajouté (absent : non). */
                            cible_supprimee?: boolean;
                            /** @description « Ont déjà reçu ce message » : personnes écartées de la préparation car le registre des envois dit qu'elles ont déjà reçu le premier message (absent : aucune). */
                            deja_recu?: number;
                            etat: string;
                            /** @description Personnes déjà préparées. */
                            inscrits: number;
                            /** @description Personnes de la cible. */
                            membres: number;
                            motif: string | null;
                            /** @description Compteurs du repli sur l'adresse générale (sous-comptes, hors somme des autres cases). */
                            repli?: {
                                /** @description Personnes écartées par le plafond journalier du repli. */
                                ecartes_plafond: number;
                                /** @description Personnes retenues par le repli. */
                                retenus: number;
                            };
                        } | null;
                        sequence: {
                            delai_jours: number;
                            envoyes: number;
                            etape: number;
                            message_id: components["schemas"]["Identifiant"];
                            /** @description Personnes dont l'adresse a rebondi (dur ou mou) après ce message. */
                            rebonds: number;
                            /** @description Messages refusés à l'envoi. */
                            refus: number;
                            /** @description Personnes ayant répondu après ce message. */
                            reponses: number;
                        }[];
                        /** @description Faux : le calcul de `sequence`, `par_boite` et `par_jour` n'a pas abouti dans son délai ; ils sont vides, pas à zéro. */
                        tableaux_lus?: boolean;
                    };
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    arreterCampagne: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Campagne"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    changerDateCampagne: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    le: components["schemas"]["Horodatage"];
                };
            };
        };
        responses: {
            200: components["responses"]["Campagne"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    listerDestinatairesCampagne: {
        parameters: {
            query?: {
                etat?: components["schemas"]["EtatDestinataire"];
                /** @description Regroupement affiché sous forme de filtres (les états détaillés restent dans `etat`). */
                groupe?: "en_file" | "partis" | "refuses" | "ont_repondu" | "arretes" | "exclus";
                page?: components["parameters"]["Page"];
                par_page?: components["parameters"]["ParPage"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
            };
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Destinataires paginés. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Destinataire"][];
                        /** @description Personnes affichables par groupe, chacune dans UN seul, sans tenir compte des filtres ni de la recherche (`exclus` : personnes opposées). */
                        groupes: {
                            arretes: number;
                            en_file: number;
                            exclus: number;
                            ont_repondu: number;
                            partis: number;
                            refuses: number;
                        };
                        meta: components["schemas"]["Pagination"];
                        /** @description Personnes de la campagne dont la fiche est effacée ou en corbeille : comptées, jamais nommées. */
                        non_affichees: number;
                    };
                };
            };
            404: components["responses"]["Erreur"];
            503: components["responses"]["Erreur"];
        };
    };
    exporterDestinatairesCampagne: {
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
            /** @description Fichier CSV. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "text/csv": string;
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    dupliquerCampagne: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    /**
                     * @description Coché par défaut : les destinataires déjà au registre pour le même message sont classés « deja_recu » (comptés, jamais supprimés). Le choix est gardé même sans les messages. Décoché, un message identique reste arrêté au départ.
                     * @default true
                     */
                    exclure_deja_recus?: boolean;
                    /** @default true */
                    garder_cible?: boolean;
                    /** @default true */
                    garder_messages?: boolean;
                    /** @description « La même campagne, pour les nouveaux » (vrai) ou « une autre campagne » (faux). Absent : comme `garder_cible`. La même campagne n’écrit jamais deux fois à la même entreprise. */
                    meme_campagne?: boolean;
                    nom: string;
                };
            };
        };
        responses: {
            201: components["responses"]["Campagne"];
            404: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    forcerLiensCampagne: {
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
                    hotes: string[];
                    motif: string;
                };
            };
        };
        responses: {
            /** @description Forçage tracé */
            201: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        avertissement: string;
                        hotes: string[];
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    lireJournalCampagne: {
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
            /** @description Journal. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["LigneJournalCampagne"][];
                    };
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    lancerCampagne: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Campagne"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    lireLiensCampagne: {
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
            /** @description État des liens de la campagne */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["LiensCampagne"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    compterNouvellesEntreprises: {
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
            /** @description Compte. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["NouvellesEntreprises"];
                };
            };
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    listerPassagesCampagne: {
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
            /** @description Passages. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["PassageCampagne"][];
                    };
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    mettreCampagneEnPause: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Campagne"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    reprendreCampagne: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Campagne"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    terminerCampagne: {
        parameters: {
            query?: never;
            header?: {
                /**
                 * @description Clé de rejeu (8 à 100 caractères, lettres, chiffres, tiret, point, souligné). Un second envoi avec la même
                 *     clé (geste envoyé deux fois) ne refait rien : la campagne est rendue telle quelle, un seul événement au journal.
                 *     Sans clé, le serveur en dérive une de la campagne, du geste et de sa version.
                 */
                "Idempotency-Key"?: components["parameters"]["CleIdempotence"];
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Campagne"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    calendrierCampagnes: {
        parameters: {
            query?: {
                au?: string;
                /** @description Premier jour (inclus). Sans `du` ni `au`, la semaine en cours (du lundi au dimanche). */
                du?: string;
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Une ligne par jour et par campagne. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** Format: date */
                        au: string;
                        data: {
                            campagne_id: components["schemas"]["Identifiant"];
                            envoyes: number;
                            /** Format: date */
                            jour: string;
                            nom: string;
                            /** @description Messages partis ou à partir ce jour-là ; nul tant que personne n'est inscrit (départ daté, nombre inconnu). */
                            prevus: number | null;
                            statut: components["schemas"]["StatutCampagne"];
                        }[];
                        /** Format: date */
                        du: string;
                        maintenant: components["schemas"]["Horodatage"];
                    };
                };
            };
        };
    };
}
