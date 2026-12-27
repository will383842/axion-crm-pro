/**
 * F5 — la VRAIE liste des secteurs (`GET /secteurs`), celle que « Réglages > Secteurs » modifie : ajoutés et renommés compris.
 *
 * Repli sur la liste figée à la construction (`referentiels.generated.ts`) tant que le serveur n'a pas répondu, ou s'il ne répond pas :
 * un filtre ne se vide jamais. Un secteur désactivé n'est plus proposé, mais garde son nom là où une fiche ou un filtre le porte.
 */
import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { SECTEURS, type EntreeReferentiel } from '@/lib/referentiels.generated';

export const CLE_SECTEURS = ['secteurs'] as const;

interface SecteurLu extends EntreeReferentiel {
  actif: boolean;
}

export interface ListeSecteurs {
  /** Ce qu'un filtre propose. */
  proposes: readonly EntreeReferentiel[];
  /** Tout ce qui a un nom, désactivés compris. */
  connus: readonly EntreeReferentiel[];
}

const FIGEE: ListeSecteurs = { proposes: SECTEURS, connus: SECTEURS };

async function chargerSecteurs(): Promise<SecteurLu[]> {
  const { data } = await api.get<unknown>('/secteurs', { params: { tous: 1 } });
  if (!Array.isArray(data)) return [];
  return (data as Partial<SecteurLu>[]).flatMap((s) =>
    typeof s?.code === 'string' && typeof s.libelle === 'string' ? [{ code: s.code, libelle: s.libelle, actif: s.actif !== false }] : [],
  );
}

export function listeSecteurs(lus: readonly SecteurLu[] | undefined): ListeSecteurs {
  if (lus === undefined || lus.length === 0) return FIGEE;
  const codes = new Set(lus.map((s) => s.code));
  return { proposes: lus.filter((s) => s.actif), connus: [...lus, ...SECTEURS.filter((s) => !codes.has(s.code))] };
}

export function useSecteurs(): ListeSecteurs {
  const { data } = useQuery({ queryKey: CLE_SECTEURS, queryFn: chargerSecteurs, staleTime: 5 * 60_000 });
  return useMemo(() => listeSecteurs(data), [data]);
}

/** Les secteurs proposés, plus ceux déjà choisis : un filtre posé sur un secteur désactivé se lit et se retire. */
export function secteursAvecChoisis({ proposes, connus }: ListeSecteurs, choisis: readonly string[]): readonly EntreeReferentiel[] {
  const manquants = choisis.filter((c) => c !== '' && !proposes.some((s) => s.code === c));
  return manquants.length === 0 ? proposes : [...proposes, ...manquants.map((code) => connus.find((s) => s.code === code) ?? { code, libelle: code })];
}
