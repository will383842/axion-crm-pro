/**
 * Les noms français des sources, pour toute la rubrique « Collecte » : liste, fiche, assistant, passages. Les mêmes que le serveur
 * (`App\Crm\Scraping\LibellesPassages`, qui sert aussi l'export) : un essai compare les deux tables.
 */
export const NOMS_SOURCES: Readonly<Record<string, string>> = {
  insee: 'INSEE Sirene',
  annuaire: 'Annuaire des entreprises',
  'annuaire-entreprises': 'Annuaire des entreprises',
  bodacc: 'BODACC (annonces légales)',
  ban: 'Base Adresse Nationale',
  'google-maps': 'Google Maps',
  'google-places': 'Google Places',
  gplaces: 'Google Places',
  'google-search': 'Recherche Google',
  'pages-jaunes': 'Pages Jaunes',
  website: 'Site web de l’entreprise',
  'direction-finder': 'Recherche des dirigeants',
  'france-travail': 'France Travail',
  mesri: 'Établissements d’enseignement supérieur',
  crunchbase: 'Crunchbase',
  infogreffe: 'Infogreffe',
  'societe-com': 'Societe.com',
  'social-light': 'Réseaux sociaux',
  'mentions-legales': 'Mentions légales du site',
  'implantations-fr-etranger': 'Implantations françaises à l’étranger',
  'evenements-pro': 'Événements professionnels',
  'federations-2026': 'Fédérations et ordres',
  'gofab-2026': 'Salon GOFAB 2026',
  'presse-2026': 'Médias et journalistes',
};

/** Les collectes écrivent un tiret bas (`google_maps`), les passages un tiret. Un code inconnu est rendu tel quel, jamais caché. */
export function nomDeSource(code: string): string {
  const cle = code.replaceAll('_', '-');
  return Object.hasOwn(NOMS_SOURCES, cle) ? (NOMS_SOURCES[cle] ?? code) : code;
}
