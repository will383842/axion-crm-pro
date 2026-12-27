/** Appels d'API et mutations des écrans de réponses (contrat : `backend/openapi/envoi/reponses.yaml`). */
import { useCallback, useRef, useState } from 'react';
import { onlineManager, useMutation, useMutationState, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useRouter } from '@tanstack/react-router';
import { isAxiosError } from 'axios';
import { toast } from 'sonner';
import { useEcranQuitte } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import type { components } from '@/features/envoi/api/reponses';
import type { components as communs } from '@/features/envoi/api/commun';
import { lireBrouillon, memePersonne, oublierBrouillon, saisiesDeLaPersonne } from './brouillons';
import { aLEcart, mettreALEcart, noterEfface } from './ecart';
import { noterStop, oublierStop, stopRelu } from './stops';
import { REPONDRE, numeroDeSession } from './session';
import { ECHEC_EXTENSION, ECHEC_STOP, ENVOI_NON_VERIFIE, EXTENSION, EXTENSION_A_REDEMANDER, EXTENSION_NON_CONFIRMEE, STOP_A_REDEMANDER, STOP_EN_COURS, TEXTE_CHANGE, type SortDuTexte, EXTENSION_SANS_DROIT, STOP_SANS_DROIT } from './libelles';

export type ReponseResume = communs['schemas']['ReponseResume'];
export type ReponseApresGeste = components['schemas']['ReponseApresGeste'];
/** `doute_leve` : seulement si le lever était demandé ; faux, elle n'est pas enregistrée au nom de la personne connectée. */
export type FicheReliee = ReponseApresGeste & { doute_leve?: boolean };
export type MessageFil = components['schemas']['MessageFil'];
export type SuggestionRattachement = components['schemas']['SuggestionRattachement'];
export type ClassementReponse = communs['schemas']['ClassementReponse'];

export type FileReponses = 'a_traiter' | 'a_rattacher' | 'traitees';

export interface ListeReponses {
  data: ReponseResume[];
  /** `total` et `pages` : pour la file et les filtres demandés. */
  meta?: communs['schemas']['Pagination'];
  par_file: Record<FileReponses, number>;
  /** Décompte par classe dans la file demandée (indépendant du filtre « classement »). */
  par_classement?: Partial<Record<ClassementReponse, number>>;
}

export interface DetailReponse {
  reponse: ReponseResume;
  fil: MessageFil[];
  /** `false` : des messages déjà envoyés manquent au fil. */
  fil_complet?: boolean;
  suggestions_rattachement: SuggestionRattachement[];
}

export interface Raccourcis {
  data: Array<{ id: string; nom: string; corps: string }>;
  collegues: Array<{ id: string; nom: string }>;
}

const RACINE = ['envoi', 'reponses'] as const;
const CLASSER = [...RACINE, 'classer'] as const;

/** Un STOP enregistré, le seul qui compte : posé par une personne, pas seulement suggéré. */
export const enStop = (r: Pick<ReponseResume, 'traitee' | 'classement'>) => r.traitee && r.classement === 'stop';

/** On n'écrit plus à cette personne : les textes préparés pour elle, sur toutes ses réponses, ne doivent plus pouvoir partir. L'écran le dit. */
function apresStop(client: QueryClient, reponse: ReponseResume): void {
  stopRelu(client, reponse);
  mettreALEcart(client, reponse);
  for (const id of new Set([String(reponse.id), ...saisiesDeLaPersonne(client, reponse)])) {
    const garde = lireBrouillon(client, id);
    if (garde?.reponse && garde.corps.trim() !== '') noterEfface(client, { reponse: garde.reponse, sort: envoiEnCours(client, id) ? 'en_route' : essaiIncertain(client, id) ? 'inconnu' : 'efface' });
    oublierTexte(client, id);
  }
}

/** Relue en STOP, d'ici ou d'ailleurs. */
function oublierSiStop(client: QueryClient, lues: readonly ReponseResume[]): void {
  for (const r of lues) if (enStop(r)) apresStop(client, r);
}

/**
 * Une page de 100 réponses. Changer de filtre repart de la première ; une page vidée par les gestes laisse la place à la dernière qui
 * reste, sauf si `retenue` (fenêtre du STOP ouverte : elle ne doit pas être démontée).
 */
