/**
 * Z1 — sous 16 px, un iPhone agrandit la page à chaque saisie. Les champs sont donc à 16 px sous 768 px, et à 14 px au-delà
 * (`text-base md:text-sm`). Garde sur les composants communs et les rubriques déjà passées ; les autres s'ajoutent ici à leur tour.
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { expect, it } from 'vitest';

const DOSSIERS = ['components', ...['audiences', 'collecte', 'collectes', 'collecte-github', 'scraping', 'coverage', 'media', 'evenements', 'federations', 'tags', 'crm', 'dashboard', 'listes', 'origines'].map((d) => `features/${d}`)];
const SANS_TEXTE = /type="(checkbox|radio|range|file|hidden|color)"/;

const fichiers = (d: string): string[] => readdirSync(d).flatMap((n) => { const c = join(d, n); return statSync(c).isDirectory() ? fichiers(c) : /(?<!\.test)\.tsx$/.test(n) ? [c] : []; });

/** Les balises `<input>`, `<select>`, `<textarea>`, accolades équilibrées (une fonction fléchée contient « > »). */
function balises(source: string): string[] {
  return [...source.matchAll(/<(input|select|textarea)(?=\s)/g)].map((m) => {
    let profondeur = 0;
    let i = m.index;
    for (; i < source.length; i += 1) {
      if (source[i] === '{') profondeur += 1;
      else if (source[i] === '}') profondeur -= 1;
      else if (source[i] === '>' && profondeur === 0) break;
    }
    return source.slice(m.index, i + 1);
  });
}

it('chaque champ de saisie est à 16 px sur téléphone, 14 px sur ordinateur', () => {
  const fautes = DOSSIERS.flatMap((d) => fichiers(join(process.cwd(), 'src', d))).flatMap((f) => {
    const source = readFileSync(f, 'utf8');
    return balises(source).filter((b) => !SANS_TEXTE.test(b)).filter((b) => {
      const constante = /className=\{(?:cn\(|`\$\{)?([A-Za-z_]+)\b/.exec(b)?.[1];
      const classes = constante === undefined ? b : (new RegExp(`const ${constante} =\\s*['"]([^'"]*)['"]`).exec(source)?.[1] ?? b);
      return !/\btext-base md:text-sm\b/.test(classes);
    }).map((b) => `${f.split('/src/')[1] ?? f} : ${b.slice(0, 90).replace(/\s+/g, ' ')}`);
  });
  expect(fautes).toEqual([]);
});
