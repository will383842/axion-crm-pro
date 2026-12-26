/** B2 — fiche d'un site de collecte : essai lancé au clavier, site remis en pause, 390 px. Démo, données fictives. */
import { expect, test } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

test('essai au clavier, résultat affiché, pause du site ; « Actif » n’allume rien ; 390 px sans débordement', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await ouvrirDemo(page, '/collecte/sites/site-1', { offre: 'crm' });
  const activation = page.getByRole('group', { name: 'Activation du site' });
  await expect(activation).toContainText('« Actif » n’allume rien');
  await expect(activation).toContainText('L’interrupteur général est fermé sur le serveur');

  await page.getByRole('tab', { name: 'Essai' }).focus();
  await page.keyboard.press('Enter');
  const essai = page.getByRole('button', { name: 'Lancer un essai' });
  await expect(essai).toBeEnabled();
  await essai.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByText(/Dernier essai, le .*version 2/)).toContainText('Réussi · 5 fiches lues');
  await controleAxe(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

  await activation.getByRole('button', { name: 'Mettre le site en pause' }).press('Enter');
  await expect(activation.getByRole('button', { name: 'Rendre le site actif' })).toBeDisabled();
  await expect(activation).toContainText('Ce site ne peut pas encore devenir actif : la collecte réelle est fermée.');
});
