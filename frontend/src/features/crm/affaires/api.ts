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
  /** « Annuler » : l'étape où l'affaire doit encore se trouver ; déplacée depuis par quelqu'un d'autre, le serveur refuse (409). */
  etape_attendue?: EtapeAffaire;
}

/**
 * Déplacer une affaire, le dire, et proposer « Annuler ». Les messages sont posés sur la mutation, pas sur `mutate()` : React Query
 * n'appelle le rappel de `mutate()` que pour le DERNIER geste, et le refus d'un déplacement suivi d'un autre resterait muet.
 * `silencieux` : la fenêtre « Perdu » montre elle-même son échec.
 */
export function useDeplacerAffaire({ silencieux = false }: { silencieux?: boolean } = {}) {
  const client = useQueryClient();
  const envoyer = async ({ affaire, etape, raison_perte, etape_attendue }: Deplacement) =>
    (await api.patch<Affaire>(`/crm/affaires/${affaire.id}`, { etape, raison_perte, etape_attendue })).data;
  const refus = (e: unknown) => { toast.error(reponsePerdue(e) ? `${GESTE_PERDU} Regardez où se trouve l’affaire avant de recommencer.` : messageApiLisible(e) ?? 'L’affaire n’a pas été déplacée.'); };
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
          onClick: () => { defaire.mutate({ affaire, etape_attendue: etape, etape: affaire.etape, raison_perte: affaire.etape === 'perdu' ? (affaire.raison_perte ?? undefined) : undefined }); },
        },
      } : undefined);
    },
    onError: (e) => { if (!silencieux) refus(e); },
    onSettled: relire,
  });
}

export type ChampsModifies = Partial<{ montant: number | null; chance: number | null; signature_prevue: string | null }>;

/** « 1 500,50 € » se lit 1500.5. Vide : `null`. Illisible : `undefined`, jamais pris pour un champ vidé. « 1.500 » est ambigu, donc refusé. */
export function nombreSaisi(v: string): number | null | undefined {
  const propre = v.replace(/[\s\u00a0\u202f€%]/g, '').replace(',', '.');
  if (v.trim() === '') return null;
  return /^\d{1,10}(\.\d{1,2})?$/.test(propre) ? Number(propre) : undefined;
}

type Chiffres = Record<'montant' | 'chance', string>;
/** Ce qui empêche d'enregistrer, champ par champ. */
export function erreursDeSaisie({ montant, chance }: Chiffres): Partial<Chiffres> {
  const c = nombreSaisi(chance);
  return {
    ...(nombreSaisi(montant) === undefined ? { montant: 'Montant illisible. Exemple : 1500,50' } : {}),
    ...(c === undefined || (c !== null && (c > 100 || !Number.isInteger(c))) ? { chance: 'Un nombre entier de 0 à 100.' } : {}),
  };
}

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
