/**
 * Appels d'API de la zone « conformité » (contrat : `backend/openapi/envoi/conformite.yaml`).
 * Un seul fichier d'accès : les écrans n'écrivent jamais une adresse d'API.
 */
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, reponsePerdue } from '@/lib/api';
import { CLE_COMPTEURS_ENVOI } from '@/features/socle/EtatEnvois';
import type { components, operations } from '@/features/envoi/api/conformite';
import type { components as commun } from '@/features/envoi/api/commun';

type S = components['schemas'];
type C = commun['schemas'];

export type Opposition = C['Opposition'];
export type RegleAlerte = C['RegleAlerte'];
export type AlerteEnvoi = S['AlerteEnvoi'];
export type ReglagesAlertes = S['ReglagesAlertes'];
export type ReglesPrudence = S['Regles'];
export type Identite = S['Identite'];
export type ConnexionCrm = S['ConnexionCrm'];
export type AccesServeurs = S['AccesServeurs'];
export type IpDomaines = S['IpDomaines'];
export type ChangementIpDomaine = operations['demanderCodeIpDomaines']['requestBody']['content']['application/json'];
export type ApercuReglages = S['ApercuReglages'];
export type ModeAbsence = S['ModeAbsence'];
export type EntreeCarnet = S['EntreeCarnet'];
type ReponseServeur = operations['puisJeEcrire']['responses'][200]['content']['application/json'];

/** Ce que l'écran affiche : le serveur ne rend que `peut` et un motif regroupé, jamais l'adresse ni le détail des gardes. */
export interface PuisJeEcrire {
  adresse: string;
  reponse: 'oui' | 'non' | 'prudence';
  raisons: string[];
}

const LIBELLE_MOTIF: Record<NonNullable<ReponseServeur['motif']>, string> = {
  opposition: 'Cette personne s’est opposée : aucun message ne doit lui être envoyé.',
  adresse_non_verifiee: 'Cette adresse n’est pas connue ou pas encore vérifiée dans votre espace.',
  contact_ecarte: 'Ce contact est écarté des envois (fiche, adresse ou entreprise non éligible).',
  conditions_envoi: 'Une condition d’envoi n’est pas remplie (domaine, article 14 du RGPD, segment…).',
  client: 'Cette adresse est celle d’un client : la prospection ne lui écrit jamais.',
  ne_pas_demarcher: 'Cette entreprise est à ne pas démarcher : aucun message de prospection ne doit partir.',
};
export type RegistreOpposition = operations['listerOpposition']['responses'][200]['content']['application/json'];

export const CLES = {
  opposition: (q: string, page: number) => ['envoi', 'opposition', q, page] as const,
  alertes: ['envoi', 'alertes'] as const,
  reglesAlertes: ['envoi', 'reglages', 'alertes'] as const,
  apercu: ['envoi', 'reglages', 'apercu'] as const,
  regles: ['envoi', 'reglages', 'regles'] as const,
  identite: ['envoi', 'reglages', 'identite'] as const,
  connexionCrm: ['envoi', 'reglages', 'connexion-crm'] as const,
  accesServeur: ['envoi', 'reglages', 'serveur-acces'] as const,
  ipDomaines: ['envoi', 'reglages', 'ip-domaines'] as const,
  carnet: (q: string) => ['envoi', 'carnet', q] as const,
};

export function useRegistre(q: string, page = 1) {
  return useQuery({
    queryKey: CLES.opposition(q, page),
    queryFn: async () => (await api.get<RegistreOpposition>('/envoi/opposition', { params: { q, page, par_page: 50 } })).data,
    placeholderData: keepPreviousData,
  });
}

/** État seul : l'API ne rend jamais l'adresse, le secret ni un certificat. */
export function useAccesServeur() {
  return useQuery({ queryKey: CLES.accesServeur, queryFn: async () => (await api.get<AccesServeurs>('/envoi/reglages/serveur-acces')).data });
}

/** Adresses IP, domaines et leur lien : lus en base par le serveur, sans appel au serveur d'envoi. */
export function useIpDomaines() {
  return useQuery({ queryKey: CLES.ipDomaines, queryFn: async () => (await api.get<IpDomaines>('/envoi/reglages/ip-domaines')).data });
}

export function useInscrireOpposition() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: { portee: Opposition['portee']; valeur: string; motif: string }) =>
      (await api.post<Opposition>('/envoi/opposition', corps)).data,
    onSuccess: () => client.invalidateQueries({ queryKey: ['envoi', 'opposition'] }),
    onError: (e) => { if (reponsePerdue(e)) void client.invalidateQueries({ queryKey: ['envoi', 'opposition'] }); },
  });
}

export type ApercuNumero = S['ApercuNumero'];

/** Lecture seule, avant d'inscrire : combien de fiches portent ce numéro. Le numéro voyage dans le corps, jamais dans l'URL. */
export function useApercuNumero() {
  return useMutation({ mutationFn: async (valeur: string) => (await api.post<ApercuNumero>('/envoi/opposition/apercu-numero', { valeur })).data });
}

