import { test, expect } from '@playwright/test';
import { sain, session } from './outils-ecran';

test.describe('RGPD', () => {
  test('rgpd requests page renders', async ({ page }) => {
    await page.route('**/api/v1/rgpd/requests*', (route) =>
      route.fulfill({ json: { data: [], total: 0 } }),
    );
    await page.goto('/rgpd/requests');
    await expect(page.getByRole('heading', { name: /Demandes RGPD/i })).toBeVisible();
  });

  // Recette V1-V2 : à 360 px, trois filtres sur six sortaient de l'écran, et seules 25 demandes étaient lisibles.
  test('à 360 px : tous les filtres dans l’écran, filtre et page demandés au serveur', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    const appels: string[] = [];
    await page.route('**/api/v1/rgpd/requests*', (route) => {
      appels.push(new URL(route.request().url()).search);
      return route.fulfill({
        json: { data: [{ id: 1, type: 'access', status: 'pending', subject_email: 'demande@example.invalid', requested_at: '2026-12-20T08:00:00Z' }], current_page: 1, last_page: 3, total: 60 },
      });
    });
    await page.goto('/rgpd/requests');
    const filtres = page.getByRole('tablist').getByRole('tab');
    await expect(filtres).toHaveCount(6);
    for (const filtre of await filtres.all()) await expect(filtre).toBeInViewport({ ratio: 1 });

    await page.getByRole('button', { name: 'Page suivante' }).click();
    await expect.poll(() => appels.at(-1)).toContain('page=2');
    await filtres.last().click();
    await expect.poll(() => appels.at(-1)).toBe('?page=1&type=opposition');
  });

  test('effacement du dernier propriétaire, à 360 px : la page dit ce qui est fait et ce qui attend', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await session(page);
    let refuse = false;
    await page.route('**/api/v1/rgpd/requests?*', (route) =>
      route.fulfill({ json: { data: [{ id: 1, type: 'erasure', status: 'pending', subject_email: 'demande@example.invalid', requested_at: '2026-12-20T08:00:00Z', metadata: refuse ? { prospection_arretee_le: '2026-12-25T01:00:00Z' } : {} }], last_page: 1, total: 1 } }),
    );
    await page.route('**/api/v1/rgpd/requests/1/process', (route) => {
      refuse = true;
      return route.fulfill({ status: 422, json: { message: 'La prospection est arrêtée pour cette personne. L’effacement, lui, reste à faire.', prospection_arretee: true } });
    });
    await page.goto('/rgpd/requests');
    await page.getByRole('button', { name: 'Traiter' }).click();
    await page.getByRole('button', { name: 'Marquer comme traitée' }).click();
    await expect(page.getByText('La prospection est arrêtée pour cette personne.')).toBeVisible();
    await expect(page.getByText('L’effacement attend un autre propriétaire.')).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await sain(page);
  });

  test('ai-act register page renders', async ({ page }) => {
    await page.route('**/api/v1/ai-act/register*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
    await page.goto('/rgpd/ai-act');
    await expect(page.getByRole('heading', { name: /Registre de l.IA/i })).toBeVisible();
  });

  test('audit logs page renders', async ({ page }) => {
    await page.route('**/api/v1/audit-logs*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
    await page.goto('/audit-logs');
    await expect(page.getByRole('heading', { name: /Journal des actions/i })).toBeVisible();
  });
});
