/**
 * Recette CRM — mise en page réelle (un test jsdom ne mesure rien).
 */
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';
import { ouvrirDemo } from './outils';

test.describe('Recette CRM', () => {
  test('kanban : à 1440 px, la première colonne a la même largeur que les autres', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await ouvrirDemo(page, '/affaires', { offre: 'les-deux' });
    const largeur = async (nom: RegExp) => (await page.getByRole('region', { name: nom }).boundingBox())?.width ?? 0;
    await expect(page.getByRole('region', { name: /^Devis/ })).toBeVisible();
    expect(await largeur(/^À contacter/)).toBeCloseTo(await largeur(/^Devis/), 0);
  });
});

/** R3, R4, R5 — contraste AA, listes bien formées, zones défilantes atteignables au clavier. */
const REGLES = ['color-contrast', 'definition-list', 'dlitem', 'list', 'listitem', 'scrollable-region-focusable'];
/** [écran, préfixe du lien de fiche à suivre depuis cet écran]. */
const ECRANS: Array<[string, string?]> = [
  ['/console/lettre-et-guide', '/console/lettre-et-guide/'], ['/audiences', '/audiences/'], ['/audiences/new'], ['/tags'], ['/medias'],
  ['/companies', '/companies/'], ['/collectes'], ['/collectes/new'], ['/llm/router'], ['/llm/rotations'],
];
for (const [taille, width, height] of [['ordinateur', 1440, 900], ['téléphone', 390, 844]] as const) {
  for (const [ecran, fiche] of ECRANS) {
    test(`accessibilité, ${taille} : ${fiche ? `fiche de ${ecran}` : ecran}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await ouvrirDemo(page, ecran, { offre: 'les-deux' });
      if (fiche !== undefined) await page.locator(`main a[href^="${fiche}"]:not([href$="/new"])`).first().click();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('[aria-busy="true"], [role="status"][aria-label^="Chargement"]')).toHaveCount(0);
      await page.waitForLoadState('networkidle');
      const { violations } = await new AxeBuilder({ page }).withRules(REGLES).analyze();
      expect(violations.flatMap((v) => v.nodes.map((n) => `${v.id} : ${n.html}`))).toEqual([]);
    });
  }
}
