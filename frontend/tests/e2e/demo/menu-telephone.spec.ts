/**
 * V1-29 — menu du TÉLÉPHONE, sur le build de démo (aucune infrastructure de plus : même suite que les autres).
 * Fenêtre de 390 × 844 px, écran tactile : bouton « Menu », tiroir « Menu », liens d'au moins 44 px, recherche.
 */
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

test.describe('V1-29 — menu du téléphone', () => {
  test('bouton « Menu » (icône + mot), tiroir « Menu », liens de 44 px au moins, « Fermer le menu »', async ({ page }) => {
    await ouvrirDemo(page, '/');
    const bouton = page.getByRole('button', { name: 'Menu', exact: true });
    await expect(bouton).toBeVisible();
    expect((await bouton.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(44);

    await bouton.click();
    const tiroir = page.getByRole('dialog');
    await expect(tiroir.getByRole('heading', { name: 'Menu', exact: true })).toBeVisible();

    // Menu à deux niveaux (CRM2-01) : les entrées sont dans le panneau de la rubrique, qu'on ouvre d'abord.
    // Les droits arrivent de /auth/me : tant qu'ils manquent, le menu n'affiche que l'essentiel.
    await tiroir.getByRole('button', { name: 'Ma base', exact: true }).click();
    await expect(tiroir.getByRole('link', { name: 'Entreprises', exact: true })).toBeVisible();
    const liens = tiroir.locator('nav a:visible');
    const n = await liens.count();
    expect(n).toBeGreaterThan(3);
    for (let i = 0; i < n; i++) {
      const boite = await liens.nth(i).boundingBox();
      expect(boite?.height ?? 0, `lien ${i} « ${await liens.nth(i).innerText()} » trop petit`).toBeGreaterThanOrEqual(43.5);
    }

    await tiroir.getByRole('button', { name: 'Fermer le menu' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
  });

  test('aucune indication de raccourci clavier sur téléphone', async ({ page }) => {
    await ouvrirDemo(page, '/');
    await expect(page.locator('kbd:visible')).toHaveCount(0);
  });
});

for (const largeur of [390, 360]) {
  test(`L4 — à ${largeur} px, le panneau des notifications tient dans l’écran`, async ({ page }) => {
    await page.setViewportSize({ width: largeur, height: 800 });
    await ouvrirDemo(page, '/collectes');
    await page.getByRole('button', { name: /^Notifications/ }).click();
    const boite = await page.getByRole('dialog', { name: 'Notifications' }).boundingBox();
    expect(boite?.x ?? -1).toBeGreaterThanOrEqual(0);
    expect((boite?.x ?? 0) + (boite?.width ?? 999)).toBeLessThanOrEqual(largeur);
  });
}
