/** Fiches saisies à la main : entreprise, contact, journaliste. Chaque parcours a ses cas qui passent et ses refus. */
import { expect, test } from '@playwright/test';
import { compte, repondre } from './outils-parcours';

const ENTREPRISE = { id: 41, siren: '000000000', denomination: 'ZZ Atelier Fictif', website: null, phone: null, priority: null, version: 'v1', contacts: [] };

test.describe('entreprise créée à la main, puis modifiée', () => {
  test.beforeEach(async ({ page }) => {
    await compte(page);
    await repondre(page, 'GET', '/companies', (route) => route.fulfill({ json: { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 100 } } }));
  });

  test('création puis modification, sans aucune suppression proposée', async ({ page }) => {
    let fiche: Record<string, unknown> = { ...ENTREPRISE };
    const envois: unknown[] = [];
    await repondre(page, 'POST', '/companies', (route, requete) => {
      envois.push(requete.postDataJSON());
      return route.fulfill({ status: 201, json: { id: 41 } });
    });
    await repondre(page, 'GET', '/companies/41', (route) => route.fulfill({ json: fiche }));
    await repondre(page, 'PUT', '/companies/41', (route, requete) => {
      envois.push({ ...(requete.postDataJSON() as object), ifMatch: requete.headers()['if-match'] });
      fiche = { ...fiche, ...(requete.postDataJSON() as object), version: 'v2' };
      return route.fulfill({ json: fiche });
    });

    await page.goto('/companies');
    await page.getByRole('button', { name: 'Nouvelle entreprise' }).click();
    const creation = page.getByRole('dialog', { name: 'Nouvelle entreprise' });
    await expect(creation.getByRole('button', { name: 'Créer' })).toBeDisabled();
    await creation.getByLabel('SIREN').fill('000 000 000');
    await creation.getByLabel('Nom').fill('ZZ Atelier Fictif');
    await creation.getByRole('button', { name: 'Créer' }).click();

    await expect(page).toHaveURL(/\/companies\/41$/);
    await expect(page.getByRole('heading', { level: 1, name: 'ZZ Atelier Fictif' })).toBeVisible();
    await expect(page.getByRole('button', { name: /Supprimer/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Modifier', exact: true }).click();
    const modification = page.getByRole('dialog', { name: 'Modifier l’entreprise' });
    await expect(modification.getByRole('button', { name: /Supprimer/ })).toHaveCount(0);
    await modification.getByLabel('Nom').fill('ZZ Atelier Renommé');
    await modification.getByRole('button', { name: 'Enregistrer' }).click();

    await expect(page.getByRole('heading', { level: 1, name: 'ZZ Atelier Renommé' })).toBeVisible();
    expect(envois).toEqual([{ siren: '000000000', denomination: 'ZZ Atelier Fictif' }, { denomination: 'ZZ Atelier Renommé', ifMatch: 'v1' }]);
  });

  test('SIREN déjà pris : refus lisible, la fenêtre reste et garde la saisie', async ({ page }) => {
    const message = 'Une entreprise avec ce SIREN existe déjà.';
    await repondre(page, 'POST', '/companies', (route) => route.fulfill({ status: 422, json: { message, errors: { siren: [message] } } }));
    await page.goto('/companies');
    await page.getByRole('button', { name: 'Nouvelle entreprise' }).click();
    const creation = page.getByRole('dialog', { name: 'Nouvelle entreprise' });
    await creation.getByLabel('SIREN').fill('000000000');
    await creation.getByRole('button', { name: 'Créer' }).click();
    await expect(creation.getByRole('alert')).toHaveText(message);
    await expect(creation.getByLabel('SIREN')).toHaveValue('000000000');
    await expect(page).toHaveURL(/\/companies$/);
  });
});

test('sur la fiche, une adresse opposée est signalée et n’offre aucun lien pour écrire', async ({ page }) => {
  await compte(page);
  const contacts = [
    { id: 1, first_name: 'Camille', last_name: 'Exemple', email: 'camille@example.invalid', opposition: { opposee: true, motifs: ['stop'] } },
    { id: 2, first_name: 'Alix', last_name: 'Modèle', email: 'alix@example.invalid', opposition: { opposee: false, motifs: [] } },
  ];
  await repondre(page, 'GET', '/companies/41', (route) => route.fulfill({ json: { ...ENTREPRISE, contacts } }));
  await page.goto('/companies/41');
  await expect(page.getByText('opposée', { exact: true })).toHaveCount(1);
  await expect(page.getByText('camille@example.invalid')).toBeVisible();
  await expect(page.locator('a[href="mailto:camille@example.invalid"]')).toHaveCount(0);
  await expect(page.locator('a[href="mailto:alix@example.invalid"]')).toHaveCount(1);
});

test.describe('contact ajouté à la main', () => {
  const EXISTANTE = { id: 7, nom_complet: 'Camille Exemple', email: 'camille@example.invalid', organisation: 'ZZ Atelier Fictif', raison: 'meme_email' };

  test.beforeEach(async ({ page }) => {
    await compte(page);
    await repondre(page, 'GET', '/crm/contacts-hub', (route) => route.fulfill({ json: { data: [], meta: { next_cursor: null } } }));
    await repondre(page, 'GET', '/crm/contacts-hub/counts', (route) =>
      route.fulfill({ json: { total: 0, by_relation_type: {}, by_lifecycle_stage: {}, gestes_fiches: true } }),
    );
    await repondre(page, 'GET', '/crm/entreprises/choix', (route) =>
      route.fulfill({ json: { data: [{ id: 41, denomination: 'ZZ Atelier Fictif', siren: '000000000', siret: null, code_postal: '69001', ville: 'Ville' }], indice: null } }),
    );
  });

  async function saisir(page: import('@playwright/test').Page) {
    await page.goto('/console/contacts?ajouter=1');
    const fenetre = page.getByRole('dialog', { name: 'Ajouter un contact' });
    await fenetre.getByLabel('Prénom').fill('Camille');
    await fenetre.getByLabel(/^Nom/).fill('Exemple');
    await fenetre.getByLabel('E-mail').fill('camille@example.invalid');
    await fenetre.getByRole('combobox', { name: /Organisation/ }).fill('Atelier');
    await fenetre.getByRole('option', { name: /ZZ Atelier Fictif/ }).click();
    await fenetre.getByLabel(/^Provenance/).selectOption({ index: 1 });
    return fenetre;
  }

  test('ajout sans doublon', async ({ page }) => {
    await repondre(page, 'POST', '/crm/contacts', (route) => route.fulfill({ status: 201, json: { resultat: 'cree', fiche: { id: 8 } } }));
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Ajouter ce contact' }).click();
    await expect(page.getByText('Contact ajouté')).toBeVisible();
    await expect(fenetre).toHaveCount(0);
  });

  test('doublon : signalé pendant la saisie, la fusion reste un choix', async ({ page }) => {
    const envois: Array<Record<string, unknown>> = [];
    await repondre(page, 'GET', '/crm/contacts/doublons', (route) => route.fulfill({ json: { data: [EXISTANTE] } }));
    await repondre(page, 'POST', '/crm/contacts', (route, requete) => {
      envois.push(requete.postDataJSON() as Record<string, unknown>);
      return route.fulfill({ json: { resultat: 'fusionne', fiche: { id: 7 } } });
    });
    const fenetre = await saisir(page);
    await expect(fenetre.getByText('Cette personne existe peut-être déjà')).toBeVisible();
    await expect(fenetre.getByRole('button', { name: 'Garder les deux fiches' })).toBeVisible();
    expect(envois).toHaveLength(0);
    await fenetre.getByRole('button', { name: 'Fusionner avec la fiche existante' }).click();
    await expect(page.getByText('Fiches fusionnées')).toBeVisible();
    expect(envois).toMatchObject([{ doublon: 'fusionner', fusionner_avec: 7, company_id: 41 }]);
  });

  test('adresse opposée : refus lisible, rien n’est annoncé comme ajouté', async ({ page }) => {
    const message = 'Cette adresse a demandé à ne plus être contactée.';
    await repondre(page, 'POST', '/crm/contacts', (route) => route.fulfill({ status: 422, json: { error: 'opposition', message } }));
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Ajouter ce contact' }).click();
    await expect(fenetre.getByRole('alert')).toContainText(message);
    await expect(page.getByText('Contact ajouté')).toHaveCount(0);
    await expect(fenetre.getByLabel('E-mail')).toHaveValue('camille@example.invalid');
  });
});

test.describe('journaliste ajouté à la main', () => {
  test.beforeEach(async ({ page }) => {
    await compte(page);
    await repondre(page, 'GET', '/journalists', (route) => route.fulfill({ json: { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 50 } } }));
  });

  async function saisir(page: import('@playwright/test').Page) {
    await page.goto('/journalists');
    await page.getByRole('button', { name: 'Ajouter', exact: true }).click();
    const fenetre = page.getByRole('dialog', { name: 'Ajouter un journaliste' });
    await fenetre.getByLabel('Nom', { exact: true }).fill('Fictif');
    await fenetre.getByLabel('Adresse du profil LinkedIn').fill('https://www.linkedin.com/in/zz-profil-fictif');
    return fenetre;
  }

  test('ajout : seuls les champs saisis partent', async ({ page }) => {
    const envois: unknown[] = [];
    await repondre(page, 'POST', '/journalists', (route, requete) => {
      envois.push(requete.postDataJSON());
      return route.fulfill({ status: 201, json: { id: 3 } });
    });
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByText('Journaliste ajouté')).toBeVisible();
    await expect(fenetre).toHaveCount(0);
    expect(envois).toEqual([{ last_name: 'Fictif', linkedin_url: 'https://www.linkedin.com/in/zz-profil-fictif' }]);
  });

  test('profil déjà pris (409) : message lisible, aucun « Créer quand même »', async ({ page }) => {
    await repondre(page, 'POST', '/journalists', (route) => route.fulfill({ status: 409, json: { error: 'meme_profil_linkedin', message: 'Ce profil LinkedIn est déjà sur une autre fiche.' } }));
    const fenetre = await saisir(page);
    await fenetre.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(fenetre.getByRole('alert')).toHaveText('Ce profil LinkedIn est déjà sur une autre fiche.');
    await expect(fenetre.getByRole('button', { name: 'Créer quand même' })).toHaveCount(0);
    await expect(fenetre.getByRole('button', { name: 'Enregistrer' })).toHaveCount(0);
  });
});
