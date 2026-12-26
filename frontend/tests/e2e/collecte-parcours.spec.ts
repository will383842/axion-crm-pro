/**
 * V1-47 — parcours de bout en bout R-01 à R-05 (plan 06, fiche V1-47), sur le build (`vite preview`), API simulée au niveau réseau.
 * Données inventées (`exemple.test`). Aucun envoi réel, aucune vraie adresse.
 *
 * « Analyser le site » et « Créer avec Claude » restent grisés avec leur motif. L'essai suit la raison rendue par le serveur : sans
 * recette, il est grisé (R-03 / R-04) ; possible, il part de l’onglet « Essai » (joué par `demo/collecte-site-essai.spec.ts`).
 * « 0 ligne en base », l'audit et le journal du site sont des contrôles serveur : ils restent aux tests Pest.
 */
import { test, expect, type Page } from '@playwright/test';

const SITE = '11111111-1111-4111-8111-111111111111';
const TOUT = ['companies.view', 'scraping.config', 'scraping.run', 'llm.view_usage'];
const site = { id: SITE, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'brouillon', cree_le: '2027-01-10T10:00:00Z', modifie_le: '2027-01-10T10:00:00Z' };
const reglages = { ...site, clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00' };

async function simuler(page: Page, role: string, permissions: string[]): Promise<string[]> {
  const requetes: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/api/v1/') && r.method() !== 'GET') requetes.push(`${r.method()} ${new URL(r.url()).pathname}`); });
  await page.route('**/sanctum/csrf-cookie', (r) => r.fulfill({ status: 204, body: '' }));
  await page.route('**/api/v1/auth/me', (r) => r.fulfill({ json: {
    user: { id: 'u1', email: 'test@exemple.test', name: 'Test', current_workspace_id: 'ws1', totp_enabled_at: null, first_login_completed_at: '2026-01-01T00:00:00Z', onboarding_tour_completed_at: '2026-01-01T00:00:00Z' },
    roles: [role], permissions,
  } }));
  await page.route('**/api/v1/collecte/systemes*', (r) => r.fulfill({ json: { data: [], menu: { systemes: 0, en_marche: 0, anomalies: 0, fermes: 0 } } }));
  await page.route('**/api/v1/collecte/depense-claude', (r) => r.fulfill({ json: { data: { total_micro: 0 } } }));
  await page.route('**/api/v1/collecte/sites?*', (r) => r.fulfill({ json: { data: [site], page: 1, limite: 25, total: 1 } }));
  await page.route(`**/api/v1/collecte/sites/${SITE}`, (r) => r.fulfill({ json: { data: reglages } }));
  await page.route(`**/api/v1/collecte/sites/${SITE}/*`, (r) => (r.request().method() === 'GET' ? r.fulfill({ json: { data: [] } }) : r.fulfill({ status: 500, json: {} })));
  await page.route(`**/api/v1/collecte/sites/${SITE}/reglages`, (r) => r.fulfill({ json: { data: { ...reglages, plafond_passage: 500 } } }));
  await page.route('**/api/v1/scraper-runs*', (r) => r.fulfill({ json: { data: [], meta: { total: 0 } } }));
  await page.route('**/api/v1/coverage*', (r) => r.fulfill({ json: { data: [] } }));
  return requetes;
}

const ENTREES = [
  { adresse: '/collecte', libelle: 'Vue d’ensemble' },
  { adresse: '/collecte/sites', libelle: 'Sites de commerciaux' },
  { adresse: '/collecte/passages', libelle: 'Passages' },
] as const;

test.describe('R-01 — chaque entrée de Collecte : titre = libellé = fil d’Ariane ; ancienne adresse redirigée', () => {
  for (const e of ENTREES) {
    test(`${e.adresse}`, async ({ page }) => {
      await simuler(page, 'owner', TOUT);
      await page.goto(e.adresse);
      await expect(page.getByRole('heading', { level: 1 })).toHaveText(e.libelle);
      // CRM2-01 : l'en-tête minimal porte le titre de la page courante (le fil d'Ariane n'y est plus).
      await expect(page.getByRole('banner').locator('[data-titre-page]')).toHaveText(e.libelle);
      // CRM2-01 : le menu n'a plus d'entrée « Vue d'ensemble » ni « Passages » ; la rubrique « Collecte » reste ouverte dessus.
      await expect(page.getByRole('button', { name: 'Collecte', exact: true })).toHaveAttribute('aria-expanded', 'true');
    });
  }
  test('/scraper-runs redirige vers /collecte/passages', async ({ page }) => {
    await simuler(page, 'owner', TOUT);
    await page.goto('/scraper-runs');
    await expect(page).toHaveURL(/\/collecte\/passages$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Passages');
  });
});

test.describe('R-02 — un opérateur ne voit pas « Moteurs d’IA » ; l’adresse directe est refusée (403)', () => {
  test('absent du menu, et aucune donnée à l’adresse directe', async ({ page }) => {
    await simuler(page, 'operator', ['companies.view']);
    await page.route('**/api/v1/llm/**', (r) => r.fulfill({ status: 403, json: { message: 'Action non autorisée.' } }));
    await page.goto('/collecte');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.getByText('Moteurs d’IA')).toHaveCount(0);
    // Adresse directe : la coque de la page peut s'afficher, mais le serveur refuse (403) et aucune donnée de moteur n'est montrée.
    const refus = page.waitForResponse((r) => r.url().includes('/api/v1/llm/') && r.status() === 403);
    await page.goto('/llm/router');
    await refus;
    await expect(page.getByText('anthropic')).toHaveCount(0);
  });
});

test.describe('R-03 / R-04 — analyse, essai et « Créer avec Claude » : grisés avec leur motif sur un site neuf, aucune requête', () => {
  test('le site ajouté propose les trois gestes, tous grisés et expliqués', async ({ page }) => {
    const requetes = await simuler(page, 'owner', TOUT);
    await page.route('**/api/v1/collecte/sites', (r) => (r.request().method() === 'POST' ? r.fulfill({ status: 201, json: { data: { ...reglages, essai_refus: 'ce site n’a pas encore de recette', analyse_refus: 'site archivé', claude_refus: 'enrichissement payant désactivé' } } }) : r.fallback()));
    await page.goto('/collecte/sites');
    await page.getByRole('button', { name: 'Ajouter un site' }).click();
    await page.getByLabel('Nom de domaine').fill('exemple.test');
    await page.getByRole('button', { name: 'Ajouter le site' }).click();
    for (const nom of ['Analyser le site', 'Essayer sur 5 fiches', 'Créer avec Claude']) {
      await expect(page.getByRole('button', { name: nom })).toBeDisabled();
    }
    await expect(page.getByText('Analyse impossible : site archivé.')).toBeVisible();
    await expect(page.getByText(/Votre rôle ne permet pas d’utiliser Claude/)).toBeVisible();
    await expect(page.getByText('Essai impossible : ce site n’a pas encore de recette.')).toBeVisible();
    expect(requetes.filter((q) => /analyse|recette-assistee|passages/.test(q))).toEqual([]);
  });
});

test.describe('R-05 — le propriétaire change le plafond par passage', () => {
  test('la requête porte le nouveau plafond ; confirmation visible ; aucun refus « juridique »', async ({ page }) => {
    await simuler(page, 'owner', TOUT);
    await page.goto(`/collecte/sites/${SITE}`);
    await page.getByRole('tab', { name: /Réglages/ }).click();
    await page.getByLabel('Fiches au plus par passage').fill('500');
    const envoi = page.waitForRequest((r) => r.method() === 'PUT' && r.url().endsWith(`/collecte/sites/${SITE}/reglages`));
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    expect((await envoi).postDataJSON()).toMatchObject({ plafond_passage: 500 });
    await expect(page.getByRole('status').filter({ hasText: 'Réglages enregistrés.' })).toBeVisible();
    await expect(page.getByText(/juridique/i)).toHaveCount(0);
  });
});
