/**
 * Parcours complet de la démo : chaque route de `src/app/routeTree.tsx` accessible
 * en démo, puis six scénarios. Faux serveur MSW, données fictives, aucun envoi réel.
 * Un test qui révèle un vrai défaut est marqué `test.fixme` (jamais supprimé).
 */
import { test, expect, type Page } from '@playwright/test';
import { ouvrirDemo } from './outils';

const MOTIFS_INTERDITS = /\bundefined\b|\bNaN\b|\[object Object\]/;

/** Routes statiques (hors authentification et redirections traitées à part). */
const ROUTES_STATIQUES = [
  '/', '/companies', '/contacts', '/evenements', '/federations', '/a-traiter', '/listes',
  '/prospects-apporteurs', '/media', '/medias', '/journalists', '/presse/envois', '/coverage',
  '/collecte', '/collecte/passages', '/collecte/sites', '/llm/router', '/llm/proxy-providers',
  '/llm/rotations', '/rgpd/requests', '/origines', '/prospection-linkedin', '/rgpd/ai-act',
  '/audit-logs', '/users', '/settings', '/reglages/secteurs', '/collectes', '/collectes/new',
  '/tags', '/audiences', '/audiences/new', '/admin/observability', '/console/contacts',
  '/console/vivier', '/apporteurs', '/console/lettre-et-guide', '/taches',
  '/affaires', '/compte',
  '/envoi/campagnes', '/envoi/campagnes/calendrier', '/envoi/campagnes/nouvelle',
  '/envoi/campagnes/messages', '/envoi/campagnes/resultats', '/envoi/campagnes/destinataires',
  '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees', '/envoi/boites',
  '/envoi/boites/adresses', '/envoi/domaines', '/envoi/serveurs', '/envoi/serveurs/configuration',
  '/envoi/chauffe', '/envoi/sante', '/envoi/sante/chercher', '/envoi/sante/reputation',
  '/envoi/sante/reputation/lot', '/envoi/sante/feu-vert', '/envoi/sante/inscriptions',
  '/envoi/sequences', '/envoi/desinscriptions', '/envoi/desinscriptions/ecartees',
  '/envoi/alertes', '/envoi/reglages', '/envoi/reglages/identite', '/envoi/reglages/alertes',
  '/envoi/reglages/regles', '/envoi/reglages/connexion-crm',
];

/** Routes à paramètre : [route, page liste, préfixe des liens de fiche]. */
const ROUTES_A_PARAMETRE: Array<[string, string, string]> = [
  ['/companies/$id', '/companies', '/companies/'],
  ['/evenements/$id', '/evenements', '/evenements/'],
  ['/federations/$id', '/federations', '/federations/'],
  ['/listes/$id', '/listes', '/listes/'],
  ['/media/$id', '/media', '/media/'],
  ['/journalists/$id', '/journalists', '/journalists/'],
  ['/collectes/$id', '/collectes', '/collectes/'],
  ['/collecte/sites/$id', '/collecte/sites', '/collecte/sites/'],
  ['/audiences/$id', '/audiences', '/audiences/'],
  ['/apporteurs/$id', '/apporteurs', '/apporteurs/'],
  ['/console/lettre-et-guide/$id', '/console/lettre-et-guide', '/console/lettre-et-guide/'],
  ['/envoi/campagnes/$id', '/envoi/campagnes', '/envoi/campagnes/'],
  ['/envoi/campagnes/messages/$id', '/envoi/campagnes/messages', '/envoi/campagnes/messages/'],
  ['/envoi/boites/$id', '/envoi/boites', '/envoi/boites/'],
  ['/envoi/domaines/$id', '/envoi/domaines', '/envoi/domaines/'],
  ['/envoi/sequences/$id', '/envoi/sequences', '/envoi/sequences/'],
];

