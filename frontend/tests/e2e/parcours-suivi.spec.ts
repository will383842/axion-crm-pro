/**
 * Apporteurs, segments figés et contacts transmis « À valider ». Données fictives.
 * Les groupes, le filtre par étape et la liste vide des apporteurs se jouent déjà sur la démo (`demo/apporteurs-etapes.spec.ts`),
 * comme la validation au clavier et par lot (`demo/contacts-a-valider.spec.ts`) : ici, les refus.
 */
import { expect, test, type Page } from '@playwright/test';
import { compte, repondre } from './outils-parcours';

test.describe('apporteurs : ce qui ne se montre pas', () => {
  const VIDE = { data: [], meta: { total: 0, par_etape: {} } };

  test('liste vide lisible, avec le compte des non protégés', async ({ page }) => {
    await compte(page);
    await repondre(page, 'GET', '/crm/reseau-apporteurs', (route) => route.fulfill({ json: { ...VIDE, meta: { ...VIDE.meta, non_proteges: 3 } } }));
    await page.goto('/apporteurs');
    await expect(page.getByRole('heading', { name: 'Aucun apporteur' })).toBeVisible();
    await expect(page.getByRole('alert').filter({ hasText: 'Apporteurs non protégés : 3.' })).toBeVisible();
  });

  test('liste refusée par le serveur : pas « aucun apporteur »', async ({ page }) => {
    await compte(page);
    await repondre(page, 'GET', '/crm/reseau-apporteurs', (route) => route.fulfill({ json: { ...VIDE, meta: { total: 0, lisible: false } } }));
    await page.goto('/apporteurs');
    await expect(page.getByText('La liste des apporteurs n’est pas accessible avec votre compte.')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Aucun apporteur' })).toHaveCount(0);
  });

  test('panne du serveur : une erreur, pas une liste vide', async ({ page }) => {
    await compte(page);
    await repondre(page, 'GET', '/crm/reseau-apporteurs', (route) => route.fulfill({ status: 500, json: {} }));
    await page.goto('/apporteurs');
    await expect(page.getByRole('main').getByRole('alert')).toBeVisible({ timeout: 15_000 });
    await expect(page.getByRole('heading', { name: 'Aucun apporteur' })).toHaveCount(0);
  });
});

test.describe('segment : « Mettre à jour »', () => {
  async function ouvrir(page: Page, chaqueNuit: boolean) {
    const calculs: string[] = [];
    const segment = { id: 5, name: 'ZZ Segment fictif', description: null, criteria: {}, is_active: true, auto_refresh: chaqueNuit, member_count: 2, refreshed_at: '2026-12-20T02:00:00Z', created_at: '2026-12-01T00:00:00Z' };
    await compte(page);
    await repondre(page, 'GET', '/audiences/5', (route) => route.fulfill({ json: { data: segment } }));
    await repondre(page, 'POST', '/audiences/5/refresh', (route) => {
      calculs.push('refresh');
      return route.fulfill({ json: { data: segment } });
    });
    await page.goto('/audiences/5');
    await expect(page.getByRole('heading', { level: 1, name: 'ZZ Segment fictif' })).toBeVisible();
    return calculs;
  }

  test('figé : confirmation d’abord ; renoncer ne recalcule rien', async ({ page }) => {
    const calculs = await ouvrir(page, false);
    const bouton = page.getByRole('button', { name: 'Mettre à jour', exact: true });
    const confirmation = page.getByRole('dialog', { name: 'Remplacer la liste gardée ?' });
    await bouton.click();
    await expect(confirmation).toContainText('ne pourra pas être retrouvée');
    await confirmation.getByRole('button', { name: 'Annuler' }).click();
    await expect(confirmation).toHaveCount(0);
    expect(calculs).toHaveLength(0);
    await bouton.click();
    await confirmation.getByRole('button', { name: 'Remplacer la liste' }).click();
    await expect.poll(() => calculs.length).toBe(1);
    await expect(confirmation).toHaveCount(0);
  });

  test('mis à jour chaque nuit : sans confirmation', async ({ page }) => {
    const calculs = await ouvrir(page, true);
    await page.getByRole('button', { name: 'Mettre à jour', exact: true }).click();
    await expect.poll(() => calculs.length).toBe(1);
    await expect(page.getByRole('dialog')).toHaveCount(0);
  });
});

test.describe('contacts transmis « À valider »', () => {
  const LIGNE = {
    id: 9, type: 'entreprise_interlocuteur', statut: 'a_valider', action_proposee: 'creer', recu_le: '2026-12-20T08:00:00Z', decidee_le: null, lot_id: null,
    empreinte: 'e1', alerte: null as string | null, coordonnees_fermees: [] as string[],
    transmis: { entreprise: { denomination: 'ZZ Atelier Fictif' }, personne: { prenom: 'Camille', nom: 'Exemple', email: 'camille@example.invalid' } },
    entreprises_candidates: [], personnes_candidates: [], transmis_par: 'ZZ Apporteur fictif',
  };

  async function ouvrir(page: Page, ligne: Partial<typeof LIGNE> = {}, refus?: { status: number; json: object }) {
    const envois: Array<{ geste: string; corps: unknown }> = [];
    await compte(page);
    await repondre(page, 'GET', '/crm/reseau/a-valider', (route) => route.fulfill({ json: { data: [], meta: { total: 0, current_page: 1, last_page: 1, per_page: 50 } } }));
    await repondre(page, 'GET', '/crm/reseau/a-valider/9', (route) => route.fulfill({ json: { data: { ...LIGNE, ...ligne } } }));
    for (const geste of ['valider', 'refuser']) {
      await repondre(page, 'POST', `/crm/reseau/a-valider/9/${geste}`, (route, requete) => {
        envois.push({ geste, corps: requete.postDataJSON() });
        return route.fulfill(refus ?? { json: { lot_id: 'lot-1' } });
      });
    }
    await page.goto('/contacts-a-valider/9');
    await expect(page.getByRole('region', { name: 'Décision' })).toBeVisible();
    return envois;
  }

  test('valider : la fiche est créée et l’écran revient à la liste', async ({ page }) => {
    const envois = await ouvrir(page);
    await page.getByRole('button', { name: 'Créer la fiche' }).click();
    await expect(page.getByText(/contact validé/)).toBeVisible();
    await expect(page).toHaveURL(/\/contacts-a-valider(\?|$)/);
    expect(envois).toEqual([{ geste: 'valider', corps: { action: 'creer', empreinte: 'e1' } }]);
  });

  test('refuser : rien ne part avant la confirmation', async ({ page }) => {
    const envois = await ouvrir(page);
    await page.getByRole('button', { name: 'Refuser' }).click();
    const confirmation = page.getByRole('dialog', { name: 'Refuser cette transmission ?' });
    await expect(confirmation).toContainText('Un refus ne s’annule pas.');
    expect(envois).toHaveLength(0);
    await confirmation.getByRole('button', { name: 'Refuser' }).click();
    await expect(page.getByText(/transmission refusée/)).toBeVisible();
    expect(envois.map((e) => e.geste)).toEqual(['refuser']);
  });

  test('« c’est une autre personne » : sans la case, rien ne se valide', async ({ page }) => {
    const envois = await ouvrir(page, { alerte: 'effacement_dans_le_carnet' });
    const creer = page.getByRole('button', { name: 'Créer la fiche' });
    await expect(creer).toBeDisabled();
    await page.getByRole('checkbox', { name: 'J’ai vérifié : c’est une autre personne' }).check();
    await creer.click();
    await expect(page.getByText(/contact validé/)).toBeVisible();
    expect(envois).toMatchObject([{ geste: 'valider', corps: { confirme_autre_personne: true } }]);
  });

  test('validation refusée par le serveur : la raison se lit, on reste sur la transmission', async ({ page }) => {
    const message = 'La situation a changé : rechargez avant de décider.';
    await ouvrir(page, {}, { status: 409, json: { erreur: 'situation_changee', message } });
    await page.getByRole('button', { name: 'Créer la fiche' }).click();
    const alerte = page.getByRole('alert').filter({ hasText: 'Validation refusée' });
    await expect(alerte).toContainText(message);
    await expect(alerte.getByRole('button', { name: 'Recharger' })).toBeVisible();
    await expect(page).toHaveURL(/\/contacts-a-valider\/9$/);
    await expect(page.getByText(/contact validé/)).toHaveCount(0);
  });
});
