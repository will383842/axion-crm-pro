/**
 * V1-28 — anciennes adresses redirigées (le menu ne les porte plus).
 */
import { describe, expect, it } from 'vitest';
import { isRedirect } from '@tanstack/react-router';

import { routeTree } from '@/app/routeTree';
import { validerRechercheEntreprises } from '@/features/companies/filtresUrl';

type Route = { options?: { path?: string; beforeLoad?: () => unknown }; children?: unknown };

function toutes(noeud: unknown): Route[] {
  const r = noeud as Route;
  const enfants = r?.children;
  const liste: Route[] = r?.options !== undefined ? [r] : [];
  const sous = Array.isArray(enfants) ? enfants : enfants && typeof enfants === 'object' ? Object.values(enfants) : [];
  for (const e of sous) liste.push(...toutes(e));
  return liste;
}

function jetee(chemin: string): { to?: string; search?: unknown } {
  const route = toutes(routeTree).find((r) => r.options?.path === chemin);
  if (route?.options?.beforeLoad === undefined) throw new Error(`${chemin} ne redirige pas`);
  try {
    route.options.beforeLoad();
  } catch (e) {
    if (isRedirect(e)) return (e as unknown as { options: { to?: string; search?: unknown } }).options;
    throw e;
  }
  throw new Error(`${chemin} n'a rien jeté`);
}

describe('V1-28 — /international/roumanie', () => {
  it('redirige vers /companies?pays=RO', () => {
    const r = jetee('/international/roumanie');
    expect(r.to).toBe('/companies');
    expect(r.search).toEqual({ pays: 'RO' });
  });

  it('la liste des entreprises lit « pays » comme le filtre Pays, et refuse un pays mal formé', () => {
    expect(validerRechercheEntreprises({ pays: 'RO' })).toEqual({ country_code: 'RO' });
    expect(validerRechercheEntreprises({ pays: 'ro' })).toEqual({ country_code: 'RO' });
    // V1-31 : plus de liste codée — les pays présents viennent de l'API ; on vérifie donc la FORME (ISO alpha-2).
    for (const mauvais of ['X', 'ROU', '1A', "RO'; DROP", 12, ['RO']]) {
      expect(validerRechercheEntreprises({ pays: mauvais })).toEqual({});
    }
  });
});
