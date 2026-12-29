/** Garde : au téléphone, aucun champ de saisie d'Envoi ni du journal sous 16 px (sinon l'iPhone agrandit la page). */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { expect, it } from 'vitest';

const RACINES = ['src/features/envoi', 'src/features/crm-console/journal'];
const fichiers = (d: string): string[] =>
  readdirSync(d).flatMap((n) => (statSync(join(d, n)).isDirectory() ? fichiers(join(d, n)) : n.endsWith('.tsx') ? [join(d, n)] : []));
const SEIZE = /(?<![\w:-])(max-md:)?text-base(?![\w-])/;

/** La balise entière, accolades comprises (un `=>` dans un attribut ne la ferme pas). */
function balise(source: string, debut: number): string {
  let profondeur = 0;
  for (let i = debut; i < source.length; i += 1) {
    const c = source[i];
    if (c === '{') profondeur += 1;
    else if (c === '}') profondeur -= 1;
    else if (c === '>' && profondeur === 0) return source.slice(debut, i + 1);
  }
  return source.slice(debut);
}

it('tout champ d’Envoi et du journal fait 16 px au téléphone', () => {
  const fautes: string[] = [];
  for (const chemin of RACINES.flatMap((r) => fichiers(resolve(r)))) {
    const source = readFileSync(chemin, 'utf8');
    const ici = chemin.slice(chemin.indexOf('src/'));
    const ligne = (i: number) => source.slice(0, i).split('\n').length;
    for (const c of source.matchAll(/const (?:CLASSE_)?CHAMP =\s*['`]([^'`]*)['`]/g)) {
      if (!SEIZE.test(c[1] ?? '')) fautes.push(`${ici}:${ligne(c.index)} (constante)`);
    }
    for (const m of source.matchAll(/<(input|select|textarea)\b(?=[\s/>])/g)) {
      const tout = balise(source, m.index);
      if (/type="(checkbox|radio|hidden|range|color)"/.test(tout)) continue;
      // Les constantes de champ sont vérifiées à leur définition.
      if (!/CHAMP\b/.test(tout) && !SEIZE.test(tout)) fautes.push(`${ici}:${ligne(m.index)}`);
    }
  }
  expect(fautes).toEqual([]);
});
