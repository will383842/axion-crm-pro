import { test, expect } from '@playwright/test';
import { sain, session } from './outils-ecran';

test.describe('Companies list', () => {
  test('renders empty state when no companies', async ({ page }) => {
    await page.route('**/api/v1/companies*', (route) =>
      route.fulfill({ json: { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 50 } } }),
    );
    await page.goto('/companies');
    await expect(page.getByRole('heading', { name: /aucune entreprise/i })).toBeVisible();
  });

  test('renders table with company rows', async ({ page }) => {
    await page.route('**/api/v1/companies*', (route) =>
      route.fulfill({
        json: {
          data: [
            { id: 1, siren: '123456789', denomination: 'Acme Inc', naf: '6201Z', size_category: 'pme', quality_score: 92, city: 'Paris' },
          ],
          meta: { total: 1, last_page: 1, current_page: 1, per_page: 50 },
        },
      }),
    );
    await page.goto('/companies');
    await expect(page.getByText('Acme Inc')).toBeVisible();
    // Audit UX lot 14 (2026-10-03) : le SIREN a quitté la LISTE (il reste sur
    // la fiche) et la colonne « Activité » dit l'activité en clair — le code
    // NAF complet passe en infobulle.
    await expect(page.getByRole('rowgroup').getByText('123456789')).toHaveCount(0);
    await expect(page.getByRole('rowgroup').getByTitle('Code d’activité : 6201Z')).toBeVisible();
    // P6-UI-008 (2026-08-20) — `getByText('PME')` seul VIOLE le mode strict.
    // Mesure sur le build servi par `vite preview` (chromium 1234) : avec une
    // seule ligne de resultat, 3 elements portent ce texte sur /companies —
    //   1) la tuile de synthese « TOP TAILLE » (div.text-2xl)
    //   2) l'<option value="pme"> du selecteur « Filtre taille »
    //   3) le badge de la ligne du tableau (span.bg-indigo-100)
    // Playwright echoue alors AVANT de regarder le badge. Le sujet du test est
    // la LIGNE, on s'ancre donc sur le `rowgroup` (le <tbody>), unique ici.
    // C'est un defaut de la GARDE, pas du produit : le badge s'affichait
    // correctement pendant tout le temps ou ce test est reste rouge en
    // silence — aucun workflow ne le jouait (14 suites sur 17 dans ce cas).
    await expect(page.getByRole('rowgroup').getByText('PME')).toBeVisible();
  });

  test('search filter updates URL params', async ({ page }) => {
    await page.route('**/api/v1/companies*', (route) =>
      route.fulfill({ json: { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 50 } } }),
    );
    await page.goto('/companies');
    await page.getByPlaceholder(/Rechercher/).fill('acme');
    // Wait for debounced re-fetch
    //
    // P6-UI-008 (2026-08-20) — ce controle cherchait `filter[denomination]=acme`
    // avec des CROCHETS BRUTS. Or axios encode les crochets. Requetes reellement
    // emises, relevees a la sonde sur le build :
    //   1) https://api.localhost/api/v1/companies?page=1&per_page=100
    //   2) https://api.localhost/api/v1/companies?page=1&per_page=100
    //      &filter%5Bdenomination%5D=acme
    // La 2e EST la bonne requete : le produit filtre bien. La garde ne pouvait
    // simplement jamais la reconnaitre et expirait a 30 s. On decode avant de
    // comparer — ainsi le controle reste lisible et ne depend pas de la forme
    // d'encodage choisie par le client HTTP.
    await page.waitForRequest((req) => decodeURIComponent(req.url()).includes('filter[denomination]=acme'));
  });

  // Recette transversale (V4-24) : la page courante tient au rechargement et au retour arrière.
  test('page 2 : gardée au rechargement et au retour arrière', async ({ page }) => {
    await session(page);
    await page.route('**/api/v1/companies?*', (route) => {
      const n = Number(new URL(route.request().url()).searchParams.get('page'));
      return route.fulfill({ json: { data: [{ id: n, siren: '000000000', denomination: `Fictive page ${n}` }], meta: { total: 150, last_page: 2, current_page: n, per_page: 100 } } });
    });
    await page.goto('/companies');
    await expect(page.getByText('Fictive page 1')).toBeVisible();
    await page.getByRole('button', { name: 'Page suivante' }).click();
    await expect(page.getByText('Fictive page 2')).toBeVisible();
    await page.reload();
    await expect(page.getByText('Fictive page 2')).toBeVisible();
    await page.getByRole('link', { name: /Fictive page 2/ }).first().click();
    await expect(page).toHaveURL(/\/companies\/2$/);
    await page.goBack();
    await expect(page.getByText('Fictive page 2')).toBeVisible();
    await expect(page).toHaveURL(/page=2/);
  });
});

