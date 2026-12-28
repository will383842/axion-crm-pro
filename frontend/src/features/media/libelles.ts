/** Les mots français d'un média. Un code inconnu s'affiche tel quel plutôt que de disparaître. */
import { REGIONS } from '@/lib/referentiels.generated';

const ZONES: Record<string, string> = { national: 'Nationale', regional: 'Régionale', departemental: 'Départementale', local: 'Locale' };

const SOURCES: Record<string, string> = {
  cppap: 'Registre de la presse (CPPAP)',
  spel: 'Registre de la presse en ligne',
  agence: 'Registre des agences de presse',
  arcom: 'Registre de l’Arcom',
  wikidata: 'Wikidata',
  'blog-curated': 'Sélection de blogs',
  'press-kit': 'Dossier de presse',
  'liste-presse': 'Liste de presse',
  'presse-2026': 'Liste de presse 2026',
  'naf-extract': 'Registre des entreprises',
  'ours-llm': 'Ours du média (lu par l’IA)',
};

const sansAccent = (v: string): string => v.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();

export const motPeriodicite = (v: string | null): string | null => (v ? v.charAt(0).toUpperCase() + v.slice(1) : v);
export const motZone = (v: string | null): string | null => (v ? ZONES[sansAccent(v)] ?? v : v);
export const motRegion = (v: string | null): string | null => (v ? REGIONS.find((r) => r.code === v)?.libelle ?? v : v);
export const motSource = (v: string | null): string | null => (v ? SOURCES[v] ?? v : v);
