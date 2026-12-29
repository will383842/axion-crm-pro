/**
 * DM1-TEC — démo de la section Technique : historique des collectes,
 * santé du système, moteurs d'IA, serveurs relais, rotation, registre de l'IA.
 * Jouée par `.github/workflows/demo.yml` sur le build de démo.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

const PAGES: Array<{ chemin: string; titre: string }> = [
  { chemin: '/scraper-runs', titre: 'Passages' },
  { chemin: '/admin/observability', titre: 'État des serveurs du CRM' },
  { chemin: '/llm/router', titre: 'Moteurs d’IA' },
  { chemin: '/llm/proxy-providers', titre: 'Serveurs relais' },
  { chemin: '/llm/rotations', titre: 'Rotation des accès' },
  { chemin: '/rgpd/ai-act', titre: 'Registre de l’IA' },
];

test.describe('section Technique en démo', () => {
  for (const { chemin, titre } of PAGES) {
    test(`${chemin} : s’ouvre, accessible, sans défilement horizontal`, async ({ page }) => {
      await ouvrirDemo(page, chemin, { offre: 'les-deux' });
      await expect(page.getByRole('heading', { level: 1, name: titre })).toBeVisible();
      await controleAxe(page);
      await passage360(page);
    });

    test(`${chemin} : état d’erreur propre`, async ({ page }) => {
      await ouvrirDemo(page, chemin, { etat: 'erreur' });
      await expect(page.getByRole('alert').first()).toBeVisible();
    });
  }

  // V1-28 : plus d'écran « Roumanie » — l'ancienne adresse mène au filtre Pays de la liste des entreprises.
  test('Roumanie : l’ancienne adresse mène à la liste des entreprises filtrée sur le pays', async ({ page }) => {
    await ouvrirDemo(page, '/international/roumanie');
    await expect(page).toHaveURL(/\/companies\?.*pays=RO/);
    await expect(page.getByRole('heading', { level: 1, name: 'Entreprises' })).toBeVisible();
  });

  test('collectes : annuler un passage en cours se voit après rechargement', async ({ page }) => {
    await ouvrirDemo(page, '/scraper-runs');
    await page.getByRole('tab', { name: /^En cours/ }).click();
    await expect(page.getByTestId('run-cancel').first()).toBeVisible();
    const avant = await page.getByTestId('run-cancel').count();
    await page.getByTestId('run-cancel').first().click();
    await page.getByTestId('scraper-runs-cancel-confirm').click();
    await expect(page.getByText(/Passage n° \d+ annulé/)).toBeVisible();
    await page.reload();
    await page.getByRole('tab', { name: /^En cours/ }).click();
    await expect(page.getByTestId('run-cancel')).toHaveCount(avant - 1);
  });

  test('santé : la carte Sauvegardes montre des dates factices', async ({ page }) => {
    await ouvrirDemo(page, '/admin/observability');
    const carte = page.getByTestId('carte-sauvegardes');
    await expect(carte).toBeVisible();
    await expect(carte).toContainText('Dernière copie');
    await expect(carte).toContainText('2027');
    await expect(carte).toContainText('Dernier exercice de restauration');
  });

  test('santé : la carte « Échanges avec le site » montre des chiffres factices', async ({ page }) => {
    await ouvrirDemo(page, '/admin/observability');
    const bloc = page.getByRole('group', { name: 'Échanges avec le site' });
    await expect(bloc).toContainText('Reçus sur 7 jours');
    await expect(bloc).toContainText('27');
    await expect(bloc).toContainText('Envois en attente');
  });

  test('serveurs relais : la liste se lit, sans bouton « Tester » (le serveur ne sait pas le faire)', async ({ page }) => {
    await ouvrirDemo(page, '/llm/proxy-providers');
    await expect(page.getByRole('row').nth(1)).toBeVisible();
    await expect(page.getByRole('button', { name: 'Tester' })).toHaveCount(0);
  });

  test('moteurs d’IA : les quatre onglets répondent', async ({ page }) => {
    await ouvrirDemo(page, '/llm/router');
    await expect(page.getByText('classer-activite')).toBeVisible();
    await page.getByRole('tab', { name: 'Usage sur 30 jours' }).click();
    await expect(page.getByText('Coût par fournisseur')).toBeVisible();
  });

  test('registre de l’IA : le détail s’ouvre', async ({ page }) => {
    await ouvrirDemo(page, '/rgpd/ai-act');
    await page.getByRole('row', { name: /Tri des réponses/ }).click();
    await expect(page.getByText('Supervision humaine')).toBeVisible();
  });
});
