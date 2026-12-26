/**
 * Recette par l'écran (26/12), au téléphone : titres entiers (G1), titre de la barre du haut lisible ou masqué (G2),
 * aucune page qui défile de côté (G3).
 */
import { test, expect, type Page } from '@playwright/test';
import { ouvrirDemo } from './outils';

const PAGES = [
  '/', '/companies', '/contacts', '/users', '/audit-logs', '/prospects-apporteurs',
  '/envoi/campagnes/messages', '/envoi/campagnes/destinataires', '/envoi/domaines', '/envoi/sante',
];

/** Chaque mot du titre tient sur une ligne, et le titre n'est ni rogné ni recouvert par les actions. */
async function mesurer(page: Page) {
  return page.evaluate(() => {
    const titre = document.querySelector<HTMLElement>('main h1')!;
    const coupes: string[] = [];
    const noeuds = document.createTreeWalker(titre, NodeFilter.SHOW_TEXT);
    for (let n = noeuds.nextNode(); n; n = noeuds.nextNode()) {
      for (const mot of (n.textContent ?? '').matchAll(/[^\s'’-]+/g)) {
        const plage = document.createRange();
        plage.setStart(n, mot.index);
        plage.setEnd(n, mot.index + mot[0].length);
        if (plage.getClientRects().length > 1) coupes.push(mot[0]);
      }
    }
    const barre = document.querySelector<HTMLElement>('[data-titre-page]')!;
    return {
      coupes,
      depasse: titre.scrollWidth - titre.clientWidth,
      debordement: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      barreLisible: getComputedStyle(barre).visibility === 'hidden' || barre.clientWidth >= 80,
    };
  });
}

for (const largeur of [390, 430]) {
  test(`téléphone ${largeur} px : titres entiers, barre lisible, aucun défilement de côté`, async ({ page }) => {
    test.setTimeout(120_000);
    await page.setViewportSize({ width: largeur, height: 844 });
    for (const chemin of PAGES) {
      await ouvrirDemo(page, chemin);
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('[aria-busy="true"]')).toHaveCount(0);
      if (chemin === '/envoi/sante') await expect(page.getByRole('table').first()).toBeVisible();
      expect.soft(await mesurer(page), chemin).toEqual({ coupes: [], depasse: 0, debordement: 0, barreLisible: true });
    }
  });
}
