/**
 * Appels API des sites de collecte.
 * Routes du serveur : sites (liste paginée avec recherche, détail, ajout), réglages, archiver, passages (liste, essai),
 * dépense-claude (PR #870) ; recette courante, versions, import (`CollecteRecettesController`, cette PR).
 * Routes de la PR #872 (branche claude/v1-41-43-essai), pas encore intégrées : analyse et création avec Claude.
 *   POST /collecte/sites/{id}/analyse         → { data: Analyse }                       (scraping.run)
 *   POST /collecte/sites/{id}/recette-assistee { url } → 201 { data: { version, cout_micro, essai } } (scraping.config)
 * Tant qu'elles ne sont pas intégrées, les boutons correspondants restent grisés, avec leur motif écrit.
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { permissionsDe } from '@/features/origines/droits';
import type { Analyse, DepenseClaude, EtatReparation, PageSites, Passage, Recette, SiteReglages, VersionRecette } from './types';

export const TAILLE_PAGE = 25;
export const listerSites = async (archives: boolean, q: string, page: number) =>
  (await api.get<PageSites>('/collecte/sites', { params: { archives: archives ? 1 : undefined, q: q === '' ? undefined : q, page, limite: TAILLE_PAGE } })).data;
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
export const analyserSite = async (id: string) => (await api.post<{ data: Analyse }>(`/collecte/sites/${id}/analyse`)).data.data;
export const creerAvecClaude = async (id: string, url: string) =>
  (await api.post<{ data: { version: number } }>(`/collecte/sites/${id}/recette-assistee`, { url })).data.data;

/** V2-16b — réparation avec Claude (`scraping.assist`). */
export const lireReparation = async (recetteId: string) => (await api.get<{ data: EtatReparation }>(`/collecte/recettes/${recetteId}/reparation`)).data.data;
export const reparerAvecClaude = async (recetteId: string, urlReference: string, urlsActuelles: string[]) =>
  (await api.post<{ data: { version: number } }>(`/collecte/recettes/${recetteId}/reparer-avec-claude`, { url_reference: urlReference, urls_actuelles: urlsActuelles })).data.data;
export const validerReparation = async (recetteId: string, version: number) =>
  (await api.post<{ data: { version: number } }>(`/collecte/recettes/${recetteId}/valider-reparation`, { version })).data.data;

/** PR #872 non intégrée : analyse et création avec Claude restent inactives. Passer à `true` avec l'intégration de #872. */
export const ASSISTANCE_DISPONIBLE = false;
export const MOTIF_ASSISTANCE = 'Pas encore disponible : l’analyse et la création avec Claude arrivent avec la PR #872 (moteur de recettes), qui n’est pas encore intégrée.';
/** Moteur d'essai (PR #872) absent : un essai créerait un passage « en cours » que rien ne terminerait. */
export const ESSAI_DISPONIBLE = false;
export const MOTIF_ESSAI = 'Pas encore disponible : le moteur d’essai (PR #872) n’est pas encore sur cette branche ; un essai resterait « en cours » sans jamais se terminer.';

export interface DroitsSites {
  voir: boolean;
  regler: boolean;
  essayer: boolean;
  /** `scraping.assist` : dépense Claude (réparer, valider). */
  assister: boolean;
  voirDepense: boolean;
  /** Rôle propriétaire de l'espace : seul à changer robots.txt, clic, plafonds. */
  proprietaire: boolean;
  /** Les droits sont connus (réponse reçue OU échec constaté). */
  charges: boolean;
  /** /auth/me n'a pas répondu : les droits sont INCONNUS, ce n'est pas un droit manquant. */
  panne: boolean;
  /** Motif d'un geste grisé : panne de /auth/me, ou permission manquante ; `null` si le geste est permis ou si rien n'est encore connu. */
  motif: (permission: string, permis: boolean) => string | null;
}

export const MOTIF_PANNE_DROITS = 'Vos droits n’ont pas pu être vérifiés (le serveur n’a pas répondu) : rechargez la page ou réessayez plus tard.';

/** Le serveur reste l’autorité (403) ; l’écran grise seulement le geste. Permissions de V1-42. */
export function useDroitsSites(): DroitsSites {
  const { data, isPending, isError } = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const p = permissionsDe(data);
  const panne = isError && data === undefined;
  return {
    charges: !isPending,
    panne,
    voir: p.has('companies.view'),
    regler: p.has('scraping.config'),
    essayer: p.has('scraping.run'),
    assister: p.has('scraping.assist'),
    voirDepense: p.has('llm.view_usage'),
    proprietaire: (data?.roles ?? []).includes('owner'),
    motif: (permission, permis) => (isPending || permis ? null : panne ? MOTIF_PANNE_DROITS : `Il vous manque la permission ${permission}.`),
  };
}