// Recette V1-V2 : à 360 px, les dernières colonnes de trois tableaux étaient coupées, sans moyen de les atteindre.
test.describe('Tableaux à 360 px : la dernière colonne s’atteint au clavier', () => {
  const PROSPECT = { id: 'p1', site_id: 's1', url: 'https://annuaire-fictif.example/1', nom: 'Prospect fictif', telephone: '+33699100001', code_postal: '69003', departement: '69', region: null };
  const CAS = [
    { page: '/listes', api: '**/api/v1/listes-manuelles*', zone: 'Tableau des listes', corps: { data: [{ id: 1, nom: 'Liste fictive', description: 'Une description assez longue pour élargir', organisations: 12, personnes: 30, created_at: '2026-12-01T00:00:00Z', updated_at: '2026-12-01T00:00:00Z', deleted_at: null }] } },
    { page: '/presse/envois', api: '**/api/v1/presse/envois*', zone: 'Tableau des envois', corps: { data: [{ id: 1, kind: 'press_release_sent', title: 'Objet fictif', cible: 'Média fictif', cible_type: 'redaction', subject_id: 1, redaction: 'Rédaction fictive', occurred_at: '2026-12-01T00:00:00Z', created_at: '2026-12-01T00:00:00Z' }], meta: { total: 1, per_page: 50, current_page: 1, last_page: 1 } } },
    { page: '/prospects-apporteurs', api: '**/api/v1/prospects-apporteurs?*', zone: 'Tableau des prospects', corps: { data: [PROSPECT], sites: [{ id: 's1', domaine: 'annuaire-fictif.example', total: 1 }], page: 1, limite: 50, total: 1 } },
  ];
  for (const cas of CAS) {
    test(cas.page, async ({ page }) => {
      await page.setViewportSize({ width: 360, height: 740 });
      await page.route(cas.api, (route) => route.fulfill({ json: cas.corps }));
      await page.goto(cas.page);
      const zone = page.getByRole('group', { name: cas.zone });
      const derniere = page.getByRole('columnheader').last();
      await expect(derniere).toBeAttached();
      await zone.focus({ timeout: 3_000 });
      for (let i = 0; i < 25; i++) await page.keyboard.press('ArrowRight');
      await expect(derniere).toBeInViewport({ ratio: 1 });
    });
  }
});

const FICHE = { siren: null, identifiant: null, code_postal: '69001', ville: 'VILLE', site: null, source: 'insee', nb_contacts: 1, protegee: false };
const META = { page: 1, per_page: 50, motifs: {}, adresses_partagees: {} };
const PAIRE = { id: 1, motif: 'nom_cp', motif_libelle: 'Même nom', score: 0.8, fusion_auto: false, garde: { ...FICHE, id: 7, denomination: 'ZZ Garde' }, absorbee: { ...FICHE, id: 9, denomination: 'ZZ Absorbee' } };
const LONG = 'ZZ Association Départementale Des Exemples Et Des Essais Réunis';

for (const width of [1280, 360]) {
  test.describe(`Doublons (D1), ${width} px`, () => {
    test.use({ viewport: { width, height: 740 } });

    test('annuler une fusion, au clavier', async ({ page }) => {
      await session(page);
      let annulee = false;
      const corps: unknown[] = [];
      await page.route('**/api/v1/doublons?*', (route) =>
        route.fulfill({ json: { data: annulee ? [PAIRE] : [], meta: { ...META, total: annulee ? 1 : 0, par_motif: {}, fusions_recentes: annulee ? [] : [{ id: 5, garde: LONG, absorbee: `${LONG} (antenne)`, faite_le: '2026-12-20T09:00:00Z' }] } } }),
      );
      await page.route('**/api/v1/doublons/fusions/5/annuler', (route) => {
        const recu = route.request().postDataJSON() as { a_blanc?: boolean };
        corps.push(recu);
        annulee = recu.a_blanc !== true;
        return route.fulfill({ json: { ok: true, bilan: { remis: 12, non_retrouves: 2, champs_remis: 1, champs_modifies_depuis: 1, taches_suivies: 1, refus_suivis: 1, adresses_partagees: 2 } } });
      });
      await page.goto('/doublons');
      const ouvrir = page.getByRole('button', { name: 'Annuler la fusion n° 5' });
      await expect(ouvrir).toBeVisible();
      await sain(page);

      await ouvrir.focus();
      await page.keyboard.press('Enter');
      const dialogue = page.getByRole('dialog', { name: 'Annuler la fusion n° 5 ?' });
      await expect(dialogue.getByRole('list', { name: 'Ce qui ne revient pas' })).toBeVisible();
      await expect(dialogue.getByText(/2 autres fiches la portent/)).toBeVisible();
      const confirmer = dialogue.getByRole('button', { name: 'Annuler la fusion' });
      await expect(confirmer).toBeInViewport({ ratio: 1 });
      await sain(page);

      await page.keyboard.press('Escape');
      await expect(dialogue).toHaveCount(0);
      await expect(ouvrir).toBeFocused();
      expect(corps).toEqual([{ a_blanc: true }]);

      await page.keyboard.press('Enter');
      await expect(confirmer).toBeVisible();
      for (let i = 0; i < 6 && !(await confirmer.evaluate((b) => b === document.activeElement)); i++) await page.keyboard.press('Tab');
      await expect(confirmer).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(page.getByTestId('paire-1')).toBeVisible();
      await expect(ouvrir).toHaveCount(0);
      await expect(page.getByRole('group', { name: 'Doublons à vérifier et fusions récentes' })).toBeFocused();
    });
  });
}
