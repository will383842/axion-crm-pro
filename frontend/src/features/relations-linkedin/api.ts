/** Les trois routes des relations (propriétaire seul). Aucune lecture de LinkedIn : tout vient du fichier déposé. */
import { api } from '@/lib/api';

export interface LigneRelation {
  ligne: number;
  prenom: string;
  nom: string;
  url: string;
  date: string;
}

export interface Comptes {
  total: number;
  nouvelles: number;
  a_verifier: number;
  deja_crm: number;
  deja_presse: number;
  deja_la: number;
  repetees: number;
  refusees: number;
  illisibles: number;
  homonymes: number;
  plusieurs_fiches: number;
}

export interface Controle {
  empreinte: string;
  comptes: Comptes;
  refusees: number[];
  illisibles: number[];
  repetees: number[];
  a_verifier: number[];
  dates_illisibles: number[];
}

export interface Bilan {
  lot: string;
  ajoutees: number;
  reliees: number;
}

export type Etat = 'a_rattacher' | 'a_trancher' | 'rattachee';
export type Tri = 'recent' | 'ancien';

export interface Relation {
  id: number;
  etat: Etat;
  prenom: string;
  nom: string;
  lien: string | null;
  relation_le: string | null;
  contact_id: number | null;
  company_id: number | null;
  organisation: string | null;
}

export interface Notice {
  pret: boolean;
  manques: string[];
  responsable: string | null;
  contact: string | null;
  page: string;
  /** Le texte publié une fois validé, donné ici à relire. */
  paragraphe?: string[];
}

/** Une fiche proposée à la comparaison : de quoi la reconnaître, sans coordonnée. */
export interface Fiche {
  id: number;
  prenom: string;
  nom: string;
  fonction: string;
  organisation: string;
  profil: 'aucun' | 'meme' | 'autre';
}

export type Motif = 'ne_plus_garder' | 'opposition';

export interface PageRelations {
  data: Relation[];
  total: number;
  page: number;
  per_page: number;
  compteurs: Record<Etat, number>;
  /** Le serveur accepte-t-il l'ajout ? Tout autre chose que `true` le ferme à l'écran. */
  import_ouvert?: boolean;
  notice: Notice;
}

export const PAR_PAGE = 50;
/** Jusqu'à 30 000 lignes dans la même requête : le délai général de 30 s est trop court. */
const DELAI = { timeout: 300_000 };

export async function controler(lignes: LigneRelation[]): Promise<Controle> {
  return (await api.post<Controle>('/crm/relations-linkedin/controle', { lignes }, DELAI)).data;
}

export async function importer(corps: { lignes: LigneRelation[]; empreinte: string; comptes: Comptes }, cle: { headers: { 'Idempotency-Key': string } }): Promise<Bilan> {
  return (await api.post<Bilan>('/crm/relations-linkedin/importer', corps, { ...DELAI, ...cle })).data;
}

export async function lireRelationsDuCrm(etat: Etat, q: string, tri: Tri, page: number, signal?: AbortSignal): Promise<PageRelations> {
  const params = new URLSearchParams({ etat, tri, page: String(page), per_page: String(PAR_PAGE) });
  if (q !== '') params.set('q', q);
  return (await api.get<PageRelations>(`/crm/relations-linkedin?${params.toString()}`, signal ? { signal } : {})).data;
}

export async function rattacher(id: number, corps: { company_id: number; fonction?: string; fusionner_avec?: number }): Promise<void> {
  await api.post<unknown>(`/crm/relations-linkedin/${id}/rattacher`, corps);
}
export async function direMemePersonne(id: number, contact: number): Promise<void> {
  await api.post<unknown>(`/crm/relations-linkedin/${id}/meme-personne`, { contact_id: contact });
}
export async function direAutrePersonne(id: number): Promise<void> {
  await api.post<unknown>(`/crm/relations-linkedin/${id}/autre-personne`, {});
}
export async function retirer(id: number, motif: Motif): Promise<void> {
  await api.post<unknown>(`/crm/relations-linkedin/${id}/retirer`, { motif });
}

export async function lireFichesAComparer(id: number, signal?: AbortSignal): Promise<{ fiches: Fiche[]; presse: boolean }> {
  return (await api.get<{ fiches: Fiche[]; presse: boolean }>(`/crm/relations-linkedin/${id}/fiches`, signal ? { signal } : {})).data;
}

export async function telechargerRelations(): Promise<void> {
  const r = await api.get<Blob>('/crm/relations-linkedin/export', { responseType: 'blob', timeout: DELAI.timeout });
  if (typeof URL.createObjectURL !== 'function') return;
  const lien = document.createElement('a');
  lien.href = URL.createObjectURL(r.data);
  lien.download = 'relations-linkedin.csv';
  document.body.appendChild(lien);
  lien.click();
  lien.remove();
  URL.revokeObjectURL(lien.href);
}
