/**
 * MC-07 — « Contacts à valider » (E-34) et son journal (E-34b), sur le build de démo : parcours au clavier, axe (toutes gravités, WCAG 2.2 AA) et
 * largeurs 360 et 1280 px, sur chaque écran et chaque état.
 */
import AxeBuilder from '@axe-core/playwright';
import { test, expect, type Page } from '@playwright/test';
import { ouvrirDemo } from './outils';

async function propre(page: Page): Promise<void> {
  await expect(page.locator('main [aria-busy="true"]')).toHaveCount(0);
  await page.waitForTimeout(350); // fin des fondus : un texte à demi transparent fausserait le contraste
  const deborde = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(deborde, 'défilement horizontal').toBeLessThanOrEqual(0);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']).include('main').analyze();
  expect(r.violations.flatMap((v) => v.nodes.map((n) => `${v.id} : ${n.html.slice(0, 160)}`))).toEqual([]);
  const dialogue = page.getByRole('dialog');
  if ((await dialogue.count()) > 0) {
    const d = await new AxeBuilder({ page }).include('[role="dialog"]').analyze();
    expect(d.violations.flatMap((v) => v.nodes.map((n) => `${v.id} : ${n.html.slice(0, 160)}`))).toEqual([]);
  }
}

test('« Transmis par » : l’état de l’apporteur au CRM, et le lien vers sa fiche', async ({ page }) => {
  for (const [id, etat] of [[5201, 'Apporteur actif'], [5204, 'Apporteur suspendu'], [5205, 'Inconnu du CRM']] as const) {
    await ouvrirDemo(page, `/contacts-a-valider/${id}`);
    await expect(page.getByRole('region', { name: 'Décision' })).toContainText(etat);
  }
  await expect(page.getByRole('link', { name: 'Voir la fiche de l’apporteur' })).toHaveCount(0);
  await ouvrirDemo(page, '/contacts-a-valider/5201');
  await page.getByRole('link', { name: 'Voir la fiche de l’apporteur' }).click();
  await expect(page).toHaveURL(/\/apporteurs\/ap-1/);
});

for (const largeur of [360, 1280]) {
  test.describe(`contacts à valider, ${largeur} px`, () => {
    test.use({ viewport: { width: largeur, height: 800 } });

    test('liste, détails et journal : accessibles, sans débordement', async ({ page }) => {
      test.setTimeout(120_000);
      await ouvrirDemo(page, '/contacts-a-valider');
      await expect(page.getByRole('link', { name: 'Camille Exemple' })).toBeVisible();
      await propre(page);
      for (const [id, titre] of [[5201, 'Camille Exemple'], [5202, 'Dominique Fictif'], [5203, 'Alix Modèle'], [5204, 'Sacha Essai'], [5205, 'Morgan Démo'], [5206, 'Radio Pour Rire'], [5209, 'Contenu retiré']] as const) {
        await ouvrirDemo(page, `/contacts-a-valider/${id}`);
        await expect(page.getByRole('heading', { level: 1, name: titre })).toBeVisible();
        await propre(page);
      }
      await ouvrirDemo(page, '/contacts-a-valider/5201');
      await page.getByRole('button', { name: 'Corriger' }).click();
      await expect(page.getByRole('textbox', { name: 'Nom' }).first()).toBeFocused();
      await propre(page);
      await ouvrirDemo(page, '/contacts-a-valider/journal');
      await expect(page.getByText('Lou Exemple').first()).toBeVisible();
      await page.getByText('2 gestes').click();
      await propre(page);
      await page.getByRole('button', { name: /^Annuler ce lot/ }).click();
      await expect(page.getByRole('heading', { name: /^Valeurs remises/ })).toBeVisible();
      await propre(page);
    });

    for (const [etat, titre] of [['vide', 'Rien à valider'], ['erreur', 'Le serveur est en panne']] as const) {
      test(`état « ${etat} » : dit juste`, async ({ page }) => {
        await ouvrirDemo(page, '/contacts-a-valider', { etat });
        await expect(page.getByRole('heading', { name: titre })).toBeVisible();
        if (etat === 'erreur') await expect(page.getByText('Rien à valider')).toHaveCount(0);
        await propre(page);
      });
    }

    test('lot : choisir, voir ce qui est mis de côté, valider, annuler', async ({ page }) => {
      await ouvrirDemo(page, '/contacts-a-valider');
      await page.getByRole('checkbox', { name: /^Tout choisir/ }).check();
      await propre(page);
      await page.getByRole('button', { name: 'Valider le lot' }).click();
      const confirmer = page.getByRole('dialog', { name: 'Valider 4 lignes ?' });
      await expect(confirmer).toContainText('1 ligne mise de côté');
      await expect(confirmer).toContainText('L’adresse ne sera pas écrite');
      await propre(page);
      await confirmer.getByRole('button', { name: 'Valider' }).click();
      const bilan = page.getByRole('dialog', { name: '4 lignes sur 4 validées' });
      await expect(bilan).toBeVisible({ timeout: 15_000 });
      await propre(page);
      await bilan.getByRole('button', { name: 'Annuler ce lot' }).click();
      const apercu = page.getByRole('dialog', { name: 'Annuler ce lot ?' });
      await expect(apercu).toContainText('Camille Exemple');
      await apercu.getByRole('button', { name: 'Annuler le lot' }).click();
      await expect(page.getByText('Lot annulé.')).toBeVisible();
      await expect(page.getByRole('link', { name: 'Sacha Essai' })).toBeVisible();
    });
  });
}

test('au clavier seul : ouvrir une ligne, lever l’alerte, valider', async ({ page }) => {
  await ouvrirDemo(page, '/contacts-a-valider');
  const lien = page.getByRole('link', { name: 'Morgan Démo' });
  await lien.focus();
  await page.keyboard.press('Enter');
  const creer = page.getByRole('button', { name: 'Créer la fiche' });
  await expect(creer).toBeDisabled();
  await page.getByRole('checkbox', { name: 'J’ai vérifié : c’est une autre personne' }).focus();
  await page.keyboard.press('Space');
  await expect(creer).toBeEnabled();
  await page.keyboard.press('Tab');
  await expect(creer).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByText(/contact validé/)).toBeVisible();
  await expect(page).toHaveURL(/\/contacts-a-valider(\?|$)/);
  await expect(page.getByRole('link', { name: 'Morgan Démo' })).toHaveCount(0);
});

test('le menu mène à l’écran, dans « À faire »', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await ouvrirDemo(page, '/a-traiter');
  await page.getByRole('navigation', { name: 'À faire' }).getByRole('link', { name: 'Contacts à valider' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Contacts à valider' })).toBeVisible();
});
