/**
 * Noms affichés des étiquettes de collecte. La base garde son nom (souvent technique) et l'identifiant ne change pas :
 * seul l'écran le dit en mots simples. Table indexée sur la source de la collecte.
 */
const PREFIXE = 'src:scraping-';

const SOURCES: ReadonlyMap<string, string> = new Map(Object.entries({
  insee: 'Répertoire des entreprises (INSEE)',
  'annuaire-entreprises': 'Annuaire des entreprises',
  bodacc: 'Annonces légales',
  'google-maps': 'Google Maps',
  'pages-jaunes': 'Pages Jaunes',
  website: 'Site des entreprises',
  'google-search': 'Recherche Google',
  'direction-finder': 'Recherche des dirigeants',
  'france-travail': 'Offres d’emploi (France Travail)',
  mesri: 'Établissements d’enseignement et de recherche',
  'social-light': 'Réseaux sociaux',
  'mentions-legales': 'Mentions légales des sites',
  'implantations-fr-etranger': 'Entreprises françaises à l’étranger',
  'evenements-pro': 'Organisateurs d’événements',
  'federations-2026': 'Fédérations professionnelles',
  'gofab-2026': 'Salon GOFAB 2026',
  'presse-2026': 'Médias et journalistes',
  gplaces: 'Adresses trouvées par Google',
}));

export const estDeCollecte = (code: string): boolean => code.startsWith(PREFIXE);

/** `nom` est rendu tel quel pour toute étiquette qui n'est pas une collecte connue. */
export function nomEtiquette(code: string, nom: string): string {
  const source = estDeCollecte(code) ? SOURCES.get(code.slice(PREFIXE.length)) : undefined;
  return source === undefined ? nom : `Collecte — ${source}`;
}

const normaliser = (texte: string): string => texte.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();

/** Comme la recherche du serveur : sans accents, casse ni ponctuation. */
export function correspond(recherche: string, ...textes: string[]): boolean {
  const cherche = normaliser(recherche);
  return cherche !== '' && textes.some((t) => normaliser(t).includes(cherche));
}
