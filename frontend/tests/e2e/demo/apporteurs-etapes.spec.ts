/** Apporteurs par étape : deux groupes, filtre dans l'adresse, liste vide. Ordinateur et téléphone. Données fictives. */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

for (const [appareil, viewport] of [['ordinateur', { width: 1440, height: 900 }], ['téléphone', { width: 390, height: 844 }]] as const) {
  test.describe(`apporteurs (${appareil})`, () => {
    test.use({ viewport });

    test('les huit étapes : deux groupes, puis « sans suite » derrière son filtre', async ({ page }) => {
      await ouvrirDemo(page, '/apporteurs', { offre: 'les-deux' });
      await expect(page.getByRole('heading', { level: 1, name: 'Apporteurs' })).toBeVisible();
      await expect(page.getByRole('region', { name: 'Sous contrat' }).getByRole('row')).toHaveCount(6); // deux tableaux : en cours, terminés
      await expect(page.getByRole('heading', { name: 'Contrats terminés 1' })).toBeVisible();
      await expect(page.getByRole('region', { name: 'Pas encore signé' }).getByRole('row')).toHaveCount(5);
      for (const etape of ['Prospect', 'Rendez-vous pris', 'Contrat envoyé', 'Signé, à contresigner', 'Actif', 'Suspendu', 'Contrat terminé']) {
        await expect(page.getByRole('cell', { name: etape, exact: true }).first()).toBeVisible();
      }
      await controleAxe(page);
      await page.getByRole('button', { name: 'Sans suite (1)' }).click();
      await expect(page.getByRole('link', { name: 'Demo Platane' })).toBeVisible();
      await expect(page).toHaveURL(/etape=sans_suite/);
      await passage360(page);
    });

    test('liste vide : dit pourquoi et quoi faire', async ({ page }) => {
      await ouvrirDemo(page, '/apporteurs', { offre: 'les-deux', etat: 'vide' });
      await expect(page.getByRole('main').getByRole('heading', { name: 'Aucun apporteur' })).toBeVisible();
      await expect(page.getByRole('main')).toContainText('À faire');
      await controleAxe(page);
      await passage360(page);
    });
  });
}
