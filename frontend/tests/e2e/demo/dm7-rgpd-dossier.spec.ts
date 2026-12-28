/** U4 : le dossier d'une demande d'accès se remet par un lien affiché une fois. Démo, au clavier, à 390 et 1440 px. Jouée par `demo.yml`. */
import { expect, test } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

for (const width of [390, 1440]) {
  test(`demande d’accès : traiter, copier le lien, le refaire (${width} px)`, async ({ page, context }) => {
    await page.setViewportSize({ width, height: 800 });
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await ouvrirDemo(page, '/rgpd/requests', { offre: 'les-deux' });
    const ligne = page.getByRole('row', { name: /paul\.morin@example\.test/ });
    await expect(ligne.getByRole('button', { name: 'Traiter' })).toBeEnabled(); // grisé tant que les droits ne sont pas lus
    await ligne.getByRole('button', { name: 'Traiter' }).press('Enter');
    // Plusieurs noms à cette adresse : l'écran le dit avant la remise, rien n'est coché d'avance.
    await expect(page.getByText('2 fiches et 1 compte à vérifier : cette adresse porte plusieurs noms')).toBeVisible();
    await page.getByRole('checkbox', { name: /Paul Morin/ }).press('Space');
    await expect(page.getByText('1 fiche et 1 compte ne partiront pas. Le dossier le dira.')).toBeVisible();
    // Le compte porte une initiale : le propriétaire le reconnaît et le coche.
    const compte = page.getByRole('checkbox', { name: /P\. Morin · Compte du CRM/ });
    await expect(compte).not.toBeChecked();
    await compte.press('Space');
    await expect(page.getByText('1 fiche ne partira pas. Le dossier le dira.')).toBeVisible();
    const traiter = page.getByRole('button', { name: 'Marquer comme traitée' });
    await expect(traiter).toBeInViewport({ ratio: 1 });
    await controleAxe(page);
    await expect(traiter).toBeEnabled();
    await traiter.press('Enter');

    const fenetre = page.getByRole('dialog', { name: 'Le dossier est prêt' });
    const champ = fenetre.getByRole('textbox', { name: 'Lien du dossier' });
    await expect(fenetre.getByRole('button', { name: 'Copier' })).toBeInViewport({ ratio: 1 });
    await expect(fenetre.getByRole('button', { name: /fermer$/ })).toBeInViewport({ ratio: 1 });
    await expect(fenetre.getByText(/Dossier incomplet, et il le dit : 1 fiche/)).toBeVisible();
    const premier = await champ.inputValue();
    expect(premier).toContain('/api/v1/rgpd/export/');
    await fenetre.getByRole('button', { name: 'Copier' }).press('Enter');
    await expect(fenetre.getByText('Lien copié.')).toBeVisible();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(premier);
    await controleAxe(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await fenetre.getByRole('button', { name: /fermer$/ }).press('Enter');
    await expect(fenetre).toHaveCount(0);

    await ligne.getByRole('button', { name: 'Refaire le lien' }).press('Enter');
    await expect(page.getByText('L’ancien lien cessera de marcher.', { exact: false })).toBeVisible();
    const fabriquer = page.getByRole('button', { name: 'Fabriquer un nouveau lien' });
    await expect(fabriquer).toBeEnabled(); // grisé tant que les fiches ne sont pas lues
    await expect(page.getByText('2 fiches et 1 compte ne partiront pas. Le dossier le dira.')).toBeInViewport({ ratio: 1 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await fabriquer.press('Enter');
    await expect(champ).toBeVisible();
    await expect(fenetre.getByText(/Dossier incomplet, et il le dit : 2 fiches et 1 autre élément/)).toBeVisible();
    expect(await champ.inputValue()).not.toBe(premier);
  });
}

for (const width of [390, 1440]) {
  test(`opposition traitée : la fiche entreprise qui porte encore son numéro est dite, et s’ouvre (${width} px)`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    await ouvrirDemo(page, '/rgpd/requests', { offre: 'les-deux' });
    const traiter = page.getByRole('row', { name: /yves\.roche@example\.test/ }).getByRole('button', { name: 'Traiter' });
    await expect(traiter).toBeEnabled();
    await traiter.press('Enter');
    await page.getByRole('button', { name: 'Marquer comme traitée' }).press('Enter');
    const avis = page.getByRole('note').filter({ hasText: '1 fiche entreprise porte encore un numéro de cette personne' });
    await expect(avis.getByText(/Le numéro est gardé : c’est à vous de décider de le retirer/)).toBeVisible();
    await controleAxe(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await avis.getByRole('link').press('Enter');
    await expect(page).toHaveURL(/\/companies\/\d+/);
  });
}
