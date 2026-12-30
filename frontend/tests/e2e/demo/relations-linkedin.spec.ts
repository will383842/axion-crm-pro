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
