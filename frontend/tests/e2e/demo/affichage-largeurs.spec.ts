/**
 * Affichage aux largeurs courantes : aucun titre coupé, aucune colonne coupée.
 * jsdom ne fait pas de mise en page : ces mesures se jouent dans Chromium.
 */
import { test, expect, type Locator, type Page } from '@playwright/test';
import { appelerApi, ouvrirDemo } from './outils';

const debordement = (l: Locator) => l.evaluate((e) => e.scrollWidth - e.clientWidth);

async function ouvrirSuivi(page: Page, debut: string): Promise<void> {
  await ouvrirDemo(page, '/envoi/campagnes', { offre: 'les-deux' });
  const liste = await appelerApi<{ data: Array<{ id: string; nom: string }> }>(page, 'GET', '/envoi/campagnes?par_page=50');
  await ouvrirDemo(page, `/envoi/campagnes/${liste.data.find((c) => c.nom.startsWith(debut))!.id}`, { offre: 'les-deux' });
  await expect(page.getByTestId('tuile-desinscriptions')).toBeVisible();
}

for (const debut of ['Organisateurs', 'Fédérations']) {
  test(`suivi d’une campagne à 1024 px : titre entier, tuiles sans débordement (${debut})`, async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 900 });
    await ouvrirSuivi(page, debut);
    const titre = page.getByRole('heading', { level: 1 });
    expect(await debordement(titre)).toBeLessThanOrEqual(0);
    expect((await titre.boundingBox())!.width).toBeGreaterThanOrEqual(300);
    for (const tuile of await page.locator('[data-testid^="tuile-"] > *, [data-testid^="carte-"] > *').all()) {
      expect(await debordement(tuile)).toBeLessThanOrEqual(0);
    }
  });
}

test('tableau des événements à 1440 px : la colonne « Relance » n’est pas coupée', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await ouvrirDemo(page, '/evenements', { offre: 'les-deux' });
  const tableau = page.getByRole('group', { name: 'Tableau des événements' });
  await expect(tableau).toBeVisible();
  expect(await debordement(tableau)).toBeLessThanOrEqual(0);
});

test('depuis la liste Contacts, « Créer > Nouveau contact » ouvre le formulaire', async ({ page }) => {
  await ouvrirDemo(page, '/console/contacts', { offre: 'crm' });
  await expect(page.getByRole('button', { name: 'Ajouter un contact' })).toBeVisible();
  await page.getByRole('button', { name: 'Créer', exact: true }).click();
  await page.getByRole('menuitem', { name: 'Nouveau contact' }).click();
  await expect(page.getByRole('dialog', { name: 'Ajouter un contact' })).toBeVisible();
});

test('fiche entreprise à 1024 px : adresses des contacts entières, « Ajouter à une liste » dans sa carte', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/companies', { offre: 'les-deux' });
  await page.locator('main a[href^="/companies/"]').first().click();
  const adresses = page.locator('aside a[href^="mailto:"]');
  await expect(adresses.first()).toBeVisible();
  for (const adresse of await adresses.all()) expect(await debordement(adresse)).toBeLessThanOrEqual(0);
  const liste = page.getByRole('combobox', { name: 'Liste manuelle' });
  await expect(liste).toBeVisible();
  expect(await liste.evaluate((e) => e.getBoundingClientRect().right - e.parentElement!.getBoundingClientRect().right)).toBeLessThanOrEqual(0);
});

test('bandeau du haut à 1024 px : rien ne dépasse, le rond du compte reste rond', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/companies', { offre: 'les-deux' });
  await expect(page.getByRole('link', { name: 'Nouvelle campagne' })).toBeVisible();
  expect(await debordement(page.getByRole('banner'))).toBeLessThanOrEqual(0);
  const rond = (await page.getByRole('button', { name: /^Menu utilisateur/ }).locator('span').first().boundingBox())!;
  expect(Math.abs(rond.width - rond.height)).toBeLessThanOrEqual(1);
  // Le titre de la page est entier ou absent, jamais réduit à quelques lettres.
  const titre = page.locator('[data-titre-page]');
  expect(await titre.evaluate((e) => getComputedStyle(e).visibility === 'hidden' || e.clientWidth >= 80)).toBe(true);
});

