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

for (const largeur of [1440, 1024, 768]) {
  test(`à ${String(largeur)} px, le début et la fin d’une plage tiennent sur la même ligne`, async ({ page }) => {
    await page.setViewportSize({ width: largeur, height: 900 });
    await ouvrirDemo(page, '/settings', { offre: 'les-deux' });
    const debut = page.getByLabel('Début de la plage 1');
    await expect(debut).toBeVisible();
    // Les deux positions se lisent au même instant : la page peut encore bouger en se remplissant.
    const ecart = await debut.evaluate((e) => {
      const fin = document.querySelector('[aria-label="Fin de la plage 1"]') as HTMLElement;
      return fin.getBoundingClientRect().top - e.getBoundingClientRect().top;
    });
    expect(ecart).toBe(0);
  });
}

test('« Hôtes surveillés » : les dates d’un hôte ont la largeur de la carte', async ({ page }) => {
  await ouvrirDemo(page, '/envoi/sante', { offre: 'les-deux' });
  const textes = page.getByRole('list', { name: 'Hôtes surveillés' }).locator('li > span:last-of-type');
  await expect(textes.first()).toBeVisible();
  for (const texte of await textes.all()) {
    expect((await texte.boundingBox())?.width ?? 0).toBeGreaterThanOrEqual(240);
  }
});
