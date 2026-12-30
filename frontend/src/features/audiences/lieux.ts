/**
 * Le LIEU d'un segment (`commune`, `autour_de`) : les critères portent des codes de commune ; l'écran montre des noms,
 * et la phrase « Lyon et 47 communes à moins de 20 km ». Lecture seule du référentiel public des communes.
 */
import { useQueries } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { AudienceCondition, AudienceCriteria } from './AudiencesListPage';

export interface Commune {
  code: string;
  nom: string;
  codes_postaux: string[];
  departement: string | null;
}

export interface LectureCommune {
  data: Commune[];
  /** Nombre des autres communes dans le rayon demandé. */
  autres?: number;
}

const ROUTE = '/audiences/communes';

export async function chercherCommunes(q: string, signal?: AbortSignal): Promise<Commune[]> {
  return (await api.get<LectureCommune>(ROUTE, { params: { q }, ...(signal ? { signal } : {}) })).data.data ?? [];
}

export async function lireCommune(code: string, km?: number): Promise<LectureCommune> {
  return (await api.get<LectureCommune>(ROUTE, { params: km ? { code, km } : { code } })).data;
}

export function phraseDuRayon(nom: string, autres: number, km: number): string {
  if (autres === 0) return `${nom} seule à moins de ${km} km`;
  return `${nom} et ${autres.toLocaleString('fr-FR')} commune${autres > 1 ? 's' : ''} à moins de ${km} km`;
}

/** La clé sous laquelle les phrases d'une condition sont rangées. */
export function clesDesLieux(c: AudienceCondition): Array<{ cle: string; code: string; km?: number }> {
  if (c.field === 'autour_de') {
    const v = c.value as { commune?: unknown; km?: unknown } | null;
    return typeof v?.commune === 'string' && typeof v.km === 'number' ? [{ cle: `${v.commune}:${v.km}`, code: v.commune, km: v.km }] : [];
  }
  if (c.field !== 'commune' && c.field !== 'commune_code') return [];
  return (Array.isArray(c.value) ? c.value : []).filter((v): v is string => typeof v === 'string').slice(0, 20).map((code) => ({ cle: code, code }));
}

export type Lieux = Readonly<Record<string, string>>;

/** Les noms (et phrases de rayon) des communes citées par des critères. */
export function useLieux(criteres: AudienceCriteria | null | undefined): Lieux {
  const cles = (['all', 'any', 'not'] as const).flatMap((b) => (criteres?.[b] ?? []).flatMap(clesDesLieux));
  const uniques = [...new Map(cles.map((c) => [c.cle, c])).values()];
  const lectures = useQueries({
    queries: uniques.map((c) => ({
      queryKey: ['communes', c.cle],
      queryFn: () => lireCommune(c.code, c.km),
      staleTime: 60 * 60 * 1000,
    })),
  });
  const lieux: Record<string, string> = {};
  uniques.forEach((c, i) => {
    const lu = lectures[i]?.data;
    const nom = lu?.data?.[0]?.nom;
    if (nom === undefined) return;
    lieux[c.cle] = c.km === undefined ? nom : phraseDuRayon(nom, lu?.autres ?? 0, c.km);
  });
  return lieux;
}
