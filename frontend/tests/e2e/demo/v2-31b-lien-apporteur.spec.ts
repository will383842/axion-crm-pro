/**
 * V2-31b — « Voir dans le CRM Pro » : du lien de la console du site à la fiche de l'apporteur. Ordinateur et téléphone. Données fictives.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

const LIEN = '/reseau/lien/00000000-0000-4000-8000-000000000001';
const INCONNU = '/reseau/lien/00000000-0000-4000-8000-0000000000ff';

for (const [appareil, viewport] of [['ordinateur', { width: 1280, height: 800 }], ['téléphone', { width: 390, height: 844 }]] as const) {
  test.describe(`lien vers un apporteur (${appareil})`, () => {
    test.use({ viewport });

    test('connecté : la fiche s’ouvre, « Précédent » ne revient pas sur le lien', async ({ page }) => {
      await ouvrirDemo(page, '/compte', { offre: 'les-deux' });
      await ouvrirDemo(page, LIEN, { offre: 'les-deux' });
      await expect(page.getByRole('heading', { level: 1, name: 'Apporteur APP-DEMO-001' })).toBeVisible();
      await expect(page).toHaveURL(/\/apporteurs\/ap-1$/);
      await controleAxe(page);
      await page.goBack();
      await expect(page).toHaveURL(/\/compte/);
    });

    test('non connecté : connexion, code, puis la fiche', async ({ page }) => {
      await page.goto(`${LIEN}?demo-scenarios=non&demo-offre=les-deux`);
      await expect(page).toHaveURL(/\/login$/, { timeout: 15_000 });
      const code = (await page.getByRole('region', { name: 'Démonstration' }).getByTestId('code-demo').innerText()).trim();
      await page.getByRole('textbox', { name: 'Adresse e-mail' }).fill('demo@example.test');
      await page.getByRole('textbox', { name: 'Mot de passe' }).fill('demo');
      await page.getByRole('button', { name: 'Se connecter' }).click();
      await page.getByRole('textbox', { name: 'Code à 6 chiffres' }).fill(code);
      await page.getByRole('button', { name: 'Vérifier' }).click();
      await expect(page).toHaveURL(/\/apporteurs\/ap-1$/, { timeout: 15_000 });
    });

    test('inconnu : page simple, accessible, et la liste au clavier', async ({ page }) => {
      await ouvrirDemo(page, INCONNU, { offre: 'les-deux' });
      await expect(page.getByRole('heading', { level: 1, name: 'Cet apporteur n’est pas encore dans le CRM' })).toBeVisible();
      await controleAxe(page);
      await passage360(page);
      await page.getByRole('link', { name: 'Voir la liste des apporteurs' }).focus();
      await page.keyboard.press('Enter');
      await expect(page).toHaveURL(/\/apporteurs$/);
    });

    test('panne : le dit et propose de réessayer', async ({ page }) => {
      await ouvrirDemo(page, LIEN, { offre: 'les-deux', etat: 'erreur' });
      await expect(page.getByRole('main').getByRole('alert')).toContainText('Le serveur est en panne');
      await expect(page.getByRole('main').getByRole('button', { name: 'Réessayer' })).toBeVisible();
      await controleAxe(page);
    });
  });
}
