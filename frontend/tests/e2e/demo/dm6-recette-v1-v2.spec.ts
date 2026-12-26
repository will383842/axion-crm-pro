/** Recette V1-V2 par l'écran : ce qui a été prouvé contre la vraie pile, gardé ici en CI (faux serveur de la démo). */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

for (const largeur of [390, 1440]) {
  test.describe(`recette V1-V2, ${largeur} px`, () => {
    test.use({ viewport: { width: largeur, height: 900 } });

    test('collecte : sans nom ni zone, l’assistant n’avance pas', async ({ page }) => {
      await ouvrirDemo(page, '/collectes/new', { offre: 'les-deux' });
      const continuer = page.getByRole('button', { name: 'Continuer' });
      await expect(continuer).toBeDisabled();
      await page.locator('main').getByRole('textbox').first().fill('Collecte fictive');
      await continuer.click();
      await expect(page.getByRole('heading', { name: 'Zones cibles' })).toBeVisible();
      await expect(continuer).toBeDisabled();
      await page.getByRole('button', { name: '75 Paris' }).click();
      await expect(continuer).toBeEnabled();
    });

    test('demandes RGPD : renoncer ne traite rien, traiter change le statut', async ({ page }) => {
      await ouvrirDemo(page, '/rgpd/requests', { offre: 'les-deux' });
      const traiter = page.locator('main').getByRole('button', { name: 'Traiter' });
      await expect(traiter.first()).toBeVisible();
      const avant = await traiter.count();
      await traiter.first().click();
      await page.getByRole('dialog').getByRole('button', { name: 'Annuler' }).click();
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await expect(traiter).toHaveCount(avant);
      await traiter.first().click();
      await page.getByRole('dialog').getByRole('textbox').fill('Note fictive');
      await page.getByRole('dialog').getByRole('button', { name: 'Marquer comme traitée' }).click();
      await expect(traiter).toHaveCount(avant - 1);
    });
  });
}
