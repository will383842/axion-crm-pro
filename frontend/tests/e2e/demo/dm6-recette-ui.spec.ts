/**
 * DM6 — recette V3-V4 par l'écran (25/12/2026), gestes qui n'avaient aucun e2e : accès au serveur d'envoi avec le code du
 * propriétaire, saisie refusée puis double clic au registre, pause au téléphone. Jouée par `demo.yml`, rien ne part.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

const SECRET = 'secret-fictif-0123456789abcdef0123456789';
/** Deux clics rapprochés, comme à la main (un clic sans aucun délai n'existe pas à la souris). */
const DOUBLE = { delay: 40 } as const;

for (const largeur of [1440, 390]) {
  test(`accès au serveur : rien sans le code du propriétaire, aucun secret réaffiché (${largeur} px)`, async ({ page }) => {
    await page.setViewportSize({ width: largeur, height: 860 });
    await ouvrirDemo(page, '/envoi/reglages', { offre: 'les-deux' });
    await page.getByRole('button', { name: /^(Enregistrer un accès|Changer)$/ }).first().click();
    const fenetre = page.getByRole('dialog', { name: 'Enregistrer l’accès au serveur' });
    const demander = fenetre.getByRole('button', { name: 'Recevoir un code' });

    await fenetre.getByLabel('Adresse du serveur').fill('https://envoi.exemple.test');
    await fenetre.getByLabel('Secret partagé').fill(SECRET);
    await fenetre.getByLabel('Autorité de certification').fill('ac fictive');
    await fenetre.getByLabel('Certificat du CRM').fill('certificat fictif');
    await expect(demander).toBeDisabled(); // il manque la clé privée
    await fenetre.getByLabel('Clé privée du CRM').fill('clé fictive');
    await demander.click();

    const code = fenetre.getByLabel('Code reçu par courriel');
    await expect(code).toBeVisible();
    await expect(fenetre.getByLabel('Secret partagé')).toHaveCount(0);
    await controleAxe(page);
    await code.fill('000000');
    await fenetre.getByRole('button', { name: 'Enregistrer l’accès' }).click();
    await expect(fenetre.getByText(/Code invalide, expiré/)).toBeVisible();
    await code.fill('123456');
    await fenetre.getByRole('button', { name: 'Enregistrer l’accès' }).dblclick(DOUBLE);

    await expect(fenetre).toBeHidden();
    await expect(page.getByText(/Le feu vert est retiré : donnez-le de nouveau/)).toBeVisible();
    expect(await page.content()).not.toContain(SECRET);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
  });
}

test('registre : une saisie refusée reste à corriger, un double clic n’inscrit qu’une ligne', async ({ page }) => {
  await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
  await page.getByRole('button', { name: 'Ajouter au registre' }).click();
  const fenetre = page.getByRole('dialog');
  const valeur = fenetre.getByRole('textbox', { name: 'Adresse ou domaine à inscrire' });
  await fenetre.getByRole('combobox', { name: 'Portée' }).selectOption('domaine');
  await valeur.fill('gmail.com');
  await fenetre.getByRole('button', { name: 'Inscrire' }).click();
  await expect(fenetre.getByText(/messagerie grand public/)).toBeVisible();
  await expect(valeur).toHaveValue('gmail.com');

  await valeur.fill('recette-ui.example');
  await fenetre.getByRole('button', { name: 'Inscrire' }).dblclick(DOUBLE);
  await expect(fenetre).toBeHidden();
  await page.getByRole('searchbox', { name: 'Rechercher dans le registre' }).or(page.getByLabel('Rechercher dans le registre')).first().fill('recette-ui');
  await expect(page.getByRole('row', { name: /recette-ui\.example/ })).toHaveCount(1);
});

test('téléphone : une pause annulée ne change rien ; confirmée d’un double clic, elle tient', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await ouvrirDemo(page, '/envoi/campagnes/cmp-01', { offre: 'envoi' });
  const pause = page.getByRole('button', { name: 'Mettre en pause', exact: true });
  const fenetre = page.getByRole('dialog', { name: 'Mettre en pause ?' });
  await pause.click();
  await fenetre.getByRole('button', { name: 'Annuler' }).click();
  await expect(fenetre).toBeHidden();
  await expect(pause).toBeVisible();

  await pause.click();
  await fenetre.getByRole('button', { name: 'Mettre en pause' }).dblclick(DOUBLE);
  await expect(fenetre).toBeHidden();
  await expect(page.getByText('La campagne est en pause : rien ne part tant que vous ne la reprenez pas.')).toBeVisible();
  await expect(pause).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Reprendre', exact: true })).toBeVisible();
});
