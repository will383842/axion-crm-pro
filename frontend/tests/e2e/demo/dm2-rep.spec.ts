/**
 * DM2-REP — démo de la boîte des réponses d'Envoi et des réponses à rattacher.
 * Jouée par `.github/workflows/demo.yml` sur le build de démo.
 *
 *  · P6  : traiter la réponse de Paul Morin en 2 clics (l'ouvrir, appliquer la suggestion) ;
 *  · T7  : répondre à Paul Morin depuis le téléphone (360 px) ;
 *  · STOP confirmé : la personne est mise à l'écart, les données restent ;
 *  · à rattacher : rattacher une réponse sans fiche ;
 *  · les 4 états, l'accessibilité et le 360 px.
 */
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

test.describe('DM2-REP — réponses', () => {
  test('P6 : traiter la réponse de Paul Morin en 2 clics', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/reponses', { offre: 'les-deux' });
    await expect(page.getByRole('heading', { level: 1, name: 'Réponses' })).toBeVisible();
    await page.getByRole('list', { name: 'Réponses à traiter' }).getByRole('button', { name: /Paul Morin/ }).click();
    await page.getByRole('button', { name: 'Appliquer la suggestion' }).click();
    await expect(page.getByRole('status', { name: 'Résumé envoyé au CRM' })).toContainText('Tâche CRM');
    await controleAxe(page);

    // Le geste survit au rechargement (la démo garde la session).
    await page.reload();
    await expect(page.getByRole('list', { name: 'Réponses à traiter' }).getByRole('button', { name: /Paul Morin/ })).toHaveCount(0);
  });

  test('T7 : répondre à Paul Morin à 360 px', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 });
    await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi' });
    await page.getByRole('list', { name: 'Réponses à traiter' }).getByRole('button', { name: /Paul Morin/ }).click();
    await passage360(page);
    const zone = page.getByRole('textbox', { name: 'Votre réponse' });
    await zone.fill('Bonjour Paul, avec plaisir. Je vous appelle jeudi à 10 h.');
    const envoyer = page.getByRole('button', { name: 'Envoyer la réponse' });
    const boite = await envoyer.boundingBox();
    expect(boite?.height ?? 0).toBeGreaterThanOrEqual(44);
    await envoyer.click();
    await expect(page.getByText('Bonjour Paul, avec plaisir. Je vous appelle jeudi à 10 h.').first()).toBeVisible();
    await passage360(page);
  });

  for (const largeur of [1440, 390]) {
    test(`répondre à ${largeur} px, au clavier : refus expliqué, texte gardé, puis envoi`, async ({ page }) => {
      await page.setViewportSize({ width: largeur, height: 844 });
      await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi' });
      await page.getByRole('list', { name: 'Réponses à traiter' }).getByRole('button', { name: /Paul Morin/ }).click();
      await expect(page.getByText('Part entre 8 h et 19 h, heure de Paris')).toBeVisible();
      const zone = page.getByRole('textbox', { name: 'Votre réponse' });
      await zone.fill('Bonjour {prénom}, merci.');
      const envoyer = page.getByRole('button', { name: 'Envoyer la réponse' });
      await envoyer.press('Enter');
      await expect(page.getByRole('alert').filter({ hasText: 'champ à remplir : {prénom}' })).toBeVisible();
      await expect(zone).toHaveValue('Bonjour {prénom}, merci.');
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await zone.fill('Bonjour Paul, merci.');
      await envoyer.press('Enter');
      await expect(page.getByRole('list', { name: 'Fil de la conversation' })).toContainText('Bonjour Paul, merci.');
      await expect(zone).toHaveValue('');
      await controleAxe(page);
    });
  }

  test('STOP confirmé : mis à l’écart des envois, rien n’est supprimé', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi' });
    await page.getByRole('list', { name: 'Réponses à traiter' }).getByRole('button', { name: /Paul Morin/ }).click();
    await page.getByRole('button', { name: /STOP/ }).click();
    const dialogue = page.getByRole('dialog');
    await expect(dialogue.getByRole('heading', { name: /à l’écart des envois/ })).toBeVisible();
    await expect(dialogue).toContainText('données sont conservées');
    await dialogue.getByRole('button', { name: 'Confirmer le STOP' }).click();
    await expect(page.getByRole('status', { name: 'Résumé envoyé au CRM' })).toContainText('écart');
    await page.getByRole('link', { name: /Traitées/ }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Réponses traitées' })).toBeVisible();
    await expect(page.getByText('Paul Morin').first()).toBeVisible();
  });

  for (const largeur of [1280, 360]) {
    test(`un STOP déjà classé s’étend à l’organisation, au clavier, à ${largeur} px ; contraste et axe`, async ({ page }) => {
      const axe = async () => {
        // Fenêtre encore en train d'apparaître : ses couleurs seraient mesurées à demi transparentes.
        await page.evaluate(() => Promise.allSettled(document.getAnimations().filter((a) => a.effect?.getComputedTiming().endTime !== Infinity).map((a) => a.finished)));
        const { violations } = await new AxeBuilder({ page }).include('main, [role="dialog"]').analyze();
        expect(violations.filter((v) => v.impact === 'critical' || v.impact === 'serious').flatMap((v) => v.nodes.map((n) => `${v.id} ${n.html}`))).toEqual([]);
      };
      await page.setViewportSize({ width: largeur, height: 800 });
      await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi' });
      await page.getByRole('list', { name: 'Réponses à traiter' }).getByRole('button', { name: /Paul Morin/ }).click();
      await expect(page.getByRole('list', { name: 'Fil de la conversation' })).toBeVisible();
      await axe();
      await page.getByRole('button', { name: /STOP/ }).click();
      await expect(page.getByRole('dialog').getByRole('checkbox', { name: /Étendre à toute l’organisation/ })).not.toBeChecked();
      await axe();
      await page.getByRole('dialog').getByRole('button', { name: 'Confirmer le STOP' }).click();
      await page.getByRole('link', { name: /Traitées/ }).click();
      const etendre = page.getByRole('button', { name: 'Étendre à toute l’organisation le STOP de Paul Morin' });
      await expect(etendre).toBeVisible();
      await axe();
      await etendre.press('Enter');
      const fenetre = page.getByRole('dialog');
      await axe();
      await fenetre.getByRole('button', { name: 'Étendre à toute l’organisation' }).press('Enter');
      await expect(page.getByText('L’entreprise n’est plus à démarcher')).toBeVisible();
      await expect(etendre).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    });
  }

  for (const largeur of [1280, 360]) {
    test(`plus de 100 réponses : la page suivante au clavier, puis un classement hors ligne, à ${largeur} px ; axe`, async ({ page, context }) => {
      const verifier = async () => {
        const { violations } = await new AxeBuilder({ page }).include('main').analyze();
        expect(violations.filter((v) => v.impact === 'critical' || v.impact === 'serious').flatMap((v) => v.nodes.map((n) => `${v.id} ${n.html}`))).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
      };
      // Réponses fictives ajoutées au journal de la démo, comme des gestes déjà faits : 120 STOP traités, 120 réponses à traiter.
      await page.addInitScript(() => {
        if (sessionStorage.getItem('axion-demo:journal') !== null) return;
        const gestes = ['stop', 'question'].flatMap((classement) => Array.from({ length: 120 }, (_, n) => ({ sorte: 'ajouter', collection: 'reponses', valeur: {
          id: `rep-e2e-${classement}-${n}`, recue_le: new Date(Date.UTC(2020, 0, 2) - n * 60_000).toISOString(), campagne_id: null, destinataire_id: null, boite_id: 'boi-claire', de: `e${n}@essai.example`,
          prenom: 'Essai', nom: `${classement}-${n}`, organisation: 'Boulangerie des Tilleuls', objet: 'RE: essai', extrait: 'Texte fictif.', classement, suggestion: { classement, confiance: 90 }, traitee: classement === 'stop' } })));
        sessionStorage.setItem('axion-demo:journal', JSON.stringify({ version: 1, gestes }));
      });
      await page.setViewportSize({ width: largeur, height: 800 });
      const pages = page.getByRole('navigation', { name: 'Pages des réponses' });

      await ouvrirDemo(page, '/envoi/reponses/traitees', { offre: 'envoi' });
      await expect(pages).toContainText(/Page 1 sur 2 · 1\d\d réponses/);
      await expect(page.getByRole('listitem', { name: 'Réponse de Essai stop-119' })).toHaveCount(0);
      await verifier();
      await pages.getByRole('button', { name: 'Suivant' }).press('Enter');
      await expect(pages).toContainText('Page 2 sur 2');
      await expect(page.getByRole('button', { name: 'Étendre à toute l’organisation le STOP de Essai stop-119' })).toBeVisible();
      await verifier();

      await page.getByRole('link', { name: /À traiter/ }).click();
      await expect(pages).toContainText('Page 1 sur 2');
      await pages.getByRole('button', { name: 'Suivant' }).press('Enter');
      await expect(pages).toContainText('Page 2 sur 2');
      await expect(page.getByRole('article', { name: /^Réponse de Essai question-/ })).toBeVisible();
      await context.setOffline(true);
      await page.keyboard.press('1');
      await expect(page.getByRole('alert').filter({ hasText: 'Vous êtes hors ligne : rien n’est parti' })).toBeVisible();
      await verifier();
      await context.setOffline(false);
    });
  }

  for (const largeur of [1280, 360]) {
    test(`hors ligne, répondre et créer une fiche : dit, la saisie reste ; recherche par adresse exacte, à ${largeur} px ; axe`, async ({ page, context }) => {
      const horsLigne = page.getByRole('alert').filter({ hasText: 'Vous êtes hors ligne : rien n’est parti' });
      const verifier = async () => {
        await page.evaluate(() => Promise.allSettled(document.getAnimations().filter((a) => a.effect?.getComputedTiming().endTime !== Infinity).map((a) => a.finished)));
        const { violations } = await new AxeBuilder({ page }).include('main, [role="dialog"]').analyze();
        expect(violations.filter((v) => v.impact === 'critical' || v.impact === 'serious').flatMap((v) => v.nodes.map((n) => `${v.id} ${n.html}`))).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
      };
      await page.setViewportSize({ width: largeur, height: 800 });
      await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi' });
      const zone = page.getByRole('textbox', { name: 'Votre réponse' });
      await zone.fill('Texte fictif.');
      await context.setOffline(true);
      await page.getByRole('button', { name: 'Envoyer la réponse' }).click();
      await expect(horsLigne).toBeVisible();
      await expect(zone).toHaveValue('Texte fictif.');
      await verifier();
      await context.setOffline(false);

      await ouvrirDemo(page, '/envoi/reponses/a-rattacher', { offre: 'envoi' });
      await page.getByRole('button', { name: /Créer une nouvelle fiche/ }).first().click();
      // Prénom et nom sont obligatoires : sans eux « Créer la fiche » reste grisé.
      await page.getByRole('dialog').getByRole('textbox', { name: 'Prénom' }).fill('Zoé');
      await page.getByRole('dialog').getByRole('textbox', { name: 'Nom', exact: true }).fill('Fictive');
      await context.setOffline(true);
      await page.getByRole('dialog').getByRole('button', { name: 'Créer la fiche' }).click();
      await expect(horsLigne).toBeVisible();
      await verifier();
      await context.setOffline(false);
      await expect(page.getByRole('dialog')).toBeVisible();

      await ouvrirDemo(page, '/envoi/reponses/traitees', { offre: 'envoi' });
      await page.getByRole('searchbox', { name: 'Rechercher une adresse e-mail exacte' }).fill('absente@essai.example');
      await expect(page.getByText('seulement l’adresse e-mail exacte')).toBeVisible();
      await verifier();
      // Comme le serveur : le nom d'une réponse listée ne la trouve pas, son adresse entière si.
      const champ = page.getByRole('searchbox', { name: 'Rechercher une adresse e-mail exacte' });
      await champ.fill('');
      const ligne = page.getByRole('listitem', { name: /^Réponse de / }).first();
      const nom = (await ligne.getAttribute('aria-label'))!.replace('Réponse de ', '');
      const adresse = (await ligne.innerText()).match(/\S+@\S+/)![0];
      await champ.fill(nom);
      await expect(page.getByText('seulement l’adresse e-mail exacte')).toBeVisible();
      await champ.fill(adresse);
      await expect(page.getByRole('listitem', { name: `Réponse de ${nom}` }).first()).toBeVisible();
    });
  }

  test('à rattacher : rattacher une réponse à une fiche', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/reponses/a-rattacher', { offre: 'envoi' });
    await expect(page.getByRole('heading', { level: 1, name: 'Réponses à rattacher' })).toBeVisible();
    const carte = page.getByRole('article', { name: /p\.morin@boulangerie-tilleuls\.example/ });
    await expect(carte).toBeVisible();
    await controleAxe(page);
    await passage360(page);
    await carte.getByRole('listitem', { name: /Paul Morin/ }).getByRole('button', { name: /Rattacher/ }).click();
    await expect(carte).toHaveCount(0);
  });

  test('les états vide et erreur sont propres', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi', etat: 'vide' });
    await expect(page.getByRole('heading', { name: 'Aucune réponse à traiter' })).toBeVisible();
    await controleAxe(page);
    await ouvrirDemo(page, '/envoi/reponses', { offre: 'envoi', etat: 'erreur' });
    await expect(page.getByRole('alert')).toBeVisible();
    await ouvrirDemo(page, '/envoi/reponses/traitees', { offre: 'envoi' });
    await expect(page.getByRole('heading', { level: 1, name: 'Réponses traitées' })).toBeVisible();
    await passage360(page);
  });
});
