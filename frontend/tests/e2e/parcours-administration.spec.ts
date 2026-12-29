/** Utilisateurs, registre de l'IA et santé des envois : ce qui se voit, ce qui est refusé. Données fictives. */
import { expect, test, type Page } from '@playwright/test';
import { compte, MOI, repondre } from './outils-parcours';

const COMPTES = [
  { id: MOI, name: 'ZZ Moi', email: 'zz@example.invalid', roles: ['admin'] },
  { id: 'u2', name: 'ZZ Propriétaire', email: 'proprietaire@example.invalid', roles: ['owner'] },
  { id: 'u3', name: 'ZZ Opératrice', email: 'operation@example.invalid', roles: ['operator'] },
];

test.describe('utilisateurs, vus par un administrateur', () => {
  test.beforeEach(async ({ page }) => {
    await compte(page, 'admin');
    await repondre(page, 'GET', '/users', (route) => route.fulfill({ json: { data: COMPTES } }));
  });

  test('aucun bouton sur la ligne d’un propriétaire', async ({ page }) => {
    await page.goto('/users');
    await expect(page.getByRole('button', { name: 'Connexions de ZZ Opératrice' })).toBeVisible();
    // La ligne du propriétaire ne porte que la phrase : aucun bouton ni liste à son nom.
    await expect(page.getByRole('group', { name: 'Utilisateurs' }).getByText('Réservé au propriétaire')).toHaveCount(1);
    await expect(page.getByRole('button', { name: /ZZ Propriétaire/ })).toHaveCount(0);
    await expect(page.getByRole('combobox', { name: /ZZ Propriétaire/ })).toHaveCount(0);
  });

  test('la fenêtre des connexions d’un compte : appareil et méthode', async ({ page }) => {
    await repondre(page, 'GET', '/users/u3/connexions', (route) =>
      route.fulfill({ json: { data: [{ id: 1, le: '2026-12-20T08:00:00Z', methode: 'lien_magique', appareil: 'Navigateur fictif' }] } }),
    );
    await page.goto('/users');
    await page.getByRole('button', { name: 'Connexions de ZZ Opératrice' }).click();
    const fenetre = page.getByRole('dialog', { name: 'Connexions de ZZ Opératrice' });
    await expect(fenetre.getByRole('listitem')).toHaveCount(1);
    await expect(fenetre.getByRole('listitem')).toContainText('Navigateur fictif');
    await expect(fenetre.getByRole('listitem')).toContainText('lien reçu par e-mail');
  });

  test('connexions refusées : l’erreur se lit, sans « aucune connexion »', async ({ page }) => {
    await repondre(page, 'GET', '/users/u3/connexions', (route) => route.fulfill({ status: 403, json: { message: 'Refusé.' } }));
    await page.goto('/users');
    await page.getByRole('button', { name: 'Connexions de ZZ Opératrice' }).click();
    const fenetre = page.getByRole('dialog', { name: 'Connexions de ZZ Opératrice' });
    await expect(fenetre.getByRole('alert')).toBeVisible();
    await expect(fenetre.getByText('Aucune connexion enregistrée.')).toHaveCount(0);
  });
});

