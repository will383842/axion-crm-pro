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

  it('aucun onglet souligné en noir', () => {
    expect(trouver(/border-slate-900/)).toEqual([]);
  });

  it('la page de connexion a le fond ivoire, sans dégradé vers le blanc', () => {
    expect(trouver(/via-white/)).toEqual([]);
  });

  it('le tableau des demandes RGPD tient à 1440 px, colonne « Actions » comprise', () => {
    const page = readFileSync(path.join(SRC, 'features/rgpd/RgpdRequestsPage.tsx'), 'utf8');
    const grille = /const GRID = '([^']+)'/.exec(page)![1]!;
    const colonnes = [...grille.matchAll(/(\d+)px/g)].map((m) => Number(m[1]));
    expect(colonnes).toHaveLength(6);
    // 1064 px disponibles, moins 5 écarts de 12 px et 2 marges de 16 px.
    expect(colonnes.reduce((a, b) => a + b, 0)).toBeLessThanOrEqual(1064 - 60 - 32);
  });

  it('les couleurs d’étiquette sont nommées comme elles se voient', () => {
    const page = readFileSync(path.join(SRC, 'features/tags/TagsManagerPage.tsx'), 'utf8');
    expect(page).toContain("slate: 'Blanc', sky: 'Sable', violet: 'Brun', emerald: 'Vert', amber: 'Or', rose: 'Rouge', indigo: 'Pêche',");
  });
});
