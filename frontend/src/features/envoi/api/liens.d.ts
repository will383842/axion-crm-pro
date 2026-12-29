/**
 * Types du contrat d'API d'Envoi, zone « liens ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/liens.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/envoi/liens/hotes": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Hôtes de liens surveillés dans l'espace, suspendus d'abord (500 au plus) */
        get: operations["listerHotesLiens"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/liens/hotes/{id}/controles": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Journal d'un hôte (100 dernières lignes, la plus récente d'abord)
         * @description Contrôles, suspensions et reprises. Un résultat inchangé n'est écrit qu'une fois par heure.
         */
        get: operations["listerControlesHoteLien"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/liens/hotes/{id}/reprise": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Lever à la main la suspension d'un hôte (tracé, ajout seul)
         * @description Réservé à l'opérateur plateforme (liste d'identifiants posée dans l'environnement), jamais par jeton d'API. En-tête
         *     `X-Code-Confirmation` exigé. 403 `operateur_requis`, `jeton_refuse`, `double_auth_requise`, `confirmation_requise` ou
         *     `confirmation_refusee`. 409 `pas_suspendu`, ou `encore_liste` tant qu'aucun contrôle de moins de 45 minutes et postérieur à
         *     la suspension n'est favorable.
         */
        post: operations["reprendreHoteLien"];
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
        ControleHoteLien: {
            /** @description Identifiant de l'opérateur, pour une reprise. */
            auteur: string | null;
            /** Format: date-time */
            controle_le: string;
            detail: string | null;
            id: components["schemas"]["Identifiant"];
            motif: string | null;
            /** @enum {string} */
            nature: "listes" | "sonde" | "suspension" | "reprise";
            /** @enum {string} */
            resultat: "non_liste" | "liste" | "douteux" | "joignable" | "injoignable" | "suspendu" | "repris";
        };
        /** Format: date-time */
        DateOuNul: string | null;
        Erreur: {
            details?: {
                [key: string]: string[];
            };
            /** @description Code machine stable (ex. `non_trouve`, `validation`, `envois_arretes`). */
            error: string;
            /** @description Phrase en français, au vouvoiement, affichable telle quelle. */
            message: string;
        };
        HoteLien: {
            /** @example offre.example.test */
            hote: string;
            id: components["schemas"]["Identifiant"];
            liste_controle_le: components["schemas"]["DateOuNul"];
            /** @description Liste et code de la réponse, ou raison du doute. */
            liste_detail: string | null;
            /**
             * @description `douteux` : panne ou réponse non fiable, jamais une mise en liste.
             * @enum {string}
             */
            liste_statut: "inconnu" | "non_liste" | "liste" | "douteux";
            repris_le: components["schemas"]["DateOuNul"];
            /** @description Suspendu, et un contrôle récent (45 minutes) et postérieur est favorable. */
            reprise_possible: boolean;
            sonde_controle_le: components["schemas"]["DateOuNul"];
            sonde_detail: string | null;
            /**
             * @description `injoignable` après plusieurs échecs de suite : motif « lien injoignable ».
             * @enum {string}
             */
            sonde_statut: "inconnu" | "joignable" | "injoignable" | "douteux";
            suspendu_le: components["schemas"]["DateOuNul"];
            suspension_motif: string | null;
        };
        /**
         * @description Identifiant stable, opaque.
         * @example cmp-01
         */
        Identifiant: string;
    };
    responses: {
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
    listerHotesLiens: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Hôtes et état des deux surveillances. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["HoteLien"][];
                        /** @description Le compte est propriétaire et opérateur de la plateforme. */
                        peut_reprendre?: boolean;
                        /** @description Sonde HTTP jouée chaque heure. */
                        sonde_active: boolean;
                        /** @description Listes noires contrôlées toutes les 15 minutes. */
                        surveillance_active: boolean;
                    };
                };
            };
            403: components["responses"]["Erreur"];
        };
    };
    listerControlesHoteLien: {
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
            /** @description Journal en ajout seul. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ControleHoteLien"][];
                    };
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
        };
    };
    reprendreHoteLien: {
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
                    motif: string;
                };
            };
        };
        responses: {
            /** @description Hôte repris ; les messages en attente repartent à leur prochaine échéance (2 heures au plus, dans la fenêtre d'envoi). */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["HoteLien"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
            429: components["responses"]["Erreur"];
        };
    };
}
