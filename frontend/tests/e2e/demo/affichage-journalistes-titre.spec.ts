/** Journalistes à 1024 px : la consigne d'export ne prend pas la place du titre. */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test('le titre « Journalistes » est entier à 1024 px', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/journalists', { offre: 'les-deux' });
  await expect(page.getByTestId('export-journalistes-portee')).toBeVisible();
  const titre = page.getByRole('heading', { level: 1, name: 'Journalistes' });
  // Mesure une fois la liste et la police arrivées : avant, le texte est plus étroit.
  await expect(page.getByRole('columnheader', { name: 'Rubrique' })).toBeVisible();
  const manque = await titre.evaluate(async (e) => {
    await document.fonts.ready;
    const texte = document.createRange();
    texte.selectNodeContents(e);
    return texte.getBoundingClientRect().right - e.getBoundingClientRect().right;
  });
  expect(manque).toBeLessThanOrEqual(0.5);
});
