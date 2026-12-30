/** Tableau de campagne dans la démo : bilan, nouvelles entreprises, copie en brouillon (jamais d'envoi), journal, export, téléphone. */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

test.describe('démo — tableau de campagne', () => {
  test('visés, retenus, partis, écartés ; « Envoyer aux nouveaux » prépare un brouillon, sans rien lancer', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-11', { offre: 'envoi' });
    const bilan = page.getByTestId('bilan-campagne');
    for (const libelle of ['Visés', 'Retenus', 'Partis', 'Écartés']) await expect(bilan.getByText(libelle, { exact: true })).toBeVisible();
    await expect(page.getByTestId('motifs-ecartes')).toContainText('Déjà contactée');
    await expect(page.getByTestId('passages')).toContainText('(affiché)');
    await expect(page.getByRole('button', { name: 'Envoyer aux nouveaux' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Compter les nouvelles entreprises' }).click();
    await expect(page.getByTestId('compte-nouveaux')).toContainText('24 nouvelles entreprises depuis le');
    await controleAxe(page);
    await page.getByRole('button', { name: 'Envoyer aux nouveaux' }).click();
    const dialogue = page.getByRole('dialog');
    await expect(dialogue).toContainText('Rien ne part tant que vous n’avez pas validé puis lancé la copie.');
    await controleAxe(page);
    await dialogue.getByRole('button', { name: 'Préparer la copie' }).click();
    await expect(page).toHaveURL(/\/envoi\/campagnes\/nouvelle\?.*brouillon=/);
  });

  test('journal en phrases, export de la liste, téléphone 360 px', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/cmp-11', { offre: 'envoi' });
    await page.getByRole('tab', { name: 'Journal' }).click();
    await expect(page.getByTestId('journal-campagne')).toContainText('a validé la campagne.');
    await page.getByRole('tab', { name: /Destinataires/ }).click();
    const attente = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Exporter la liste' }).click();
    expect((await attente).suggestedFilename()).toBe('destinataires-campagne.csv');
    await page.getByRole('tab', { name: 'Progression' }).click();
    await passage360(page);
    await expect(page.getByTestId('bilan-campagne')).toBeVisible();
    await controleAxe(page);
  });
});
