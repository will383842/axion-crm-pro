import type { Case, Filtre, Filtres, Presence } from './types';

const valeur = (f: Filtres, cle: string) => f[cle] ?? '';

/** La case active : égalité sur toutes les clés que les cases gouvernent. Aucune si l'adresse combine autrement. */
export function caseActive(cases: Case[], clesCase: string[], etat: Filtres, neutre: Filtres): Case | undefined {
  return cases.find((c) => c.lien === undefined && clesCase.every((k) => valeur(etat, k) === (c.pose[k] ?? valeur(neutre, k))));
}

/** Ce qu'une case pose : ses filtres, et les autres clés des cases vidées. */
export const poseDeLaCase = (c: Case, clesCase: string[], neutre: Filtres): Filtres =>
  Object.fromEntries(clesCase.map((k) => [k, c.pose[k] ?? valeur(neutre, k)]));

export interface Pastille { cle: string; libelle: string }

/** Les filtres choisis, hors ceux que la case active pose déjà. */
export function filtresChoisis(filtres: Filtre[], presences: Presence[], ignorees: readonly string[], etat: Filtres, neutre: Filtres): Pastille[] {
  const choisi = (cle: string, rien: string) => !ignorees.includes(cle) && valeur(etat, cle) !== rien;
  return [
    ...filtres.filter((f) => choisi(f.cle, f.neutre ?? valeur(neutre, f.cle))).map((f) => {
      const v = valeur(etat, f.cle);
      const dit = f.genre === 'date' ? v.split('-').reverse().join('/') : f.options?.find((o) => o.value === v)?.label ?? v;
      return { cle: f.cle, libelle: `${f.libelle} : ${dit}` };
    }),
    ...presences.filter((p) => choisi(p.cle, valeur(neutre, p.cle))).map((p) => ({ cle: p.cle, libelle: p.libelle })),
  ];
}

/** « Enlever tous les filtres » : tout revient au neutre, sauf ce que la case active pose et les clés à garder (le tri). */
export const sansFiltres = (neutre: Filtres, gardees: readonly string[]): Filtres =>
  Object.fromEntries(Object.entries(neutre).filter(([k]) => !gardees.includes(k)));