/** Redirections : [adresse, début de l'adresse d'arrivée]. */
const REDIRECTIONS: Array<[string, string]> = [
  ['/international/roumanie', '/companies'], ['/doublons', '/a-traiter'], ['/scraper-runs', '/collecte/passages'],
  ['/rgpd/effacements', '/a-traiter'], ['/campaigns', '/collectes'], ['/campaigns/new', '/collectes/new'],
  ['/console/arbitrage', '/a-traiter'], ['/console/propositions', '/a-traiter'],
  ['/cold-email', '/'], ['/linkedin', '/'], ['/pas-encore-livre', '/'], ['/crm', '/console/contacts'], ['/contacts', '/console/contacts'],
  ['/analytics', '/'], ['/envoi', '/envoi/campagnes'],
];

/** Défaut D1 (voir PR) : le menu appelle `/prospection-linkedin/file`, sans réponse de démo (501). */
const BRUIT_CONNU_D1 = '/prospection-linkedin/file';

interface Surveillance {
  /** Erreurs JavaScript et messages d'erreur de la console (hors « Failed to load resource »). */
  erreurs: string[];
  /** Réponses HTTP en échec du faux serveur, « METHODE statut chemin ». */
  echecs: string[];
}

/** Défauts propres à une route : la raison s'affiche dans le rapport (`test.fixme`). */
const DEFAUTS_CONNUS: Record<string, string> = {
  '/prospects-apporteurs': 'D3 : GET /prospects-apporteurs → 501, pas de gestionnaire de démo.',
  '/collecte/sites': 'D4 : GET /collecte/sites → 501, pas de gestionnaire de démo.',
  '/reglages/secteurs': 'D5 : GET /reglages/secteurs → 501, pas de gestionnaire de démo.',
  '/apporteurs': 'D6 : GET /crm/reseau-apporteurs → 501, pas de gestionnaire de démo.',
  '/prospection-linkedin': 'D2 : la file LinkedIn répond 501 en démo, l’écran affiche une erreur sans titre h1.',
};

function surveillerConsole(page: Page): Surveillance {
  const suivi: Surveillance = { erreurs: [], echecs: [] };
  page.on('pageerror', (e) => suivi.erreurs.push(`pageerror: ${e.message}`));
  page.on('console', (m) => {
    if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) suivi.erreurs.push(`console: ${m.text()}`);
  });
  page.on('response', (r) => {
    if (r.status() >= 400) suivi.echecs.push(`${r.request().method()} ${r.status()} ${r.url().replace(/^https:\/\/demo\.invalid\/api\/v1/, '')}`);
  });
  return suivi;
}

/** Les échecs HTTP d'une page, sans le bruit D1 (qui a son propre test). */
function echecsDeLaPage(suivi: Surveillance): string[] {
  return suivi.echecs.filter((e) => !e.includes(BRUIT_CONNU_D1));
}

async function attendreChargement(page: Page): Promise<void> {
  await expect(page.locator('[aria-busy="true"]')).toHaveCount(0, { timeout: 10_000 });
  await expect(page.locator('[role="status"][aria-label^="Chargement"]')).toHaveCount(0, { timeout: 10_000 });
}

async function verifierPage(page: Page, chemin: string, suivi: Surveillance): Promise<void> {
  await ouvrirDemo(page, chemin, { offre: 'les-deux' });
  await expect(page.getByRole('heading', { level: 1 }).first(), `${chemin} : h1`).toBeVisible();
  await attendreChargement(page);
  const texte = await page.locator('body').innerText();
  expect(texte, `${chemin} : texte interdit`).not.toMatch(MOTIFS_INTERDITS);
  expect(suivi.erreurs, `${chemin} : erreurs console`).toEqual([]);
}

