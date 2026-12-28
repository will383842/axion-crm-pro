/**
 * LISTES MANUELLES (2026-09-30) — types et appels partagés par les écrans.
 *
 * Une liste manuelle désigne des fiches qui EXISTENT déjà dans le CRM
 * (organisations ou personnes), cochées à la main ou rapprochées d'un
 * fichier. Rien n'y est jamais supprimé : retirer une fiche garde sa ligne
 * (`retire_le`), une liste va à la corbeille.
 */
import { api } from '@/lib/api';

export interface ListeManuelle {
  id: number;
  nom: string;
  description: string | null;
  organisations: number;
  personnes: number;
  contient: boolean;
  created_at: string | null;
  updated_at: string | null;
  deleted_at: string | null;
  /** t3 — rendue par la lecture d'UNE liste, à renvoyer en `If-Match`. */
  version?: string;
}

export interface MembreListe {
  id: number;
  type: 'organisation' | 'personne';
  origine: 'coche' | 'import';
  ajoute_le: string;
  company_id: number | null;
  contact_id: number | null;
  organisation_id: number | null;
  denomination: string | null;
  siren: string | null;
  email_generic: string | null;
  first_name: string | null;
  last_name: string | null;
  role: string | null;
  email: string | null;
  /** Ce que le fichier a le droit d'emporter, dit par le serveur (oppositions, « ne pas démarcher »). Absent = inconnu : rien ne sort. */
  export?: 'ouverte' | 'adresse_fermee' | 'retiree' | 'illisible';
}

export interface BilanAjout {
  ajoutes: number;
  reactives: number;
  deja_presents: number;
  introuvables: number;
  /**
   * Médias et journalistes REFUSÉS : la presse n'entre dans aucune liste tant
   * que son segment est fermé (`GardePresse` côté serveur).
   */
  presse_refusees?: number;
}

export interface BilanImport {
  lignes_lues: number;
  rapprochees: number;
  rejetees: { format_inconnu: number; introuvable: number };
  doublons_dans_le_fichier: number;
  rapprochees_a_plusieurs_fiches: number;
  par_type: { crm: number; siren: number; email_personne: number; email_organisation: number };
  organisations_retrouvees: number;
  personnes_retrouvees: number;
  /** Lignes rapprochées de la presse, que l'import refusera (segment fermé). */
  presse_refusees?: number;
  exemples_rejets: Array<{ ligne: number; motif: string }>;
  a_blanc: boolean;
  ajout?: BilanAjout;
}

/** « 1 fiche », « 1 240 fiches ». */
export const compte = (n: number, un: string, plusieurs: string): string => `${n.toLocaleString('fr-FR')} ${n > 1 ? plusieurs : un}`;

export const MOTIFS_REJET: Record<string, string> = {
  introuvable: 'absente du CRM',
  format_inconnu: 'illisible (ni SIREN, ni identifiant, ni adresse)',
};

export async function chargerListes(params: { corbeille?: boolean; company_id?: number; contact_id?: number } = {}): Promise<ListeManuelle[]> {
  const query = new URLSearchParams();
  if (params.corbeille === true) query.set('corbeille', '1');
  if (params.company_id !== undefined) query.set('company_id', String(params.company_id));
  if (params.contact_id !== undefined) query.set('contact_id', String(params.contact_id));
  const suffixe = query.toString();
  const { data } = await api.get<{ data?: ListeManuelle[] }>(`/listes-manuelles${suffixe === '' ? '' : `?${suffixe}`}`);
  return data.data ?? [];
}

/**
 * DM1-CIB — les listes ET l'annonce des gestes du ciblage (`meta.gestes_ciblage`).
 * Le vrai serveur ne l'envoie pas encore : `gestes` vaut alors `false` et les
 * écrans restent ceux d'avant (aucun élément nouveau en production).
 */
export async function chargerListesEtAnnonce(): Promise<{ listes: ListeManuelle[]; gestes: boolean }> {
  const { data } = await api.get<{ data?: ListeManuelle[]; meta?: { gestes_ciblage?: boolean } }>('/listes-manuelles');
  return { listes: data.data ?? [], gestes: data.meta?.gestes_ciblage === true };
}

export async function creerListe(nom: string, description?: string): Promise<ListeManuelle> {
  const { data } = await api.post<{ data: ListeManuelle }>('/listes-manuelles', {
    nom,
    ...(description !== undefined && description !== '' ? { description } : {}),
  });
  return data.data;
}

export async function ajouterALaListe(
  listeId: number,
  fiches: { company_ids?: number[]; contact_ids?: number[] },
): Promise<BilanAjout> {
  const { data } = await api.post<{ data: BilanAjout }>(`/listes-manuelles/${listeId}/membres`, fiches);
  return data.data;
}

export async function retirerDeLaListe(
  listeId: number,
  fiches: { company_ids?: number[]; contact_ids?: number[] },
): Promise<{ retires: number; absents: number }> {
  const { data } = await api.post<{ data: { retires: number; absents: number } }>(
    `/listes-manuelles/${listeId}/membres/retirer`,
    fiches,
  );
  return data.data;
}

