/**
 * RECETTE V1-V2 CONTRE LA VRAIE PILE : vraie API, vraie base, aucune réponse simulée.
 *
 * Base JETABLE seulement, données fictives : ces essais écrivent. Non jouée en CI (motif dans `couverture-e2e.json`).
 * Montage : `docs/recettes/RECETTE-V1-V2.md`, § 8. Commande :
 *   CI=1 E2E_PILE=http://127.0.0.1:5180 E2E_PASSWORD=… pnpm exec playwright test recette-pile-v1-v2 --project=chromium --workers=1
 */
import { test, expect, type Browser, type Page } from '@playwright/test';

const PILE = process.env['E2E_PILE'] ?? 'http://127.0.0.1:5180';
const MOT_DE_PASSE = process.env['E2E_PASSWORD'] ?? '';
const SUFFIXE = Date.now().toString(36);
/** Le serveur limite les connexions : une seule par compte, gardée pour toute la suite. */
const sessions = new Map<string, Awaited<ReturnType<Awaited<ReturnType<Browser['newContext']>>['storageState']>>>();

// Poste dont le Chromium n'est pas celui de Playwright : `E2E_CHROMIUM`, comme pour la démo.
const chromium = process.env['E2E_CHROMIUM'];
test.use({ baseURL: PILE, locale: 'fr-FR', timezoneId: 'Europe/Paris', ...(chromium ? { launchOptions: { executablePath: chromium } } : {}) });
test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
  // Jamais la production : la pile est locale, ou rien ne part.
  expect(['127.0.0.1', 'localhost']).toContain(new URL(PILE).hostname);
});

async function seConnecter(page: Page, compte: string, motDePasse: string): Promise<void> {
  await page.goto('/login');
  await page.getByRole('textbox', { name: 'Adresse e-mail' }).fill(`${compte}@exemple.test`);
  await page.getByRole('textbox', { name: 'Mot de passe' }).fill(motDePasse);
  await page.getByRole('button', { name: 'Se connecter' }).click();
}

async function ouvrir(browser: Browser, compte: string, largeur = 1440): Promise<Page> {
  let etat = sessions.get(compte);
  if (etat === undefined) {
    const page = await browser.newPage();
    await seConnecter(page, compte, MOT_DE_PASSE);
    await expect(page).not.toHaveURL(/\/login/);
    etat = await page.context().storageState();
    sessions.set(compte, etat);
    await page.context().close();
  }
  return browser.newPage({ storageState: etat, viewport: { width: largeur, height: 900 } });
}

test('connexion : sans session, mauvais mot de passe', async ({ page }) => {
  await page.goto('/companies');
  await expect(page).toHaveURL(/\/login/);
  await seConnecter(page, 'proprietaire', 'mauvais-mot-de-passe');
  await expect(page.getByText('Adresse e-mail ou mot de passe incorrect.')).toBeVisible();
  await expect(page).toHaveURL(/\/login/);
});

test('liste : un double clic n’en crée qu’une ; un autre espace ne la voit pas', async ({ browser }) => {
  const nom = `Liste ${SUFFIXE}`;
  const page = await ouvrir(browser, 'proprietaire');
  await page.goto('/listes');
  const creer = page.getByRole('button', { name: 'Créer la liste' });
  await expect(creer).toBeDisabled();
  await page.locator('main').getByRole('textbox').first().fill(nom);
  await creer.dblclick();
  const lien = page.getByRole('link', { name: nom });
  await expect(lien).toHaveCount(1);
  await page.reload();
  await expect(lien).toHaveCount(1);
  const adresse = await lien.getAttribute('href');
  const autre = await ouvrir(browser, 'proprietaire-b');
  await autre.goto(adresse ?? '');
  await expect(autre.getByText('Ressource introuvable')).toBeVisible();
  await expect(autre.getByText(nom)).toHaveCount(0);
});

