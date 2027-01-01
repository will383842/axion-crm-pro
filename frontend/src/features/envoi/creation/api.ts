/**
 * Appels de l'assistant « Nouvelle campagne » et des messages types.
 * Contrat : `backend/openapi/envoi/creation.yaml` (types générés par `pnpm api:envoi`).
 */
import { useMutation, useQuery, keepPreviousData, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { api, reponsePerdue } from '@/lib/api';
import { useConsoleFeaturesQuery } from '@/features/crm-console/useConsoleFeatures';
import type { components } from '@/features/envoi/api/creation';

type S = components['schemas'];

export type Cible = S['Cible'];
export type CibleProposee = S['CibleProposee'];
export type Brouillon = S['Brouillon'];
export type ContenuEtape = S['ContenuEtape'];
export type EtapeSequence = S['EtapeSequence'];
export type Controle = S['Controle'];
export type ControleContenu = S['ControleContenu'];
export type BoiteChoix = S['BoiteChoix'];
export type ChampUtilise = S['ChampUtilise'];
export type MessageTypeEtat = S['MessageTypeEtat'];
export type BlocReutilisable = S['BlocReutilisable'];
export type DestinataireExemple = S['DestinataireExemple'];
export type SaisieMessage = S['SaisieMessage'];
export type ChampFusion = S['ChampFusion'];

export interface Estimation {
  total: number;
  exclus: number;
  restant: number;
  exclusions: Record<string, number>;
  /** Faux tant que les exclusions ne sont pas évaluées : `restant` n'est alors PAS un nombre de joignables. */
  exclusions_evaluees?: boolean;
  /** Faux si l'examen a été interrompu : `total` = membres examinés, `restant` = un minimum (« au moins »). */
  complet?: boolean;
  /** Personnes à informer d'abord : `ecartees` ne sont pas inscrites (déjà dans `exclusions`), `attendront` le sont mais partiront plus tard. */
  a_informer?: { ecartees: number; attendront: number };
  /** Effet de chaque élément de « Exclure aussi », dans l'ordre saisi ; absent si rien n'est saisi. `restent_contactees` : entreprises encore contactées par une autre adresse. */
  exclusions_par_element?: { element: string; ecartees: number; restent_contactees?: number }[];
  /** Présent seulement si le type « entreprises » est fermé et touche la cible. `si_ouvert` : messages de plus s'il était ouvert ; `null` : non calculé. */
  type_ferme?: { partiraient: number; si_ouvert: number | null };
  /** Présent seulement si des messages partiraient à une adresse générale : plafond par jour et pied d'information tel qu'il partira. */
  adresse_generale?: { retenues: number; par_jour: number; pieds: string[]; pied_manquant: boolean };
}

/** Une audience passée dans l'adresse n'est transmise que si c'est un identifiant (chiffres, moins de 18). */
export const AUDIENCE_VALIDE = /^\d{1,17}$/;

export const CLES = {
  cibles: (entreprise: string | null, audience: string | null = null, etiquette: string | null = null) => ['envoi', 'creation', 'cibles', entreprise, audience, etiquette] as const,
  boites: ['envoi', 'creation', 'boites'] as const,
  contexte: ['envoi', 'creation', 'contexte'] as const,
  exemples: ['envoi', 'creation', 'exemples'] as const,
  messages: ['envoi', 'messages'] as const,
  message: (id: string) => ['envoi', 'messages', id] as const,
};

// ── Lectures ──────────────────────────────────────────────────────────────

// Un nombre d'étiquette en cours de calcul est redemandé : vite d'abord, puis toutes les 30 s.
const relecture = ({ state }: { state: { data?: CibleProposee[] | undefined; dataUpdateCount: number } }) =>
  state.data?.some((c) => c.type === 'etiquette' && (c.total === null || c.provisoire === true)) ? (state.dataUpdateCount < 10 ? 4_000 : 30_000) : false;

const lireCibles = async (params: Record<string, string>) => (await api.get<{ data: CibleProposee[] }>('/envoi/creation/cibles', { params })).data.data;

/** `etiquette` : celle de l'adresse, demandée à chaque lecture pour ne jamais sortir de la liste (l'assistant reste ouvert). */
export function useCibles(entreprise: string | null, audience: string | null = null, etiquette: string | null = null) {
  const audienceSure = audience !== null && AUDIENCE_VALIDE.test(audience) ? audience : null;
  return useQuery({
    queryKey: CLES.cibles(entreprise, audienceSure, etiquette),
    queryFn: () => lireCibles({ ...(entreprise === null ? {} : { entreprise }), ...(audienceSure === null ? {} : { audience: audienceSure }), ...(etiquette === null ? {} : { etiquette }) }),
    refetchInterval: relecture,
  });
}

/** Recherche dans un type de cible ; la cible déjà choisie est redemandée avec, pour rester affichée. */
export function useRechercheCibles(type: CibleProposee['type'], q: string, choisie: string | null, actif: boolean) {
  return useQuery({
    queryKey: ['envoi', 'creation', 'cibles', 'recherche', type, q, choisie],
    queryFn: () => lireCibles({ type, ...(q === '' ? {} : { q }), ...(choisie === null || (type !== 'etiquette' && type !== 'audience') ? {} : { [type]: choisie }) }),
    enabled: actif,
    placeholderData: keepPreviousData,
    refetchInterval: relecture,
  });
}

export function useBoites() {
  return useQuery({
    queryKey: CLES.boites,
    queryFn: async () => (await api.get<{ data: BoiteChoix[] }>('/envoi/creation/boites')).data.data,
  });
}

export interface Rythme {
  domaine: string;
  par_jour: number;
  jours: number[];
}

export function useContexte(boites: readonly string[] = []) {
  return useQuery({
    queryKey: [...CLES.contexte, ...boites],
    queryFn: async () =>
      (
        await api.get<{ maintenant: string; fuseau: string; champs?: ChampFusion[]; corps_propose?: string; rythme?: Rythme | null }>(
          '/envoi/creation/contexte',
          boites.length === 0 ? undefined : { params: { boites } },
        )
      ).data,
    placeholderData: (avant) => avant,
    staleTime: 60_000,
  });
}

export function useExemples() {
  return useQuery({
    queryKey: CLES.exemples,
    queryFn: async () => (await api.get<{ data: DestinataireExemple[] }>('/envoi/creation/destinataires-exemples')).data.data,
  });
}

/** Un réseau proposé pour restreindre la cible, avec le nombre de personnes venues par lui. */
export interface ReseauPropose {
  reseau: string;
  personnes: number;
}

/** Motif du serveur pour un réseau (`FiltreOrigine`). */
export const JETON_RESEAU = /^[a-z0-9][a-z0-9._-]{0,63}$/;
export const RESEAUX_MAX = 10;

export type ReseauxOrigine = { etat: 'actif'; reseaux: ReseauPropose[] } | { etat: 'inactif' } | { etat: 'indisponible' };

/** R2 — le serveur annonce-t-il la lecture des origines fermée ? On ne la demande alors pas (elle répondrait 404). */
function useLectureOrigines(): { connue: boolean; fermee: boolean } {
  const features = useConsoleFeaturesQuery();
  return { connue: !features.isPending, fermee: features.data?.lectures?.origines === false };
}

/**
 * Réseaux d'origine proposables (lecture seule, `GET /crm/origines/par-reseau`).
 * 404 (écran éteint ou fonction d'espace fermée) ou `actif: false` : « inactif » —
 * le bloc n'est pas affiché. Toute autre erreur : « indisponible » (rien n'est proposé).
 * Jamais de réessai automatique : un refus ne doit pas se répéter seul.
 */
export function useReseauxOrigine() {
  const { connue, fermee } = useLectureOrigines();
  return useQuery<ReseauxOrigine>({
    enabled: connue,
    queryKey: ['envoi', 'creation', 'reseaux-origine', fermee],
    retry: false,
    staleTime: 60_000,
    queryFn: async () => {
      if (fermee) return { etat: 'inactif' };
      try {
        const r = (await api.get<{ actif?: boolean; data?: Array<{ reseau: string | null; personnes: number; personnes_reseau?: number }> }>('/crm/origines/par-reseau')).data;
        if (r.actif !== true) return { etat: 'inactif' };
        // Un réseau peut revenir sur plusieurs canaux ou comptes : on regroupe.
        const parReseau = new Map<string, number>();
        for (const l of r.data ?? []) {
          if (l.reseau === null || !JETON_RESEAU.test(l.reseau)) continue;
          parReseau.set(l.reseau, l.personnes_reseau ?? (parReseau.get(l.reseau) ?? 0) + l.personnes);
        }
        const reseaux = [...parReseau].map(([reseau, personnes]) => ({ reseau, personnes })).sort((a, b) => b.personnes - a.personnes || a.reseau.localeCompare(b.reseau));
        return { etat: 'actif', reseaux };
      } catch (e) {
        return isAxiosError(e) && e.response?.status === 404 ? { etat: 'inactif' } : { etat: 'indisponible' };
      }
    },
  });
}

/** Un mot ou un guide proposé, avec le nombre de personnes venues par lui. */
export interface ContenuPropose {
  valeur: string;
  personnes: number;
}
export type ContenuOrigine = { etat: 'actif'; valeurs: ContenuPropose[] } | { etat: 'inactif' } | { etat: 'indisponible' };

/**
 * Mots (`par-mot`) ou guides (`par-guide`) d'origine proposables (lecture seule). Mêmes portes que les réseaux :
 * 404 ou `actif: false` ⇒ « inactif » (liste absente) ; autre erreur ⇒ « indisponible » ; jamais de réessai.
 */
function useContenuOrigine(genre: 'mot' | 'guide', enabled: boolean) {
  const { connue, fermee } = useLectureOrigines();
  return useQuery<ContenuOrigine>({
    enabled: enabled && connue,
    queryKey: ['envoi', 'creation', `${genre}s-origine`, fermee],
    retry: false,
    staleTime: 60_000,
    queryFn: async () => {
      if (fermee) return { etat: 'inactif' };
      try {
        const lire = async (page: number) =>
          (await api.get<{ actif?: boolean; data?: Array<Record<string, string | number | null>>; meta?: { has_more?: boolean } }>(`/crm/origines/par-${genre}`, page > 1 ? { params: { page } } : undefined)).data;
        let r = await lire(1);
        if (r.actif !== true) return { etat: 'inactif' };
        const lignes = [...(r.data ?? [])];
        for (let page = 2; r.meta?.has_more === true && page <= 200; page += 1) {
          r = await lire(page);
          lignes.push(...(r.data ?? []));
        }
        const parValeur = new Map<string, number>();
        for (const l of lignes) {
          const v = l[genre];
          if (typeof v !== 'string' || !JETON_RESEAU.test(v)) continue;
          parValeur.set(v, (parValeur.get(v) ?? 0) + Number(l['personnes'] ?? 0));
        }
        const valeurs = [...parValeur].map(([valeur, personnes]) => ({ valeur, personnes })).sort((a, b) => b.personnes - a.personnes || a.valeur.localeCompare(b.valeur));
        return { etat: 'actif', valeurs };
      } catch (e) {
        return isAxiosError(e) && e.response?.status === 404 ? { etat: 'inactif' } : { etat: 'indisponible' };
      }
    },
  });
}

export const useMotsOrigine = (enabled = true) => useContenuOrigine('mot', enabled);
export const useGuidesOrigine = (enabled = true) => useContenuOrigine('guide', enabled);

/** `lecture` : augmenté pour relire le brouillon après une modification faite ailleurs. */
export function useBrouillon(id: string | null, lecture = 0) {
  return useQuery({
    queryKey: ['envoi', 'brouillon', id, lecture],
    enabled: id !== null,
    queryFn: () => lireBrouillon(id),
    staleTime: Infinity,
    // Rouvrir l'assistant relit le brouillon : une version en cache serait refusée à l'enregistrement.
    gcTime: 0,
  });
}

export function useEstimation(brouillonId: string | null, cible: Cible | null) {
  return useQuery({
    queryKey: ['envoi', 'estimation', cible],
    // Le serveur n'estime que pour un brouillon existant (l'enregistrement automatique le crée).
    enabled: cible !== null && brouillonId !== null,
    placeholderData: (precedent) => precedent,
    queryFn: async () => (await api.post<Estimation>(`/envoi/brouillons/${brouillonId ?? ''}/cible/estimation`, cible)).data,
  });
}

export function useChamps(cible: Cible | null, sequence: readonly EtapeSequence[], repli: Record<string, string>, brouillonId: string | null = null) {
  return useQuery({
    queryKey: ['envoi', 'champs', cible, sequence, repli, brouillonId],
    enabled: cible !== null && sequence.length > 0,
    placeholderData: (precedent) => precedent,
    queryFn: async () =>
      (await api.post<{ champs: ChampUtilise[]; bloquants: number; a_corriger?: string[] }>('/envoi/creation/champs', { cible, sequence, repli, ...(brouillonId === null ? {} : { brouillon_id: brouillonId }) })).data,
  });
}

export function useControles(brouillonId: string | null, empreinte: string) {
  return useQuery({
    queryKey: ['envoi', 'controles', brouillonId, empreinte],
    enabled: brouillonId !== null,
    gcTime: 0,
    queryFn: async () => (await api.get<{ controles: Controle[]; bloquants: number }>(`/envoi/brouillons/${brouillonId ?? ''}/controles`)).data,
  });
}

export function useMessagesTypes(archives: boolean) {
  return useQuery({
    queryKey: [...CLES.messages, { archives }],
    // Toutes les pages : au-delà de 200 messages, aucun ne doit disparaître en silence.
    queryFn: async () => {
      const lire = async (page: number) => (await api.get<{ data: MessageTypeEtat[]; blocs: BlocReutilisable[]; meta?: { pages: number } }>('/envoi/messages', { params: { archives, ...(page > 1 ? { page } : {}) } })).data;
      const premiere = await lire(1);
      const data = [...premiere.data];
      for (let page = 2; page <= Math.min(premiere.meta?.pages ?? 1, 25); page += 1) data.push(...(await lire(page)).data);
      return { ...premiere, data };
    },
  });
}

export function useMessageType(id: string | null) {
  return useQuery({
    queryKey: CLES.message(id ?? ''),
    enabled: id !== null,
    queryFn: async () => (await api.get<MessageTypeEtat>(`/envoi/messages/${id ?? ''}`)).data,
  });
}

/** Message enregistré avec un champ mal écrit : il ne se valide pas et ne part pas. */
export const aCorriger = (m: { a_corriger?: readonly string[] }): boolean => (m.a_corriger?.length ?? 0) > 0;

// ── Gestes ────────────────────────────────────────────────────────────────

export async function creerBrouillon(nom: string): Promise<Brouillon> {
  return (await api.post<Brouillon>('/envoi/brouillons', { nom })).data;
}

/** `If-Match` : la version lue (verrou optimiste du serveur : 428 sans, 409 périmée). */
export async function enregistrerEtape(id: string, etape: number, contenu: ContenuEtape, version: number, fermeture = false): Promise<Brouillon> {
  return (await api.put<Brouillon>(`/envoi/brouillons/${id}/etapes/${etape}`, contenu, {
    headers: { 'If-Match': String(version) },
    // Page qui se ferme : `keepalive` laisse la requête aller au bout, un XHR serait coupé.
    ...(fermeture ? { adapter: 'fetch' as const, fetchOptions: { keepalive: true } } : {}),
  })).data;
}

/** Le brouillon a été modifié ailleurs (409 de version) : réessayer échouera toujours, il faut le relire. Les autres 409 (campagne figée…) gardent leur motif. */
export function estModifieAilleurs(e: unknown): boolean {
  return isAxiosError<{ error?: string }>(e) && e.response?.status === 409 && e.response.data?.error === 'conflit_version';
}

export async function lireBrouillon(id: string | null): Promise<Brouillon> {
  return (await api.get<Brouillon>(`/envoi/brouillons/${id ?? ''}`)).data;
}

/** `If-Match` : on ne demande jamais un code pour un contenu qu'on n'a pas vu. */
export async function demanderCode(id: string, version: number): Promise<{ envoye_a: string; expire_le: string }> {
  return (await api.post<{ envoye_a: string; expire_le: string }>(`/envoi/brouillons/${id}/validation/code`, undefined, { headers: { 'If-Match': String(version) } })).data;
}

export async function validerCampagne(id: string, code: string): Promise<{ campagne: { id: string; nom: string }; annulable_jusqua: string }> {
  return (await api.post<{ campagne: { id: string; nom: string }; annulable_jusqua: string }>(`/envoi/brouillons/${id}/valider`, { code })).data;
}

export async function annulerValidation(campagneId: string): Promise<Brouillon> {
  return (await api.post<Brouillon>(`/envoi/campagnes/${campagneId}/annuler-validation`)).data;
}

export function useGestesMessages() {
  const client = useQueryClient();
  // Jamais attendue : la réussite se dit et la fenêtre se ferme sans attendre la relecture.
  const relire = () => { void client.invalidateQueries({ queryKey: CLES.messages }); };
  // Réponse perdue : l'état relu dit si le geste est fait.
  const apres = { onSuccess: relire, onError: (e: unknown) => { if (reponsePerdue(e)) relire(); } };
  return {
    creer: useMutation({
      mutationFn: async (s: SaisieMessage) => (await api.post<MessageTypeEtat>('/envoi/messages', s)).data,
      ...apres,
    }),
    enregistrer: useMutation({
      mutationFn: async ({ id, saisie }: { id: string; saisie: SaisieMessage }) => (await api.put<MessageTypeEtat>(`/envoi/messages/${id}`, saisie)).data,
      ...apres,
    }),
    restaurer: useMutation({
      mutationFn: async ({ id, numero }: { id: string; numero: number }) => (await api.post<MessageTypeEtat>(`/envoi/messages/${id}/versions/${numero}/restaurer`)).data,
      ...apres,
    }),
    valider: useMutation({
      mutationFn: async ({ id, numero }: { id: string; numero: number }) => (await api.post<MessageTypeEtat>(`/envoi/messages/${id}/versions/${numero}/valider`)).data,
      ...apres,
    }),
    archiver: useMutation({
      mutationFn: async ({ id, archive }: { id: string; archive: boolean }) => (await api.post<MessageTypeEtat>(`/envoi/messages/${id}/archivage`, { archive })).data,
      ...apres,
    }),
  };
}

export async function controlerMessage(s: SaisieMessage): Promise<{ controles: ControleContenu[]; bloquants: number }> {
  return (await api.post<{ controles: ControleContenu[]; bloquants: number }>('/envoi/messages/controler', s)).data;
}

export async function apercuMessage(s: { objet: string; corps: string; bloc_information: boolean; destinataire_exemple_id?: string }): Promise<{ objet: string; corps: string; de: string; pied: string | null }> {
  return (await api.post<{ objet: string; corps: string; de: string; pied: string | null }>('/envoi/messages/apercu', s)).data;
}

