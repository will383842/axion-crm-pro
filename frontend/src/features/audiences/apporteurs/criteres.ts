/**
 * V2-14b / V2-36e — critères des apporteurs : la forme exacte du serveur (`/crm/reseau-segments/*`) et ses lectures.
 * Le registre vient du serveur : un critère ajouté là-bas apparaît ici sans toucher à l'écran.
 */
import { useQuery } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { api, messageApiLisible } from '@/lib/api';

export interface CritereApporteur {
  nom: string;
  libelle: string;
  type: 'intervalle' | 'booleen' | 'liste' | 'dates';
  source: string;
  periode: boolean;
}

export type Criteres = Record<string, unknown>;
export interface Periode {
  du: string;
  au: string;
}
export interface Segment {
  criteres: Criteres;
  periode: Periode;
}

export const SEGMENT_VIDE: Segment = { criteres: {}, periode: { du: '', au: '' } };

/** Le corps envoyé : une période n'est transmise que complète. */
export function corpsSegment(s: Segment): { criteres: Criteres; periode: Periode | null } {
  return { criteres: s.criteres, periode: s.periode.du !== '' && s.periode.au !== '' ? s.periode : null };
}

/** Motif lisible d'un refus ou d'une panne. 404 (console fermée) et 503 (espace du réseau absent) se disent tels quels. */
export function motifApporteurs(erreur: unknown): string {
  const statut = isAxiosError(erreur) ? erreur.response?.status : undefined;
  if (statut === 503 || statut === 404) return 'Le réseau d’apporteurs n’est pas ouvert sur ce serveur.';
  if (statut === 403) return 'Vous n’avez pas le droit de faire ce geste.';
  return messageApiLisible(erreur) ?? 'Le serveur n’a pas répondu : réessayez dans un instant.';
}

export function useRegistreCriteres(actif: boolean) {
  return useQuery({
    queryKey: ['reseau-criteres'],
    enabled: actif,
    retry: false,
    staleTime: 60_000,
    queryFn: async () => (await api.get<{ data: CritereApporteur[] }>('/crm/reseau-segments/criteres')).data.data,
  });
}

export interface ApercuApporteurs {
  compte: number;
  avertissement: string | null;
  flux: 'reseau';
}

export function useCompteApporteurs(s: Segment, actif = true) {
  const corps = corpsSegment(s);
  return useQuery({
    queryKey: ['reseau-apercu', corps],
    enabled: actif,
    retry: false,
    queryFn: async () => (await api.post<{ data: ApercuApporteurs }>('/crm/reseau-segments/apercu', corps)).data.data,
  });
}
