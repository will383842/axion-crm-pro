/**
 * Recette administration — contraste des textes secondaires (axe `color-contrast`).
 */
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

for (const [adresse, titre] of [
  ['/users', 'Utilisateurs'],
  ['/admin/observability', 'État des serveurs du CRM'],
  ['/page-inexistante', 'Page introuvable'],
] as const) {
  test(`contraste suffisant : ${adresse}`, async ({ page }) => {
    await ouvrirDemo(page, adresse);
    await expect(page.getByRole('heading', { level: 1, name: titre })).toBeVisible();
    await page.waitForLoadState('networkidle');
    const resultat = await new AxeBuilder({ page }).withRules(['color-contrast']).analyze();
    expect(resultat.violations.flatMap((v) => v.nodes.map((n) => n.html))).toEqual([]);
  });
}
