/** DM7 — défauts mineurs de la recette V1-V2 : recherche sans résultat, export, saisie à ne pas perdre, journal en clair. Clavier et 390 px. */
import { test, expect, type Page } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

test.use({ viewport: { width: 390, height: 844 } });
const sansDebord = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

test('prospects : rien ne correspond, effacer au clavier, exporter', async ({ page }) => {
  await ouvrirDemo(page, '/prospects-apporteurs', { offre: 'crm' });
  await expect(page.getByText('Camille Exemple')).toBeVisible();
  await page.getByRole('textbox', { name: 'Recherche', exact: true }).fill('zzz-introuvable');
  await expect(page.getByRole('heading', { name: 'Aucun prospect ne correspond' })).toBeVisible();
  await sansDebord(page);
  await controleAxe(page);
  await page.getByRole('button', { name: 'Effacer la recherche' }).press('Enter');
  await expect(page.getByText('Camille Exemple')).toBeVisible();

  const fichier = page.waitForEvent('download');
  await page.getByRole('button', { name: /Exporter tous les prospects/ }).press('Enter');
  expect((await fichier).suggestedFilename()).toMatch(/^prospects-apporteurs-.*\.csv$/);
});

test('assistant de collecte : « Précédent » du navigateur demande avant de perdre la saisie', async ({ page }) => {
  await ouvrirDemo(page, '/collectes', { offre: 'crm' });
  await page.getByRole('link', { name: /Nouvelle collecte/ }).or(page.getByRole('button', { name: /Nouvelle collecte/ })).first().click();
  const nom = page.getByPlaceholder(/Prospection PME Paris IT/);
  await nom.fill('Collecte à garder');
  const questions: string[] = [];
  page.once('dialog', (d) => { questions.push(d.message()); void d.dismiss(); });
  await page.evaluate(() => { window.history.back(); });
  await expect.poll(() => questions.length).toBe(1);
  expect(questions[0]).toContain('perdre votre saisie');
  await expect(nom).toHaveValue('Collecte à garder');

  page.once('dialog', (d) => void d.accept());
  await page.evaluate(() => { window.history.back(); });
  await expect(page).toHaveURL(/\/collectes(\?|$)/);
});

test('journal du CRM : aucun code technique', async ({ page }) => {
  await ouvrirDemo(page, '/console/journal', { offre: 'crm' });
  const tableau = page.getByRole('table', { name: 'Journal du CRM' });
  await expect(tableau.getByText('Liste créée').first()).toBeVisible();
  await expect(tableau).not.toContainText('liste_manuelle');
  await sansDebord(page);
  await controleAxe(page);
});