export function useListeReponses(file: FileReponses, q = '', classement = '', contactId: number | null = null, retenue = false) {
  const client = useQueryClient();
  const filtres = JSON.stringify([q, classement, contactId]);
  const [choix, setChoix] = useState({ filtres, page: 1 });
  // Oublié dès que le filtre change : y revenir repart aussi de la première page.
  if (choix.filtres !== filtres) setChoix({ filtres, page: 1 });
  const page = choix.filtres === filtres ? choix.page : 1;
  /** À poser sur l'écran : le bouton de page disparaît avec la liste, le clavier repart d'ici. */
  const haut = useRef<HTMLDivElement>(null);
  const liste = useQuery({
    queryKey: [...RACINE, 'liste', file, q, classement, contactId, page],
    queryFn: async () => {
      const { data } = await api.get<ListeReponses>('/envoi/reponses', {
        params: { file, par_page: 100, page, ...(q !== '' ? { q } : {}), ...(classement !== '' ? { classement } : {}), ...(contactId !== null ? { contact_id: contactId } : {}) },
      });
      oublierSiStop(client, data.data);
      return data;
    },
  });
  const pages = Math.max(1, liste.data?.meta?.pages ?? 1);
  if (liste.data !== undefined && page > pages && !retenue) setChoix({ filtres, page: pages });
  const allerPage = (vers: number) => {
    setChoix({ filtres, page: vers });
    haut.current?.focus();
  };
  return { liste, haut, pagination: { page, pages, total: liste.data?.meta?.total ?? liste.data?.data.length ?? 0, allerPage } };
}

export const cleDetail = (id: string | null) => [...RACINE, 'detail', id];
const lectureDetail = (client: QueryClient, id: string | null) => ({
  queryKey: cleDetail(id),
  queryFn: async () => {
    const { data } = await api.get<DetailReponse>(`/envoi/reponses/${String(id)}`);
    oublierSiStop(client, [data.reponse]);
    return data;
  },
});

export function useDetailReponse(id: string | null) {
  return useQuery({ ...lectureDetail(useQueryClient(), id), enabled: id !== null });
}

/** Relire une réponse sortie de la liste, une fois par lecture de celle-ci, sans se servir de la fiche en mémoire. */
export function useVerification(id: string, listeLueLe: number) {
  return useQuery({ queryKey: [...RACINE, 'verification', id, listeLueLe], queryFn: lectureDetail(useQueryClient(), id).queryFn, staleTime: Infinity, gcTime: 0 });
}

/** La fiche n'est pas à l'écran : en chargement ou en erreur. Relecture perdue, ou en erreur fenêtre du STOP ouverte : elle reste, avec sa case et son message. */
export function ficheMasquee(detail: ReturnType<typeof useDetailReponse>, stopOuvert: boolean): boolean {
  return detail.data === undefined || (detail.isError && !stopOuvert && !reponsePerdue(detail.error));
}

export function useRaccourcis() {
  return useQuery({
    queryKey: [...RACINE, 'raccourcis'],
    staleTime: 5 * 60_000,
    queryFn: async () => (await api.get<Raccourcis>('/envoi/reponses/raccourcis')).data,
  });
}

interface SuitesGeste<V> {
  reussi?: (r: ReponseApresGeste, v: V) => void;
  /** `session` : celle du geste, pas celle du moment où il échoue. */
  echoue?: (e: unknown, v: V, session: number | undefined) => void;
  cle?: readonly string[];
  /** Combien de temps garder le geste en mémoire une fois fini (5 minutes sinon). */
  gcTime?: number;
}

/** Geste refusé sans réseau : rien n'est parti. */
export class HorsLigne extends Error {}

/** Mis en attente, le geste partirait seul au retour du réseau : il échoue tout de suite, et l'écran le dit. */
function enLigneSeulement<V, R extends ReponseApresGeste>(appel: (v: V) => Promise<R>) {
  return (v: V) => (onlineManager.isOnline() ? appel(v) : Promise.reject(new HorsLigne()));
}

function useGeste<V, R extends ReponseApresGeste = ReponseApresGeste>(appel: (v: V) => Promise<R>, suites: SuitesGeste<V> = {}, networkMode: 'online' | 'always' = 'online') {
  const client = useQueryClient();
  return useMutation({
    mutationFn: appel,
    networkMode,
    onMutate: () => numeroDeSession(client),
    ...(suites.cle ? { mutationKey: suites.cle } : {}),
    ...(suites.gcTime === undefined ? {} : { gcTime: suites.gcTime }),
    // Sans `return` : la mutation n’attend pas la relecture de la file. Les
    // rappels passés à `mutate(...)` partent alors AVANT que la réponse traitée
    // quitte la liste (et démonte l'écran qui les a posés).
    onSuccess: (r, v) => {
      void client.invalidateQueries({ queryKey: RACINE });
      suites.reussi?.(r, v);
    },
    onError: (e, v, session) => {
      if (reponsePerdue(e)) void client.invalidateQueries({ queryKey: RACINE });
      suites.echoue?.(e, v, session);
    },
  });
}

