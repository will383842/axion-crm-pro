/**
 * Types du contrat d'API d'Envoi, zone « creation ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/creation.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/envoi/brouillons": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Créer un brouillon de campagne */
        post: operations["creerBrouillon"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Lire un brouillon */
        get: operations["lireBrouillon"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/apercu": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Aperçu d'une étape rendu pour 3 vrais destinataires de la cible
         * @description Lecture seule (F2a-2) : les 3 premiers destinataires RETENUS de la cible du brouillon (ordre des clés, jamais un opposé), objet et corps rendus avec les mêmes valeurs que l'envoi. Aucune adresse n'est rendue. Étape hors séquence : 422.
         */
        post: operations["apercuMessage"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/cible/estimation": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Compter la cible après exclusions */
        post: operations["estimerCible"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/cible/exemples": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Au plus 20 fiches retenues, ou écartées pour un motif, calculées à la demande et non enregistrées */
        post: operations["exemplesDeCible"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/controles": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Les 7 contrôles avant validation */
        get: operations["lancerControles"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/etapes/{etape}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        /** Enregistrer une étape de l'assistant (1 à 5) */
        put: operations["enregistrerEtape"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/test": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** M'envoyer un test (à mes adresses de test seulement) */
        post: operations["envoyerTest"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/validation/code": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Envoyer le code de validation par e-mail */
        post: operations["demanderCodeValidation"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/brouillons/{id}/valider": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Valider avec le code e-mail (annulable 5 minutes) */
        post: operations["validerCampagne"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/campagnes/{id}/annuler-validation": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Annuler la validation (dans les 5 minutes) */
        post: operations["annulerValidation"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/creation/boites": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Boîtes d'envoi choisissables pour une campagne */
        get: operations["listerBoitesPourCampagne"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/creation/champs": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Champs de fusion utilisés par la séquence, personnes sans valeur et blocage si un champ obligatoire manque */
        post: operations["analyserChamps"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/creation/cibles": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Cibles proposables (étiquettes, audiences, listes, entreprise d'origine) avec les joignables
         * @description 50 au plus par type, étiquettes vides après les autres ; la cible déjà choisie est en plus, en tête. 90 lectures par minute et par compte.
         */
        get: operations["listerCibles"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/creation/contexte": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Date et heure du serveur et fuseau (pour « demain 9:00 » et les durées estimées) */
        get: operations["lireContexteCreation"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/creation/destinataires-exemples": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Destinataires pour l'aperçu réel d'un message
         * @description Avec `brouillon_id`, les 3 premiers destinataires retenus de la cible (sans adresse) ; sans, les premiers contacts de l'espace (écran des messages types).
         */
        get: operations["listerDestinatairesExemples"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Messages types (jamais supprimés, les archivés se montrent sur demande) */
        get: operations["listerMessagesTypes"];
        put?: never;
        /** Créer un message type */
        post: operations["creerMessageType"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/{id}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Lire un message type */
        get: operations["lireMessageType"];
        /** Enregistrer (crée une nouvelle version) */
        put: operations["enregistrerMessageType"];
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/{id}/archivage": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Archiver ou désarchiver un message type (il n'est jamais supprimé) */
        post: operations["archiverMessageType"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/{id}/versions/{numero}/restaurer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Restaurer une ancienne version (crée une nouvelle version) */
        post: operations["restaurerVersion"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/{id}/versions/{numero}/valider": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Valider une version (elle seule est utilisable dans une campagne) */
        post: operations["validerVersion"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/apercu": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Aperçu réel d'un message pour un destinataire exemple */
        post: operations["apercuMessageType"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/controler": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Contrôleur de contenu (mots interdits, liens, bloc d'information art. 14, texte simple, valeurs de repli) */
        post: operations["controlerMessage"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/suggestion": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Brouillon de séquence proposé par l'IA (une suggestion à relire, jamais envoyée seule) */
        post: operations["suggererSequence"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/messages/test": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** M'envoyer un test (à mes adresses de test seulement, jamais à un destinataire) */
        post: operations["envoyerTestMessage"];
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
        ApercuReel: {
            destinataires: {
                corps: string;
                /** @description Identifiant du contact. */
                id: number;
                /** @description Ex. « Destinataire 1 » : jamais une adresse. */
                libelle: string;
                objet: string;
                /** @description Champs pour lesquels le repli a servi. */
                replis: string[];
            }[];
        };
        BlocReutilisable: {
            id: string;
            nom: string;
            texte: string;
            utilise: number;
        };
        BoiteChoix: {
            adresse: string;
            id: components["schemas"]["Identifiant"];
            quota_jour: number;
            statut: components["schemas"]["StatutBoite"];
        };
        Brouillon: {
            /** @description Fin de la fenêtre d'annulation de 5 minutes (présent une fois validé). */
            annulable_jusqua?: components["schemas"]["Horodatage"] | null;
            /** @description Campagne créée par la validation (présent une fois validé). */
            campagne_id?: components["schemas"]["Identifiant"] | null;
            contenu: components["schemas"]["ContenuEtape"];
            /** @description Étape à rouvrir, la dernière enregistrée. Les étapes déjà faites restent ouvertes dans la frise. */
            etape_courante: number;
            etapes_faites: number[];
            id: components["schemas"]["Identifiant"];
            mis_a_jour_le: components["schemas"]["Horodatage"];
            nom: string;
            statut?: components["schemas"]["StatutCampagne"];
            /** @description Version à renvoyer dans `If-Match` pour enregistrer une étape (aussi dans l'en-tête `ETag`). */
            version?: number;
        };
        CampagneResume: {
            /** @description Test A/B sur l'objet du premier message. */
            ab_objet: boolean;
            boites: components["schemas"]["Identifiant"][];
            cible: components["schemas"]["CibleCampagne"];
            cree_le: components["schemas"]["Horodatage"];
            envoyes: number;
            /** @description Nombre de messages de la séquence (1 à 3). */
            etapes: number;
            id: components["schemas"]["Identifiant"];
            nom: string;
            prochain_envoi_le: components["schemas"]["Horodatage"] | null;
            reponses: number;
            reponses_interessees: number;
            statut: components["schemas"]["StatutCampagne"];
            total: number;
        };
        ChampFusion: {
            /**
             * @description Syntaxe de l'envoi, repli compris.
             * @example {{prenom|Madame, Monsieur}}
             */
            insertion: string;
            libelle: string;
            nom: string;
        };
        ChampUtilise: {
            /** @description Champ obligatoire vide pour au moins une personne, sans valeur de repli. */
            bloquant: boolean;
            /** @description Personnes de la cible pour qui ce champ est vide. */
            manquants: number;
            /** @description Faux sans `brouillon_id` (la cible n'est pas parcourue). */
            manquants_connus?: boolean;
            /** @description Nom du champ sans accolades, ex. `prenom`. */
            nom: string;
            obligatoire: boolean;
            /** @description Vrai si le compte porte sur les 5 000 premiers destinataires seulement. */
            partiel?: boolean;
            /** @description Valeur de repli écrite dans le message (la seule que l'envoi connaisse). */
            repli: string | null;
            /** @description Destinataires retenus parcourus pour le compte (0 si `manquants_connus` est faux). */
            sur?: number;
        };
        Cible: {
            exclusions?: ("clients" | "desinscrits" | "opposition" | "rebonds_durs" | "sans_adresse" | "autres_campagnes_en_cours")[];
            /** @description Organisations ou domaines à exclure en plus (100 au plus), appliqués par la même règle à l'estimation (`exclusions.saisies`), aux contrôles et à la préparation. Organisation : mots entiers qui se suivent dans la dénomination ou l'enseigne. Domaine : adresse du destinataire, site ou adresse générale de la fiche, sous-domaines compris (`*.exemple.fr`, `.exemple.fr` et `exemple.fr.` valent `exemple.fr`). Élément illisible (adresse e-mail, étoile ailleurs qu'en tête, domaine mal écrit ou mêlé à d'autres mots) : 422 `exclusions_illisibles`, jamais ignoré. */
            exclusions_libres?: string[];
            libelle?: string;
            /** @description Filtre d'origine (réseau, mot, guide ; restreint la cible, ne l'élargit jamais). Écrit à l'étape 1 ; rendu depuis les colonnes de la campagne. `null` le retire. Au moins une clé ; une même entrée d'origine doit satisfaire toutes les clés posées. */
            origine?: {
                guides?: string[];
                mots?: string[];
                reseaux?: string[];
            } | null;
            reference: string;
            type: components["schemas"]["TypeCible"];
        };
        CibleCampagne: {
            libelle: string;
            /** @description Identifiant de la liste ou de l'audience, ou nom de l'étiquette. */
            reference: string;
            total: number;
            type: components["schemas"]["TypeCible"];
        };
        CibleProposee: {
            /** @description Nul = non estimé (jamais égal à `total` par défaut) ; l'estimation vraie se lit par la route d'estimation. */
            joignables: number | null;
            libelle: string;
            /** @description Présent pour un segment et pour une étiquette. Segment, vrai pendant son calcul ou si le dernier n'est pas allé au bout ; `total` est alors incomplet et l'estimation répond 409 `segment_incomplet`. Étiquette, vrai si `total` date de plus de dix minutes et se met à jour après la réponse. */
            provisoire?: boolean;
            reference: string;
            /** @description Nul = pas encore compté (étiquette, comptage groupé en cours) ou pas compté à temps (liste) ; la cible reste proposable, et ce n'est jamais un zéro. */
            total: number | null;
            type: components["schemas"]["TypeCible"];
        };
        /** @description Contenu d'une étape. Étape 1 : `nom`, `cible`, `reseau`, `exclure_deja_recus`, `exclure_campagnes` ; étape 2 : `sequence`, `repli` ; étape 3 : `depart_immediat`, `debut_le`, `jours`, `heures`, `boites`, `plafond_jour` ; étapes 4 et 5 : rien. Une clé d'une autre étape est refusée (422), jamais ignorée. Campagne `a_valider` : 409 `campagne_figee`, sauf pour son auteur quand la date de départ est passée ; l'étape enregistrée la rend alors au brouillon et les codes déjà envoyés ne servent plus. */
        ContenuEtape: {
            boites?: components["schemas"]["Identifiant"][];
            cible?: components["schemas"]["Cible"];
            /** @description Départ programmé, à venir (422 `depart_passe` sinon ; sans fuseau écrit, heure de Paris). `null` efface la date enregistrée ; un départ immédiat l'efface aussi. */
            debut_le?: components["schemas"]["Horodatage"] | null;
            /** @description Départ dès la validation (sinon programmé à `debut_le`). */
            depart_immediat?: boolean;
            /** @description Étape 1. « Exclure aussi ceux qui ont reçu » : campagnes de l'espace (copies « pour les nouveaux » comprises) dont les destinataires ne sont pas écrits (motif `campagne_exclue`, contrôlé à la préparation et au premier départ). Liste vide : retire le choix. Rendu seulement s'il n'est pas vide. */
            exclure_campagnes?: string[];
            /** @description Étape 1. Vrai par défaut. Écarter les personnes qui ont déjà reçu le premier message. Rendu seulement quand il vaut `false`. */
            exclure_deja_recus?: boolean;
            heures?: {
                a: string;
                de: string;
            };
            jours?: ("lun" | "mar" | "mer" | "jeu" | "ven" | "sam" | "dim")[];
            nom?: string;
            plafond_jour?: number;
            /** @description Valeur de repli saisie pour chaque champ (`prénom`, `entreprise`, `lien_rdv`…). */
            repli?: {
                [key: string]: string;
            };
            /** @description V2-36e (étape 1). Public au flux « reseau » : le brouillon n'a alors aucune cible de prospection et ne se valide pas par l'assistant. Une `cible` envoyée le retire. `null` sans `cible` : plus aucune cible ni filtre d'origine, la validation est refusée jusqu'à un nouveau choix. */
            reseau?: components["schemas"]["PublicReseau"] | null;
            sequence?: components["schemas"]["EtapeSequence"][];
        };
        Controle: {
            /** @enum {string} */
            code: "cible_non_vide" | "opposition_retiree" | "lien_desinscription" | "identite_expediteur" | "boites_pretes" | "domaines_sains" | "plafond_respecte" | "depart_a_choisir" | "depart_passe" | "exclusions_saisies" | "filtre_origine" | "filtre_origine_estimation" | "champs_a_corriger" | "textes_proches";
            detail: string | null;
            /** @enum {string} */
            etat: "ok" | "attention" | "bloquant";
            libelle: string;
        };
        ControleContenu: {
            /** @enum {string} */
            code: "mots_interdits" | "liens" | "bloc_information" | "texte_simple" | "valeurs_repli";
            detail: string | null;
            /** @enum {string} */
            etat: "ok" | "attention" | "bloquant";
            libelle: string;
        };
        DestinataireExemple: {
            id: components["schemas"]["Identifiant"];
            libelle: string;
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
        EtapeSequence: {
            /** @description Jours ouvrés après le message précédent (0 pour le premier, 1 à 60 pour une relance). */
            delai_jours: number;
            etape: number;
            message_id: components["schemas"]["Identifiant"];
            /** @description Objet B du test A/B (premier message seulement). */
            objet_b?: string | null;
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
        MessageType: {
            id: components["schemas"]["Identifiant"];
            nom: string;
            /** @description Nombre de campagnes qui l'utilisent. */
            utilise_par: number;
            version_courante: number;
            versions: components["schemas"]["VersionMessage"][];
        };
        /** @description Un message type de l'espace et son état de validation. */
        MessageTypeEtat: components["schemas"]["MessageType"] & {
            /** @description Champs mal écrits de la dernière version. Non vide = ne se valide pas et ne part pas ; le texte n'est jamais réécrit. */
            a_corriger: string[];
            /** @description Bloc d'information (art. 14 du RGPD) et lien de désinscription ajoutés au message. */
            bloc_information: boolean;
            statut: components["schemas"]["StatutMessage"];
            /** @description Version validée, la seule utilisable dans une campagne. */
            version_validee: number | null;
        };
        Pagination: {
            page: number;
            pages: number;
            par_page: number;
            total: number;
        };
        PublicReseau: {
            /** @description Critères du registre `GET /crm/reseau-segments/criteres` (vide = tous les apporteurs au contrat). */
            criteres: {
                [key: string]: unknown;
            };
            /** @description Objet de l'e-mail ; absent d'un brouillon qui n'en a pas encore. */
            objet?: string;
            periode: {
                au: string;
                du: string;
            } | null;
            /** @enum {string} */
            public: "apporteurs" | "tout_le_monde";
            texte: string;
        };
        SaisieMessage: {
            /** @description Ajouter le bloc d'information (art. 14) et le lien de désinscription. */
            bloc_information?: boolean;
            corps: string;
            nom: string;
            objet: string;
            objet_b?: string | null;
        };
        /**
         * @description Statut d'une boîte ou d'une adresse IP ; `inconnu` (ajouté de façon compatible) quand la santé n'est pas mesurable.
         * @enum {string}
         */
        StatutBoite: "prete" | "ralentie" | "en_chauffe" | "suspendue" | "inconnu";
        /** @enum {string} */
        StatutCampagne: "brouillon" | "a_valider" | "programmee" | "en_cours" | "en_pause" | "terminee" | "arretee";
        /** @enum {string} */
        StatutMessage: "brouillon" | "a_relire" | "valide" | "archive";
        Succes: {
            message?: string;
            /** @constant */
            ok: true;
        };
        /** @enum {string} */
        TypeCible: "liste" | "audience" | "etiquette" | "carnet" | "tous";
        VersionMessage: {
            corps: string;
            modifie_le: components["schemas"]["Horodatage"];
            numero: number;
            objet: string;
            /** @description Objet B du test A/B, s'il y en a un. */
            objet_b?: string | null;
        };
    };
    responses: {
        /** @description Brouillon. */
        Brouillon: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["Brouillon"];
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
        /** @description Message type et ses versions. */
        MessageType: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["MessageTypeEtat"];
            };
        };
        /** @description Message type, ses versions et son état. */
        MessageTypeEtat: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["MessageTypeEtat"];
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
        Identifiant: components["schemas"]["Identifiant"];
        Page: number;
        /** @description Recherche texte (insensible à la casse et aux accents). */
        Recherche: string;
    };
    requestBodies: never;
    headers: never;
    pathItems: never;
}
export type $defs = Record<string, never>;
export interface operations {
    creerBrouillon: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    nom: string;
                };
            };
        };
        responses: {
            201: components["responses"]["Brouillon"];
        };
    };
    lireBrouillon: {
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
            200: components["responses"]["Brouillon"];
            404: components["responses"]["Erreur"];
        };
    };
    apercuMessage: {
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
                    etape: number;
                };
            };
        };
        responses: {
            /** @description Messages rendus. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ApercuReel"];
                };
            };
        };
    };
    estimerCible: {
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
                "application/json": components["schemas"]["Cible"];
            };
        };
        responses: {
            /** @description Comptes de la cible. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Présent avec `exclusions_evaluees` vrai. Personnes à informer d'abord, avec 15 jours d'attente ensuite. `ecartees` : retirées aujourd'hui pour cette raison (comptées aussi dans `exclusions.information_a_donner`). `attendront` : gardées, mais la date de départ tombe après leurs 30 jours : elles reçoivent la campagne une fois informées. */
                        a_informer?: {
                            attendront: number;
                            ecartees: number;
                        };
                        /** @description Présent seulement si des messages partiraient à une adresse générale (réglage allumé). `retenues` : entreprises concernées parmi les membres examinés. `par_jour` : plafond de ces messages. `pieds` : le pied d'information tel qu'il partira, un par origine d'adresse, sans le lien de désinscription. `pied_manquant` : un pied ne peut pas être composé, ces messages attendraient. */
                        adresse_generale?: {
                            par_jour: number;
                            pied_manquant: boolean;
                            pieds: string[];
                            retenues: number;
                        };
                        /** @description Présent avec `exclusions_evaluees` vrai. Faux si l'échéance ou le plafond de lots est atteint ; `total` est alors le nombre de membres examinés et `restant` un minimum (« au moins »), jamais extrapolé. */
                        complet?: boolean;
                        /** @description Toujours vrai, c'est une estimation, pas un compte définitif. */
                        estimation?: boolean;
                        exclus: number;
                        exclusions: {
                            [key: string]: number;
                        };
                        /** @description Faux tant que les exclusions ne sont pas évaluées (alors `exclus` vaut 0, par défaut et non par mesure). */
                        exclusions_evaluees?: boolean;
                        /** @description Effet de chaque élément de « Exclure aussi », dans l'ordre saisi (absent si rien n'est saisi). Une personne écartée par deux éléments compte dans les deux. `ecartees` à 0 : l'élément n'écarte personne parmi les membres examinés, à signaler. `restent_contactees` : entreprises où il écarte une adresse, mais qui restent contactées par une autre, même si celle-ci est aussi portée par une autre fiche de la cible (le message part alors une seule fois). */
                        exclusions_par_element?: {
                            ecartees: number;
                            element: string;
                            restent_contactees: number;
                        }[];
                        restant: number;
                        total: number;
                        /** @description Présent seulement si le type « entreprises » est fermé et que la cible porte des entreprises ordinaires : aucune ne recevrait de message (`partiraient` vaut 0). `si_ouvert` : messages de plus si le type était ouvert ; null si ce nombre n'a pas pu être calculé. */
                        type_ferme?: {
                            partiraient: number;
                            si_ouvert: number | null;
                        };
                    };
                };
            };
        };
    };
    exemplesDeCible: {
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
                    /** @description `retenus`, ou une clé de `exclusions` de l'estimation. */
                    motif: string;
                    reference: string;
                    type: components["schemas"]["TypeCible"];
                };
            };
        };
        responses: {
            /** @description Exemples. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: {
                            /** @description Masquée sans le droit aux coordonnées ; nulle pour une fiche écartée par la sélection (opposition, protection, délai…). */
                            adresse: string | null;
                            entreprise: string | null;
                            personne: string | null;
                            ville: string | null;
                        }[];
                    };
                };
            };
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            503: components["responses"]["Erreur"];
        };
    };
    lancerControles: {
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
            /** @description Résultat de chaque contrôle. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        bloquants: number;
                        /** @description Les 7 contrôles, puis `depart_a_choisir` et le filtre d'origine quand ils s'appliquent. */
                        controles: components["schemas"]["Controle"][];
                    };
                };
            };
        };
    };
    enregistrerEtape: {
        parameters: {
            query?: never;
            header: {
                /** @description Version du brouillon lue (verrou optimiste) ; 428 si absente, 409 si périmée. */
                "If-Match": string;
            };
            path: {
                etape: number;
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["ContenuEtape"];
            };
        };
        responses: {
            200: components["responses"]["Brouillon"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            428: components["responses"]["Erreur"];
        };
    };
    envoyerTest: {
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
                    destinataire_exemple_id?: components["schemas"]["Identifiant"];
                    etape: number;
                };
            };
        };
        responses: {
            200: components["responses"]["Succes"];
            /** @description Envois fermés au palier 0 (`envoi_ferme_palier_0`) : aucun message ne part, aucun effet. */
            409: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
        };
    };
    demanderCodeValidation: {
        parameters: {
            query?: never;
            header?: {
                /** @description Version du brouillon affichée. Si elle est envoyée et périmée, 409 `conflit_version` et aucun code. */
                "If-Match"?: string;
            };
            path: {
                id: components["parameters"]["Identifiant"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Code envoyé. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        envoye_a: string;
                        expire_le: components["schemas"]["Horodatage"];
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
    validerCampagne: {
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
                    code: string;
                };
            };
        };
        responses: {
            /** @description Campagne validée ; annulable jusqu'à `annulable_jusqua`. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        annulable_jusqua: components["schemas"]["Horodatage"];
                        campagne: components["schemas"]["CampagneResume"];
                    };
                };
            };
            403: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    annulerValidation: {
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
            200: components["responses"]["Brouillon"];
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    listerBoitesPourCampagne: {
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
                        data: components["schemas"]["BoiteChoix"][];
                    };
                };
            };
        };
    };
    analyserChamps: {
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
                     * Format: uuid
                     * @description Présent ⇒ vrais comptes sur la cible retenue ; absent ⇒ `manquants_connus` faux.
                     */
                    brouillon_id?: string;
                    cible: components["schemas"]["Cible"];
                    repli?: {
                        [key: string]: string;
                    };
                    sequence: components["schemas"]["EtapeSequence"][];
                };
            };
        };
        responses: {
            /** @description Champs utilisés. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Ce qui empêchera ces messages de partir : champ inconnu ou mal écrit. */
                        a_corriger: string[];
                        bloquants: number;
                        champs: components["schemas"]["ChampUtilise"][];
                    };
                };
            };
        };
    };
    listerCibles: {
        parameters: {
            query?: {
                /** @description Identifiant d'une audience (chiffres, moins de 18 caractères) ; proposée en tête même hors des 50 premières. Ignorée si elle n'est pas de l'espace, supprimée ou inactive. */
                audience?: string;
                /** @description Identifiant d'une entreprise du CRM (ajoute sa cible « carnet »). */
                entreprise?: string;
                /** @description Référence d'une étiquette déjà choisie ; proposée en tête même hors des 50 premières. Ignorée si elle n'est pas de l'espace. */
                etiquette?: string;
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
                /** @description Ne lire qu'un type de cible. */
                type?: "etiquette" | "audience" | "liste" | "carnet";
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Cibles. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["CibleProposee"][];
                    };
                };
            };
        };
    };
    lireContexteCreation: {
        parameters: {
            query?: {
                /** @description Boîtes choisies (pour le rythme estimé) ; aucune = domaine par défaut. */
                boites?: string[];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Contexte. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Ce que l'envoi sait appliquer, lu des refus du serveur (faux = refusé à la préparation). */
                        capacites: {
                            /** @description Test A/B de l'objet (objet_b). */
                            ab: boolean;
                            /** @description Boîtes d'envoi choisies par campagne. */
                            boites: boolean;
                            /** @description Plafond par jour choisi par campagne. */
                            plafond: boolean;
                        };
                        /** @description Seule liste des champs de fusion (`App\Envoi\Message\VariablesMessage`) ; l'écran insère `insertion` telle quelle. */
                        champs: components["schemas"]["ChampFusion"][];
                        /** @description Texte proposé pour un nouveau message. */
                        corps_propose: string;
                        /** @example Europe/Paris */
                        fuseau: string;
                        maintenant: components["schemas"]["Horodatage"];
                        /** @description Ce que les boîtes peuvent envoyer, jour d'envoi après jour d'envoi (chauffe comprise) ; nul sans boîte prête. */
                        rythme?: {
                            domaine: string;
                            /** @description Plafond des 20 prochains jours d'envoi, aujourd'hui compris. */
                            jours: number[];
                            /** @description Plafond d'aujourd'hui. */
                            par_jour: number;
                        } | null;
                    };
                };
            };
        };
    };
    listerDestinatairesExemples: {
        parameters: {
            query?: {
                brouillon_id?: string;
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Destinataires exemples. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["DestinataireExemple"][];
                    };
                };
            };
        };
    };
    listerMessagesTypes: {
        parameters: {
            query?: {
                /** @description Inclure les messages archivés. */
                archives?: boolean;
                page?: components["parameters"]["Page"];
                /** @description Recherche texte (insensible à la casse et aux accents). */
                q?: components["parameters"]["Recherche"];
            };
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Messages types. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Blocs réutilisables (signatures, appels, bloc d'information). */
                        blocs: components["schemas"]["BlocReutilisable"][];
                        data: components["schemas"]["MessageTypeEtat"][];
                        meta?: components["schemas"]["Pagination"];
                    };
                };
            };
        };
    };
    creerMessageType: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["SaisieMessage"];
            };
        };
        responses: {
            201: components["responses"]["MessageType"];
            422: components["responses"]["Erreur"];
        };
    };
    lireMessageType: {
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
            200: components["responses"]["MessageType"];
            404: components["responses"]["Erreur"];
        };
    };
    enregistrerMessageType: {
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
                "application/json": components["schemas"]["SaisieMessage"];
            };
        };
        responses: {
            200: components["responses"]["MessageType"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    archiverMessageType: {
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
                    archive: boolean;
                };
            };
        };
        responses: {
            200: components["responses"]["MessageTypeEtat"];
        };
    };
    restaurerVersion: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
                numero: number;
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["MessageType"];
        };
    };
    validerVersion: {
        parameters: {
            query?: never;
            header?: never;
            path: {
                id: components["parameters"]["Identifiant"];
                numero: number;
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            200: components["responses"]["MessageTypeEtat"];
            422: components["responses"]["Erreur"];
        };
    };
    apercuMessageType: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    bloc_information?: boolean;
                    corps: string;
                    destinataire_exemple_id?: components["schemas"]["Identifiant"];
                    objet: string;
                };
            };
        };
        responses: {
            /** @description Message rendu. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        corps: string;
                        de: string;
                        objet: string;
                        /** @description Ce qui s'ajoute sous le texte au départ : mentions, bloc d'information, désinscription (le lien, propre à chaque personne, est seulement annoncé). `null` : identité de l'expéditeur incomplète, rien ne partira. */
                        pied: string | null;
                    };
                };
            };
        };
    };
    controlerMessage: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["SaisieMessage"];
            };
        };
        responses: {
            /** @description Résultat de chaque contrôle. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        bloquants: number;
                        controles: components["schemas"]["ControleContenu"][];
                    };
                };
            };
        };
    };
    suggererSequence: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    cible?: string;
                };
            };
        };
        responses: {
            /** @description Suggestion. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        messages: {
                            corps: string;
                            delai_jours: number;
                            objet: string;
                        }[];
                        /** @constant */
                        suggestion: true;
                    };
                };
            };
            /** @description Palier 0 : la suggestion par IA n'est pas ouverte (coût, données confiées à un tiers : décision du propriétaire). Code `non_disponible`. */
            501: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
        };
    };
    envoyerTestMessage: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    a_moi?: boolean;
                    boites_temoins?: boolean;
                    corps: string;
                    destinataire_exemple_id?: components["schemas"]["Identifiant"];
                    deux_versions?: boolean;
                    objet: string;
                    objet_b?: string | null;
                };
            };
        };
        responses: {
            /** @description Test envoyé. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        adresses: number;
                        /** @constant */
                        ok: true;
                    };
                };
            };
            /** @description Palier 0 : l'envoi de test est fermé, sans aucun effet. Code `envoi_ferme_palier_0`. Aucune route de ce domaine ne fait partir un message. */
            409: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
        };
    };
}
