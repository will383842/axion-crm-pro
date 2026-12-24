/** Appels de « Contacts à valider ». Rien n'est gardé après l'écran (`gcTime: 0`) : ce sont des données de personnes. */
import { isAxiosError } from 'axios';
import { api, messageApiLisible } from '@/lib/api';
import type { BilanAnnulation, Coordonnee, DecisionJournal, LigneAValider, PageDe, TransmissionDetail, Valeurs } from './types';

export const CLE = ['crm', 'reseau', 'a-valider'] as const;
export const PAR_PAGE = 50;

export interface Validation {
  action: 'creer' | 'mettre_a_jour' | 'rattacher';
  empreinte: string;
  cible_entreprise_id?: number;
  cible_contact_id?: number;
  champs_conflit_acceptes?: string[];
  valeurs_modifiees?: { entreprise?: Valeurs; personne?: Valeurs };
  /** Seulement après la case cochée par l'humain, devant l'alerte. */
  confirme_autre_personne?: true;
  lot_id?: string;
}

export async function lireFile(filtres: { statut: string; type: string }, page: number): Promise<PageDe<LigneAValider> | null> {
  const params = { page, per_page: PAR_PAGE, ...(filtres.statut === '' ? {} : { statut: filtres.statut }), ...(filtres.type === '' ? {} : { type: filtres.type }) };
  return complete((await api.get<PageDe<LigneAValider>>('/crm/reseau/a-valider', { params })).data);
}
export async function lireJournal(page: number): Promise<PageDe<DecisionJournal> | null> {
  return complete((await api.get<PageDe<DecisionJournal>>('/crm/reseau/a-valider/journal', { params: { page, per_page: PAR_PAGE } })).data);
}
/** Une réponse sans liste ni total n'est pas une liste vide. */
const complete = <T,>(r: PageDe<T> | undefined): PageDe<T> | null => (Array.isArray(r?.data) && typeof r?.meta?.total === 'number' ? r : null);

export const lireDetail = async (id: number): Promise<TransmissionDetail> => (await api.get<{ data: TransmissionDetail }>(`/crm/reseau/a-valider/${id}`)).data.data;
export const valider = async (id: number, corps: Validation): Promise<{ lot_id: string }> => (await api.post<{ lot_id: string }>(`/crm/reseau/a-valider/${id}/valider`, corps)).data;
export const refuser = async (id: number): Promise<unknown> => (await api.post<unknown>(`/crm/reseau/a-valider/${id}/refuser`)).data;
/** Dans le corps, jamais dans l'adresse : ce sont des coordonnées. */
export const lireFermees = async (id: number, personne: Valeurs, entreprise: number | null): Promise<Coordonnee[]> =>
  (await api.post<{ data: { fermees: Coordonnee[] } }>(`/crm/reseau/a-valider/${id}/coordonnees`, { valeurs_modifiees: { personne }, ...(entreprise === null ? {} : { cible_entreprise_id: entreprise }) })).data.data.fermees;
export const annulerLot = async (lot: string, apercu: boolean): Promise<BilanAnnulation> => (await api.post<BilanAnnulation>(`/crm/reseau/a-valider/lots/${lot}/annuler`, { apercu })).data;

/** Le motif fermé d'un refus (`erreur`), ou `null`. */
export function motifDuRefus(e: unknown): string | null {
  const motif = isAxiosError<{ erreur?: unknown }>(e) ? e.response?.data?.erreur : undefined;
  return typeof motif === 'string' ? motif : null;
}
export const moduleEteint = (e: unknown): boolean => motifDuRefus(e) === 'canal_ferme';
export const messageDuRefus = (e: unknown): string => messageApiLisible(e) ?? 'Le serveur n’a pas accepté. Rien n’a été écrit. Réessayez dans un instant.';