const PAGES_DE_CONNEXION = ['/login', '/2fa', '/magic-link', '/password-reset'];

/**
 * Notifier en NOMMANT une personne, parfois longtemps après le geste : rien si, depuis le geste, on s'est déconnecté ou qu'un autre compte
 * s'est connecté. `session` : celle du geste, sinon celle du dernier affichage. Un STOP non enregistré ne passe pas par ici : il se dit
 * toujours, sans nommer personne.
 */
export function useNotifierNomme() {
  const client = useQueryClient();
  const routeur = useRouter();
  const affichee = numeroDeSession(client);
  return useCallback((genre: 'success' | 'error', texte: string, session = affichee) => {
    if (session !== numeroDeSession(client) || PAGES_DE_CONNEXION.some((p) => routeur.state.location.pathname.startsWith(p))) return;
    toast[genre](texte);
  }, [client, routeur, affichee]);
}

/** `dejaStop` : on étend un STOP déjà classé. `reponse` : pour nommer la personne. Pour les messages seulement, jamais envoyés. */
interface GesteClasser { id: string; classement: ClassementReponse; creer_tache?: boolean; toute_organisation?: boolean; dejaStop?: boolean; reponse?: ReponseResume | undefined }

/** Sans réseau, un classement est refusé tout de suite : en attente, il partirait seul au retour. Un STOP, lui, n'est jamais refusé. */
export function classementHorsLigne(classement: ClassementReponse): boolean {
  return classement !== 'stop' && !onlineManager.isOnline();
}

