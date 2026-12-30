/**
 * Le ciblage par ville et rayon, de bout en bout : créer « boulangers, TPE, Lyon et 20 km », le relire
 * sur sa fiche, le modifier. À trois largeurs, sans débordement ni mot technique hors du « Réglage avancé ».
 */
import { test, expect, type Page } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

const PHRASE_20 = 'Lyon et 2 communes à moins de 20 km';

async function sansDebordement(page: Page): Promise<void> {
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
}

for (const [largeur, hauteur] of [[1440, 900], [1024, 768], [390, 844]] as const) {
  test(`boulangers, TPE, Lyon et 20 km : créer, relire, modifier (${largeur} px)`, async ({ page }) => {
    await page.setViewportSize({ width: largeur, height: hauteur });
    await ouvrirDemo(page, '/audiences/new', { offre: 'crm' });
    await page.getByRole('textbox', { name: /^Nom( \*)?$/ }).fill('Boulangers autour de Lyon');

    await page.getByLabel('Ville ou code postal').fill('lyo');
    await page.getByRole('list', { name: 'Communes proposées' }).getByRole('button', { name: /Lyon/ }).click();
    await page.getByLabel('Rayon en kilomètres').fill('20');
    await expect(page.getByRole('status', { name: 'Lieu visé' })).toHaveText(PHRASE_20);

    await page.getByLabel('Filtrer les métiers').fill('boulangers');
    await page.getByRole('button', { name: 'Boulangeries et pâtisseries' }).click();
    // La puce ne porte plus le code technique devant le mot (« tpe TPE » → « TPE »).
    await page.getByRole('button', { name: 'TPE', exact: true }).click();
    await sansDebordement(page);
    await controleAxe(page);

    // « NAF » n'est montré qu'une fois le réglage avancé ouvert.
    await expect(page.locator('main').getByText(/NAF/).filter({ visible: true })).toHaveCount(0);
    await page.locator('summary', { hasText: 'Réglage avancé' }).click();
    await expect(page.getByLabel(/Code d’activité/)).toBeVisible();
    await sansDebordement(page);
    expect(await page.locator('main').innerText()).not.toMatch(/INSEE/i);
    if (process.env['CAPTURES']) await page.screenshot({ path: `${process.env['CAPTURES']}/creer-${largeur}.png`, fullPage: true });

    await page.locator('main').getByRole('button', { name: /Créer/ }).first().click();
    await expect(page).toHaveURL(/\/audiences\/\d+/);
    await page.getByRole('tab', { name: /Critères/ }).click();
    await expect(page.locator('main')).toContainText(PHRASE_20);
    await sansDebordement(page);
    expect(await page.locator('main').innerText()).not.toMatch(/INSEE|NAF/);
    if (process.env['CAPTURES']) await page.screenshot({ path: `${process.env['CAPTURES']}/fiche-${largeur}.png`, fullPage: true });

    await page.getByRole('button', { name: 'Modifier', exact: true }).click();
    await expect(page.getByRole('status', { name: 'Lieu visé' })).toHaveText(PHRASE_20);
    await page.getByLabel(/^Le nom contient/).fill('bo');
    await expect(page.locator('main')).toContainText('écrivez au moins 3 lettres par mot');
    await expect(page.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    await page.getByLabel(/^Le nom contient/).fill('');
    await page.getByLabel('Rayon en kilomètres').fill('5');
    await expect(page.getByRole('status', { name: 'Lieu visé' })).toHaveText('Lyon et 1 commune à moins de 5 km');
    await sansDebordement(page);
    if (process.env['CAPTURES']) await page.screenshot({ path: `${process.env['CAPTURES']}/modifier-${largeur}.png`, fullPage: true });
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await page.getByRole('tab', { name: /Critères/ }).click();
    await expect(page.locator('main')).toContainText('Lyon et 1 commune à moins de 5 km');
  });
}
