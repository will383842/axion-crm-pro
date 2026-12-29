/** Au téléphone (390 px) : les plages horaires des Paramètres restent dans la carte, la « Mise en route » respire. */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test.use({ viewport: { width: 390, height: 844 } });

test('les plages horaires ne touchent pas le bord de la carte', async ({ page }) => {
  await ouvrirDemo(page, '/settings', { offre: 'les-deux' });
  const fins = page.getByLabel(/^Fin de la plage/);
  await expect(fins.first()).toBeVisible();
  for (const fin of await fins.all()) {
    // Même marge à droite que les autres champs de la carte.
    const ecart = await fin.evaluate((e) => {
      const formulaire = e.closest('form') as HTMLElement;
      return formulaire.getBoundingClientRect().right - e.getBoundingClientRect().right;
    });
    expect(ecart).toBeGreaterThanOrEqual(0);
  }
});

test('la « Mise en route » laisse la largeur au texte de chaque étape', async ({ page }) => {
  await ouvrirDemo(page, '/envoi/sante/mise-en-route', { offre: 'les-deux' });
  const textes = page.locator('li[data-etape] > div');
  await expect(textes.first()).toBeVisible();
  for (const texte of await textes.all()) {
    expect((await texte.boundingBox())?.width ?? 0).toBeGreaterThanOrEqual(240);
  }
});