export function useClasser() {
  const client = useQueryClient();
  const quitte = useEcranQuitte();
  return useGeste(async (v: GesteClasser) => {
    const { id, classement, creer_tache, toute_organisation } = v;
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/classer`, { classement, creer_tache, toute_organisation })).data;
  }, {
    cle: CLASSER,
    // Page quittée pendant un STOP : ce qui n'est pas enregistré, ou pas su, se dit quand même. Personne n'est nommé.
    reussi: (r, v) => {
      if (v.classement === 'stop') {
        apresStop(client, r);
        // Extension demandée : le serveur vient de dire ce qu'il en est, et l'écran l'affiche. Pas demandée : celle d'avant est abandonnée.
        oublierStop(client, v.id);
        // La fiche en mémoire le dit tout de suite : plus de champ de réponse, même avant sa relecture.
        client.setQueryData<DetailReponse>(cleDetail(v.id), (d) => d && { ...d, reponse: { ...d.reponse, classement: r.classement, traitee: r.traitee } });
      }
      const extension = r.resume_crm?.extension_organisation;
      if (quitte() && extension !== undefined && extension !== 'enregistree') toast.error(EXTENSION[extension]);
    },
    echoue: (e, v, session) => {
      // Gardé avant la relecture, qui l'oubliera s'il est en fait enregistré. Rien si la session a changé : un autre compte lirait le nom.
      const refuse = isAxiosError(e) && e.response?.status === 403;
      if (v.classement === 'stop' && v.reponse && session === numeroDeSession(client)) {
        noterStop(client, { reponse: v.reponse, etendue: v.toute_organisation === true, texte: refuse ? (v.dejaStop ? EXTENSION_SANS_DROIT : STOP_SANS_DROIT) : v.dejaStop ? EXTENSION_NON_CONFIRMEE : reponsePerdue(e) ? `${GESTE_PERDU} ${STOP_A_REDEMANDER}` : ECHEC_STOP });
      }
      // Peut-être enregistré : la fiche relue le dira, et oubliera le texte. Les listes affichées peuvent ne plus la contenir.
      if (v.classement === 'stop' && reponsePerdue(e)) void client.fetchQuery({ ...lectureDetail(client, v.id), staleTime: 0 }).catch(() => undefined);
      if (!quitte() || v.classement !== 'stop') return;
      if (refuse) toast.error(v.dejaStop ? EXTENSION_SANS_DROIT : STOP_SANS_DROIT);
      else if (v.dejaStop) toast.error(reponsePerdue(e) ? `Extension d’un STOP à toute l’organisation. ${GESTE_PERDU} Retournez dans « Réponses traitées ». ${EXTENSION_A_REDEMANDER}` : ECHEC_EXTENSION);
      else toast.error(reponsePerdue(e) ? `STOP d’une réponse reçue. ${GESTE_PERDU} Retournez dans « Réponses ». ${STOP_A_REDEMANDER}` : ECHEC_STOP);
    },
  });
}

/** Les réponses classées depuis cet écran (en cours, faites, ou réponse perdue) : elles quittent la liste, c'est attendu. */
export function useClasseesIci(): string[] {
  const [depuis] = useState(Date.now);
  return useMutationState({
    filters: { mutationKey: CLASSER, predicate: ({ state }) => state.submittedAt >= depuis && (state.status !== 'error' || reponsePerdue(state.error)) },
    select: ({ state }) => (state.variables as GesteClasser).id,
  });
}

/** Annule le classement humain : la réponse revient « à traiter ». Rien n'est supprimé ; un STOP répond 409. */
export function useAnnuler() {
  return useGeste(async (v: { id: string }) => (await api.post<ReponseApresGeste>(`/envoi/reponses/${v.id}/annuler`)).data);
}

interface GesteRepondre { id: string; corps: string; cle_rejeu: string; raccourci_id?: string; attribuer_a?: string | null }

/**
 * Les envois de cette réponse, du plus ancien au dernier, même si sa fiche a été quittée entre-temps : un envoi en cours ou en échec s'y
 * retrouve. En mémoire seulement (jamais le stockage du navigateur), jusqu'au succès, à la déconnexion ou au rechargement.
 */
export function useEnvois(id: string) {
  return useMutationState({
    filters: { mutationKey: REPONDRE, predicate: ({ state }) => (state.variables as GesteRepondre | undefined)?.id === id },
    select: ({ state }) => ({ statut: state.status, erreur: state.error }),
  });
}

const envoisDe = (client: QueryClient, id: string) =>
  client.getMutationCache().findAll({ mutationKey: REPONDRE, predicate: ({ state }) => (state.variables as GesteRepondre | undefined)?.id === id });

const envoiEnCours = (client: QueryClient, id: string) => envoisDe(client, id).some(({ state }) => state.status === 'pending');

/** Un essai fini dont personne ne sait s'il est parti. À lire avant d'oublier le texte : les essais s'en vont avec lui. */
const essaiIncertain = (client: QueryClient, id: string) => envoisDe(client, id).some(({ state }) => state.status === 'error' && !pasParti(state.error));

/** Oublie les envois terminés de cette réponse. */
function oublierEnvois(client: QueryClient, id: string): void {
  for (const envoi of envoisDe(client, id)) if (envoi.state.status !== 'pending') client.getMutationCache().remove(envoi);
}

/** Oublie le texte gardé pour cette réponse, et ses envois terminés. */
export function oublierTexte(client: QueryClient, id: string): void {
  oublierBrouillon(client, id);
  oublierEnvois(client, id);
}

/** Retenu ici, ou refusé par le serveur (4xx) : sûr. Réponse perdue, erreur du serveur, départ d'avant jamais confirmé : personne ne sait. */
export function pasParti(e: unknown): boolean {
  if (!isAxiosError<{ error?: string }>(e)) return true;
  const { status = 0, data } = e.response ?? {};
  return status >= 400 && status < 500 && data?.error !== 'depart_non_confirme';
}

/**
 * Envoyer une réponse. Le même texte renvoyé après un échec garde sa clé de rejeu : si le premier envoi était en fait parti, le serveur le
 * reconnaît et ne le renvoie pas. Réussi : ni le texte ni les essais d'avant ne restent en mémoire, même la fiche quittée.
 */
export function useRepondre() {
  const client = useQueryClient();
  const { mutateAsync } = usePosterReponse();
  return async (v: Omit<GesteRepondre, 'cle_rejeu'>) => {
    // Deux soumissions au même instant, avant tout affichage : la première suffit.
    if (envoiEnCours(client, v.id)) return;
    const session = numeroDeSession(client);
    const reponse = lireBrouillon(client, v.id)?.reponse;
    const incertain = essaiIncertain(client, v.id);
    /** Un STOP a oublié le texte pendant l'envoi : on sait maintenant ce que ce texte est devenu. */
    const direSort = (sort: SortDuTexte) => {
      if (reponse && session === numeroDeSession(client) && lireBrouillon(client, v.id) === undefined && aLEcart(client, reponse)) noterEfface(client, { reponse, sort });
    };
    const deja = envoisDe(client, v.id).map(({ state }) => state.variables as GesteRepondre).find((e) => e.corps === v.corps);
    try {
      await mutateAsync({ ...v, cle_rejeu: deja?.cle_rejeu ?? crypto.randomUUID() });
    } catch (e) {
      // Texte oublié pendant l'envoi (STOP, autre compte) : l'essai raté ne doit pas le garder.
      if (lireBrouillon(client, v.id) === undefined) oublierEnvois(client, v.id);
      direSort(pasParti(e) && !incertain ? 'arrete' : 'inconnu');
      throw e;
    }
    direSort('parti');
    oublierBrouillon(client, v.id, v.corps);
    oublierEnvois(client, v.id);
  };
}

/** L'envoi est retenu juste avant de partir ; le message dit pourquoi, et le texte reste. */
export class EnvoiRetenu extends Error {}

/** Un STOP demandé pour cette personne, d'ici, dont le serveur n'a pas encore répondu. */
const stopEnCours = (client: QueryClient, reponse: ReponseResume) => client.getMutationCache().findAll({ mutationKey: CLASSER, status: 'pending' }).some(({ state }) => {
  const v = state.variables as GesteClasser;
  return v.classement === 'stop' && (v.id === String(reponse.id) || (v.reponse !== undefined && memePersonne(v.reponse, reponse)));
});

/**
 * Juste avant l'envoi, la fiche est relue : un STOP a pu être posé ailleurs depuis l'affichage. Cette relecture peut durer : ce que l'écran a
 * appris pendant ce temps (déconnexion, autre compte, STOP d'ici, même en cours, texte oublié ou changé) arrête aussi l'envoi. Le serveur reste le dernier garde.
 */
async function arreterSiInterdit(client: QueryClient, id: string, corps: string): Promise<void> {
  // Dans les écrans, le champ n'existe qu'avec sa fiche ; sans fiche (champ monté seul), il n'y a rien à relire.
  if (client.getQueryData(cleDetail(id)) === undefined) return;
  const session = numeroDeSession(client);
  const incertain = essaiIncertain(client, id);
  const lue = await api.get<DetailReponse>(`/envoi/reponses/${id}`).catch(() => { throw new EnvoiRetenu(ENVOI_NON_VERIFIE); });
  // La mémoire n'est plus à la même personne : ni envoi, ni nom, ni rien d'écrit dedans.
  if (session !== numeroDeSession(client)) throw new Error('Session changée : rien ne part.');
  const { reponse } = lue.data;
  if (enStop(reponse)) {
    client.setQueryData(cleDetail(id), lue.data);
    oublierSiStop(client, [reponse]);
  }
  const enMemoire = client.getQueryData<DetailReponse>(cleDetail(id))?.reponse;
  const garde = lireBrouillon(client, id);
  if (garde !== undefined && !(enMemoire && enStop(enMemoire)) && !aLEcart(client, reponse)) {
    if (stopEnCours(client, reponse)) throw new EnvoiRetenu(STOP_EN_COURS);
    if (garde.corps.trim() !== corps) throw new EnvoiRetenu(TEXTE_CHANGE);
    return;
  }
  noterEfface(client, { reponse, sort: incertain ? 'inconnu' : 'arrete' });
  throw new Error('Personne à l’écart : rien ne part.');
}

function usePosterReponse() {
  const client = useQueryClient();
  return useGeste(enLigneSeulement(async (v: GesteRepondre) => {
    const { id, ...corps } = v;
    await arreterSiInterdit(client, id, v.corps);
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/repondre`, corps)).data;
  }), { cle: REPONDRE, gcTime: Infinity }, 'always');
}

