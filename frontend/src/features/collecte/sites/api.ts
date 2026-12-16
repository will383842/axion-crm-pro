/**
 * Appels API des sites de collecte.
 * RÉELLES (V1-42, PR #870) : sites (liste, détail, ajout), réglages, archiver, passages (liste, essai), dépense-claude.
 * À ÉCRIRE (contrats évidents, listés dans la PR) :
 *   GET  /collecte/sites/{id}/recette      → { data: Recette | null }
 *   GET  /collecte/sites/{id}/recettes     → { data: VersionRecette[] }
 *   POST /collecte/sites/{id}/recettes     { definition }  → 201 { data: Recette }
 *   POST /collecte/sites/analyse           { domaine }     → { data: Analyse }
 *   POST /collecte/sites/{id}/recette/claude               → 202 { data: { version } }
 * « Essayer sur 5 fiches » réutilise la route réelle POST /collecte/sites/{id}/passages (mode essai, `fiches: 5`).
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { permissionsDe } from '@/features/origines/droits';
import type { Analyse, DepenseClaude, Passage, Recette, SiteReglages, SiteResume, VersionRecette } from './types';

export const listerSites = async (archives: boolean) =>
  (await api.get<{ data: SiteResume[] }>('/collecte/sites', { params: { archives: archives ? 1 : undefined, limite: 100 } })).data.data;
export const lireSite = async (id: string) => (await api.get<{ data: SiteReglages }>(`/collecte/sites/${id}`)).data.data;
export const ajouterSite = async (domaine: string, nom: string) =>
  (await api.post<{ data: SiteReglages }>('/collecte/sites', { domaine, nom: nom.trim() === '' ? null : nom.trim() })).data.data;
export const changerReglages = async (id: string, changements: Record<string, unknown>) =>
  (await api.put<{ data: SiteReglages }>(`/collecte/sites/${id}/reglages`, changements)).data.data;
export const archiverSite = async (id: string) => (await api.post<unknown>(`/collecte/sites/${id}/archiver`)).data;
export const listerPassages = async (id: string) => (await api.get<{ data: Passage[] }>(`/collecte/sites/${id}/passages`)).data.data;
export const lancerEssai = async (id: string, fiches?: number) =>
  (await api.post<{ data: { id: string } }>(`/collecte/sites/${id}/passages`, { mode: 'essai', ...(fiches ? { fiches } : {}) })).data.data;
export const lireDepense = async () => (await api.get<{ data: DepenseClaude }>('/collecte/depense-claude')).data.data;
export const lireRecette = async (id: string) => (await api.get<{ data: Recette | null }>(`/collecte/sites/${id}/recette`)).data.data;
export const listerVersions = async (id: string) => (await api.get<{ data: VersionRecette[] }>(`/collecte/sites/${id}/recettes`)).data.data;
export const importerRecette = async (id: string, definition: unknown) =>
  (await api.post<{ data: Recette }>(`/collecte/sites/${id}/recettes`, { definition })).data.data;
export const analyserDomaine = async (domaine: string) => (await api.post<{ data: Analyse }>('/collecte/sites/analyse', { domaine })).data.data;
export const creerAvecClaude = async (id: string) => (await api.post<{ data: { version: number } }>(`/collecte/sites/${id}/recette/claude`)).data.data;

export interface DroitsSites {
  voir: boolean;
  regler: boolean;
  essayer: boolean;
  voirDepense: boolean;
  charges: boolean;
}

/** Le serveur reste l’autorité (403) ; l’écran grise seulement le geste. Permissions de V1-42. */
export function useDroitsSites(): DroitsSites {
  const { data, isPending } = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const p = permissionsDe(data);
  return {
    charges: !isPending,
    voir: p.has('companies.view'),
    regler: p.has('scraping.config'),
    essayer: p.has('scraping.run'),
    voirDepense: p.has('llm.view_usage'),
  };
}
