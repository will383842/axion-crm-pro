/**
 * ENV-L5B (écran) — démo : messages retenus à cause de leurs liens, autorisation au clavier avec confirmation forte,
 * trace, droit manquant, accessibilité et téléphone. Aucun envoi.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

test.describe('démo — liens retenus (ENV-L5B)', () => {
  test('du bandeau à l’autorisation, au clavier', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
    await page.getByRole('button', { name: 'Voir les liens' }).press('Enter');
    const liste = page.getByRole('list', { name: 'Messages retenus à cause de leurs liens' });
    await expect(liste.getByRole('button', { name: /^Autoriser ces liens/ })).toHaveCount(1);
    await expect(page.getByText(/Une autorisation est sans effet tant que l’hôte n’est pas autorisé/)).toBeVisible();
    await controleAxe(page);

    await liste.getByRole('button', { name: /^Autoriser ces liens/ }).press('Enter');
    const dialogue = page.getByRole('dialog', { name: 'Autoriser ces liens ?' });
    await controleAxe(page);
    await dialogue.getByRole('textbox', { name: /Pourquoi/ }).fill('Lien voulu par le responsable');
    await dialogue.getByRole('button', { name: 'Autoriser ces liens' }).press('Enter');
    await page.getByRole('textbox', { name: /Code de l’application/ }).fill('123456');
    await page.getByRole('button', { name: 'Confirmer' }).press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(liste.getByText('Autorisés', { exact: true })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Autorisations passées' })).toContainText('Lien voulu par le responsable');
    await expect(page.getByRole('heading', { name: 'Messages retenus à cause de leurs liens' })).toBeFocused();
  });

  test('sans le droit : aucun bouton', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-02', { offre: 'envoi' });
    await page.getByRole('tab', { name: /^Liens/ }).click();
    await expect(page.getByText(/s’il est aussi opérateur de la plateforme/)).toBeVisible();
    await expect(page.getByRole('button', { name: /^Autoriser/ })).toHaveCount(0);
  });

  test('site suspendu, muet ou pas encore contrôlé : rien à autoriser, et l’écran dit quoi attendre', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-04', { offre: 'envoi' });
    await page.getByRole('tab', { name: /^Liens/ }).click();
    const liste = page.getByRole('list', { name: 'Messages retenus à cause de leurs liens' });
    await expect(liste.getByText(/Départs suspendus/)).toBeVisible();
    await expect(liste.getByText(/repartiront seuls/)).toHaveCount(2);
    await expect(liste.getByText(/ne repartiront pas seuls.*il faudra encore autoriser/)).toHaveCount(1);
    await expect(page.getByRole('button', { name: /^Autoriser/ })).toHaveCount(0);
    await controleAxe(page);
  });

  test('téléphone à 360 px : page et fenêtre', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
    await page.getByRole('tab', { name: /^Liens/ }).click();
    await expect(page.getByRole('list', { name: 'Autorisations passées' })).toBeVisible();
    await passage360(page);
    await page.getByRole('button', { name: /^Autoriser ces liens/ }).click();
    const dialogue = page.getByRole('dialog', { name: 'Autoriser ces liens ?' });
    await expect(dialogue.getByRole('button', { name: 'Autoriser ces liens' })).toBeInViewport();
    await passage360(page);
  });
});
