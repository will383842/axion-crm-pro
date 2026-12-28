/**
 * Appels API des sites de collecte.
 * Routes du serveur : sites (liste paginée avec recherche, détail, ajout), réglages, archiver, passages (liste, essai),
 * dépense-claude (PR #870) ; recette courante, versions, import (`CollecteRecettesController`).
 * Analyse et création avec Claude : l'écran suit `analyse_refus` et `claude_refus`, rendus avec la fiche du site.
 *   POST /collecte/sites/{id}/analyse         → { data: Analyse }                       (scraping.run)
 *   POST /collecte/sites/{id}/recette-assistee { url } → 201 { data: { version, cout_micro, essai } } (scraping.assist)
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { enteteVersion } from '@/lib/version';
import { permissionsDe } from '@/features/origines/droits';
import { droitManquant } from './motsRecette';
import type { Analyse, DepenseClaude, EtatReparation, PageSites, Passage, Recette, SiteReglages, VersionRecette } from './types';

export const TAILLE_PAGE = 25;
export const listerSites = async (archives: boolean, q: string, page: number) =>
  (await api.get<PageSites>('/collecte/sites', { params: { archives: archives ? 1 : undefined, q: q === '' ? undefined : q, page, limite: TAILLE_PAGE } })).data;
export const lireSite = async (id: string) => (await api.get<{ data: SiteReglages }>(`/collecte/sites/${id}`)).data.data;
export const ajouterSite = async (domaine: string, nom: string) =>
  (await api.post<{ data: SiteReglages }>('/collecte/sites', { domaine, nom: nom.trim() === '' ? null : nom.trim() })).data.data;
/** `version` (t3) : celle lue avec les valeurs saisies ; périmée, le serveur refuse (409). */
export const changerReglages = async (id: string, changements: Record<string, unknown>, version?: string | null) =>
  (await api.put<{ data: SiteReglages }>(`/collecte/sites/${id}/reglages`, changements, enteteVersion(version))).data.data;
export const archiverSite = async (id: string) => (await api.post<unknown>(`/collecte/sites/${id}/archiver`)).data;
export const desarchiverSite = async (id: string) => (await api.post<unknown>(`/collecte/sites/${id}/desarchiver`)).data;
export const lancerEssai = async (id: string, fiches?: number) =>
  (await api.post<{ data: { id: string } }>(`/collecte/sites/${id}/passages`, { mode: 'essai', ...(fiches ? { fiches } : {}) })).data.data;
export const listerPassages = async (id: string) => (await api.get<{ data: Passage[] }>(`/collecte/sites/${id}/passages`)).data.data;
export const lireDepense = async () => (await api.get<{ data: DepenseClaude }>('/collecte/depense-claude')).data.data;
export const lireRecette = async (id: string) => (await api.get<{ data: Recette | null }>(`/collecte/sites/${id}/recette`)).data.data;
export const listerVersions = async (id: string) => (await api.get<{ data: VersionRecette[] }>(`/collecte/sites/${id}/recettes`)).data.data;
/** `cle` : la même pour les deux clics d'un double clic ou une reprise ; le serveur rend alors la version déjà créée. */
export const importerRecette = async (id: string, definition: unknown, cle: string) =>
  (await api.post<{ data: Recette }>(`/collecte/sites/${id}/recettes`, { definition }, { headers: { 'Idempotency-Key': cle } })).data.data;
export const analyserSite = async (id: string) => (await api.post<{ data: Analyse }>(`/collecte/sites/${id}/analyse`)).data.data;
export const creerAvecClaude = async (id: string, url: string) =>
  (await api.post<{ data: { version: number } }>(`/collecte/sites/${id}/recette-assistee`, { url })).data.data;

/** V2-16b — réparation avec Claude (`scraping.assist`). `version` null : une réparation demandée ailleurs tourne encore. */
export const lireReparation = async (recetteId: string) => (await api.get<{ data: EtatReparation }>(`/collecte/recettes/${recetteId}/reparation`)).data.data;
export const reparerAvecClaude = async (recetteId: string, urlReference: string, urlsActuelles: string[]) =>
  (await api.post<{ data: { version: number | null; deja?: boolean } }>(`/collecte/recettes/${recetteId}/reparer-avec-claude`, { url_reference: urlReference, urls_actuelles: urlsActuelles })).data.data;
export const validerReparation = async (recetteId: string, version: number) =>
  (await api.post<{ data: { version: number } }>(`/collecte/recettes/${recetteId}/valider-reparation`, { version })).data.data;

/** Serveur plus ancien que l'écran : on n'affirme jamais qu'un geste est permis. */
export const REFUS_INCONNU = 'Le serveur ne dit pas si ce geste est possible : rechargez la page.';
export const ESSAI_INCONNU = 'Le serveur ne dit pas si un essai est possible : rechargez la page.';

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
    motif: (permission, permis) => (isPending || permis ? null : panne ? MOTIF_PANNE_DROITS : droitManquant(permission)),
  };
}
