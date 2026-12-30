/** « Nouveau segment » : l’aperçu reste à portée quand on descend choisir un métier. */
import { expect, test } from '@playwright/test';
import { ouvrirDemo } from './outils';

const metiers = { name: 'Métiers', exact: true } as const;

test('écran large : le panneau d’aperçu suit le défilement, sans dépasser la fenêtre', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 800 });
  await ouvrirDemo(page, '/audiences/new');
  await page.getByRole('heading', metiers).scrollIntoViewIfNeeded();

  const panneau = page.getByRole('complementary', { name: 'Aperçu en direct' });
  await expect(panneau.getByRole('heading', { name: 'Aperçu en direct' })).toBeInViewport();
  await expect.poll(async () => { const b = await panneau.boundingBox(); return b !== null && b.y >= 0 && b.y + b.height <= 800; }).toBe(true);
});

for (const largeur of [1024, 390]) {
  test(`à ${largeur} px : une barre en bas rappelle les nombres et ramène au panneau`, async ({ page }) => {
    await page.setViewportSize({ width: largeur, height: 800 });
    await ouvrirDemo(page, '/audiences/new');
    await page.getByRole('heading', metiers).scrollIntoViewIfNeeded();

    const barre = page.getByRole('button', { name: /entreprises? · .*contacts? : revenir à l’aperçu/ });
    await expect(barre).toBeInViewport();
    await barre.click();
    await expect(page.getByRole('heading', { name: 'Aperçu en direct' })).toBeInViewport();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
  });
}
