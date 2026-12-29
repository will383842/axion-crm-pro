/**
 * Types du contrat d'API d'Envoi, zone « reponses ».
 * FICHIER GÉNÉRÉ par `pnpm api:envoi` depuis `backend/openapi/envoi/reponses.yaml`.
 * Ne pas modifier à la main : modifier la description, puis régénérer.
 */
export interface paths {
    "/envoi/reponses": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** File des réponses */
        get: operations["listerReponses"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/{id}": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Lire une réponse et son fil */
        get: operations["lireReponse"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/{id}/annuler": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Annuler le classement humain d'une réponse
         * @description Ajoute une ligne d'annulation : la réponse revient « à traiter ». Rien n'est effacé ni défait
         *     (arrêts, tâches et opposition restent). Un STOP ne s'annule pas.
         */
        post: operations["annulerReponse"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/{id}/classer": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Classer une réponse */
        post: operations["classerReponse"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/{id}/creer-fiche": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Créer une nouvelle personne à partir d'une réponse sans fiche
         * @description Crée la personne dans le CRM avec sa provenance, rattache la réponse
         *     et la remet dans « À traiter ». Rien n'est jamais supprimé.
         */
        post: operations["creerFicheDepuisReponse"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/{id}/rattacher": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** Rattacher une réponse d'adresse inconnue à une fiche */
        post: operations["rattacherReponse"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/{id}/repondre": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Répondre dans le même fil, depuis la même boîte
         * @description Le destinataire, la boîte, l'objet et le fil sont ceux du message reçu : tout autre champ envoyé est ignoré. Le message passe par la
         *     passerelle et toutes ses portes, et compte dans les plafonds de la boîte. Aucune séquence n'avance.
         */
        post: operations["repondreReponse"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/reponses/raccourcis": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Raccourcis de réponse */
        get: operations["listerRaccourcis"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/validations": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Messages retenus par un filtre anti-spam, à valider à la main (200 au plus, les plus récents d'abord) */
        get: operations["listerValidations"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/validations/{id}/abandonner": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** « Abandonner » : la personne sort de la séquence, rien n'est effacé */
        post: operations["abandonnerValidation"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/validations/{id}/reponse": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** « C'est une réponse de la personne » : séquence arrêtée, le message rejoint la file des réponses */
        post: operations["validationEstUneReponse"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/envoi/validations/{id}/valider": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /** « C'est validé » : les relances reprennent */
        post: operations["validerValidation"];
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
        /** @enum {string} */
        ClassementReponse: "interesse" | "pas_maintenant" | "question" | "refus" | "stop" | "absence" | "a_rattacher";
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
        MessageFil: {
            /** @description Texte à lire par `POST /envoi/registre/contenus/{id}/lecture` (lecture journalisée) ; nul s'il n'est pas lisible d'ici. */
            contenu_id?: string | null;
            /** @description Nul pour un message envoyé dont le texte ne sort pas ici (voir `contenu_id`). */
            corps: string | null;
            de: string;
            /** @description Rang du message dans la séquence ; nul pour une réponse envoyée depuis l'outil. */
            etape?: number | null;
            /**
             * @description Message envoyé seulement. `parti` : remis au serveur d'envoi, remise à la personne inconnue ; `livre` : accepté par la messagerie de la
             *     personne ; `non_remis` : rejeté ; `a_verifier` : départ jamais confirmé ; `en_attente` : reporté ; `non_parti` : ne partira pas.
             * @enum {string}
             */
            etat?: "parti" | "livre" | "non_remis" | "a_verifier" | "en_attente" | "non_parti";
            id: components["schemas"]["Identifiant"];
            le: components["schemas"]["Horodatage"];
            /** @description Vide pour un message envoyé dont le texte se lit à la demande. */
            objet: string;
            /** @enum {string} */
            sens: "envoye" | "recu";
        };
        Pagination: {
            page: number;
            pages: number;
            par_page: number;
            total: number;
        };
        ReponseApresGeste: components["schemas"]["ReponseResume"] & {
            resume_crm: components["schemas"]["ResumeCrm"] | null;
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
        /**
         * @description Résumé envoyé au CRM après un geste (les réponses restent dans Envoi,
         *     le CRM n'en reçoit que ce résumé).
         */
        ResumeCrm: {
            classement: components["schemas"]["ClassementReponse"];
            /**
             * @description Présent seulement si `toute_organisation` a été demandé. Autre que `enregistree` : le STOP de la personne est enregistré,
             *     mais pas l'extension (aucune entreprise certaine liée à la réponse, ou entreprise sans SIREN).
             * @enum {string}
             */
            extension_organisation?: "enregistree" | "entreprise_inconnue" | "sans_siren";
            le: components["schemas"]["Horodatage"];
            /** @description Lien vers la réponse dans Envoi. */
            lien: string;
            /**
             * @description Vrai si le contact est mis à l'écart des envois (données gardées).
             * @default false
             */
            opposition: boolean;
            /** @description Libellé de la tâche créée dans le CRM. */
            tache: string | null;
        };
        SuggestionRattachement: {
            libelle: string;
            raison: string;
            reference: string;
            /** @enum {string} */
            type: "contact" | "entreprise";
        };
        ValidationDemandee: {
            /** @description Adresse visée ; nulle si la fiche ne la porte plus. */
            adresse: string | null;
            /** @description Boîte d'envoi concernée. */
            boite: string;
            /** @description Nom de domaine du lien. */
            domaine: string | null;
            entreprise: string | null;
            filtre: string;
            id: number;
            /** @description https seulement ; nul si le message n'en donne aucun de sûr. */
            lien: string | null;
            recue_le: components["schemas"]["Horodatage"];
            /** @description Texte du message reçu, sans balise ; nul s'il n'a pas été gardé. */
            texte: string | null;
        };
    };
    responses: {
        /** @description Décision enregistrée (rejouer le même geste ne change rien). */
        Decision: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": {
                    /** @enum {string} */
                    decision: "valide" | "abandonne" | "reponse";
                    /** @description Faux si la personne est arrêtée, ou sa séquence finie : rien ne repart. */
                    relances_reprises: boolean;
                };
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
        /** @description Réponse après le geste, avec le résumé envoyé au CRM. */
        Reponse: {
            headers: {
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ReponseApresGeste"];
            };
        };
    };
    parameters: {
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
    listerReponses: {
        parameters: {
            query?: {
                classement?: components["schemas"]["ClassementReponse"];
                /**
                 * @description Ne rend que les réponses de ce contact (id d'injection de l'événement, dernier rattachement manuel, ou geste « fiche »).
                 *     Les comptes `par_file` et `par_classement` suivent le filtre. Contact d'un autre espace : liste vide.
                 */
                contact_id?: number;
                file?: "a_traiter" | "a_rattacher" | "traitees";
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
            /** @description Réponses paginées et compte par file. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ReponseResume"][];
                        meta: components["schemas"]["Pagination"];
                        /** @description Décompte par classe dans la file demandée (indépendant du filtre `classement`). */
                        par_classement?: {
                            [key: string]: number;
                        };
                        par_file: {
                            a_rattacher: number;
                            a_traiter: number;
                            traitees: number;
                        };
                    };
                };
            };
            /** @description `contact_id` invalide (entier strictement positif attendu). */
            422: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
        };
    };
    lireReponse: {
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
            /** @description Réponse et fil complet. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        fil: components["schemas"]["MessageFil"][];
                        /**
                         * @description Faux si des messages déjà envoyés n'ont pas pu être lus, ou s'il y en a trop. Le fil est alors incomplet.
                         * @default true
                         */
                        fil_complet: boolean;
                        reponse: components["schemas"]["ReponseResume"];
                        /** @description Réponse « à rattacher » seulement. Les derniers envois vers le même domaine d'adresse, 5 au plus, jamais une personne opposée. */
                        suggestions_rattachement: components["schemas"]["SuggestionRattachement"][];
                    };
                };
            };
            404: components["responses"]["Erreur"];
        };
    };
    annulerReponse: {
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
            /** @description Réponse revenue à traiter, avec un message de confirmation. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ReponseResume"] & {
                        message: string;
                    };
                };
            };
            404: components["responses"]["Erreur"];
            /** @description `pas_traitee` (rien à annuler) ou `stop_definitif` (un STOP ne s'annule pas). */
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
    classerReponse: {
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
                    classement: components["schemas"]["ClassementReponse"];
                    /** @default false */
                    creer_tache?: boolean;
                    /**
                     * @description Pour « stop » seulement (422 sinon, ou si ce n'est pas un booléen). L'entreprise liée à la réponse n'est plus à
                     *     démarcher, sans date de fin ; aucune autre personne n'est opposée. Vaut aussi pour un STOP déjà classé.
                     *     Le résultat est dans `resume_crm.extension_organisation`.
                     * @default false
                     */
                    toute_organisation?: boolean;
                };
            };
        };
        responses: {
            200: components["responses"]["Reponse"];
            /** @description Le classement courant est un STOP (`stop_definitif`), qui ne se corrige pas. */
            409: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
            /** @description Classement inconnu, `toute_organisation` non booléen, ou demandé pour un autre classement que « stop ». */
            422: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
        };
    };
    creerFicheDepuisReponse: {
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
                    /** @description L'entreprise choisie, déjà au CRM. Elle l'emporte sur `organisation`. */
                    entreprise_id?: number;
                    /**
                     * @description Après un refus `origine_introuvable` : la personne connectée confirme savoir à qui elle répond. Noté avec son auteur. Une
                     *     réponse déjà reliée garde sa fiche ; les autres champs sont alors ignorés.
                     */
                    lever_doute?: boolean;
                    nom: string;
                    organisation?: string | null;
                    prenom: string;
                    provenance: string;
                };
            };
        };
        responses: {
            /** @description Réponse après le geste. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["ReponseApresGeste"] & {
                        /**
                         * @description Seulement si `lever_doute` est demandé. Vrai : la confirmation est enregistrée au nom de la personne connectée. Faux : la
                         *     réponse a changé entre-temps (collègue, opposition), rien n'est annoncé à son nom ; `repondre` peut encore refuser.
                         */
                        doute_leve?: boolean;
                    };
                };
            };
        };
    };
    rattacherReponse: {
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
                    reference: string;
                    /** @enum {string} */
                    type: "contact" | "entreprise" | "carnet";
                };
            };
        };
        responses: {
            200: components["responses"]["Reponse"];
        };
    };
    repondreReponse: {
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
                    /** @description Collègue à qui la suite est confiée (facultatif). */
                    attribuer_a?: string | null;
                    /**
                     * Format: uuid
                     * @description La même clé redemande le MÊME envoi (réponse du serveur perdue) : déjà parti, 200 sans rien renvoyer ; départ jamais
                     *     confirmé, 409 `depart_non_confirme` ; autre texte sous la même clé, 409 `cle_autre_contenu`. Un nouveau texte prend une nouvelle clé.
                     *     Obligatoire pour envoyer (422 sans elle). Le départ se réserve sous `envoi_departs.cle_depart = reponse-<id>-<clé>` (unique
                     *     par espace) avant tout appel au serveur d'envoi.
                     */
                    cle_rejeu?: string;
                    corps: string;
                    raccourci_id?: components["schemas"]["Identifiant"];
                };
            };
        };
        responses: {
            200: components["responses"]["Reponse"];
            /**
             * @description Aucun nouveau message n'est parti, `message` dit pourquoi. SEUL `depart_non_confirme` laisse un doute : issue inconnue, jamais renvoyé.
             *     Portes : `envoi_ferme_palier_0` (envoi éteint), `base_restauree`, `boite_retiree`, `boite_en_pause`, `tout_arreter`, `mode_temoins`,
             *     `feu_vert_non_accorde`, `feu_vert_a_revoir`, `domaine_ferme`, `hors_horaires`, `envois_en_pause`, `plafond_atteint`, `portes_illisibles`,
             *     `serveur_attend`, `refus_du_serveur`, `expedition_incomplete`. Message : `cle_autre_contenu`, `deja_envoye` (même texte, autre clé),
             *     `reponse_en_cours` (une autre réponse part, ou son issue est inconnue), `collegue_a_repondu` (partie d'un collègue depuis moins de 10 minutes),
             *     `trop_d_essais`, `contenu_refuse`, `lien_en_attente`. Personne : `expediteur_incertain`, `fil_introuvable`, `personne_opposee`, `adresse_fermee`, `organisation_ecartee` (adresse qui a répondu, celle de la fiche, celle
             *     d'origine ; un STOP reçu d'une autre adresse compte si les deux réponses sont liées à la même fiche de personne) ;
             *     `origine_introuvable` (l'adresse à qui on avait écrit n'est plus dans aucune fiche : relier la réponse à la bonne fiche avec `lever_doute`) ;
             *     `opposition_illisible` (l'opposition n'a pas pu être vérifiée : refus).
             */
            409: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
            /** @description `validation` (`cle_rejeu` absente ou mal formée, texte vide ou trop long) ou `champ_a_remplir` (« {prénom} » dans le texte). */
            422: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["Erreur"];
                };
            };
        };
    };
    listerRaccourcis: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Raccourcis. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        /** @description Collègues à qui une réponse peut être attribuée. */
                        collegues: {
                            id: string;
                            nom: string;
                        }[];
                        data: {
                            corps: string;
                            id: components["schemas"]["Identifiant"];
                            nom: string;
                        }[];
                    };
                };
            };
        };
    };
    listerValidations: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Demandes sans décision. Le lien n'est JAMAIS ouvert par le serveur ; une personne l'ouvre dans son navigateur. */
            200: {
                headers: {
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ValidationDemandee"][];
                    };
                };
            };
        };
    };
    abandonnerValidation: {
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
            200: components["responses"]["Decision"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    validationEstUneReponse: {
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
            200: components["responses"]["Decision"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
    validerValidation: {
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
            200: components["responses"]["Decision"];
            404: components["responses"]["Erreur"];
            409: components["responses"]["Erreur"];
        };
    };
}
