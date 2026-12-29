/** DM8 — défauts n1, n3, n4, n5 et n10 de la recette V3-V4, au clavier, à 390 et 1440 px. */
import { test, expect, type Page } from '@playwright/test';
import { controleAxe, ouvrirDemo } from './outils';

const sansDebord = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

for (const largeur of [390, 1440]) {
  test.describe(`${largeur} px`, () => {
    test.use({ viewport: { width: largeur, height: largeur === 390 ? 844 : 900 } });

    test('n1 : la fiche d’une personne qui a dit STOP n’invite plus à appeler', async ({ page }) => {
      await ouvrirDemo(page, '/console', { offre: 'crm' });
      const cle = await page.evaluate(async () => {
        const lire = async (chemin: string): Promise<unknown> => (await fetch(`/api/v1${chemin}`)).json();
        const hub = await lire('/crm/contacts-hub?per_page=100') as { data: { contacts: { person_key: string }[] }[] };
        for (const c of hub.data.flatMap((o) => o.contacts)) {
          const t = await lire(`/crm/persons/${c.person_key}/timeline`) as { fiche: { etat_telephone?: string; retire_le: string | null } };
          if (t.fiche.etat_telephone === 'oppose' && t.fiche.retire_le === null) return c.person_key;
        }
        return null;
      });
      expect(cle).not.toBeNull();
      await ouvrirDemo(page, `/console/personnes/${cle}`, { offre: 'crm' });
      const bloc = page.getByRole('region', { name: 'Coordonnées et oppositions' });
      await expect(bloc.getByText('Ne pas appeler', { exact: true })).toBeVisible();
      await expect(bloc.getByText('Ouvert', { exact: true })).toHaveCount(0);
      await expect(page.getByText(/ne veut plus être contactée : ne pas appeler/)).toBeVisible();
      await expect(page.getByRole('button', { name: /Noter un appel|Planifier un rappel/ })).toHaveCount(0);
      await sansDebord(page);
      await controleAxe(page);
    });

    test('n4 : la relance proposée a un autre texte, le texte déjà pris est grisé', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/campagnes/nouvelle?etiquette=salon-artisans-2026', { offre: 'envoi' });
      await page.getByRole('button', { name: /Continuer : message/ }).press('Enter');
      const premier = page.getByLabel('Message 1');
      await expect(premier).not.toHaveValue('');
      await page.getByRole('button', { name: /Ajouter une relance/ }).press('Enter');
      const relance = page.getByLabel('Message 2');
      await expect(relance).not.toHaveValue(await premier.inputValue());
      await expect(relance.locator('option', { hasText: 'même texte que le message 1' })).toBeDisabled();
      await sansDebord(page);
      await controleAxe(page);
    });

    test('réglages d’envoi : la consigne d’accès au serveur se lit sur toute la largeur utile, pas mot à mot', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/reglages', { offre: 'les-deux' });
      const consigne = page.getByText('Aucun accès : rien ne peut partir par ce serveur.');
      await expect(consigne).toBeVisible();
      expect((await consigne.boundingBox())!.width).toBeGreaterThan(200);
      await sansDebord(page);
    });

    test('n5 : la campagne nomme le domaine qui arrête l’envoi', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/campagnes/cmp-blq-domaine_non_regle', { offre: 'envoi' });
      await expect(page.getByTestId('bandeau-blocage')).toContainText('nouveau.exemple n’est pas réglé');
      await sansDebord(page);
      await controleAxe(page);
    });

    test('n3 et n10 : l’éditeur s’ouvre une fois ; le retour arrière demande avant de perdre le texte', async ({ page }) => {
      await ouvrirDemo(page, '/envoi/campagnes/messages', { offre: 'envoi' });
      await page.getByRole('link', { name: /Nouveau message/ }).or(page.getByRole('button', { name: /Nouveau message/ })).first().click();
      const texte = page.getByRole('textbox', { name: 'Texte' });
      await texte.fill('Texte à garder');
      const questions: string[] = [];
      page.once('dialog', (d) => { questions.push(d.message()); void d.dismiss(); });
      await page.evaluate(() => { window.history.back(); });
      await expect.poll(() => questions.length).toBe(1);
      expect(questions[0]).toContain('votre texte sera perdu');
      await expect(texte).toHaveValue('Texte à garder');
      await sansDebord(page);
      page.once('dialog', (d) => void d.accept());
      await page.evaluate(() => { window.history.back(); });
      await expect(page).toHaveURL(/\/envoi\/campagnes\/messages(\?|$)/);
    });
  });
}
