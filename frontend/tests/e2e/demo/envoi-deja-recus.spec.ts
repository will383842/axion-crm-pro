/** EM-09 — « Exclure ceux qui ont déjà reçu » dans la démo : au clavier, au téléphone (360 px), et le compteur de la campagne. */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

const PHRASE = 'Même si la case est décochée, une personne ne reçoit jamais deux fois exactement le même message.';

test.describe('démo — déjà reçu (EM-09)', () => {
  test('dupliquer au clavier, case décochée, sans les messages : l’assistant rouvre la copie avec la case décochée', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes', { offre: 'envoi' });
    const bouton = page.getByRole('row', { name: /Clubs d’entreprises Savoie/ }).getByRole('button', { name: /^Dupliquer/ });
    await bouton.focus();
    await page.keyboard.press('Enter');
    const dialogue = page.getByRole('dialog');
    const case_ = dialogue.getByRole('checkbox', { name: 'Exclure ceux qui ont déjà reçu' });
    await expect(case_).toBeChecked();
    await expect(case_).toHaveAccessibleDescription(PHRASE);
    // On atteint la case par la seule touche Tab, puis Espace la décoche.
    for (let i = 0; i < 12 && !(await case_.evaluate((e) => e === document.activeElement)); i++) await page.keyboard.press('Tab');
    await expect(case_).toBeFocused();
    await page.keyboard.press('Space');
    await expect(case_).not.toBeChecked();
    await page.keyboard.press('Shift+Tab');
    await expect(dialogue.getByRole('checkbox', { name: 'Garder les messages' })).toBeFocused();
    await page.keyboard.press('Space');
    await controleAxe(page);
    await dialogue.getByRole('button', { name: /Créer la copie/ }).press('Enter');
    await page.getByRole('link', { name: 'Reprendre la création' }).press('Enter');
    await expect(page.getByRole('checkbox', { name: /Exclure ceux qui ont déjà reçu/ })).not.toBeChecked();
  });

  test('téléphone 360 px : la case de l’assistant, sa phrase et le compteur tiennent dans l’écran', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/nouvelle', { offre: 'envoi' });
    const case_ = page.getByRole('checkbox', { name: /Exclure ceux qui ont déjà reçu/ });
    await expect(case_).toBeChecked();
    await passage360(page);
    await expect(page.getByText(PHRASE)).toBeVisible();
    const zone = await page.locator('label', { has: case_ }).boundingBox();
    expect(zone!.height).toBeGreaterThanOrEqual(44);
    await page.locator('label', { has: case_ }).click();
    await expect(case_).not.toBeChecked();
    await controleAxe(page);

    await ouvrirDemo(page, '/envoi/campagnes/cmp-11', { offre: 'envoi' });
    await expect(page.getByTestId('bandeau-deja-recu')).toHaveText('Ont déjà reçu ce message : 12 personnes, écartées de la préparation.');
    await passage360(page);
    await controleAxe(page);
  });
});
