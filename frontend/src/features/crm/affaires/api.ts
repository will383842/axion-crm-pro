import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { api, GESTE_PERDU, messageApiLisible, reponsePerdue } from '@/lib/api';
import { enteteVersion } from '@/lib/version';
import { libelleEtape, type Affaire, type EtapeAffaire, type ReponseAffaires } from './etapes';

export const CLE_AFFAIRES = ['crm', 'affaires'] as const;

export function useAffaires() {
  return useQuery({
    queryKey: CLE_AFFAIRES,
    queryFn: async ({ signal }) => (await api.get<ReponseAffaires>('/crm/affaires', { signal })).data,
  });
}

interface Deplacement {
  affaire: Affaire;
  etape: EtapeAffaire;
  raison_perte?: string | undefined;
}

/**
 * Déplacer une affaire, le dire, et proposer « Annuler ». Les messages sont posés sur la mutation, pas sur `mutate()` : React Query
 * n'appelle le rappel de `mutate()` que pour le DERNIER geste, et le refus d'un déplacement suivi d'un autre resterait muet.
 * `silencieux` : la fenêtre « Perdu » montre elle-même son échec.
 */
export function useDeplacerAffaire({ silencieux = false }: { silencieux?: boolean } = {}) {
  const client = useQueryClient();
  const envoyer = async ({ affaire, etape, raison_perte }: Deplacement) =>
    (await api.patch<Affaire>(`/crm/affaires/${affaire.id}`, { etape, raison_perte })).data;
  const refus = (e: unknown) => { toast.error(reponsePerdue(e) ? `${GESTE_PERDU} Regardez où se trouve l’affaire avant de recommencer.` : 'L’affaire n’a pas été déplacée.'); };
  // Sans attendre la relecture : le résultat se dit tout de suite.
  const relire = () => { void client.invalidateQueries({ queryKey: CLE_AFFAIRES }); };

  const defaire = useMutation({
    mutationFn: envoyer,
    onSuccess: (_r, { affaire, etape }) => { toast.success(`${affaire.entreprise} : revenue en « ${libelleEtape(etape)} ».`); },
    onError: refus,
    onSettled: relire,
  });
  return useMutation({
    mutationFn: envoyer,
    onSuccess: (_r, { affaire, etape }) => {
      // Revenir en « Perdu » exige la raison d'alors : sans elle, le serveur refuserait.
      const annulable = affaire.etape !== 'perdu' || affaire.raison_perte !== null;
      toast.success(`${affaire.entreprise} : passée en « ${libelleEtape(etape)} ».`, annulable ? {
        action: {
          label: 'Annuler',
          onClick: () => { defaire.mutate({ affaire, etape: affaire.etape, raison_perte: affaire.etape === 'perdu' ? (affaire.raison_perte ?? undefined) : undefined }); },
        },
      } : undefined);
    },
    onError: (e) => { if (!silencieux) refus(e); },
    onSettled: relire,
  });
}

export type ChampsModifies = Partial<{ montant: number | null; chance: number | null; signature_prevue: string | null }>;

export const nombreSaisi = (v: string): number | null => (v === '' ? null : Number(v));

/** Seuls les champs changés partent, avec la version lue à l'ouverture de la fenêtre. */
export function useModifierAffaire(onFait: () => void) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async ({ affaire, champs }: { affaire: Affaire; champs: ChampsModifies }) =>
      (await api.put<Affaire>(`/crm/affaires/${affaire.id}`, champs, enteteVersion(affaire.version))).data,
    onSuccess: () => { toast.success('Affaire modifiée'); onFait(); },
    onSettled: () => { void client.invalidateQueries({ queryKey: CLE_AFFAIRES }); },
  });
}

export const messageRefus = (e: unknown, defaut: string, ou: string): string => (reponsePerdue(e) ? `${GESTE_PERDU} ${ou}` : messageApiLisible(e) ?? defaut);
