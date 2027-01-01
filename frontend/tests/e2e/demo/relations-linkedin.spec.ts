/** « Mes relations LinkedIn » en démo : la liste, puis déposer un fichier fictif, contrôler, dire oui. */
import { expect, test } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

const FICHIER = [
  'Notes:',
  '"Fichier fictif de démonstration."',
  '',
  'First Name,Last Name,URL,Connected On',
  'Inès,Garnier,https://profil.example.test/in/ines-garnier,30 Dec 2025',
  'Hugo,Marchand,https://profil.example.test/in/hugo-marchand,02 Oct 2026',
  '',
].join('\n');

test('déposer, contrôler, ajouter, retrouver dans la liste', async ({ page }) => {
  await ouvrirDemo(page, '/console/relations-linkedin');
  await expect(page.getByRole('heading', { level: 1, name: 'Mes relations LinkedIn' })).toBeVisible();
  await expect(page.getByText('Camille Vidal')).toBeVisible();

  await page.getByRole('button', { name: 'Déposer un fichier' }).click();
  await page.getByLabel('Fichier des relations').setInputFiles({ name: 'Connections.csv', mimeType: 'text/csv', buffer: Buffer.from(FICHIER, 'utf8') });
  await page.getByRole('button', { name: 'Contrôler' }).click();
  await expect(page.getByText('2 personnes lues : 1 déjà dans le CRM, 1 nouvelle, 0 à vérifier.')).toBeVisible();
  await controleAxe(page);
  await page.getByRole('button', { name: 'Ajouter cette personne' }).click();
  await page.getByRole('button', { name: 'Voir mes relations' }).click();
  await expect(page.getByText('Inès Garnier')).toBeVisible();
  await controleAxe(page);
  await passage360(page);
});

test('rattacher, comparer, ne plus garder, et la notice avant le dépôt', async ({ page }) => {
  await ouvrirDemo(page, '/console/relations-linkedin');

  await page.getByRole('button', { name: 'Rattacher Camille Vidal' }).click();
  await page.getByRole('combobox', { name: 'Entreprise' }).fill('sa');
  await expect(page.getByText(/devient un contact comme les autres/)).toBeVisible();
  await controleAxe(page);
  await passage360(page);
  await page.getByRole('button', { name: 'Fermer' }).click();

  await page.getByRole('tab', { name: /À vérifier/ }).click();
  await page.getByRole('button', { name: 'Comparer Julie Perrin' }).click();
  await expect(page.getByText('Responsable des achats')).toBeVisible();
  await controleAxe(page);
  await passage360(page);
  await page.getByRole('button', { name: 'C’est la même personne (fiche Julie Perrin)' }).click();
  await expect(page.getByText('Aucune relation à vérifier')).toBeVisible();

  await page.getByRole('tab', { name: /Rattachées/ }).click();
  await page.getByRole('button', { name: 'Ne plus garder Paul Morin' }).click();
  await expect(page.getByRole('dialog')).toContainText('ne reviendra pas');
  await controleAxe(page);
  await page.getByRole('dialog').getByRole('button', { name: 'Ne plus garder' }).click();
  await expect(page.getByText('Paul Morin', { exact: true })).toHaveCount(0);

  await page.getByRole('button', { name: 'Déposer un fichier' }).click();
  await expect(page.getByRole('heading', { name: 'Avant de déposer : informer ces personnes' })).toBeVisible();
  await controleAxe(page);
  await passage360(page);
});

test('fichier mal formé refusé avec sa raison ; ligne répétée comptée une seule fois', async ({ page }) => {
  await ouvrirDemo(page, '/console/relations-linkedin');
  await page.getByRole('button', { name: 'Déposer un fichier' }).click();
  const champ = page.getByLabel('Fichier des relations');
  await champ.setInputFiles({ name: 'Connections.csv', mimeType: 'text/csv', buffer: Buffer.from('a,b,c\n1,2,3\n', 'utf8') });
  await expect(page.getByRole('alert')).toContainText('n’est pas la liste des relations');
  await expect(page.getByRole('button', { name: 'Contrôler' })).toBeDisabled();

  const ligne = 'Alice,Nouvelle,https://profil.example.test/in/alice-nouvelle,02 Oct 2026';
  await champ.setInputFiles({ name: 'Connections.csv', mimeType: 'text/csv', buffer: Buffer.from(`First Name,Last Name,URL,Connected On\n${ligne}\n${ligne}\n`, 'utf8') });
  await page.getByRole('button', { name: 'Contrôler' }).click();
  await expect(page.getByText(/1 ligne répétée dans le fichier, comptée une seule fois/)).toBeVisible();
});
