/** Appels d'API et mutations des écrans de réponses (contrat : `backend/openapi/envoi/reponses.yaml`). */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { useEcranQuitte } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import type { components } from '@/features/envoi/api/reponses';
import type { components as communs } from '@/features/envoi/api/commun';
import { ECHEC_EXTENSION, ECHEC_STOP, EXTENSION, EXTENSION_A_REDEMANDER, STOP_A_REDEMANDER } from './libelles';

export type ReponseResume = communs['schemas']['ReponseResume'];
export type ReponseApresGeste = components['schemas']['ReponseApresGeste'];
export type MessageFil = components['schemas']['MessageFil'];
export type SuggestionRattachement = components['schemas']['SuggestionRattachement'];
export type ClassementReponse = communs['schemas']['ClassementReponse'];

export type FileReponses = 'a_traiter' | 'a_rattacher' | 'traitees';

export interface ListeReponses {
  data: ReponseResume[];
  par_file: Record<FileReponses, number>;
  /** Décompte par classe dans la file demandée (indépendant du filtre « classement »). */
  par_classement?: Partial<Record<ClassementReponse, number>>;
}

export interface DetailReponse {
  reponse: ReponseResume;
  fil: MessageFil[];
  suggestions_rattachement: SuggestionRattachement[];
}

export interface Raccourcis {
  data: Array<{ id: string; nom: string; corps: string }>;
  collegues: Array<{ id: string; nom: string }>;
}

const RACINE = ['envoi', 'reponses'] as const;

export function useListeReponses(file: FileReponses, q = '', classement = '', contactId: number | null = null) {
  return useQuery({
    queryKey: [...RACINE, 'liste', file, q, classement, ...(contactId !== null ? [contactId] : [])],
    queryFn: async () => {
      const { data } = await api.get<ListeReponses>('/envoi/reponses', {
        params: { file, par_page: 100, ...(q !== '' ? { q } : {}), ...(classement !== '' ? { classement } : {}), ...(contactId !== null ? { contact_id: contactId } : {}) },
      });
      return data;
    },
  });
}

export function useDetailReponse(id: string | null) {
  return useQuery({
    queryKey: [...RACINE, 'detail', id],
    enabled: id !== null,
    queryFn: async () => {
      const { data } = await api.get<DetailReponse>(`/envoi/reponses/${String(id)}`);
      return data;
    },
  });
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
  echoue?: (e: unknown, v: V) => void;
}

function useGeste<V>(appel: (v: V) => Promise<ReponseApresGeste>, suites: SuitesGeste<V> = {}) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: appel,
    // Sans `return` : la mutation n’attend pas la relecture de la file. Les
    // rappels passés à `mutate(...)` partent alors AVANT que la réponse traitée
    // quitte la liste (et démonte l'écran qui les a posés).
    onSuccess: (r, v) => {
      void client.invalidateQueries({ queryKey: RACINE });
      suites.reussi?.(r, v);
    },
    onError: (e, v) => {
      if (reponsePerdue(e)) void client.invalidateQueries({ queryKey: RACINE });
      suites.echoue?.(e, v);
    },
  });
}

/** `dejaStop` : on étend un STOP déjà classé. Pour les messages seulement, jamais envoyé. */
interface GesteClasser { id: string; classement: ClassementReponse; creer_tache?: boolean; toute_organisation?: boolean; dejaStop?: boolean }

export function useClasser() {
  const quitte = useEcranQuitte();
  return useGeste(async (v: GesteClasser) => {
    const { id, classement, creer_tache, toute_organisation } = v;
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/classer`, { classement, creer_tache, toute_organisation })).data;
  }, {
    // Page quittée pendant un STOP : ce qui n'est pas enregistré, ou pas su, se dit quand même. Personne n'est nommé.
    reussi: (r) => {
      const extension = r.resume_crm?.extension_organisation;
      if (quitte() && extension !== undefined && extension !== 'enregistree') toast.error(EXTENSION[extension]);
    },
    echoue: (e, v) => {
      if (!quitte() || v.classement !== 'stop') return;
      if (v.dejaStop) toast.error(reponsePerdue(e) ? `Extension d’un STOP à toute l’organisation. ${GESTE_PERDU} Retournez dans « Réponses traitées ». ${EXTENSION_A_REDEMANDER}` : ECHEC_EXTENSION);
      else toast.error(reponsePerdue(e) ? `STOP d’une réponse reçue. ${GESTE_PERDU} Retournez dans « Réponses ». ${STOP_A_REDEMANDER}` : ECHEC_STOP);
    },
  });
}

/** Annule le classement humain : la réponse revient « à traiter ». Rien n'est supprimé ; un STOP répond 409. */
export function useAnnuler() {
  return useGeste(async (v: { id: string }) => (await api.post<ReponseApresGeste>(`/envoi/reponses/${v.id}/annuler`)).data);
}

export function useRepondre() {
  return useGeste(async (v: { id: string; corps: string; raccourci_id?: string; attribuer_a?: string | null }) => {
    const { id, ...corps } = v;
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/repondre`, corps)).data;
  });
}

export function useRattacher() {
  return useGeste(async (v: { id: string; type: 'contact' | 'entreprise' | 'carnet'; reference: string }) => {
    const { id, ...corps } = v;
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/rattacher`, corps)).data;
  });
}

export function useCreerFiche() {
  return useGeste(async (v: { id: string; prenom: string; nom: string; organisation: string | null; provenance: string }) => {
    const { id, ...corps } = v;
    return (await api.post<ReponseApresGeste>(`/envoi/reponses/${id}/creer-fiche`, corps)).data;
  });
}
