/**
 * DM1-ENT — Entreprises et fiche entreprise en démo.
 * Tâche T1 : « Boulangerie des Tilleuls », poser l'étiquette
 * `salon-artisans-2026`, exporter la sélection, en moins de 3 minutes.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

test.describe('entreprises en démo', () => {
  test('T1 : cocher des fiches, poser l’étiquette, exporter la sélection (moins de 3 min)', async ({ page }) => {
    const debut = Date.now();
    await ouvrirDemo(page, '/companies');
    await expect(page.getByRole('main').getByRole('link', { name: 'Boulangerie des Tilleuls' })).toBeVisible();

    await page.getByRole('checkbox', { name: 'Sélectionner Boulangerie des Tilleuls' }).check();
    await page.getByRole('checkbox', { name: 'Sélectionner Atelier Bois & Forme' }).check();
    await expect(page.getByText('2 sélectionnées')).toBeVisible();

    await page.getByRole('combobox', { name: 'Étiquette à poser ou retirer' }).fill('salon');
    await page.getByRole('option', { name: 'Salon des artisans 2026' }).click();
    await page.getByRole('button', { name: 'Poser l’étiquette' }).click();
    await expect(page.getByRole('status').filter({ hasText: /fiche\(s\) modifiée\(s\)/ })).toBeVisible();

    // La sélection est vidée par l'action de masse : on la refait pour l'export.
    await page.getByRole('checkbox', { name: 'Sélectionner Boulangerie des Tilleuls' }).check();
    await page.getByRole('checkbox', { name: 'Sélectionner Atelier Bois & Forme' }).check();
    const telechargement = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Exporter la sélection' }).click();
    const fichier = await telechargement;
    expect(fichier.suggestedFilename()).toBe('entreprises-selection-2.csv');
    expect(Date.now() - debut).toBeLessThan(3 * 60_000);
  });

  test('un nom de deux lettres se cherche au début d’un mot ; une seule lettre, ou deux lettres parmi plusieurs noms : refus expliqué', async ({ page }) => {
    const principal = page.getByRole('main');
    await ouvrirDemo(page, '/companies?search=ti');
    await expect(principal.getByRole('link', { name: 'Boulangerie des Tilleuls' })).toBeVisible();
    await expect(principal.getByRole('link', { name: 'Atelier Bois & Forme' })).toHaveCount(0);

    await ouvrirDemo(page, '/companies?search=t');
    await expect(principal.getByText(/^Tapez au moins 2 lettres ou chiffres qui se suivent/)).toBeVisible();
    await expect(principal.getByText('Aucune entreprise')).toHaveCount(0);

    await ouvrirDemo(page, '/companies?search=ti,boulangerie');
    await expect(principal.getByText(/^« ti » est trop court : quand vous cherchez plusieurs noms/)).toBeVisible();
  });

  test('une vue enregistrée survit au rechargement', async ({ page }) => {
    await ouvrirDemo(page, '/companies?priority=haute');
    await page.getByRole('button', { name: 'Enregistrer cette vue' }).click();
    await page.getByRole('textbox', { name: 'Nom de la vue' }).fill('Priorité haute du mois');
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.getByText('Vue « Priorité haute du mois » enregistrée.')).toBeVisible();
    await page.reload();
    await expect(page.getByRole('combobox', { name: 'Vues enregistrées' }).locator('option', { hasText: 'Priorité haute du mois' })).toHaveCount(1);
  });

  test('la fiche montre le suivi, les liens et les envois d’Envoi', async ({ page }) => {
    await ouvrirDemo(page, '/companies/1', { offre: 'les-deux' });
    await expect(page.getByRole('heading', { level: 1, name: 'Boulangerie des Tilleuls' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Envois reçus' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Liens entre entreprises' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Ajouter à une campagne' })).toBeVisible();
    await controleAxe(page);
  });

  test('« CRM seul » : la fiche ne parle pas d’Envoi', async ({ page }) => {
    await ouvrirDemo(page, '/companies/1', { offre: 'crm' });
    await expect(page.getByRole('heading', { level: 1, name: 'Boulangerie des Tilleuls' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Envois reçus' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Ajouter à une campagne' })).toHaveCount(0);
  });

  test('états de la liste : vide et erreur (chargement et plein couverts par les autres tests)', async ({ page }) => {
    await ouvrirDemo(page, '/companies', { etat: 'vide' });
    await expect(page.getByRole('heading', { name: 'Aucune entreprise' })).toBeVisible();
    await ouvrirDemo(page, '/companies', { etat: 'erreur' });
    await expect(page.getByText(/momentanément indisponible|n’a pas pu|Réessayer/).first()).toBeVisible();
  });

  test('accessibilité et téléphone', async ({ page }) => {
    await ouvrirDemo(page, '/companies');
    await expect(page.getByRole('main').getByRole('link', { name: 'Boulangerie des Tilleuls' })).toBeVisible();
    await controleAxe(page);
    await passage360(page);
    await ouvrirDemo(page, '/companies/1');
    await expect(page.getByRole('heading', { level: 1, name: 'Boulangerie des Tilleuls' })).toBeVisible();
    await passage360(page);
  });

  // Captures de la PR (1440 et 360 px), déposées en artefact par `demo.yml`.
  test('captures 1440 et 360 px : liste et fiche', async ({ page }) => {
    for (const [nom, chemin] of [['entreprises', '/companies'], ['entreprise', '/companies/1']] as const) {
      for (const largeur of [1440, 360]) {
        await page.setViewportSize({ width: largeur, height: largeur === 1440 ? 900 : 780 });
        await ouvrirDemo(page, chemin);
        await expect(
          nom === 'entreprises'
            ? page.getByRole('main').getByRole('link', { name: 'Boulangerie des Tilleuls' })
            : page.getByRole('heading', { level: 1, name: 'Boulangerie des Tilleuls' }),
        ).toBeVisible();
        await page.waitForLoadState('networkidle');
        await page.screenshot({ path: `captures-demo/dm1-ent-${nom}-${largeur}.png`, fullPage: true });
      }
    }
  });
});
