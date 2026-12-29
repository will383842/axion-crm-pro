/** Assistant de campagne, étape 5 à 1024 px : la date de départ tient sur deux lignes au plus. */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test('la date de départ reste lisible à l’étape 5, à 1024 px', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/envoi/campagnes/nouvelle?etiquette=salon-artisans-2026', { offre: 'les-deux', envoiFerme: true });
  const bouton = (n: string | RegExp) => page.getByRole('button', { name: n });
  await bouton(/Continuer : message/).click();
  await expect(page.getByLabel('Message 1')).not.toHaveValue('');
  await bouton(/Continuer : quand/).click();
  await bouton('Demain 9:00').click();
  await bouton(/Continuer : vérification/).click();
  await bouton(/Continuer : lancement/).click();
  await expect(page.getByRole('region', { name: 'Étape 5' })).toBeVisible();

  // Le chiffre « départ » de l'étape, au-dessus du code.
  const date = page.getByRole('region', { name: 'Étape 5' }).locator('dt', { hasText: 'départ' }).locator('xpath=preceding-sibling::dd');
  await expect(date).toBeVisible();
  const lignes = await date.evaluate((e) => e.getBoundingClientRect().height / parseFloat(getComputedStyle(e).lineHeight));
  expect(Math.round(lignes)).toBeLessThanOrEqual(2);
});
