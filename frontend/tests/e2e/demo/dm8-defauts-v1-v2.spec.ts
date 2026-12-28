/** Défauts de la recette V1-V2 du 26/12, rejoués sur la démo à 390 et 1440 px. Données inventées, aucun envoi, aucun site lu. */
import { expect, test, type Page } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

const sansDebord = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

for (const width of [390, 1440]) {
  test.describe(`${width} px`, () => {
    test.use({ viewport: { width, height: 844 } });

    test('n1 : analyse ouverte et comprise, « Créer avec Claude » fermé avec sa raison', async ({ page }) => {
      await ouvrirDemo(page, '/collecte/sites', { offre: 'crm' });
      await page.getByRole('button', { name: 'Ajouter un site' }).click();
      const d = page.getByRole('dialog');
      await d.getByLabel('Nom de domaine').fill('nouveau-site.test');
      await d.getByRole('button', { name: 'Ajouter le site' }).press('Enter');
      const analyser = d.getByRole('button', { name: 'Analyser le site' });
      await expect(analyser).toBeEnabled();
      await analyser.dblclick();
      await expect(d.getByText(/Analyse terminée : 4 pages lues, 3 liens de téléphone et 0 lien d’e-mail trouvés/)).toBeVisible();
      await expect(d.getByRole('button', { name: 'Créer avec Claude' })).toBeDisabled();
      await expect(d.getByText('« Créer avec Claude » est fermé : la création avec Claude est éteinte.')).toBeVisible();
      await sansDebord(page);
      await controleAxe(page);
    });

    test('n2, n4 : un passage finit sans recharger ; double clic sur « Arrêter » sans erreur', async ({ page }) => {
      await ouvrirDemo(page, '/collecte/sites/site-2', { offre: 'crm' });
      await page.getByRole('tab', { name: 'Passages' }).click();
      const ligne = page.getByTestId('passage-pas-court');
      await expect(ligne).toContainText('En cours');
      await expect(ligne).toContainText('Réussi', { timeout: 10_000 });

      await ouvrirDemo(page, '/collecte/sites/site-3', { offre: 'crm' });
      await page.getByRole('tab', { name: 'Passages' }).click();
      await page.getByRole('button', { name: /^Arrêter/ }).dblclick();
      await expect(page.getByText(/Passage arrêté\. La page en cours se termine/)).toBeVisible();
      await expect(page.getByTestId('passage-pas-long')).toContainText('Arrêté à la main');
      await expect(page.getByRole('main').getByRole('alert')).toHaveCount(0);
      await sansDebord(page);
      await controleAxe(page);
    });

    test('n11 : jours de lecture au clavier ; n12 : versions en mots simples', async ({ page }) => {
      await ouvrirDemo(page, '/collecte/sites/site-1', { offre: 'crm' });
      await page.getByRole('tab', { name: 'Réglages' }).click();
      const samedi = page.getByRole('group', { name: 'Jours de lecture' }).getByLabel('Samedi');
      await expect(samedi).toBeEnabled();
      await samedi.press('Space');
      await page.getByRole('button', { name: 'Enregistrer' }).press('Enter');
      await expect(page.getByText('Réglages enregistrés.')).toBeVisible();
      await expect(samedi).toBeChecked();
      await sansDebord(page);
      await controleAxe(page);
      await page.getByRole('tab', { name: 'Versions' }).click();
      await expect(page.getByRole('row').nth(1)).toContainText('Actuelle');
      await expect(page.getByRole('row').nth(2)).toContainText('Ancienne');
    });

    test('n6 : adresse inconnue, le dossier est dit vide', async ({ page }) => {
      await ouvrirDemo(page, '/rgpd/requests', { offre: 'les-deux' });
      await page.getByRole('button', { name: 'Nouvelle requête' }).click();
      const saisie = page.getByRole('dialog');
      await saisie.getByRole('combobox').selectOption('access');
      await saisie.getByRole('textbox').first().fill('personne-inconnue@example.test');
      await saisie.getByRole('button', { name: 'Créer' }).click();
      await page.getByRole('row', { name: /personne-inconnue@example\.test/ }).getByRole('button', { name: 'Traiter' }).click();
      await page.getByRole('button', { name: 'Marquer comme traitée' }).click();
      const d = page.getByRole('dialog', { name: 'Aucune donnée trouvée' });
      await expect(d.getByText(/ne connaît rien de cette adresse/)).toBeVisible();
      await sansDebord(page);
      await controleAxe(page);
    });

    test('n7 : département inexistant refusé et nommé', async ({ page }) => {
      await ouvrirDemo(page, '/audiences/new', { offre: 'crm' });
      await page.getByRole('radio', { name: /Des apporteurs/ }).check();
      const carte = page.getByTestId('segment-apporteurs');
      await carte.getByRole('button', { name: /Ajouter un critère apporteur/ }).click();
      await carte.getByLabel('Ajouter un critère').selectOption('departement');
      await carte.getByRole('textbox', { name: /Département/ }).fill('99Z');
      await expect(carte.getByText('Département inconnu : 99Z. Exemples : 38, 2A, 971.')).toBeVisible();
      await carte.getByRole('textbox', { name: /Département/ }).fill('38');
      await expect(carte.getByText(/apporteur\(s\) au contrat/)).toBeVisible();
      await sansDebord(page);
    });

    test('n10 : lien de connexion, rien ne part et l’écran le dit', async ({ page }) => {
      await ouvrirDemo(page, '/magic-link', { connecte: false });
      await page.getByRole('textbox').fill('personne@example.test');
      await page.getByRole('button', { name: 'Envoyer le lien' }).press('Enter');
      await expect(page.getByText(/n’envoie aucun courriel pour l’instant : aucun lien n’est parti/)).toBeVisible();
      await expect(page.getByText(/Lien envoyé/)).toHaveCount(0);
      await sansDebord(page);
      await controleAxe(page);
    });
  });
}
