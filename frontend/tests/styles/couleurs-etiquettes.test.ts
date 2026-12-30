/**
 * Étiquettes : deux couleurs au choix doivent se distinguer à l’œil. Les clés
 * enregistrées (`slate`, `sky`…) ne changent pas, seuls le nom et le rendu bougent.
 */
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import path from 'node:path';

const PAGE = readFileSync(path.resolve(__dirname, '../../src/features/tags/TagsManagerPage.tsx'), 'utf8');
const classe = (cle: string) => new RegExp(`^  ${cle}:\\s+'([^']*text-[^']*)',`, 'm').exec(PAGE)![1]!;

describe('couleurs d’étiquettes', () => {
  it('la clé « slate » se nomme « Blanc » et se voit sur fond blanc avec un liseré', () => {
    expect(PAGE).toContain("slate: 'Blanc', sky: 'Sable'");
    expect(classe('slate')).toMatch(/\bbg-white\b/);
    expect(classe('slate')).toMatch(/\bborder-slate-300\b/);
    expect(classe('sky')).toMatch(/\bbg-sky-100\b/);
  });
});