test.describe('registre de l’IA', () => {
  async function saisir(page: Page) {
    await page.goto('/rgpd/ai-act');
    await page.getByRole('button', { name: 'Ajouter une entrée' }).click();
    const fenetre = page.getByRole('dialog', { name: 'Ajouter un outil d’IA' });
    await expect(fenetre.getByRole('button', { name: 'Ajouter' })).toBeDisabled();
    await fenetre.getByLabel('Nom de l’outil').fill('ZZ Outil fictif');
    await fenetre.getByLabel('À quoi il sert').fill('Essai de parcours');
    return fenetre;
  }

  test('double clic : une seule demande, une seule entrée', async ({ page }) => {
    await compte(page);
    const entrees: unknown[] = [];
    await repondre(page, 'GET', '/ai-act/register', (route) =>
      route.fulfill({ json: { data: entrees.map((e, i) => ({ id: i + 1, impact_assessment: {}, ...(e as object) })) } }),
    );
    await repondre(page, 'POST', '/ai-act/register', async (route, requete) => {
      entrees.push(requete.postDataJSON());
      await new Promise((fin) => setTimeout(fin, 300));
      await route.fulfill({ status: 201, json: { data: { id: 1 } } });
    });
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Ajouter' }).dblclick();
    await expect(page.getByText('Outil ajouté au registre')).toBeVisible();
    await expect(page.getByRole('row', { name: /ZZ Outil fictif/ })).toHaveCount(1);
    expect(entrees).toHaveLength(1);
  });

  test('entrée déjà enregistrée (200) : rien n’est annoncé comme ajouté', async ({ page }) => {
    await compte(page);
    await repondre(page, 'POST', '/ai-act/register', (route) => route.fulfill({ status: 200, json: { data: { id: 1 } } }));
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Ajouter' }).click();
    await expect(page.getByText('Cette entrée est déjà au registre')).toBeVisible();
    await expect(page.getByText('Outil ajouté au registre')).toHaveCount(0);
  });

  test('refus du serveur : la phrase se lit, la saisie reste', async ({ page }) => {
    await compte(page);
    await repondre(page, 'POST', '/ai-act/register', (route) => route.fulfill({ status: 422, json: { message: 'Le nom de l’outil est refusé.' } }));
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Ajouter' }).click();
    await expect(fenetre.getByRole('alert')).toHaveText('Le nom de l’outil est refusé.');
    await expect(fenetre.getByLabel('Nom de l’outil')).toHaveValue('ZZ Outil fictif');
  });

  test('administrateur : l’ajout n’est pas proposé', async ({ page }) => {
    await compte(page, 'admin');
    await page.goto('/rgpd/ai-act');
    await expect(page.getByRole('heading', { name: 'Registre de l’IA' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Ajouter une entrée' })).toHaveCount(0);
  });
});

test.describe('santé des envois', () => {
  async function ouvrir(page: Page, envoiReel: boolean, nonProteges: number | null) {
    await compte(page);
    await repondre(page, 'GET', '/envoi/etat', (route) =>
      route.fulfill({ json: { etat: 'actif', feu: 'vert', depuis: '2026-12-20T08:00:00Z', par: null, motif: null, envoi_reel: envoiReel } }),
    );
    await repondre(page, 'GET', '/envoi/compteurs', (route) => route.fulfill({ json: { alertes_ouvertes: 0 } }));
    await repondre(page, 'GET', '/envoi/liens/hotes', (route) => route.fulfill({ json: { data: [] } }));
    await repondre(page, 'GET', '/envoi/sante', (route) =>
      route.fulfill({
        json: {
          feu: 'vert',
          boites: [],
          domaines: [{ id: 'd1', nom: 'envoi.example.invalid', etat: 'vert', boites: 0, chauffe: null, dmarc: null, listes_noires: 0 }],
          serveurs: [],
          test_du_matin: { le: null, temoins_ok: 0, temoins_total: 0, etat: 'gris' },
          alertes: 0,
          verifie_le: null,
          volume_jour: { possibles: 0, envoyes: 0 },
          rythme_messageries: [],
          envoyes_14_jours: [],
          apporteurs_non_proteges: nonProteges,
        },
      }),
    );
    await page.goto('/envoi/sante');
    await expect(page.getByRole('heading', { level: 1, name: 'Santé des envois' })).toBeVisible();
  }

  test('envoi réel éteint : « Éteints », et les apporteurs non protégés sont signalés', async ({ page }) => {
    await ouvrir(page, false, 2);
    await expect(page.getByRole('status').filter({ hasText: 'Envois éteints' })).toContainText('Éteints');
    await expect(page.getByText('Envois normaux')).toHaveCount(0);
    await expect(page.getByRole('alert').filter({ hasText: 'Apporteurs non protégés : 2.' })).toContainText('prospection est suspendue');
  });

  test('envoi réel allumé : pas d’« Éteints » ; zéro non protégé se dit sans alerte', async ({ page }) => {
    await ouvrir(page, true, 0);
    await expect(page.getByText('Envois normaux')).toBeVisible();
    await expect(page.getByText(/Éteints|Envois éteints/)).toHaveCount(0);
    await expect(page.getByText('Apporteurs non protégés : 0')).toBeVisible();
    await expect(page.getByRole('alert').filter({ hasText: 'Apporteurs' })).toHaveCount(0);
  });

  test('compte que le serveur ne donne pas : aucune ligne inventée', async ({ page }) => {
    await ouvrir(page, false, null);
    await expect(page.getByText('Envois éteints')).toBeVisible();
    await expect(page.getByText(/Apporteurs non protégés/)).toHaveCount(0);
  });
});