/** Carte ou page quittée pendant le geste : son échec se dit quand même, en nommant l'adresse. */
function useEchecQuitte(de: string) {
  const quitte = useEcranQuitte();
  const notifier = useNotifierNomme();
  return (e: unknown, _geste: unknown, session: number | undefined) => {
    if (quitte()) notifier('error', `${de} : ${reponsePerdue(e) ? `${GESTE_PERDU} Si cette réponse est encore « à rattacher », recommencez.` : 'cette réponse n’a pas pu être rattachée. Recommencez depuis « À rattacher ».'}`, session);
  };
}

export function useRattacher(de: string) {
  const echoue = useEchecQuitte(de);
  return useGeste(enLigneSeulement(async (v: { id: string; type: 'contact' | 'entreprise' | 'carnet'; reference: string }) => {
    const { id, ...corps } = v;
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/rattacher`, corps)).data;
  }), { echoue }, 'always');
}

export function useCreerFiche(de: string) {
  const echoue = useEchecQuitte(de);
  return useGeste(enLigneSeulement(async (v: { id: string; prenom: string; nom: string; organisation: string | null; provenance: string; lever_doute?: true }) => {
    const { id, ...corps } = v;
    return (await api.post<FicheReliee>(`/envoi/reponses/${id}/creer-fiche`, corps)).data;
  }), { echoue }, 'always');
}
