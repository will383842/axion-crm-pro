/**
 * Recette U1 : les champs insérés par les boutons sont ceux de l'envoi, l'aperçu les remplit, un champ mal écrit est refusé avec sa
 * correction. Ordinateur et téléphone 390 px. Démo : rien ne part.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

for (const [nom, width, height] of [['ordinateur', 1440, 900], ['téléphone', 390, 844]] as const) {
  test(`U1 (${nom}) : écrire avec les boutons, au clavier, puis corriger un champ mal écrit`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await ouvrirDemo(page, '/envoi/campagnes/messages/nouveau');
    const texte = page.getByRole('textbox', { name: 'Texte' });
    await expect(texte).toHaveValue(/^Bonjour \{\{prenom\|Madame, Monsieur\}\},/);
    await page.getByRole('textbox', { name: 'Objet' }).fill('Une question');
    await texte.fill('Bonjour ');
    await page.getByRole('button', { name: 'Insérer le champ Prénom' }).press('Enter');
    await page.keyboard.type(', un mot pour ');
    await page.getByRole('button', { name: 'Insérer le champ Entreprise' }).press('Enter');
    await expect(texte).toHaveValue('Bonjour {{prenom|Madame, Monsieur}}, un mot pour {{organisation|votre entreprise}}');
    const apercu = page.getByTestId('apercu-mail');
    await expect(apercu).toContainText('Bonjour Paul, un mot pour Boulangerie des Tilleuls');
    await page.getByLabel('Voir pour').selectOption({ label: 'Sans prénom (valeur de repli)' });
    await expect(apercu).toContainText('Bonjour Madame, Monsieur, un mot pour Imprimerie du Lac');

    await texte.fill('Bonjour {prénom}');
    await expect(apercu).toContainText('Ce message ne peut pas partir.');
    await page.getByRole('button', { name: 'Enregistrer la version' }).click();
    await expect(page.getByRole('alert').filter({ hasText: 'Écrivez {{prenom|Madame, Monsieur}} à la place.' }).first()).toBeVisible();
    await controleAxe(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

    await texte.fill('Bonjour {{prenom|Madame, Monsieur}}');
    await page.getByRole('button', { name: 'Enregistrer la version' }).click();
    await expect(page.getByText(/Version 1 enregistrée/)).toBeVisible();
  });
}
