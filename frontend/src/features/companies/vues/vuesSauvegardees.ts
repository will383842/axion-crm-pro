/**
 * Vues sauvegardées de l'écran Entreprises (`SavedViewsController`, entité
 * « companies ») : un nom et les filtres renseignés.
 */
import { api } from '@/lib/api';
import { EMPTY_FILTER, filtreDepuisRecherche, type Filter } from '../filtresUrl';

export const ENTITE_VUES = 'companies';

export interface VueSauvegardee {
  id: number;
  name: string;
  filters: Partial<Filter>;
  is_default: boolean;
}

export const CLE_VUES = ['saved-views', ENTITE_VUES] as const;

export async function chargerVues(): Promise<VueSauvegardee[]> {
  const { data } = await api.get<{ data: VueSauvegardee[] }>(`/saved-views?entity=${ENTITE_VUES}`);
  return data.data;
}

/** Seuls les filtres renseignés sont gardés dans la vue. */
export function filtresARetenir(filtre: Filter): Partial<Filter> {
  return Object.fromEntries(Object.entries(filtre).filter(([, v]) => v !== ''));
}

export async function enregistrerVue(nom: string, filtre: Filter): Promise<VueSauvegardee> {
  const { data } = await api.post<{ data: VueSauvegardee }>('/saved-views', {
    entity: ENTITE_VUES,
    name: nom.trim(),
    filters: filtresARetenir(filtre),
  });
  return data.data;
}

/** Le filtre complet d'une vue : les champs absents repartent de zéro. */
export function filtreDeLaVue(vue: VueSauvegardee): Filter {
  // Seules les clés connues, avec une valeur TEXTE, sont reprises ; chacune passe par la même validation
  // que l'adresse (une vue ancienne ou abîmée ne peut pas injecter une valeur que l'écran refuserait).
  const brut: Record<string, unknown> = {};
  const source = vue.filters as unknown as Record<string, unknown> | null | undefined;
  for (const cle of Object.keys(EMPTY_FILTER)) {
    const valeur = source !== null && source !== undefined && Object.hasOwn(source, cle) ? source[cle] : undefined;
    if (typeof valeur === 'string') brut[cle] = valeur;
  }
  return filtreDepuisRecherche(brut);
}

/** Renommer une vue : le serveur répond 409 si le nom est déjà pris. */
export async function renommerVue(id: number, nom: string): Promise<VueSauvegardee> {
  const { data } = await api.put<{ data: VueSauvegardee }>(`/saved-views/${id}`, { name: nom.trim() });
  return data.data;
}

/** Mettre une vue par défaut (le serveur retire le défaut des autres) ou le retirer. */
export async function definirVueParDefaut(id: number, parDefaut: boolean): Promise<VueSauvegardee> {
  const { data } = await api.put<{ data: VueSauvegardee }>(`/saved-views/${id}`, { is_default: parDefaut });
  return data.data;
}

/** Supprimer une vue : ne touche AUCUNE entreprise, seulement le filtre enregistré. */
export async function supprimerVue(id: number): Promise<void> {
  await api.delete(`/saved-views/${id}`);
}

/** Aucun filtre renseigné : l'écran est « nu » et peut ouvrir la vue par défaut. */
export function filtreVide(filtre: Filter): boolean {
  return Object.keys(EMPTY_FILTER).every((cle) => filtre[cle as keyof Filter] === '');
}