test('opposition traitée : la personne est à l’écart sur tous les canaux', async ({ browser }) => {
  const page = await ouvrir(browser, 'proprietaire');
  await page.goto('/console/contacts');
  const adresse = `refus.${SUFFIXE}@exemple.test`;
  await page.getByRole('button', { name: 'Ajouter un contact' }).click();
  const fenetre = page.getByRole('dialog');
  await fenetre.getByLabel(/^Nom/).fill(`Refusante ${SUFFIXE}`);
  await fenetre.getByLabel(/mail/i).first().fill(adresse);
  await fenetre.getByLabel(/^Organisation/).fill(process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07');
  await fenetre.getByRole('option', { name: process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07' }).first().click();
  await fenetre.getByLabel(/^Provenance/).selectOption('salon');
  const cree = page.waitForResponse((r) => r.url().endsWith('/crm/contacts') && r.request().method() === 'POST');
  await fenetre.getByRole('button', { name: 'Ajouter ce contact' }).click();
  const reponse = await cree;
  expect(reponse.status()).toBe(201);
  const cle = /"person_key":"([0-9a-f]{64})"/.exec(await reponse.text())?.[1];
  expect(cle).toBeDefined();

  await page.goto('/rgpd/requests');
  await page.getByRole('button', { name: 'Nouvelle demande' }).click();
  await fenetre.getByRole('combobox').selectOption('opposition');
  await fenetre.getByRole('textbox').fill(adresse);
  await fenetre.getByRole('button', { name: 'Créer' }).click();
  const ligne = page.getByRole('row').filter({ hasText: adresse });
  await ligne.getByRole('button', { name: 'Traiter' }).click();
  await fenetre.getByRole('button', { name: 'Marquer comme traitée' }).click();
  await expect(ligne).toContainText('Traitée');

  // Sa fiche, relue : plus aucun canal ouvert, et plus de rappel possible.
  await page.goto(`/console/personnes/${cle}`);
  await expect(page.getByText('À l’écart')).toBeVisible();
  await expect(page.locator('main').getByText('Opposé', { exact: true }).first()).toBeVisible();
  await expect(page.locator('main').getByText('Ouvert', { exact: true })).toHaveCount(0);
});

test('demande d’accès : lien montré une fois, fichier téléchargé sans session, ancien lien fermé', async ({ browser, request }) => {
  const page = await ouvrir(browser, 'proprietaire');
  const adresse = `acces.${SUFFIXE}@exemple.test`;
  await page.goto('/rgpd/requests');
  await page.getByRole('button', { name: 'Nouvelle demande' }).click();
  const fenetre = page.getByRole('dialog');
  await fenetre.getByRole('combobox').selectOption('access');
  await fenetre.getByRole('textbox').fill(adresse);
  await fenetre.getByRole('button', { name: 'Créer' }).dblclick();
  const ligne = page.getByRole('row').filter({ hasText: adresse });
  await expect(ligne).toHaveCount(1);
  await ligne.getByRole('button', { name: 'Traiter' }).click();
  await fenetre.getByRole('button', { name: 'Marquer comme traitée' }).click();
  const champ = fenetre.getByLabel('Lien du dossier');
  await expect(champ).toHaveValue(/\/rgpd\/export\/.+/);
  const premier = await champ.inputValue();
  // `request` n'a pas de session : c'est la personne qui ouvre son lien.
  const dossier = await request.get(premier);
  expect(dossier.status()).toBe(200);
  expect(dossier.headers()['content-disposition']).toContain('attachment');
  expect(((await dossier.json()) as { subject: string }).subject).toBe(adresse);

  await fenetre.getByRole('button', { name: 'J’ai gardé le lien, fermer' }).click();
  await expect(ligne).toContainText('Traitée');
  await ligne.getByRole('button', { name: 'Refaire le lien' }).click();
  await fenetre.getByRole('button', { name: 'Fabriquer un nouveau lien' }).click();
  await expect(champ).toHaveValue(/\/rgpd\/export\/.+/);
  expect(await champ.inputValue()).not.toBe(premier);
  expect((await request.get(premier)).status()).toBe(404);
});

test('journal : la vérification relit tout ; il est fermé à l’opérateur', async ({ browser }) => {
  const page = await ouvrir(browser, 'proprietaire');
  await page.goto('/audit-logs');
  await page.getByRole('button', { name: 'Vérifier que rien n’a été modifié' }).click();
  await expect(page.getByText('Rien n’a été modifié : tout le journal a été relu.')).toBeVisible();
  const operateur = await ouvrir(browser, 'operateur');
  await operateur.goto('/audit-logs');
  await expect(operateur.getByText('Vous n’avez pas les droits sur cette vue')).toBeVisible();
});

test('lecteur : aucune création de collecte ni de segment', async ({ browser }) => {
  const page = await ouvrir(browser, 'lecteur');
  for (const ecran of ['/collectes/new', '/audiences/new']) {
    await page.goto(ecran);
    await expect(page.getByText('Création réservée')).toBeVisible();
  }
});

// Recette transversale (V4-24), `docs/recettes/RECETTE-TRANSVERSALE.md`.
test('contact : serveur en panne puis revenu, corbeille et retour avec son historique', async ({ browser }) => {
  const page = await ouvrir(browser, 'proprietaire', 390);
  const nom = `Reprise ${SUFFIXE}`;
  await page.goto('/console/contacts');
  await page.getByRole('button', { name: 'Ajouter un contact' }).click();
  const fenetre = page.getByRole('dialog');
  await fenetre.getByLabel(/^Nom/).fill(nom);
  await fenetre.getByLabel(/mail/i).first().fill(`reprise.${SUFFIXE}@exemple.test`);
  await fenetre.getByLabel(/^Organisation/).fill(process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07');
  await fenetre.getByRole('option', { name: process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07' }).first().click();
  await fenetre.getByLabel(/^Provenance/).selectOption('salon');
  // Une seule réponse en panne : la demande n'atteint pas le serveur, la saisie reste, le second envoi passe.
  await page.route(/\/crm\/contacts$/, (r) => r.fulfill({ status: 500, json: {} }), { times: 1 });
  const ajouter = fenetre.getByRole('button', { name: 'Ajouter ce contact' });
  await ajouter.click();
  await expect(fenetre.getByRole('alert')).toBeVisible();
  await expect(fenetre.getByLabel(/^Nom/)).toHaveValue(nom);
  const cree = page.waitForResponse((r) => r.url().endsWith('/crm/contacts') && r.status() === 201);
  await ajouter.click();
  const cle = /"person_key":"([0-9a-f]{64})"/.exec(await (await cree).text())?.[1];

  await page.goto(`/console/personnes/${cle}`);
  await page.getByRole('button', { name: 'Ajouter une note' }).click();
  await fenetre.getByRole('textbox').fill(`Note été « œuvre » 🎄 ${SUFFIXE}`);
  await fenetre.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(fenetre).toHaveCount(0);
  await page.getByRole('button', { name: 'Retirer' }).click();
  await fenetre.getByRole('button', { name: 'Retirer de la base' }).click();
  const restaurer = page.getByRole('button', { name: 'Restaurer' });
  await restaurer.click();
  await expect(restaurer).toHaveCount(0);
  await page.reload();
  await page.getByRole('region', { name: 'Chronologie' }).getByRole('button', { name: 'Lire' }).first().click();
  await expect(page.getByText(`Note été « œuvre » 🎄 ${SUFFIXE}`)).toBeVisible();
});

test('t1 — utilisateurs : le vrai rôle de chacun, et il tient après un changement', async ({ browser }) => {
  const page = await ouvrir(browser, 'proprietaire');
  await page.goto('/users');
  const role = (compte: string) => page.locator('div.grid', { hasText: `${compte}@exemple.test` }).last().getByRole('combobox');
  await expect(role('operateur')).toHaveValue('operator');
  await expect(role('lecteur')).toHaveValue('viewer');
  for (const nouveau of ['operator', 'viewer']) {
    const fait = page.waitForResponse((r) => /\/users\//.test(r.url()) && r.request().method() === 'PUT');
    await role('lecteur').selectOption(nouveau);
    await page.getByRole('dialog', { name: 'Changer le rôle ?' }).getByRole('button', { name: 'Changer le rôle' }).click();
    expect((await fait).status()).toBe(200);
    await page.reload();
    await expect(role('lecteur')).toHaveValue(nouveau);
  }
});

test('t2 — entreprise passée en « Opportunité », puis affaire créée une seule fois', async ({ browser }) => {
  const page = await ouvrir(browser, 'operateur');
  const nom = process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07';
  await page.goto(`/companies?search=${encodeURIComponent(nom)}`);
  await page.getByText(nom, { exact: true }).first().click();
  const etape = page.getByLabel('Étape', { exact: true });
  // Rejouable : l'étape laissée par un passage d'avant est d'abord changée.
  await expect(etape).toBeVisible();
  if ((await etape.inputValue()) !== 'opportunite') {
    await etape.selectOption('opportunite');
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.getByText('Relation enregistrée')).toBeVisible();
  }
  await page.getByRole('button', { name: 'Créer une affaire' }).click();
  const fenetre = page.getByRole('dialog');
  await fenetre.getByLabel('Intitulé').fill(`Affaire ${SUFFIXE}`);
  await fenetre.getByLabel('Montant estimé (€)').fill('1500');
  await fenetre.getByRole('button', { name: 'Créer l’affaire' }).dblclick();
  await expect(fenetre).toHaveCount(0);
  await page.getByRole('link', { name: 'Voir les affaires' }).click();
  await expect(page.getByRole('region', { name: /^À contacter/ }).getByText(`Affaire ${SUFFIXE}`)).toHaveCount(1);
});

test('t3 — deux personnes modifient la même fiche : la seconde est prévenue, rien n’est perdu', async ({ browser }) => {
  const un = await ouvrir(browser, 'proprietaire');
  const deux = await ouvrir(browser, 'operateur');
  await un.goto('/console/contacts');
  await un.getByRole('button', { name: 'Ajouter un contact' }).click();
  const ajout = un.getByRole('dialog');
  await ajout.getByLabel(/^Nom/).fill(`Partagée ${SUFFIXE}`);
  await ajout.getByLabel(/mail/i).first().fill(`partagee.${SUFFIXE}@exemple.test`);
  await ajout.getByLabel(/^Organisation/).fill(process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07');
  await ajout.getByRole('option', { name: process.env['E2E_ENTREPRISE'] ?? 'Société Fictive A07' }).first().click();
  await ajout.getByLabel(/^Provenance/).selectOption('salon');
  const cree = un.waitForResponse((r) => r.url().endsWith('/crm/contacts') && r.status() === 201);
  await ajout.getByRole('button', { name: 'Ajouter ce contact' }).click();
  const cle = /"person_key":"([0-9a-f]{64})"/.exec(await (await cree).text())?.[1];

  const enregistrer = async (page: Page, champ: string, valeur: string) => {
    await page.getByRole('dialog').getByLabel(champ, { exact: true }).fill(valeur);
    await page.getByRole('dialog').getByRole('button', { name: 'Enregistrer' }).click();
  };
  for (const page of [un, deux]) {
    await page.goto(`/console/personnes/${cle}`);
    await page.getByRole('button', { name: 'Modifier' }).click();
  }
  await enregistrer(un, 'Fonction', 'Directrice');
  await expect(un.getByText('Fiche enregistrée')).toBeVisible();
  await enregistrer(deux, 'Prénom', 'Alicia');
  const fenetre = deux.getByRole('dialog');
  await expect(fenetre.getByText('Cette fiche a été modifiée par quelqu’un d’autre')).toBeVisible();
  await expect(fenetre.getByLabel('Prénom', { exact: true })).toHaveValue('Alicia');
  await fenetre.getByRole('button', { name: 'Recharger la fiche' }).click();
  await expect(fenetre.getByLabel('Fonction', { exact: true })).toHaveValue('Directrice');
  await enregistrer(deux, 'Prénom', 'Alicia');
  await expect(fenetre).toHaveCount(0);
  await un.reload();
  await expect(un.getByText('Directrice')).toBeVisible();
  await expect(un.getByRole('heading', { level: 1 })).toContainText('Alicia');
});

for (const largeur of [390, 1440]) {
  test(`${largeur} px : aucun débordement, aucune erreur du serveur`, async ({ browser }) => {
    const page = await ouvrir(browser, 'proprietaire', largeur);
    const pannes: string[] = [];
    page.on('response', (r) => { if (r.status() >= 500) pannes.push(`${r.status()} ${r.url()}`); });
    for (const ecran of ['/collectes', '/collecte/sites', '/prospects-apporteurs', '/medias', '/audiences', '/apporteurs', '/rgpd/requests', '/console/journal']) {
      await page.goto(ecran);
      await expect(page.locator('main h1')).toBeVisible();
      await page.waitForLoadState('networkidle');
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), ecran).toBeLessThanOrEqual(0);
    }
    expect(pannes).toEqual([]);
  });
}
