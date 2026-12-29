import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

/** Liens, boutons et choix des écrans : une seule couleur d'action, celle de la charte. */
const SRC = path.resolve(__dirname, '../../src');

/** Composants communs, carte et graphiques : traités à part. */
const A_PART = /(components\/ui\/(StatusPill|Avatar|Tabs|SizeCategoryBadge)|MenuDeuxNiveaux|features\/coverage\/|GraphiqueJours|CampagneSuiviPage|ReglagesAlertesPage)/;

const fichiers = (readdirSync(SRC, { recursive: true }) as string[])
  .filter((f) => /\.tsx?$/.test(f) && !A_PART.test(f.replaceAll('\\', '/')));

/** Les lignes fautives, sans les variantes `dark:` (inertes). */
function trouver(motif: RegExp): string[] {
  return fichiers.flatMap((f) =>
    readFileSync(path.join(SRC, f), 'utf8')
      .split('\n')
      .flatMap((ligne, i) => (motif.test(ligne.replace(/\bdark:\S+?(?=[\s'"`]|$)/g, '')) ? [`${f}:${i + 1}`] : [])),
  );
}

describe('couleur d’action dans les écrans', () => {
  it('aucun lien dans une autre couleur', () => {
    expect(trouver(/(text-(sky|indigo|blue|violet)-\d+(?=.*(underline|CLASSE_LIEN))|(underline|CLASSE_LIEN).*text-(sky|indigo|blue|violet)-\d+|hover:(text|bg)-(sky|indigo|blue|violet)-\d+)/)).toEqual([]);
  });

  it('aucun choix actif, case ou anneau de focus dans une autre couleur', () => {
    expect(trouver(/(accent-(sky|indigo|blue|violet)-|ring-(sky|indigo|blue|violet)-(500|600|700)|(?<![\w-])bg-(sky|blue|indigo)-(500|700)\b.*text-white|bg-gradient-to-br from-sky-50 to-blue-50)/)).toEqual([]);
  });

  it('aucun bouton noir écrit à la main', () => {
    const boutons = /(bg-slate-900 px-[34] py-2|bg-gradient-to-b from-slate-900)/;
    expect(trouver(boutons)).toEqual([]);
  });

  it('les couleurs d’étiquette sont nommées comme elles se voient', () => {
    const page = readFileSync(path.join(SRC, 'features/tags/TagsManagerPage.tsx'), 'utf8');
    expect(page).toContain("slate: 'Gris', sky: 'Sable', violet: 'Brun', emerald: 'Vert', amber: 'Or', rose: 'Rouge', indigo: 'Pêche',");
  });
});
