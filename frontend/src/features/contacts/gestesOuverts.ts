/**
 * Ajouter, importer, corbeille : le serveur n'annonce pas encore ces gestes, seule la démo les sert (`VITE_DEMO`,
 * figé au build). Une seule règle pour Ctrl K et pour « Créer » du menu.
 */
export const gestesContactsOuverts = (): boolean => import.meta.env.VITE_DEMO === '1';