export async function demanderPuisJeEcrire(adresse: string): Promise<PuisJeEcrire> {
  const { peut, motif } = (await api.post<ReponseServeur>('/envoi/puis-je-ecrire', { adresse })).data;
  return {
    adresse: adresse.trim(),
    reponse: peut ? 'oui' : 'non',
    raisons: peut ? ['Aucun obstacle connu pour cette adresse.'] : [LIBELLE_MOTIF[motif ?? 'conditions_envoi'], 'Aucun message ne part vers cette adresse.'],
  };
}

/** Télécharge le registre en CSV (preuve) : l'export est produit côté serveur. */
export async function exporterRegistre(): Promise<void> {
  const reponse = await api.get<string>('/envoi/opposition/export', { responseType: 'text' });
  const fichier = new Blob(['﻿', reponse.data], { type: 'text/csv;charset=utf-8' });
  const adresse = URL.createObjectURL(fichier);
  const lien = document.createElement('a');
  lien.href = adresse;
  lien.download = 'registre-opposition.csv';
  document.body.appendChild(lien);
  lien.click();
  lien.remove();
  URL.revokeObjectURL(adresse);
}

export function useAlertes() {
  return useQuery({ queryKey: CLES.alertes, queryFn: async () => (await api.get<{ data: AlerteEnvoi[] }>('/envoi/alertes')).data.data });
}

export function useRegler() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (id: string) => (await api.post<AlerteEnvoi>(`/envoi/alertes/${id}/regler`)).data,
    // Le compteur du menu et de Santé change avec la liste.
    onSuccess: () => { void client.invalidateQueries({ queryKey: CLES.alertes }); return client.invalidateQueries({ queryKey: CLE_COMPTEURS_ENVOI }); },
  });
}

export function useReglesAlertes() {
  return useQuery({ queryKey: CLES.reglesAlertes, queryFn: async () => (await api.get<ReglagesAlertes>('/envoi/reglages/alertes')).data });
}

export function useEnregistrerReglesAlertes() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: ReglagesAlertes) => (await api.put<ReglagesAlertes>('/envoi/reglages/alertes', corps)).data,
    onSuccess: (donnees) => client.setQueryData(CLES.reglesAlertes, donnees),
  });
}

export function useAlerteDeTest() {
  return useMutation({ mutationFn: async () => (await api.post<unknown>('/envoi/reglages/alertes/test')).data });
}

export function useApercu() {
  return useQuery({ queryKey: CLES.apercu, queryFn: async () => (await api.get<ApercuReglages>('/envoi/reglages/apercu')).data });
}

export function useModeAbsence() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: ModeAbsence) => (await api.put<ModeAbsence>('/envoi/reglages/absence', corps)).data,
    onSuccess: () => client.invalidateQueries({ queryKey: CLES.apercu }),
  });
}

export function useRegles() {
  return useQuery({ queryKey: CLES.regles, queryFn: async () => (await api.get<ReglesPrudence>('/envoi/reglages/regles')).data });
}

export function useEnregistrerRegles() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: ReglesPrudence) => (await api.put<ReglesPrudence>('/envoi/reglages/regles', corps)).data,
    onSuccess: (donnees) => {
      client.setQueryData(CLES.regles, donnees);
      void client.invalidateQueries({ queryKey: CLES.apercu });
    },
  });
}

export function useEnregistrerDelais() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: { delai_entreprise_jours: number; delai_personne_jours: number }) => (await api.put<ReglesPrudence>('/envoi/reglages/delais', corps)).data,
    onSuccess: (donnees) => client.setQueryData(CLES.regles, donnees),
  });
}

export function useIdentite() {
  return useQuery({ queryKey: CLES.identite, queryFn: async () => (await api.get<Identite>('/envoi/reglages/identite')).data });
}

export function useEnregistrerIdentite() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: Identite) => (await api.put<Identite>('/envoi/reglages/identite', corps)).data,
    onSuccess: (donnees) => client.setQueryData(CLES.identite, donnees),
  });
}

export function useConnexionCrm() {
  return useQuery({ queryKey: CLES.connexionCrm, queryFn: async () => (await api.get<ConnexionCrm>('/envoi/reglages/connexion-crm')).data });
}

export function useTesterConnexionCrm() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async () => (await api.post<ConnexionCrm>('/envoi/reglages/connexion-crm/tester')).data,
    onSuccess: (donnees) => client.setQueryData(CLES.connexionCrm, donnees),
  });
}

export function useCarnet(q: string) {
  return useQuery({
    queryKey: CLES.carnet(q),
    queryFn: async () =>
      (await api.get<{ data: EntreeCarnet[]; meta: { total: number } }>('/envoi/carnet', { params: { q, par_page: 50 } })).data,
  });
}

export function useAjouterAuCarnet() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async (corps: { adresse: string; prenom?: string; nom?: string; organisation?: string }) =>
      (await api.post<EntreeCarnet>('/envoi/carnet', corps)).data,
    // Sans attendre la relecture : l'échec se dit tout de suite.
    onSettled: () => { void client.invalidateQueries({ queryKey: ['envoi', 'carnet'] }); },
  });
}
