/** Les chemins, les champs et les codes du serveur, dits avec les mots de l'écran (n12). */
const CHEMINS: ReadonlyArray<[RegExp, string]> = [
  [/^decouverte\.depart/, 'Adresse de départ'],
  [/^decouverte\.filtre_url/, 'Filtre des adresses'],
  [/^decouverte\.pagination/, 'Pagination'],
  [/^decouverte/, 'Découverte des fiches'],
  [/^controle/, 'Contrôle de la recette'],
  [/^moteur/, 'Moteur'],
  [/^site$/, 'Site'],
];

/** `decouverte.depart` → « Adresse de départ » ; un chemin inconnu reste « Recette », le message du serveur dit le reste. */
export function libelleChemin(chemin: string): string {
  const champ = /^fiche\.champs\.([a-z_]+)/.exec(chemin)?.[1];
  if (champ !== undefined) return `Champ « ${champ.replace(/_/g, ' ')} »`;
  return CHEMINS.find(([motif]) => motif.test(chemin))?.[1] ?? (chemin.startsWith('fiche') ? 'Champs de la fiche' : 'Recette');
}

const REGLAGES: Record<string, string> = {
  nom: 'Nom affiché', delai_ms: 'Pause entre deux pages', plage_horaire: 'Plage horaire', jours: 'Jours de lecture',
  plafond_passage: 'Fiches au plus par passage', respect_robots: 'Fichier robots.txt', statut: 'État du site',
  plafond_jour: 'Pages au plus par jour', concurrence: 'Pages lues en même temps',
};
export const libelleReglage = (champ: string): string => REGLAGES[champ] ?? 'Réglage';

/** Le nom technique d'un interrupteur, entre parenthèses, ne sert à personne à l'écran. */
export const sansCode = (m: string): string => m.replace(/ \([A-Z0-9_]+\)/g, '');

const MOTIFS: Record<string, string> = {
  'enrichissement payant désactivé': 'les appels payants à Claude sont éteints',
  url_hors_site: 'une adresse n’est pas sur ce site',
  page_illisible: 'une page du site n’a pas pu être lue',
  page_vide: 'une page du site est vide',
  masque_incomplet: 'une page contient des coordonnées impossibles à masquer, rien n’a été envoyé à Claude',
  recette_invalide: 'la recette écrite par Claude n’est pas utilisable',
  recette_non_transmissible: 'la recette actuelle ne peut pas être envoyée à Claude',
};
/** Le motif d'un refus lié à Claude, sans code. */
export const motifSimple = (motif: string): string => sansCode(MOTIFS[motif] ?? motif);

/** `actuelle` : la version que la collecte utilise. Seule elle est « Actuelle », quel que soit l'état noté par le serveur. */
export function etatVersion(version: number, actuelle: number | null | undefined): string {
  if (actuelle === undefined) return '…';
  if (version === actuelle) return 'Actuelle';
  return actuelle !== null && version < actuelle ? 'Ancienne' : 'Pas utilisée';
}

const DROITS: Record<string, string> = {
  'scraping.config': 'de régler les sites de collecte',
  'scraping.run': 'de lancer une lecture',
  'scraping.assist': 'd’utiliser Claude (dépense)',
};
export const droitManquant = (permission: string): string => `Votre rôle ne permet pas ${DROITS[permission] ?? 'ce geste'} : demandez-le au propriétaire de l’espace.`;
