/**
 * Au téléphone (390 px), le contenu tient dans la page. `passage360` ne suffit pas ici : ce qui dépasse est coupé,
 * et la page ne défile pas. On mesure donc le bord droit des blocs eux-mêmes.
 */
import { test, expect, type Page } from '@playwright/test';
import { ouvrirDemo } from './outils';

test.use({ viewport: { width: 390, height: 844 } });

const bordDroit = (page: Page, selecteur: string) =>
  page.locator(selecteur).evaluateAll((blocs) => Math.max(...blocs.map((b) => Math.round(b.getBoundingClientRect().right))));

test('fiche d’une fédération : les blocs ne dépassent pas de l’écran', async ({ page }) => {
  await ouvrirDemo(page, '/federations/1007');
  await expect(page.getByRole('heading', { name: 'Contacts', exact: true })).toBeVisible();
  expect(await bordDroit(page, 'main section')).toBeLessThanOrEqual(390);
});

test('contacts (écran classique) : les filtres ne dépassent pas de l’écran', async ({ page }) => {
  // Console fermée : c'est l'ancien écran qui s'affiche.
  await page.addInitScript(() => {
    const lire = JSON.parse;
    JSON.parse = (texte: string, ...reste) => {
      const v: unknown = lire(texte, ...reste);
      if (typeof v === 'object' && v !== null && 'console_v2' in v) v.console_v2 = false;
      return v;
    };
  });
  await ouvrirDemo(page, '/contacts');
  await expect(page.getByLabel('Joignabilité')).toBeVisible();
  expect(await bordDroit(page, 'main select')).toBeLessThanOrEqual(390);
});
