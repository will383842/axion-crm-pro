/** Réglages d’envoi à 1024 px : un nom de domaine n’est jamais coupé en plein mot. */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test('les noms de domaine tiennent sur une ligne à 1024 px', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/envoi/reglages', { offre: 'les-deux' });
  const noms = page.getByRole('region', { name: 'Domaines d’envoi' }).locator('li > span:first-child > span:first-child');
  await expect(noms.first()).toBeVisible();
  for (const nom of await noms.all()) {
    const lignes = await nom.evaluate((e) => e.getBoundingClientRect().height / parseFloat(getComputedStyle(e).lineHeight));
    expect(Math.round(lignes), await nom.innerText()).toBe(1);
  }
});
