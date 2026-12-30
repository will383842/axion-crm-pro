/**
 * Types du contrat d'API d'Envoi, zone « conformite ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/conformite.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/desinscription/{jeton}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Page publique de désinscription (sans connexion) */
        get: operations["lirePageDesinscription"];
        put?: never;
        /** Confirmer la désinscription (un clic) */
        post: operations["confirmerDesinscription"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/adresses-ecartees": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Adresses écartées de l'envoi (lecture seule)
         * @description Fiches de l'espace dont l'adresse est écartée : rebond définitif, plainte, STOP (lien de
         *     désinscription) ou opposition (article 21, liste de refus, opposition posée sur la personne,
         *     demande RGPD d'opposition non rejetée). Rien n'est écrit ni supprimé ; les autres méthodes
         *     répondent 405. L'adresse est masquée sans le droit de la voir (la recherche ne renvoie alors rien).
         */
        get: operations["listerAdressesEcartees"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/alertes": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Alertes d'envoi */
        get: operations["listerAlertesEnvoi"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/alertes/{id}/regler": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Marquer une alerte comme réglée (elle reste dans l'historique) */
        post: operations["marquerAlerteReglee"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/carnet": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Carnet de destinataires (Envoi sans CRM) */
        get: operations["listerCarnet"];
        put?: never;
        /** Ajouter une entrée au carnet */
        post: operations["ajouterAuCarnet"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/desinscriptions": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Désinscriptions */
        get: operations["listerDesinscriptions"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/opposition": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Registre d'opposition (« ne plus écrire ») */
        get: operations["listerOpposition"];
        put?: never;
        /**
         * Inscrire une adresse, une organisation, un domaine ou un numéro
         * @description Propriétaire seul (`workspaces.manage`). Inscription DÉFINITIVE (aucun retrait par l'écran). `valeur` : adresse
         *     e-mail, SIREN (organisation), domaine ou numéro de téléphone, sous toute écriture lisible (deux numéros dans
         *     la saisie : les deux sont inscrits, le premier est rendu). Un numéro ferme les appels et les SMS ; porté par
         *     plusieurs personnes ou par une entreprise, il est fermé sans marquer ces personnes. Un domaine de messagerie grand public est refusé (422). Le motif
         *     (1 à 500 caractères) ne doit contenir aucune adresse. Source toujours `manuel`. N'envoie aucun message.
         */
        post: operations["inscrireOpposition"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/opposition/apercu-numero": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Combien de fiches portent ce numéro (avant de l'inscrire)
         * @description Propriétaire seul (`workspaces.manage`). LECTURE SEULE : rien n'est écrit, pas même une ligne d'audit. Le numéro
         *     voyage dans le corps, jamais dans l'URL. Aucun nom n'est rendu. N'empêche jamais l'inscription.
         *     Limite : 30 demandes par minute et par compte (429 au-delà).
         */
        post: operations["apercevoirNumero"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/opposition/export": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Export du registre (CSV)
         * @description Réservé au propriétaire (`workspaces.manage`) ET à la permission `data.export`. Envoyé en flux, journalisé
         *     (qui, quand, combien de lignes ; jamais les adresses). Les cellules commençant par `=`, `+`, `-`, `@` sont
         *     neutralisées. Limite : 2 exports par heure (429 au-delà).
         */
        get: operations["exporterOpposition"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/opposition/import": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Importer une liste de refus (simulation puis confirmation)
         * @description Propriétaire seul (`workspaces.manage`, 403 sinon). Corps `application/json` seulement,
         *     jamais `multipart/form-data` : le fichier est lu dans le navigateur et son texte envoyé
         *     (CSV d'une colonne, adresse ou domaine ; 5 000 lignes et 1 048 576 octets au plus, 422 au-delà).
         *     Deux temps : `simulation` (compte des lignes valides, déjà présentes et refusées, par numéro de
         *     ligne, sans jamais renvoyer une adresse ; rend un `jeton` valable 15 minutes), puis `confirmation`
         *     avec le même texte et le `jeton` (consommé une seule fois ; sans jeton valide : 409). Tout ou rien.
         *     Une ligne refusée porte son numéro et son motif.
         */
        post: operations["importerOpposition"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/puis-je-ecrire": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * « Puis-je écrire à… ? »
         * @description Rend seulement `peut` et un motif codé REGROUPÉ (jamais le détail d'une garde). Une adresse inconnue de l'espace
         *     et une adresse connue seulement d'un autre espace reçoivent EXACTEMENT la même réponse (aucun oracle « contact connu »).
         *     Limite : 30 demandes par minute et par compte (429 au-delà). POST de LECTURE SEULE : rien n'est écrit (ni registre, ni drapeau, ni journal d'audit). L'adresse voyage dans le corps JSON, jamais dans l'URL : elle n'apparaît ni dans les journaux d'accès du proxy ni dans la chaîne de requête envoyée à Sentry (`before_send` retire la chaîne de requête des routes `/envoi/*`), et elle n'est jamais journalisée en clair par l'application.
         */
        post: operations["puisJeEcrire"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Réglages d'envoi (vue d'ensemble) */
        get: operations["lireReglagesEnvoi"];
        /** Enregistrer les réglages d'envoi */
        put: operations["enregistrerReglagesEnvoi"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/absence": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        /** Mode absence (campagnes en pause, réponses en attente) */
        put: operations["enregistrerModeAbsence"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/alertes": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Règles d'alerte (type × canal) */
        get: operations["listerReglesAlerte"];
        /** Enregistrer les règles d'alerte */
        put: operations["enregistrerReglesAlerte"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/alertes/test": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Envoyer une alerte de test (cloche et e-mail seulement ; aucun message réel en démo) */
        post: operations["envoyerAlerteDeTest"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/apercu": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Accueil des réglages d'envoi (résumé et boucles de retour) */
        get: operations["lireApercuReglages"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/connexion-crm": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Connexion au CRM (adaptateur) */
        get: operations["lireConnexionCrm"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/connexion-crm/tester": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Tester la connexion au CRM */
        post: operations["testerConnexionCrm"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/delais": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        /** Délais entre deux campagnes différentes, par entreprise et par personne (0 à 365 jours, dans les deux sens), inscrits au journal */
        put: operations["enregistrerDelais"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/identite": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Identité de l'expéditeur (mentions, adresse postale, signature) */
        get: operations["lireIdentite"];
        /** Enregistrer l'identité */
        put: operations["enregistrerIdentite"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/ip-domaines": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Adresses IP d'envoi, IP et adaptateur de chaque domaine (lu en base, aucun appel réseau) */
        get: operations["lireIpDomaines"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/ip-domaines/{id}/confirmer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Confirmer avec le code reçu, en renvoyant le même changement (retire le feu vert) */
        post: operations["confirmerIpDomaines"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/ip-domaines/code": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Préparer un changement d'IP, de lien ou d'adaptateur et envoyer un code au propriétaire */
        post: operations["demanderCodeIpDomaines"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/regles": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Règles de prudence et horaires */
        get: operations["lireRegles"];
        /** Enregistrer les règles (durcir seulement ; un assouplissement répond 422) */
        put: operations["enregistrerRegles"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/serveur-acces": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** État de l'accès au serveur d'envoi (jamais l'adresse, le secret ni un certificat) */
        get: operations["lireAccesServeur"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/serveur-acces/{id}/confirmer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Confirmer la demande avec le code reçu (retire le feu vert) */
        post: operations["confirmerAccesServeur"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reglages/serveur-acces/code": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Préparer un accès (ou son retrait) et envoyer un code au propriétaire */
        post: operations["demanderCodeAccesServeur"];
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
        AccesServeurs: {
            cle_posee: boolean;
            serveurs: {
                /** @enum {string} */
                acces: "enregistre" | "illisible" | "environnement" | "aucun";
                actif: boolean;
                enregistre_le: components["schemas"]["Horodatage"] | null;
                source: string;
            }[];
        };
        AlerteEnvoi: {
            ce_que_le_systeme_a_fait: string;
            ce_qui_se_passe: string;
            close: boolean;
            detail: string;
            id: components["schemas"]["Identifiant"];
            lien: string | null;
            /** @enum {string} */
            niveau: "a_faire" | "attention" | "nouveau" | "fait";
            que_faire: string;
            survenue_le: components["schemas"]["Horodatage"];
            titre: string;
            type?: components["schemas"]["TypeAlerte"];
        };
        ApercuNumero: {
            /** @description Autres numéros de la même personne que l'inscription fermera aussi. Un compte, jamais un numéro. */
            autres_numeros: number;
            /** @description Parmi eux, ceux que d'autres personnes ou une entreprise utilisent aussi (standard). */
            autres_partages: number;
            /** @description Une entreprise au moins le porte. */
            entreprise: boolean;
            /** @description Fiches de l'espace qui portent ce numéro (contacts, entreprises, presse, santé, prospects), corbeille comprise. */
            fiches: number;
            /** @description Vrai : plusieurs personnes ou une entreprise le portent ; il sera fermé sans marquer personne. */
            partage: boolean;
        };
        ApercuReglages: {
            absence: components["schemas"]["ModeAbsence"];
            boucles_de_retour: components["schemas"]["BoucleDeRetour"][];
            canaux: components["schemas"]["CanalAlerte"][];
            oppositions: number;
            regles_actives: number;
        };
        BoucleDeRetour: {
            detail: string;
            /** @enum {string} */
            etat: "fait" | "a_faire";
            nom: string;
        };
        /**
         * @description Alertes par la cloche de la console et par e-mail seulement.
         * @enum {string}
         */
        CanalAlerte: "console" | "email";
        ConnexionCrm: {
            /**
             * @description interne = CRM de la même application (palier 0).
             * @enum {string}
             */
            adaptateur: "interne" | "crm_pro" | "generique" | "aucun";
            /** @description Ce qui ne quitte jamais Envoi ou le CRM. */
            ce_qui_ne_passe_pas: string[];
            /** @description Ce que l'adaptateur échange avec le CRM (phrases courtes). */
            ce_qui_passe: string[];
            contacts_vus: number;
            derniere_synchro_le: components["schemas"]["Horodatage"] | null;
            /** @description `vert` : les contacts viennent d'être lus ; `rouge` : la lecture a échoué. */
            etat: components["schemas"]["EtatFeu"];
        };
        /**
         * @description Une désinscription ne garde qu'une empreinte de l'adresse : `adresse` n'est
         *     renseignée que si la fiche du CRM de l'espace la porte encore (et si le compte
         *     a le droit de voir les coordonnées) ; sinon `null`. `adresse_masquee` est toujours
         *     présente et ne permet pas de retrouver l'adresse.
         */
        Desinscription: {
            adresse: string | null;
            adresse_masquee: string;
            campagne_id: components["schemas"]["Identifiant"] | null;
            id: components["schemas"]["Identifiant"];
            source: components["schemas"]["SourceDesinscription"];
            survenue_le: components["schemas"]["Horodatage"];
        };
        EntreeCarnet: {
            /** Format: email */
            adresse: string;
            ajoute_le: components["schemas"]["Horodatage"];
            etiquettes: string[];
            id: components["schemas"]["Identifiant"];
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
        /**
         * @description Feu de santé (vert bon, ambre attention, rouge arrêté, bleu en montée, gris inconnu).
         * @enum {string}
         */
        EtatFeu: "vert" | "ambre" | "rouge" | "bleu" | "gris";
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
        Identite: {
            adresse_postale: string;
            /** @description Bloc d'information des destinataires (art. 14 du RGPD), présent sous chaque message. */
            bloc_information: string;
            /**
             * @description Forme juridique de l'entité d'envoi (SAS française).
             * @example SAS
             */
            forme: string;
            /** @constant */
            lien_desinscription: true;
            /** @description Lien de rendez-vous ajouté au message (facultatif). */
            lien_rendez_vous: string | null;
            raison_sociale: string;
            signature: string;
        };
        ImportOppositionsDemande: {
            /** @description Texte du CSV. La limite qui fait foi est de 1 048 576 octets UTF-8, vérifiée par le serveur (maxLength compte des caractères). */
            contenu: string;
            /** @enum {string} */
            etape: "simulation" | "confirmation";
            /** @description Jeton rendu par la simulation ; exigé pour la confirmation. */
            jeton?: string;
        };
        ImportOppositionsReponse: {
            deja_presentes: number;
            /** @enum {string} */
            etape: "simulation" | "confirmation";
            /** @description Présent à la confirmation. */
            import_id?: string;
            /** @description Présent à la simulation. */
            jeton?: string;
            /** @description Lignes refusées, par numéro et motif (jamais l'adresse). */
            refusees: {
                ligne: number;
                motif: string;
            }[];
            valides: number;
        };
        IpDomaines: {
            domaines: {
                /** @enum {string} */
                adaptateur: "faux" | "kumo" | "smtp";
                /**
                 * @description Raison pour laquelle ce domaine ne peut pas envoyer.
                 * @enum {string|null}
                 */
                blocage: "sans_ip" | "ip_hors_service" | null;
                /** @enum {string|null} */
                flux: "prospection" | "lettre" | "reseau" | null;
                ip: string | null;
                nom: string;
            }[];
            ips: {
                domaines: string[];
                en_service: boolean;
                /** @enum {string} */
                flux: "prospection" | "lettre" | "reseau";
                ip: string;
            }[];
        };
        ModeAbsence: {
            actif: boolean;
            au: string | null;
            du: string | null;
            /** @description Rendu par le serveur : la pause d'absence retient l'envoi en ce moment. */
            retient?: boolean;
        };
        /** @description Ligne du registre d'opposition (« ne plus écrire »). Jamais supprimée. */
        Opposition: {
            id: components["schemas"]["Identifiant"];
            inscrite_le: components["schemas"]["Horodatage"];
            motif: string;
            /**
             * @description `telephone` : numéro fermé aux appels et aux SMS, depuis une fiche ou depuis l'écran des oppositions.
             * @enum {string}
             */
            portee: "adresse" | "organisation" | "domaine" | "telephone";
            source: components["schemas"]["SourceDesinscription"];
            /** @description Forme montrable ; une adresse ou un numéro est toujours masqué. */
            valeur: string;
        };
        Pagination: {
            page: number;
            pages: number;
            par_page: number;
            total: number;
        };
        Reglages: {
            /** @example Europe/Paris */
            fuseau: string;
            heures: {
                a: string;
                de: string;
            };
            jours: ("lun" | "mar" | "mer" | "jeu" | "ven" | "sam" | "dim")[];
            pause_si_refus_pct: number;
            plafond_jour: number;
        };
        /** @description Règles d'alerte par type et canal (console et e-mail seulement), seconde adresse, regroupement. */
        ReglagesAlertes: {
            data: components["schemas"]["RegleAlerte"][];
            /** @description Les alertes de même type sont regroupées sur cette durée (15 minutes). */
            regroupement_minutes: number;
            seconde_adresse: string | null;
        };
        RegleAlerte: {
            actif: boolean;
            canaux: components["schemas"]["CanalAlerte"][];
            condition: components["schemas"]["TypeAlerte"];
            id: components["schemas"]["Identifiant"];
            nom: string;
            seuil: number | null;
        };
        /**
         * @description Règles de prudence et horaires. On ne peut que DURCIR (valeur plus
         *     prudente) : un seuil plus haut, une fenêtre plus large ou un frein plus
         *     lâche répond 422 `assouplissement_refuse`.
         */
        Regles: {
            /** @description Délai réellement appliqué, en jours, avant d'écrire à une même entreprise pour une autre campagne (90 par défaut ; 0, aucun délai). En écriture, voir `PUT /envoi/reglages/delais`. */
            readonly delai_entreprise_jours?: number;
            /** @description Délai réellement appliqué, en jours, avant de recontacter une même personne pour une autre campagne (90 par défaut). En écriture, de 30 à 365 ; ne peut que monter ; facultatif. */
            delai_recontact_jours?: number;
            /** @description Au-delà de ce nombre de réponses en attente par jour, les envois ralentissent (15 par défaut). */
            frein_reponses_par_jour: number;
            /** @example 17:30 */
            heure_a: string;
            /** @example 09:00 */
            heure_de: string;
            /** @description Pas de week-end ni de jour férié français. */
            jours_ouvres_seulement: boolean;
            pause_si_plaintes_pour_mille: number;
            pause_si_refus_pct: number;
            /** @description Nombre maximal de messages vers une même organisation sur 30 jours (pression commerciale). Défaut 3. */
            pression_max_par_organisation_30j: number;
            /** @constant */
            test_du_matin_bloquant: true;
        };
        ReponsePuisJeEcrire: {
            /** @description Groupe de motif quand `peut` est faux ; `null` quand c'est oui. */
            motif: ("opposition" | "adresse_non_verifiee" | "contact_ecarte" | "conditions_envoi" | "client" | "ne_pas_demarcher") | null;
            peut: boolean;
        };
        /** @enum {string} */
        SourceDesinscription: "lien" | "reponse_stop" | "plainte" | "manuel" | "import" | "automatique";
        Succes: {
            message?: string;
            /** @constant */
            ok: true;
        };
        /**
         * @description Type d'alerte d'envoi. Les sept derniers (ajoutés de façon compatible) sont les motifs de frein
         *     de la garde de chauffe : témoin en indésirables, réponses en baisse, reports en hausse,
         *     tableau de bord non validé (homme mort), santé silencieuse, réponses non traitées,
         *     et (R14) réputation dégradée.
         * @enum {string}
         */
        TypeAlerte: "taux_refus" | "plainte" | "liste_noire" | "boite_ralentie" | "test_matin" | "reponse_interessee" | "quota_atteint" | "temoin_indesirable" | "reponses_en_baisse" | "reports_en_hausse" | "homme_mort" | "sante_silencieuse" | "reponses_non_traitees" | "reputation_mauvaise";
    };
    responses: {
        /** @description État de la connexion au CRM. */
        ConnexionCrm: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ConnexionCrm"];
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
        /** @description Identité de l'expéditeur. */
        Identite: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Identite"];
            };
        };
        /** @description Réglages d'envoi. */
        Reglages: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Reglages"];
            };
        };
        /** @description Règles d'alerte. */
        ReglagesAlertes: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ReglagesAlertes"];
            };
        };
        /** @description Règles de prudence et horaires. */
        Regles: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Regles"];
            };
        };
        /** @description Geste accepté. */
        Succes: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Succes"];
            };
        };
    };
    parameters: {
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
    lirePageDesinscription: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                jeton: string;
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Adresse masquée et expéditeur. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        adresse_masquee: string;
                        deja_desinscrit: boolean;
                        expediteur: string;
                        /** @description Nom de l'organisation du destinataire, si connue (option « toute mon organisation »). */
                        organisation: string | null;
                        /** @description Texte « pourquoi ce message » (source, données, et aucun suivi des clics). */
                        pourquoi_ce_message: string;
                    };
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    confirmerDesinscription: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                jeton: string;
            };
            cookie?: never;
        };
        requestBody?: {
            content: {
                "application/json": {
                    /** @description Inscrit aussi l'organisation (portée « organisation » du registre). */
                    toute_l_organisation?: boolean;
                };
            };
        };
        responses: {
            200: components["responses"]["Succes"];
            404: components["responses"]["Erreur"];
        };
    };
    listerAdressesEcartees: {
        parameters: {
            query?: {
                motif?: "rebond_definitif" | "plainte" | "stop" | "opposition";
                page?: components["parameters"]["Page"];
                par_page?: components["parameters"]["ParPage"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Page d'adresses écartées. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: {
                            adresse: string | null;
                            adresse_masquee: string;
                            company_id: number;
                            contact_id: number;
                            entreprise: string | null;
                            id: string;
                            /** @enum {string} */
                            motif: "rebond_definitif" | "plainte" | "stop" | "opposition";
                            /** Format: date-time */
                            survenue_le: string;
                        }[];
                        meta: components["schemas"]["Pagination"];
                        /** @description Nombre de fiches écartées par motif. */
                        resume: {
                            opposition: number;
                            plainte: number;
                            rebond_definitif: number;
                            stop: number;
                        };
                    };
                };
            };
            403: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    listerAlertesEnvoi: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Alertes ouvertes et récentes. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["AlerteEnvoi"][];
                    };
                };
            };
        };
    };
    marquerAlerteReglee: {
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
            /** @description L'alerte après changement. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["AlerteEnvoi"];
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    listerCarnet: {
        parameters: {
            query?: {
                page?: components["parameters"]["Page"];
                par_page?: components["parameters"]["ParPage"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Entrées du carnet. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["EntreeCarnet"][];
                        meta: components["schemas"]["Pagination"];
                    };
                };
            };
        };
    };
    ajouterAuCarnet: {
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
                    etiquettes?: string[];
                    nom?: string;
                    organisation?: string;
                    prenom?: string;
                };
            };
        };
        responses: {
            /** @description Entrée créée. */
            201: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["EntreeCarnet"];
                };
            };
        };
    };
    listerDesinscriptions: {
        parameters: {
            query?: {
                page?: components["parameters"]["Page"];
                par_page?: components["parameters"]["ParPage"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Désinscriptions paginées. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Desinscription"][];
                        meta: components["schemas"]["Pagination"];
                    };
                };
            };
        };
    };
    listerOpposition: {
        parameters: {
            query?: {
                page?: components["parameters"]["Page"];
                par_page?: components["parameters"]["ParPage"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Lignes du registre. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Opposition"][];
                        meta: components["schemas"]["Pagination"];
                        /** @description Chiffres du registre entier (indépendants de la page affichée). */
                        resume: {
                            ce_mois: number;
                            ce_mois_par_lien: number;
                            domaines_entiers: number;
                            organisations: number;
                            total: number;
                        };
                    };
                };
            };
        };
    };
    inscrireOpposition: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    motif: string;
                    /** @enum {string} */
                    portee: "adresse" | "organisation" | "domaine" | "telephone";
                    valeur: string;
                };
            };
        };
        responses: {
            /** @description Déjà inscrite (même portée et même valeur) : la ligne existante est rendue, aucun doublon. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Opposition"];
                };
            };
            /** @description Ligne inscrite. */
            201: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Opposition"];
                };
            };
            /** @description Réservé au propriétaire. */
            403: {
                headers: {
                    [name: string]: unknown;
                };
                content?: never;
            };
            /** @description Portée, valeur ou motif refusés (domaine grand public, SIREN invalide, numéro illisible, motif avec adresse). */
            422: {
                headers: {
                    [name: string]: unknown;
                };
                content?: never;
            };
            /** @description Numéro seulement : la clé d'empreinte manque sur le serveur, rien n'est enregistré et le message le dit. */
            503: {
                headers: {
                    [name: string]: unknown;
                };
                content?: never;
            };
        };
    };
    apercevoirNumero: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    valeur: string;
                };
            };
        };
        responses: {
            /** @description Le compte des fiches. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ApercuNumero"];
                };
            };
            403: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    exporterOpposition: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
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
            429: components["responses"]["Erreur"];
        };
    };
    importerOpposition: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["ImportOppositionsDemande"];
            };
        };
        responses: {
            /** @description Résultat de la simulation ou de la confirmation. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ImportOppositionsReponse"];
                };
            };
            403: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    puisJeEcrire: {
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
                };
            };
        };
        responses: {
            /** @description La réponse et, si c'est non, le groupe de motif. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ReponsePuisJeEcrire"];
                };
            };
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
    lireReglagesEnvoi: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Reglages"];
        };
    };
    enregistrerReglagesEnvoi: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["Reglages"];
            };
        };
        responses: {
            200: components["responses"]["Reglages"];
        };
    };
    enregistrerModeAbsence: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["ModeAbsence"];
            };
        };
        responses: {
            /** @description Mode absence enregistré. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ModeAbsence"];
                };
            };
            422: components["responses"]["Erreur"];
        };
    };
    listerReglesAlerte: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["ReglagesAlertes"];
        };
    };
    enregistrerReglesAlerte: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["ReglagesAlertes"];
            };
        };
        responses: {
            200: components["responses"]["ReglagesAlertes"];
        };
    };
    envoyerAlerteDeTest: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Succes"];
        };
    };
    lireApercuReglages: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Résumé. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ApercuReglages"];
                };
            };
        };
    };
    lireConnexionCrm: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["ConnexionCrm"];
        };
    };
    testerConnexionCrm: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["ConnexionCrm"];
        };
    };
    enregistrerDelais: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    delai_entreprise_jours: number;
                    delai_personne_jours: number;
                };
            };
        };
        responses: {
            200: components["responses"]["Regles"];
            422: components["responses"]["Erreur"];
            503: components["responses"]["Erreur"];
        };
    };
    lireIdentite: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Identite"];
        };
    };
    enregistrerIdentite: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["Identite"];
            };
        };
        responses: {
            200: components["responses"]["Identite"];
        };
    };
    lireIpDomaines: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description État des adresses IP et des domaines d'envoi. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["IpDomaines"];
                };
            };
        };
    };
    confirmerIpDomaines: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: string;
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    /**
                     * @description Pour adaptateur ; smtp est refusé (422).
                     * @enum {string}
                     */
                    adaptateur?: "faux" | "kumo";
                    code: string;
                    /** @description Pour adaptateur et lien. */
                    domaine?: string;
                    /**
                     * @description Pour ip_ajoutee.
                     * @enum {string}
                     */
                    flux?: "prospection" | "lettre" | "reseau";
                    /** @enum {string} */
                    geste: "adaptateur" | "lien" | "ip_ajoutee" | "ip_retiree";
                    /** @description IPv4 ; pour lien, ip_ajoutee et ip_retiree. */
                    ip?: string;
                };
            };
        };
        responses: {
            /** @description État des adresses IP et des domaines d'envoi. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["IpDomaines"];
                };
            };
        };
    };
    demanderCodeIpDomaines: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    /**
                     * @description Pour adaptateur ; smtp est refusé (422).
                     * @enum {string}
                     */
                    adaptateur?: "faux" | "kumo";
                    /** @description Pour adaptateur et lien. */
                    domaine?: string;
                    /**
                     * @description Pour ip_ajoutee.
                     * @enum {string}
                     */
                    flux?: "prospection" | "lettre" | "reseau";
                    /** @enum {string} */
                    geste: "adaptateur" | "lien" | "ip_ajoutee" | "ip_retiree";
                    /** @description IPv4 ; pour lien, ip_ajoutee et ip_retiree. */
                    ip?: string;
                };
            };
        };
        responses: {
            /** @description Code envoyé, valable 10 minutes. Rien n'a encore changé. */
            202: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** Format: uuid */
                        demande_id: string;
                        expire_le: components["schemas"]["Horodatage"];
                    };
                };
            };
        };
    };
    lireRegles: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["Regles"];
        };
    };
    enregistrerRegles: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["Regles"];
            };
        };
        responses: {
            200: components["responses"]["Regles"];
            422: components["responses"]["Erreur"];
        };
    };
    lireAccesServeur: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description État des accès au serveur d'envoi. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["AccesServeurs"];
                };
            };
        };
    };
    confirmerAccesServeur: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: string;
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    code: string;
                };
            };
        };
        responses: {
            /** @description État des accès au serveur d'envoi. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["AccesServeurs"];
                };
            };
        };
    };
    demanderCodeAccesServeur: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    ac?: string;
                    certificat?: string;
                    cle_privee?: string;
                    /** @enum {string} */
                    geste: "pose" | "retire";
                    secret?: string;
                    source: string;
                    url?: string;
                };
            };
        };
        responses: {
            /** @description Code envoyé, valable 10 minutes. Rien n'a encore changé. */
            202: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** Format: uuid */
                        demande_id: string;
                        expire_le: components["schemas"]["Horodatage"];
                    };
                };
            };
        };
    };
}
