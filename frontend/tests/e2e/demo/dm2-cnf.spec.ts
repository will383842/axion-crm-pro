/**
 * DM2-CNF — démo des désinscriptions, alertes, réglages d'envoi et page
 * publique. Parcours P8 : Ctrl K → « Puis-je écrire à… ? ». Jouée par
 * `.github/workflows/demo.yml` sur le build de démo.
 */
import { test, expect } from '@playwright/test';
import { controleAxe, ouvrirDemo, passage360 } from './outils';

test.describe('DM2-CNF : conformité et réglages d’envoi', () => {
  test('P8 : Ctrl K mène à « Puis-je écrire à… ? » et répond avec le motif', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes', { offre: 'les-deux' });
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(async () => {
      await page.keyboard.press('ControlOrMeta+k');
      await expect(page.locator('[cmdk-input]')).toBeVisible({ timeout: 1_000 });
    }).toPass({ timeout: 10_000 });
    await page.locator('[cmdk-input]').fill('Puis-je écrire');
    await page.getByRole('option', { name: /Puis-je écrire à/ }).first().click();
    await expect(page).toHaveURL(/\/envoi\/desinscriptions/);
    await expect(page.getByRole('heading', { level: 1, name: 'Désinscriptions' })).toBeVisible();

    await page.getByRole('textbox', { name: 'Adresse ou domaine' }).fill('yves@bois-forme.example');
    await page.getByRole('button', { name: 'Vérifier' }).click();
    const reponse = page.getByTestId('reponse-puis-je-ecrire');
    await expect(reponse).toContainText('Non');
    await expect(reponse).toContainText(/aucun message ne part/i);
    await expect(reponse).not.toContainText(/ouverture|pixel/i);
    await controleAxe(page);
  });

  test('l’export du registre télécharge un fichier', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
    const telechargement = page.waitForEvent('download');
    await page.getByRole('button', { name: /Exporter le registre/ }).click();
    const fichier = await telechargement;
    expect(fichier.suggestedFilename()).toMatch(/\.csv$/);
  });

  test('une inscription au registre se voit après rechargement', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
    await page.getByRole('button', { name: /Ajouter au registre/ }).click();
    await page.getByRole('textbox', { name: 'Adresse ou domaine à inscrire' }).fill('test-e2e@client.example');
    await page.getByRole('button', { name: 'Inscrire' }).click();
    await expect(page.getByText('test-e2e@client.example')).toBeVisible();
    await page.reload();
    await expect(page.getByText('test-e2e@client.example')).toBeVisible();
  });

  test('opposer un standard, au clavier et à 320 px : prévenu avant, puis inscrit', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 640 });
    await ouvrirDemo(page, '/entreprises', { offre: 'les-deux' });
    // Le téléphone d'une entreprise de la démo : son standard.
    const standard = await page.evaluate(async () => {
      const liste = (await (await fetch('/api/v1/companies?per_page=1')).json()) as { data: Array<{ id: number }> };
      const fiche = (await (await fetch(`/api/v1/companies/${liste.data[0]!.id}`)).json()) as { phone: string };
      return fiche.phone;
    });
    await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
    await page.getByRole('button', { name: /Ajouter au registre/ }).press('Enter');
    const dialogue = page.getByRole('dialog');
    await dialogue.getByLabel('Portée').selectOption('telephone');
    await dialogue.getByRole('textbox', { name: 'Numéro à inscrire' }).fill(standard);
    await dialogue.getByRole('button', { name: 'Inscrire' }).press('Enter');
    await expect(dialogue.getByRole('alert')).toContainText('porte ce numéro. Il sera fermé aux appels et aux SMS');
    const boite = (await dialogue.getByRole('button', { name: 'Inscrire quand même' }).boundingBox())!;
    expect(boite.x).toBeGreaterThanOrEqual(0);
    expect(boite.x + boite.width).toBeLessThanOrEqual(320);
    expect(boite.y + boite.height).toBeLessThanOrEqual(640);
    await controleAxe(page);
    await expect(dialogue.getByRole('button', { name: 'Inscrire quand même' })).toBeEnabled(); // après le temps de lecture
    await dialogue.getByRole('button', { name: 'Inscrire quand même' }).press('Enter');
    await expect(dialogue).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: 'Téléphone' }).first()).toContainText('***');
  });

  test('opposer un standard d’un double clic : l’avertissement reste à lire, rien n’est inscrit ; « Annuler » n’inscrit rien', async ({ page }) => {
    await ouvrirDemo(page, '/entreprises', { offre: 'les-deux' });
    const standard = await page.evaluate(async () => {
      const liste = (await (await fetch('/api/v1/companies?per_page=1')).json()) as { data: Array<{ id: number }> };
      return ((await (await fetch(`/api/v1/companies/${liste.data[0]!.id}`)).json()) as { phone: string }).phone;
    });
    await ouvrirDemo(page, '/envoi/desinscriptions', { offre: 'les-deux' });
    const opposes = page.getByRole('row').filter({ hasText: 'Téléphone' });
    await expect(page.getByRole('row').nth(1)).toBeVisible();
    const avant = await opposes.count();
    await page.getByRole('button', { name: /Ajouter au registre/ }).click();
    const dialogue = page.getByRole('dialog');
    await dialogue.getByLabel('Portée').selectOption('telephone');
    await dialogue.getByRole('textbox', { name: 'Numéro à inscrire' }).fill(standard);
    await dialogue.getByRole('button', { name: 'Inscrire' }).dblclick({ delay: 60 });
    await expect(dialogue.getByRole('alert')).toContainText('porte ce numéro');
    await expect(dialogue.getByRole('button', { name: 'Inscrire quand même' })).toBeEnabled();
    await dialogue.getByRole('button', { name: 'Annuler' }).click();
    await expect(dialogue).toHaveCount(0);
    await expect(opposes).toHaveCount(avant);
  });

  test('l’offre « Envoi seul » montre Destinataires, pas l’offre avec CRM', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes', { offre: 'envoi' });
    await expect(page.getByRole('link', { name: 'Destinataires' })).toBeVisible();
    await page.getByRole('link', { name: 'Destinataires' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Destinataires' })).toBeVisible();
    await controleAxe(page);

    await ouvrirDemo(page, '/envoi/campagnes', { offre: 'les-deux' });
    await expect(page.getByRole('link', { name: 'Destinataires' })).toHaveCount(0);
  });

  test('les alertes montrent « ce que le système a fait » et se règlent', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/alertes', { offre: 'les-deux' });
    await expect(page.getByRole('heading', { level: 1, name: 'Alertes d’envoi' })).toBeVisible();
    await expect(page.getByText('Ce que le système a fait').first()).toBeVisible();
    await page.getByRole('button', { name: /Marquer comme réglée/ }).first().click();
    await expect(page.getByText(/réglée/i).first()).toBeVisible();
    await controleAxe(page);
  });

  test('réglages : alertes (console et e-mail seulement), règles, identité SAS, connexion au CRM', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/reglages/alertes', { offre: 'les-deux' });
    await expect(page.getByRole('columnheader', { name: 'Console' })).toBeVisible();
    await expect(page.getByRole('columnheader', { name: 'E-mail' })).toBeVisible();
    await expect(page.getByText(/telegram|sms/i)).toHaveCount(0);
    await page.getByRole('button', { name: 'Envoyer une alerte de test' }).click();
    await expect(page.locator('p[role="status"]')).toContainText(/alerte de test/i);

    await page.goto(page.url().replace('/alertes', '/identite'));
    await expect(page.getByText(/SAS/).first()).toBeVisible();
    await expect(page.getByText(/ouverture|pixel/i)).toHaveCount(0);
    await expect(page.getByText(/aucun clic/i).first()).toBeVisible();
    await controleAxe(page);

    await page.goto(page.url().replace('/identite', '/regles'));
    await expect(page.getByRole('spinbutton', { name: /adresses refusées/i })).toBeVisible();
    await controleAxe(page);

    await page.goto(page.url().replace('/regles', '/connexion-crm'));
    await expect(page.getByText('CRM Pro').first()).toBeVisible();
    await controleAxe(page);
  });

  test('360 px : les pages du lot ne défilent pas à l’horizontale', async ({ page }) => {
    for (const chemin of [
      '/envoi/desinscriptions',
      '/envoi/alertes',
      '/envoi/reglages',
      '/envoi/reglages/identite',
      '/envoi/reglages/alertes',
      '/envoi/reglages/regles',
      '/envoi/reglages/connexion-crm',
    ]) {
      await ouvrirDemo(page, chemin, { offre: 'les-deux' });
      await passage360(page);
    }
  });

  // Captures de la PR (1440 et 360 px), déposées par `demo.yml` dans l'artefact « captures-demo ».
  test('captures 1440 et 360 px des pages du lot', async ({ page }) => {
    test.setTimeout(120_000);
    const pages: ReadonlyArray<readonly [string, string, boolean]> = [
      ['desinscriptions', '/envoi/desinscriptions', true],
      ['alertes', '/envoi/alertes', true],
      ['destinataires', '/envoi/campagnes/destinataires', true],
      ['reglages', '/envoi/reglages', true],
      ['identite', '/envoi/reglages/identite', true],
      ['reglages-alertes', '/envoi/reglages/alertes', true],
      ['regles', '/envoi/reglages/regles', true],
      ['connexion-crm', '/envoi/reglages/connexion-crm', true],
    ];
    for (const [largeur, hauteur] of [[1440, 900], [360, 780]] as const) {
      await page.setViewportSize({ width: largeur, height: hauteur });
      for (const [nom, chemin, connecte] of pages) {
        await ouvrirDemo(page, chemin, { offre: nom === 'destinataires' ? 'envoi' : 'les-deux', connecte });
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await expect(page.getByRole('status', { name: 'Chargement' })).toHaveCount(0);
        await page.screenshot({ path: `captures-demo/dm2-cnf-${nom}-${largeur}.png`, fullPage: true });
      }
    }
  });
});
