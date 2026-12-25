/** Recette par l'écran, section 6 (U2, U3, m2, m5) : un essai par écran corrigé, à 1440 et 390 px. Jouée par `demo.yml`. */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

for (const largeur of [1440, 390]) {
  test.describe(`suivi réel (${largeur} px)`, () => {
    test.use({ viewport: { width: largeur, height: 844 } });
    test.afterEach(async ({ page }) => {
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    });

    test('Destinataires : les filtres annoncent ce que la liste montre', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
      await page.getByRole('tab', { name: /^Destinataires/ }).click();
      const filtre = page.getByRole('button', { name: /^Refusés · \d+$/ });
      const n = Number((await filtre.innerText()).split('·')[1]);
      await filtre.click();
      await expect(page.getByRole('table', { name: 'Destinataires' }).getByRole('row').filter({ hasText: '@' })).toHaveCount(n);
      await expect(page.getByRole('row', { name: /Yves Roche.*Adresse invalide/ })).toBeVisible();
      await controleAxe(page);
    });

    test('Chercher un envoi : les messages partis y sont', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
      await page.getByRole('tab', { name: /^Destinataires/ }).click();
      await page.getByRole('button', { name: /^Partis/ }).click();
      const adresse = (await page.getByRole('table', { name: 'Destinataires' }).getByText(/^\S+@\S+$/).first().innerText()).trim();
      await ouvrirDemo(page, '/envoi/sante/chercher', { offre: 'envoi' });
      await page.getByRole('searchbox', { name: 'Adresse e-mail' }).fill(adresse);
      await page.getByRole('button', { name: 'Chercher', exact: true }).click();
      await expect(page.getByRole('row', { name: /@.*Message parti : campagne/ }).first()).toBeVisible();
      await controleAxe(page);
    });

    test('Mettre en pause : un double clic laisse la fenêtre ouverte, rien n’est fermé en silence', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
      await page.getByRole('button', { name: 'Mettre en pause', exact: true }).dblclick({ delay: 30 });
      const fenetre = page.getByRole('dialog', { name: 'Mettre en pause ?' });
      await expect(fenetre).toBeVisible();
      await page.waitForTimeout(400); // le second clic a fini de produire ses effets
      await expect(fenetre).toBeVisible();
      await fenetre.getByRole('button', { name: 'Mettre en pause' }).click();
      await expect(page.getByRole('button', { name: 'Reprendre', exact: true })).toBeVisible();
    });

    test('Connexion au CRM : le test rend un résultat ; un domaine sans étape prévue n’est pas dit « au plus strict »', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/reglages/connexion-crm', { offre: 'envoi' });
      await page.getByRole('button', { name: 'Tester la connexion' }).click();
      await expect(page.getByText(/^Test réussi : le CRM répond, .* contacts lus\.$/)).toBeVisible();
      await controleAxe(page);
      await ouvrirDemo(page, '/envoi/domaines/dom-d', { offre: 'envoi' });
      await expect(page.getByText('Elle peut être durcie ; aucune étape n’est prévue.')).toBeVisible();
      await expect(page.getByText(/la plus stricte atteinte/)).toHaveCount(0);
    });
  });
}
