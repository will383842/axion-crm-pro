/**
 * Titres de section : les `h2` de 14 ou 16 px (ou sans taille) passent par la classe commune `titre-section`.
 * Hors champ : les titres plus grands, et ceux des fenêtres, volets et menus (habillage, pas section de page).
 */
import { describe, expect, it } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const SRC = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../src');
const HABILLAGE = new Set([
  'components/ui/Modal.tsx',
  'components/ui/ErrorBoundary.tsx',
  'components/layout/NotificationsBell.tsx',
  'components/layout/MenuDeuxNiveaux.tsx',
]);
const PLUS_GRAND = /\btext-(lg|xl|2xl|3xl)\b/;

function fichiers(dossier: string): string[] {
  return readdirSync(dossier).flatMap((e) => {
    const chemin = path.join(dossier, e);
    if (statSync(chemin).isDirectory()) return fichiers(chemin);
    return e.endsWith('.tsx') && !e.endsWith('.test.tsx') ? [chemin] : [];
  });
}

describe('Titres de section', () => {
  it('tout `h2` qui n’est pas plus grand porte `titre-section`', () => {
    let gardes = 0;
    const fautifs: string[] = [];
    for (const chemin of fichiers(SRC)) {
      const rel = path.relative(SRC, chemin).split(path.sep).join('/');
      if (HABILLAGE.has(rel)) continue;
      readFileSync(chemin, 'utf8').split('\n').forEach((ligne, i) => {
        // La balise ouvrante est la suite de la ligne à partir de `<h2`.
        const debut = ligne.indexOf('<h2');
        if (debut < 0) return;
        const balise = ligne.slice(debut).split('</h2>')[0] ?? '';
        if (PLUS_GRAND.test(balise)) return;
        if (balise.includes('titre-section')) gardes += 1;
        else fautifs.push(`${rel}:${i + 1}`);
      });
    }
    expect(fautifs).toEqual([]);
    expect(gardes).toBeGreaterThanOrEqual(38);
  });

  it('la classe est définie une seule fois, à 16 px : un cran au plus au-dessus de 14 px', () => {
    const feuille = readFileSync(path.join(SRC, 'styles/index.css'), 'utf8');
    expect(feuille.match(/@utility titre-section \{\s*@apply text-base font-semibold;\s*\}/g)).toHaveLength(1);
  });
});
