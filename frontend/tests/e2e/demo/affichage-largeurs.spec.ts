/**
 * Affichage aux largeurs courantes : aucun titre coupé, aucune colonne coupée.
 * jsdom ne fait pas de mise en page : ces mesures se jouent dans Chromium.
 */
import { test, expect, type Locator, type Page } from '@playwright/test';
import { appelerApi, ouvrirDemo } from './outils';

const debordement = (l: Locator) => l.evaluate((e) => e.scrollWidth - e.clientWidth);

async function ouvrirSuivi(page: Page, debut: string): Promise<void> {
  await ouvrirDemo(page, '/envoi/campagnes', { offre: 'les-deux' });
  const liste = await appelerApi<{ data: Array<{ id: string; nom: string }> }>(page, 'GET', '/envoi/campagnes?par_page=50');
  await ouvrirDemo(page, `/envoi/campagnes/${liste.data.find((c) => c.nom.startsWith(debut))!.id}`, { offre: 'les-deux' });
  await expect(page.getByTestId('tuile-desinscriptions')).toBeVisible();
}

for (const debut of ['Organisateurs', 'Fédérations']) {
  test(`suivi d’une campagne à 1024 px : titre entier, tuiles sans débordement (${debut})`, async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 900 });
    await ouvrirSuivi(page, debut);
    const titre = page.getByRole('heading', { level: 1 });
    expect(await debordement(titre)).toBeLessThanOrEqual(0);
    expect((await titre.boundingBox())!.width).toBeGreaterThanOrEqual(300);
    for (const tuile of await page.locator('[data-testid^="tuile-"] > *, [data-testid^="carte-"] > *').all()) {
      expect(await debordement(tuile)).toBeLessThanOrEqual(0);
    }
  });
}

test('tableau des événements à 1440 px : la colonne « Relance » n’est pas coupée', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await ouvrirDemo(page, '/evenements', { offre: 'les-deux' });
  const tableau = page.getByRole('group', { name: 'Tableau des événements' });
  await expect(tableau).toBeVisible();
  expect(await debordement(tableau)).toBeLessThanOrEqual(0);
});

test('depuis la liste Contacts, « Créer > Nouveau contact » ouvre le formulaire', async ({ page }) => {
  await ouvrirDemo(page, '/console/contacts', { offre: 'crm' });
  await expect(page.getByRole('button', { name: 'Ajouter un contact' })).toBeVisible();
  await page.getByRole('button', { name: 'Créer', exact: true }).click();
  await page.getByRole('menuitem', { name: 'Nouveau contact' }).click();
  await expect(page.getByRole('dialog', { name: 'Ajouter un contact' })).toBeVisible();
});
