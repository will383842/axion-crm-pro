/**
 * Recette CRM — mise en page réelle (un test jsdom ne mesure rien).
 */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test.describe('Recette CRM', () => {
  test('kanban : à 1440 px, la première colonne a la même largeur que les autres', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await ouvrirDemo(page, '/affaires', { offre: 'les-deux' });
    const largeur = async (nom: RegExp) => (await page.getByRole('region', { name: nom }).boundingBox())?.width ?? 0;
    await expect(page.getByRole('region', { name: /^Devis/ })).toBeVisible();
    expect(await largeur(/^À contacter/)).toBeCloseTo(await largeur(/^Devis/), 0);
  });
});
