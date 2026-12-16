/**
 * V1-31 — le filtre Pays n'a plus de liste codée : les pays viennent de
 * `GET /companies/pays`. Garde : aucun code pays (« FR », « RO », « BE »…) ni
 * « Roumanie » écrit en dur dans `frontend/src`, sauf la redirection de l'ancienne
 * adresse (`routeTree.tsx`).
 *
 * Exclus, et pourquoi : `src/demo` (faux serveur : ses données SONT fictives) et
 * `src/features/audiences` (critère « France / étranger » d'une audience, pas le filtre Pays).
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const RACINE = join(__dirname, '..', '..', 'src');
const EXCLUS = ['demo', join('features', 'audiences'), 'lib/referentiels.generated.ts'].map((e) => join(RACINE, e));
const REDIRECTION = join(RACINE, 'app', 'routeTree.tsx');

function fichiers(dossier: string): string[] {
  return readdirSync(dossier).flatMap((nom) => {
    const chemin = join(dossier, nom);
    if (EXCLUS.includes(chemin)) return [];
    if (statSync(chemin).isDirectory()) return fichiers(chemin);
    return /\.(ts|tsx)$/.test(nom) ? [chemin] : [];
  });
}

/** Un littéral « 'RO' » / « "FR" » / « `BE` » (deux majuscules entre guillemets) ou le mot « Roumanie ». */
const CODE_EN_DUR = /(['"`])(?:FR|RO|BE|DE|ES|IT|LU|CH|GB|NL|PT)\1|Roumanie/;

describe('V1-31 — aucun pays en dur dans frontend/src', () => {
  it('ni code pays, ni « Roumanie » (hors redirection de l’ancienne adresse)', () => {
    const fautifs: string[] = [];
    for (const f of fichiers(RACINE)) {
      if (f === REDIRECTION) continue;
      readFileSync(f, 'utf8')
        .split('\n')
        .forEach((ligne, i) => {
          if (CODE_EN_DUR.test(ligne)) fautifs.push(`${relative(RACINE, f)}:${i + 1}  ${ligne.trim()}`);
        });
    }
    expect(fautifs).toEqual([]);
  });

  it('la redirection est la SEULE trace : une ligne, vers ?pays=', () => {
    const lignes = readFileSync(REDIRECTION, 'utf8').split('\n').filter((l) => /pays: 'RO'/.test(l));
    expect(lignes).toHaveLength(1);
  });
});