test.describe('parcours complet — toutes les routes (démo)', () => {
  for (const chemin of ROUTES_STATIQUES) {
    test(`route ${chemin} : charge, h1, aucun texte cassé, console propre`, async ({ page }) => {
      test.fixme(chemin === '/prospection-linkedin', DEFAUTS_CONNUS[chemin] ?? '');
      const suivi = surveillerConsole(page);
      await verifierPage(page, chemin, suivi);
    });
  }

  for (const chemin of ROUTES_STATIQUES) {
    test(`route ${chemin} : aucune réponse en échec du faux serveur`, async ({ page }) => {
      const connu = DEFAUTS_CONNUS[chemin];
      test.fixme(connu !== undefined, connu ?? '');
      const suivi = surveillerConsole(page);
      await ouvrirDemo(page, chemin, { offre: 'les-deux' });
      await attendreChargement(page);
      await page.waitForTimeout(500);
      expect(echecsDeLaPage(suivi), `${chemin} : réponses en échec`).toEqual([]);
    });
  }

  test('D1 · le menu n’appelle plus une adresse sans réponse de démo (/prospection-linkedin/file)', async ({ page }) => {
    test.fixme(true, 'D1 : GET /prospection-linkedin/file → 501 sur chaque page (useDrapeauxMenu.ts:21), aucun gestionnaire MSW de démo.');
    const suivi = surveillerConsole(page);
    await ouvrirDemo(page, '/', { offre: 'les-deux' });
    await attendreChargement(page);
    expect(suivi.echecs.filter((e) => e.includes(BRUIT_CONNU_D1))).toEqual([]);
  });

  for (const [route, liste, prefixe] of ROUTES_A_PARAMETRE) {
    test(`route ${route} : fiche ouverte depuis ${liste}`, async ({ page }) => {
      const suivi = surveillerConsole(page);
      await ouvrirDemo(page, liste, { offre: 'les-deux' });
      await attendreChargement(page);
      const connu = DEFAUTS_CONNUS[liste];
      test.fixme(connu !== undefined, connu ?? '');
      const chercher = async (): Promise<string | undefined> => {
        const hrefs = await page.locator('main a[href]').evaluateAll((els) => els.map((e) => e.getAttribute('href') ?? ''));
        return hrefs.find((h) => h.startsWith(prefixe) && !/\/(nouveau|nouvelle|new|calendrier|resultats|messages|destinataires|adresses|configuration)$/.test(h) && h.length > prefixe.length);
      };
      await expect.poll(chercher, { message: `${liste} : aucun lien vers une fiche`, timeout: 10_000 }).toBeDefined();
      const href = await chercher();
      expect(href, `${liste} : aucun lien vers une fiche`).toBeDefined();
      await verifierPage(page, href ?? liste, suivi);
    });
  }

  for (const [depart, arrivee] of REDIRECTIONS) {
    test(`redirection ${depart} → ${arrivee}`, async ({ page }) => {
      const suivi = surveillerConsole(page);
      await ouvrirDemo(page, depart, { offre: 'les-deux' });
      await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
      expect(new URL(page.url()).pathname).toBe(arrivee);
      expect(await page.locator('body').innerText()).not.toMatch(MOTIFS_INTERDITS);
      expect(suivi.erreurs).toEqual([]);
    });
  }

  test('une adresse inconnue montre « Page introuvable » avec un h1', async ({ page }) => {
    await ouvrirDemo(page, '/cette-page-n-existe-pas', { offre: 'les-deux' });
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
  });
});

