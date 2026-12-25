import { test, expect } from '@playwright/test';
import { sain, session } from './outils-ecran';

test.describe('LLM pages', () => {
  test.beforeEach(async ({ page }) => {
    await page.route('**/api/v1/auth/me', (route) =>
      route.fulfill({
        json: { user: { id: 'u1', email: 'a@b.c', name: 'A', current_workspace_id: 'w1', onboarding_tour_completed_at: '2026-01-01T00:00:00Z' }, roles: ['owner'] },
      }),
    );
    await page.route('**/api/v1/llm/use-cases*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
    await page.route('**/api/v1/llm/usage*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
    await page.route('**/api/v1/proxy-providers*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
    await page.route('**/api/v1/rotations*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
  });

  test('LLM router page loads', async ({ page }) => {
    await page.goto('/llm/router');
    await expect(page).toHaveURL(/router/);
  });

  test('LLM proxy providers page loads', async ({ page }) => {
    await page.goto('/llm/proxy-providers');
    await expect(page).toHaveURL(/proxy-providers/);
  });

  test('LLM rotations page loads', async ({ page }) => {
    await page.goto('/llm/rotations');
    await expect(page).toHaveURL(/rotations/);
  });
});

test.describe('Audit logs page', () => {
  test.beforeEach(async ({ page }) => {
    await page.route('**/api/v1/auth/me', (route) =>
      route.fulfill({
        json: { user: { id: 'u1', email: 'a@b.c', name: 'A', current_workspace_id: 'w1', onboarding_tour_completed_at: '2026-01-01T00:00:00Z' }, roles: ['owner'] },
      }),
    );
    await page.route('**/api/v1/audit-logs*', (route) =>
      route.fulfill({ json: { data: [] } }),
    );
  });

  test('audit logs page loads', async ({ page }) => {
    await page.goto('/audit-logs');
    await expect(page).toHaveURL(/audit-logs/);
  });
});

test.describe('Phase 2 pages (stubs)', () => {
  test.beforeEach(async ({ page }) => {
    await page.route('**/api/v1/auth/me', (route) =>
      route.fulfill({
        json: { user: { id: 'u1', email: 'a@b.c', name: 'A', current_workspace_id: 'w1', onboarding_tour_completed_at: '2026-01-01T00:00:00Z' }, roles: ['owner'] },
      }),
    );
  });

  test('campaigns page loads', async ({ page }) => {
    await page.goto('/collectes');
    await expect(page).toHaveURL(/collectes/);
  });

  // 2026-08-23 — §8.2 de `10_NAVIGATION-CIBLE.md`, et MEME RAISONNEMENT QUE
  // POUR `/crm` ET `/analytics` CI-DESSOUS, quatre lignes plus bas : ces deux
  // ecrans bouchons sont SUPPRIMES. `I48-008` les nomme « le seul endroit ou le
  // produit DEPASSE son perimetre » — le lot L7 est explicitement exclu, et un
  // ecran de demonstration donnait le change.
  //
  // Les deux cas qui verifiaient qu'ils « chargeaient » figeaient donc un
  // comportement retire volontairement. On verifie desormais la redirection —
  // et on la verifie sur l'URL D'ARRIVEE, pas sur l'absence d'un texte : un
  // `toHaveCount(0)` passerait aussi bien sur une page blanche ou une erreur.
  // Finitions P2 (2026-10-02) — l'ecran « pas encore livre » ne parle plus du
  // chantier : il renvoie au tableau de bord avec un message court.
  test('/cold-email renvoie au tableau de bord avec « Cette fonction n existe pas encore »', async ({ page }) => {
    await page.goto('/cold-email');
    await expect(page.getByText('Cette fonction n’existe pas encore.')).toBeVisible();
    await expect(page).toHaveURL(/\/$/);
  });

  // Finitions P2 (2026-10-02) — l'ecran « pas encore livre » ne parle plus du
  // chantier : il renvoie au tableau de bord avec un message court.
  test('/linkedin renvoie au tableau de bord avec « Cette fonction n existe pas encore »', async ({ page }) => {
    await page.goto('/linkedin');
    await expect(page.getByText('Cette fonction n’existe pas encore.')).toBeVisible();
    await expect(page).toHaveURL(/\/$/);
  });

  test('/crm mene desormais a /contacts, et non plus au 404 hors gabarit', async ({ page }) => {
    await page.goto('/crm');
    await expect(page).toHaveURL(/\/contacts/);
  });

  // F7 (étape 0) — les écrans bouchons `/crm` et `/analytics` ont été
  // SUPPRIMÉS : leurs noms sont ceux du chantier CRM cible. Les deux cas qui
  // vérifiaient qu'ils « chargeaient » testaient un comportement retiré
  // volontairement. On vérifie désormais l'inverse : ces deux adresses ne
  // servent plus d'écran bouchon, elles tombent sur le 404 applicatif.
  test('/crm ne sert plus d’écran bouchon', async ({ page }) => {
    await page.goto('/crm');
    await expect(page.getByText(/CRM pipeline/i)).toHaveCount(0);
  });

  test('/analytics ne sert plus d’écran bouchon', async ({ page }) => {
    await page.goto('/analytics');
    await expect(page.getByText(/^Analytics$/)).toHaveCount(0);
  });
});

for (const width of [1280, 360]) {
  test.describe(`Moteurs d’IA (D6), ${width} px`, () => {
    test.use({ viewport: { width, height: 740 } });

    test('réglages d’IA communs : la lecture seule est expliquée', async ({ page }) => {
      await session(page);
      const reglage = { id: 1, slug: 'zz_reglage', commun: true, primary_provider: 'mistral', model: 'zz', fallback_chain: [], prompt_version: 1, cost_cap_eur: 5, enabled: true };
      await page.route('**/api/v1/llm/use-cases*', (route) => route.fulfill({ json: { data: [reglage], meta: { communs_modifiables: false } } }));
      await page.goto('/llm/router');
      await expect(page.getByRole('note')).toContainText('seul le propriétaire de l’espace principal peut les modifier');
      await expect(page.getByText('Commun à tous les espaces')).toBeVisible();
      await sain(page);
    });
  });
}
