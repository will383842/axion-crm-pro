/** DM4 — recette V3-V4, flux sans e2e jusqu'ici : taux d'une campagne, réputation, refus par SIREN, tableaux au clavier. Jouée par `demo.yml`. */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

test.describe('recette V3-V4 (démo)', () => {
  test('campagne : la part des refus se lit en %, avec sa limite', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
    const tuile = page.getByTestId('tuile-refus');
    await expect(tuile).toContainText('limite 2 %');
    const [refuses, envoyes] = [Number(await tuile.locator('dd, .tabular-nums').first().innerText()), 168];
    const part = Math.round((refuses / (envoyes + refuses)) * 10_000) / 10_000; // arrondie comme par le serveur
    await expect(tuile).toContainText(`${(part * 100).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} %`);
  });

  test('réputation : un constat saisi s’affiche, au clavier et à 360 px', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/sante/reputation', { offre: 'envoi' });
    const saisie = page.getByRole('form', { name: 'Saisir un constat' });
    await saisie.getByRole('combobox', { name: /^Source/ }).selectOption('google_postmaster');
    await saisie.getByRole('textbox', { name: 'Ressource' }).fill('envoi-demo.example');
    await saisie.getByRole('combobox', { name: 'Niveau constaté' }).selectOption('mauvaise');
    await saisie.getByRole('textbox', { name: /Ce qui a été lu/ }).fill('Constat fictif de recette');
    await saisie.getByRole('button', { name: 'Enregistrer la réputation' }).press('Enter');
    await expect(page.getByRole('row', { name: /envoi-demo\.example.*Mauvaise/ })).toBeVisible();
    await passage360(page);
    const zone = page.getByRole('group', { name: /Constats de réputation/ });
    await zone.focus();
    await page.keyboard.press('End');
    await page.keyboard.press('ArrowRight');
    await expect.poll(() => zone.evaluate((z) => z.scrollLeft)).toBeGreaterThan(0);
    await controleAxe(page);
  });

  test('registre : un SIREN ferme toute l’organisation, et le champ le demande', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
    await page.getByRole('button', { name: /Ajouter au registre/ }).click();
    const fenetre = page.getByRole('dialog');
    await fenetre.getByRole('combobox', { name: 'Portée' }).selectOption('organisation');
    await fenetre.getByRole('textbox', { name: 'SIREN de l’organisation (9 chiffres)' }).fill('910000017');
    await controleAxe(page);
    await fenetre.getByRole('button', { name: 'Inscrire' }).click();
    await expect(fenetre).toHaveCount(0);
    await expect(page.getByRole('row', { name: /910000017.*Toute l’organisation/ })).toBeVisible();
  });
});