test.describe('parcours complet — six scénarios (démo)', () => {
  test('1 · menu à deux niveaux : aucun lien ne mène à une page vide ou 404', async ({ page }) => {
    const suivi = surveillerConsole(page);
    const hrefs: string[] = [];
    for (const [offre, depart] of [['les-deux', '/'], ['envoi', '/envoi/campagnes']] as const) {
      await ouvrirDemo(page, depart, { offre });
      const menu = page.getByRole('navigation', { name: 'Navigation principale' });
      // Les droits arrivent de /auth/me : on attend que le menu soit complet avant de le lire.
      await expect(menu.locator('a[href^="/"]').nth(5)).toBeVisible();
      await page.waitForTimeout(800);
      // Niveau 1 : on déplie les sections repliées ; niveau 2 : les liens.
      const repliees = menu.locator('button[aria-expanded="false"]');
      for (let i = (await repliees.count()) - 1; i >= 0; i -= 1) await repliees.nth(i).click();
      hrefs.push(...(await menu.locator('a[href^="/"]').evaluateAll((els) => els.map((e) => e.getAttribute('href') ?? ''))));
    }
    const uniques = [...new Set(hrefs)];
    expect(uniques.length).toBeGreaterThan(30);
    for (const href of uniques) {
      await ouvrirDemo(page, href, { offre: 'les-deux' });
      await expect(page.getByRole('heading', { level: 1 }).first(), `menu ${href} : h1`).toBeVisible();
      await attendreChargement(page);
      await expect(page.getByRole('heading', { level: 1, name: /introuvable/i }), `menu ${href} : 404`).toHaveCount(0);
      expect((await page.locator('main').innerText()).trim().length, `menu ${href} : page vide`).toBeGreaterThan(20);
    }
    expect(suivi.erreurs).toEqual([]);
  });

  test('2 · liste des contacts puis ouverture d’une fiche', async ({ page }) => {
    await ouvrirDemo(page, '/console/contacts', { offre: 'les-deux' });
    await attendreChargement(page);
    const lien = page.locator('main a[href^="/console/personnes/"]').first();
    await expect(lien).toBeVisible();
    const nom = (await lien.innerText()).trim();
    await lien.click();
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
    await attendreChargement(page);
    await expect(page.locator('main')).toContainText(nom.split(/\s+/)[0] ?? nom);
    expect(await page.locator('main').innerText()).not.toMatch(MOTIFS_INTERDITS);
  });

  test('3 · carte de France', async ({ page }) => {
    const suivi = surveillerConsole(page);
    await ouvrirDemo(page, '/coverage', { offre: 'les-deux' });
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
    await attendreChargement(page);
    expect(await page.locator('main').innerText()).not.toMatch(MOTIFS_INTERDITS);
    // Les tuiles de carte hors démo sont refusées par la garde : ce bruit-là est attendu.
    expect(suivi.erreurs.filter((e) => !/tile|demo\.invalid|WebGL/i.test(e))).toEqual([]);
  });

  test('4 · création d’une campagne jusqu’à la vérification, sans lancer', async ({ page }) => {
    await ouvrirDemo(page, '/envoi/campagnes/nouvelle?etiquette=salon-artisans-2026', { offre: 'envoi' });
    await page.getByRole('textbox', { name: 'Nom de la campagne' }).fill('Essai parcours (démo)');
    await page.getByRole('button', { name: /Continuer : message/ }).click();
    await page.getByRole('button', { name: /Continuer : quand/ }).click();
    await page.getByRole('button', { name: 'Demain 9:00' }).click();
    await page.getByRole('button', { name: /Continuer : vérification/ }).click();
    await expect(page.getByText('Tous les contrôles sont au vert')).toBeVisible();
    // On s'arrête ici : jamais de validation, jamais de code.
    await expect(page.getByRole('button', { name: 'Valider et programmer' })).toHaveCount(0);
    expect(await page.locator('main').innerText()).not.toMatch(MOTIFS_INTERDITS);
  });

  test('5 · écrans Envoi : santé, domaines, boîtes, serveurs, réglages', async ({ page }) => {
    const suivi = surveillerConsole(page);
    for (const chemin of ['/envoi/sante', '/envoi/domaines', '/envoi/boites', '/envoi/serveurs', '/envoi/reglages']) {
      await verifierPage(page, chemin, suivi);
    }
  });

  test('6 · écran des retours (réponses)', async ({ page }) => {
    const suivi = surveillerConsole(page);
    await verifierPage(page, '/envoi/reponses', suivi);
    for (const onglet of ['À rattacher', 'Traitées']) {
      const lien = page.getByRole('link', { name: new RegExp(onglet) }).first();
      if (await lien.count()) {
        await lien.click();
        await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
        expect(await page.locator('main').innerText()).not.toMatch(MOTIFS_INTERDITS);
      }
    }
  });
});