/** Le message qu'explique le serveur (422, 409), sinon `null`. */
export function messageServeur(err: unknown): string | null {
  if (typeof err === 'object' && err !== null) {
    const e = err as { response?: { data?: { message?: string; error?: string } } };
    return e.response?.data?.message ?? e.response?.data?.error ?? null;
  }
  return null;
}

/** « 3 ajoutée(s), 1 déjà présente(s), 2 introuvable(s) » — le compte réel, jamais « fait ». */
export function resumerAjout(b: BilanAjout): string {
  const morceaux = [`${b.ajoutes + b.reactives} fiche(s) ajoutée(s)`];
  if (b.deja_presents > 0) morceaux.push(`${b.deja_presents} déjà présente(s)`);
  if (b.introuvables > 0) morceaux.push(`${b.introuvables} introuvable(s)`);
  if ((b.presse_refusees ?? 0) > 0) morceaux.push(`${b.presse_refusees ?? 0} de presse refusée(s) (segment presse fermé)`);
  return `${morceaux.join(', ')}.`;
}

/**
 * Télécharge un CSV (séparateur « ; », BOM pour Excel) — rien ne quitte le navigateur. Une cellule qui s'ouvrirait comme une formule est
 * précédée d'une apostrophe : même règle que `CelluleCsv` côté serveur.
 */
export function telechargerCsv(nom: string, entetes: string[], lignes: string[][]): void {
  const cellule = (v: string) => `"${(/^[=+\-@\t\r]/.test(v) ? `'${v}` : v).replace(/"/g, '""')}"`;
  const corps = [entetes, ...lignes].map((l) => l.map(cellule).join(';')).join('\r\n');
  telechargerBlob(nom, new Blob([`\uFEFF${corps}`], { type: 'text/csv;charset=utf-8' }));
}

/** Fait télécharger un fichier déjà en mémoire. */
export function telechargerBlob(nom: string, blob: Blob): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = nom;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

const ENTETES_EXPORT = ['Type', 'Organisation', 'SIREN', 'Prénom', 'Nom', 'Fonction', 'E-mail'];

/**
 * Les fiches d'une liste (ou d'une sélection) en CSV : une ligne par fiche, sans les opposées ni les adresses fermées. Rend le compte réel, en
 * clair. Oppositions inconnues : refusé. Liste plus longue que ce qui a été lu (`total`) : le fichier et le message le disent.
 */
export function exporterMembres(nom: string, membres: readonly MembreListe[], total = membres.length): string {
  if (membres.some((m) => m.export === undefined || m.export === 'illisible')) {
    throw new Error('Les oppositions n’ont pas pu être lues : l’export est refusé, aucun fichier n’est produit.');
  }
  const gardes = membres.filter((m) => m.export !== 'retiree');
  const n = (v: number) => v.toLocaleString('fr-FR');
  const coupe = total > membres.length ? `la liste compte ${n(total)} fiches, seules les ${n(membres.length)} dernières ajoutées ont été lues` : null;
  telechargerCsv(nom, ENTETES_EXPORT, [
    ...gardes.map((m) => [
      m.type === 'organisation' ? 'Organisation' : 'Personne',
      m.denomination ?? '',
      m.siren ?? '',
      m.first_name ?? '',
      m.last_name ?? '',
      m.role ?? '',
      m.export === 'adresse_fermee' ? '' : (m.email ?? m.email_generic ?? ''),
    ]),
    ...(coupe === null ? [] : [[`EXPORT TRONQUE : ${coupe}.`, ...ENTETES_EXPORT.slice(1).map(() => '')]]), // même marque que `PlafondExport`
  ]);
  const exclues = membres.length - gardes.length;
  return `${n(gardes.length)} fiche(s) exportée(s)${exclues > 0 ? `, ${exclues} opposée(s) écartée(s)` : ''}.${coupe === null ? '' : ` Fichier incomplet : ${coupe}.`}`;
}

/** Les fiches de la liste, page après page : 50 pages de 100 (le plus que rend le serveur). `total` : ce que compte la liste. */
export async function chargerTousLesMembres(listeId: number): Promise<{ membres: MembreListe[]; total: number }> {
  let total = 0;
  const toutes: MembreListe[] = [];
  for (let page = 1; page <= 50; page += 1) {
    const { data } = await api.get<{ data: MembreListe[]; meta: { total: number } }>(`/listes-manuelles/${listeId}/membres`, {
      params: { page, per_page: 100 },
    });
    toutes.push(...data.data);
    total = data.meta.total;
    if (toutes.length >= total || data.data.length === 0) break;
  }
  return { membres: toutes, total };
}

/** Les segments qui empêchent de mettre une liste à la corbeille (409). */
export function segmentsDuRefus(e: unknown): string[] {
  const segments = (e as { response?: { data?: { audiences?: unknown } } }).response?.data?.audiences;
  return Array.isArray(segments) ? segments.flatMap((s: unknown) => (typeof s === 'object' && s !== null && 'nom' in s && typeof s.nom === 'string' ? [`« ${s.nom} »`] : [])) : [];
}
