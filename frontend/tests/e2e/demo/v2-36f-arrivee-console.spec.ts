/**
 * V2-36f — arrivée depuis le bouton de la console du site : connexion, retour à la page, public choisi, adresse propre.
 * Ordinateur et téléphone. Le réseau fermé (503/404) est couvert par Vitest : la démo n'a pas cet état.
 */
import { test, expect, type Page } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

const PAGE = '/envoi/campagnes/nouvelle';
const ARRIVEE = `${PAGE}?public=apporteurs&origine=console`;

async function verifierArrivee(page: Page): Promise<void> {
  await expect(page.getByRole('button', { name: 'Tous les apporteurs' })).toHaveAttribute('aria-pressed', 'true', { timeout: 15_000 });
  await expect(page.getByTestId('compte-apporteurs')).toContainText('24 apporteur(s) au contrat');
  await expect(page).toHaveURL((url) => `${url.pathname}${url.search}` === ARRIVEE);
}

for (const [appareil, viewport] of [['ordinateur', { width: 1280, height: 800 }], ['téléphone', { width: 390, height: 844 }]] as const) {
  test.describe(`arrivée depuis la console (${appareil})`, () => {
    test.use({ viewport });

    test('non connecté : connexion, code, puis retour à la page, sans rien de personnel dans l’adresse', async ({ page }) => {
      await page.goto(`${ARRIVEE}&nom=Dupont&montant=1500&demo-scenarios=non&demo-offre=les-deux`);
      await expect(page).toHaveURL(/\/login$/, { timeout: 15_000 });
      const code = (await page.getByRole('region', { name: 'Démonstration' }).getByTestId('code-demo').innerText()).trim();
      await page.getByRole('textbox', { name: 'Adresse e-mail' }).fill('demo@example.test');
      await page.getByRole('textbox', { name: 'Mot de passe' }).fill('demo');
      await page.getByRole('button', { name: 'Se connecter' }).click();
      await page.getByRole('textbox', { name: 'Code à 6 chiffres' }).fill(code);
      await page.getByRole('button', { name: 'Vérifier' }).click();
      await verifierArrivee(page);
    });

    test('connecté : public choisi, critères libres, accessible, sans débordement', async ({ page }) => {
      await ouvrirDemo(page, `${ARRIVEE}&apporteur_id=42`, { offre: 'les-deux' });
      await verifierArrivee(page);
      await page.getByRole('button', { name: '+ Ajouter un critère apporteur' }).click();
      await page.getByRole('combobox', { name: 'Ajouter un critère' }).selectOption('departement');
      await page.getByRole('textbox', { name: /Département/ }).fill('38');
      await expect(page.getByTestId('compte-apporteurs')).toContainText('16 apporteur(s)');
      await controleAxe(page);
      await passage360(page);
    });
  });
}

test('les états : vide, erreur, chargement', async ({ page }) => {
  await ouvrirDemo(page, ARRIVEE, { etat: 'vide' });
  await expect(page.getByText(/Aucun apporteur au contrat n’est encore connu/)).toBeVisible();
  await ouvrirDemo(page, ARRIVEE, { etat: 'erreur' });
  await expect(page.getByRole('alert')).toBeVisible();
  await ouvrirDemo(page, ARRIVEE, { etat: 'chargement' });
  await expect(page.getByRole('status', { name: 'Chargement en cours' })).toBeVisible();
});