test('liste Contacts à 390 px : les choix de vue tiennent sur une ligne chacun', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 900 });
  await ouvrirDemo(page, '/console/contacts', { offre: 'crm' });
  const choix = page.getByRole('button', { name: 'Prospection (base froide)' });
  await expect(choix).toBeVisible();
  expect((await choix.boundingBox())!.height).toBeLessThanOrEqual(32);
});

test('utilisateurs à 1024 px : le rôle n’est pas recouvert par les boutons', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/users', { offre: 'les-deux' });
  const role = page.getByRole('cell').getByText('Administrateur', { exact: true }).first();
  await expect(role).toBeVisible();
  expect(await role.evaluate((e) => e.getBoundingClientRect().right - e.closest('[role="cell"]')!.getBoundingClientRect().right)).toBeLessThanOrEqual(0);
});

test('entreprises à 1024 px : la ville et le code postal sont entiers sous le nom', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/companies', { offre: 'les-deux' });
  const ville = page.getByText('Villeurbanne(69100)').or(page.getByText('Villeurbanne (69100)')).first();
  await expect(ville).toBeVisible();
  expect(await debordement(ville)).toBeLessThanOrEqual(0);
});

test('réponses à 1024 px : le détail garde assez de place pour être lu', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await ouvrirDemo(page, '/envoi/reponses', { offre: 'les-deux' });
  const nom = page.getByRole('heading', { name: 'Olivier Vidal' });
  await expect(nom).toBeVisible();
  expect((await nom.boundingBox())!.height).toBeLessThanOrEqual(32);
});

test('désinscriptions à 390 px : une adresse n’est pas coupée lettre par lettre', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 900 });
  await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
  const adresse = page.getByRole('cell', { name: 'chloe.meunier@electricite-fontaine.example' });
  await expect(adresse).toBeVisible();
  expect((await adresse.boundingBox())!.width).toBeGreaterThanOrEqual(150);
});

test('fiche contact à 390 px : les cartes gardent leur marge à droite', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 900 });
  await ouvrirDemo(page, '/console/contacts', { offre: 'les-deux' });
  await page.locator('main a[href*="/console/personnes/"]').first().click();
  const carte = page.getByRole('region', { name: 'État de ses messages (Envoi)' });
  await expect(carte.getByRole('table')).toBeVisible();
  expect(await carte.evaluate((e) => e.getBoundingClientRect().right)).toBeLessThanOrEqual(390 - 16);
});

for (const [adresse, nom, colonne] of [
  ['/federations', 'Tableau des fédérations', 'Partenariat'],
  ['/medias', 'Tableau des médias', 'Téléphone'],
  ['/evenements', 'Tableau des événements', 'Relance'],
] as const) {
  test(`${nom} à 1024 px : toutes les colonnes se lisent sans défiler`, async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 900 });
    await ouvrirDemo(page, adresse, { offre: 'les-deux' });
    const tableau = page.getByRole('group', { name: nom });
    await expect(tableau).toBeVisible();
    expect(await debordement(tableau)).toBeLessThanOrEqual(0);
    // En fiches, chaque case porte le nom de sa colonne.
    const derniere = tableau.locator(`tbody tr:first-child td[data-label="${colonne}"]`);
    await expect(derniere).toBeVisible();
    expect(await derniere.evaluate((e) => getComputedStyle(e, '::before').content)).toContain(colonne);
  });
}

for (const largeur of [1440, 1024]) {
  test(`Affaires à ${largeur} px : « Déplacer vers… » se lit en entier`, async ({ page }) => {
    await page.setViewportSize({ width: largeur, height: 900 });
    await ouvrirDemo(page, '/affaires', { offre: 'les-deux' });
    const listes = page.getByRole('combobox', { name: /^Déplacer .* vers…$/ });
    await expect(listes.first()).toBeVisible();
    for (const liste of await listes.all()) {
      // La place du texte (hors marges et flèche) suffit au libellé le plus long proposé au repos.
      expect((await liste.boundingBox())!.width).toBeGreaterThanOrEqual(170);
    }
  });
}

for (const [adresse, nom] of [
  ['/federations', 'Tableau des fédérations'],
  ['/evenements', 'Tableau des événements'],
] as const) {
  test(`${nom} à 390 px : en fiches, sans défilement de côté`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await ouvrirDemo(page, adresse, { offre: 'les-deux' });
    const tableau = page.getByRole('group', { name: nom });
    await expect(tableau).toBeVisible();
    expect(await debordement(tableau)).toBeLessThanOrEqual(0);
  });
}
