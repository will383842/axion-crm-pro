/**
 * Types du contrat d'API d'Envoi, zone « registre ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/registre.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/envoi/registre/contenus/{id}/lecture": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Lire l'objet et le texte d'un envoi (motif obligatoire)
         * @description POST à corps JSON : l'adresse de la personne et le motif ne passent jamais dans l'URL (journaux d'accès, historique du navigateur).
         *     Sans droit sur la ligne : 403, quelle que soit la personne proposée. Avec droit : 404 si la personne ne correspond pas.
         */
        post: operations["lireContenuRegistre"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/registre/export": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Export d'accès — envois et objets pour une personne
         * @description POST à corps JSON (aucune adresse dans l'URL). Ne rend que les objets : le texte n'est ni déchiffré ni journalisé par l'export.
         */
        post: operations["exporterRegistrePersonne"];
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
        ContenuLu: {
            data: {
                /** Format: uuid */
                contenu_id: string;
                message: string | null;
                objet: string | null;
                /** @enum {string} */
                statut: "ok" | "masque" | "cle_detruite" | "illisible";
                texte: string | null;
            };
        };
        EnvoiRegistre: {
            campagne_id?: string | null;
            etape?: number | null;
            /** Format: uuid */
            id: string;
            objet: string | null;
            /** @enum {string} */
            origine: "campagne" | "sequence" | "individuel" | "presse" | "boite_externe";
            parti_le: string;
            sequence_id?: string | null;
            /** @enum {string} */
            statut: "ok" | "masque" | "cle_detruite" | "illisible" | "sans_droit" | "sans_contenu";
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
    parameters: never;
    requestBodies: never;
    headers: never;
    pathItems: never;
}
export type $defs = Record<string, never>;
export interface operations {
    lireContenuRegistre: {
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
                    motif: string;
                    personne: string;
                };
            };
        };
        responses: {
            /** @description Contenu lu, masqué (« contenu masqué »), dont la clé a été détruite (`cle_detruite`) ou illisible (`illisible`). */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ContenuLu"];
                };
            };
            403: components["responses"]["Erreur"];
            404: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
    exporterRegistrePersonne: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": {
                    personne: string;
                };
            };
        };
        responses: {
            /** @description Envois de la personne ; objet nul s'il est masqué, illisible ou hors des droits de l'appelant. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["EnvoiRegistre"][];
                    };
                };
            };
            403: components["responses"]["Erreur"];
            422: components["responses"]["Erreur"];
        };
    };
}
