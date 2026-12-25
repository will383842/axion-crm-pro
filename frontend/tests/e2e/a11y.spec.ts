/**
 * PORTE D'ACCESSIBILITE — axe-core sur le produit REELLEMENT rendu.
 *
 * ── Ce que cette porte ne faisait pas (defaut D28-002) ────────────────────
 *  1. Elle n'assurait que sur `impact === 'critical'`. Or axe classe
 *     `color-contrast` en `serious`. Mesure du 2026-08-20 sur le build
 *     (`vite preview`, chromium 1223) : en mode sombre, axe remontait
 *     2 violations `color-contrast` sur /companies, 6 sur /coverage,
 *     2 sur /rgpd/requests — et la porte etait VERTE sur les trois.
 *  2. Elle visitait les ecrans SANS session et SANS simulation d'API. Aucun
 *     backend n'ecoute derriere `vite preview` : les ecrans se rabattaient sur
 *     leur etat d'erreur ou de liste vide. Ils n'etaient pas vides au sens du
 *     DOM (mesure : 150 a 1 445 caracteres de texte) — la porte mesurait donc
 *     bien quelque chose — mais elle ne mesurait PAS le produit avec des
 *     donnees, la ou vivent badges, pastilles et lignes de tableau.
 *  3. Elle ne visitait qu'un seul theme. Les defauts de contraste du mode
 *     sombre etaient hors de sa portee par construction.
 *
 * ── Ce que cette porte fait maintenant ────────────────────────────────────
 *  · session simulee au niveau reseau + charge utile choisie (vide OU peuplee)
 *  · chaque ecran visite en CLAIR — le seul theme : le mode sombre a ete
 *    retire le 2026-10-02 (lot 2 UX, decision permanente du proprietaire)
 *  · assertion sur `critical` ET `serious`, moins un socle nomme, date et
 *    justifie (§ SOCLE)
 *  · trois verrous anti-« vert sans mesure » : titre de niveau 1 attendu,
 *    repere textuel de l'ecran, et nombre minimal de regles evaluees par axe.
 *
 * ⚠️ CE QU'ELLE NE COUVRE TOUJOURS PAS, explicitement :
 *  · les impacts `moderate` et `minor` (axe en remonte ; ils ne bloquent pas).
 *  · le mode sombre : il n'existe plus (`src/lib/theme.ts` force le clair a
 *    l'amorcage) — pinne par le test « CONSTAT » en bas de fichier.
 *  · les autres ecrans de route du produit (V1-47 : sept ecrans mesures, dont les trois de la section Collecte).
 */
import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

/**
 * SOCLE — dette d'accessibilite connue, toleree, NOMMEE et BORNEE.
 *
 * Une porte qui rougit tous les jours pour la meme raison finit desarmee. On
 * tolere donc, une par une, les violations deja presentes au 2026-08-20 — mais
 * chaque tolerance est bornee sur trois axes : la REGLE, l'ECRAN, et le NOMBRE
 * DE NOEUDS mesure. Une cinquieme ligne de tableau fautive, ou la meme regle
 * sur un autre ecran, fait rougir.
 *
 * ⚠️ Le socle ne se retracte pas tout seul : il n'exige pas que la violation
 * soit encore la. `target-size` depend de la largeur du glyphe rendu (« ☾ »,
 * « 👁 ») donc de la fonte du runner — l'exiger produirait un faux rouge sur un
 * runner Linux sans fonte emoji. A relire quand les composants cites bougent.
 *
 * ⚠️ AUCUNE de ces lignes n'est reparee par le lot qui a pose cette porte :
 * elles vivent toutes dans `src/components/**` ou `src/features/**`, hors de
 * son perimetre (`styles/index.css`, les specs, le workflow). Elles sont ecrites
 * ici pour EXISTER quelque part, pas pour etre acceptees.
 */
const SOCLE: ReadonlyArray<{ regle: string; url: string; noeudsMax: number; pourquoi: string }> = [
  {
    regle: 'target-size',
    url: '*',
    noeudsMax: 1,
    pourquoi:
      'Le bouton « Afficher le mot de passe » de `LoginPage.tsx` (`p-0.5` -> 20 x 20 px), '
      + 'minimum WCAG 2.2 AA : 24 x 24 px. (Le second fautif mesure le 2026-08-20, un '
      + 'bouton du selecteur de theme, a disparu avec le mode sombre — lot 2 UX.) '
      + "Le plafond n'est pas abaisse — le socle ne se retracte pas tout seul "
      + '(cf. avertissement ci-dessus : `target-size` depend de la fonte du runner).',
  },
  // ── Le tableau virtualise des entreprises ────────────────────────────────
  // Ces quatre lignes n'etaient PAS visibles de l'ancienne porte : elle
  // visitait /companies sans donnees, donc sans une seule ligne de tableau.
  // Trois d'entre elles sont `critical` — la porte assurait pourtant deja sur
  // `critical` et restait verte. C'est la demonstration que le defaut de
  // couverture pesait plus lourd que le defaut de seuil.
  {
    regle: 'aria-required-parent',
    url: '/companies',
    noeudsMax: 2,
    pourquoi:
      '`CompanyRow`/`CompaniesListPage` posent `role="row"` et `role="rowgroup"` sans '
      + 'ancetre `role="grid"` ni `role="table"` (grille CSS + `@tanstack/react-virtual`).',
  },
  {
    regle: 'aria-required-children',
    url: '/companies',
    noeudsMax: 2,
    pourquoi: 'Meme cause : les `role="row"` ne contiennent aucun `role="cell"`/`gridcell`.',
  },
  {
    regle: 'aria-allowed-attr',
    url: '/companies',
    noeudsMax: 2,
    pourquoi:
      '`aria-rowcount` / `aria-rowindex` poses sur des elements dont le role ne les admet pas '
      + '(consequence directe de la grille sans `role="grid"`).',
  },
  {
    regle: 'nested-interactive',
    url: '/companies',
    noeudsMax: 1,
    pourquoi:
      'Le declencheur de menu (`aria-haspopup="menu"`) de la ligne d\'entreprise est imbrique '
      + 'dans un element deja interactif : un lecteur d\'ecran ne peut atteindre que l\'externe.',
  },
];

const IMPACTS_BLOQUANTS = new Set(['critical', 'serious']);

function estTolere(regle: string, url: string, noeuds: number): boolean {
  return SOCLE.some(
    (s) => s.regle === regle && (s.url === '*' || s.url === url) && noeuds <= s.noeudsMax,
  );
}

/**
 * Plancher de TEMOIN sur le travail d'axe. Une page blanche ne produit AUCUNE
 * violation — donc un vert. Le nombre de regles REUSSIES est, lui, la preuve
 * qu'axe a eu de la matiere a analyser. Mesure du 2026-08-20 : 26 a 33 regles
 * passees selon l'ecran. On exige 15.
 */
const PLANCHER_REGLES_EVALUEES = 15;

const IDENTITE_UTILISATEUR = {
  user: {
    id: 'u1',
    email: 'porte-a11y@axion-ia.test',
    name: 'Porte A11y',
    current_workspace_id: 'w1',
    onboarding_tour_completed_at: '2026-01-01T00:00:00Z',
  },
  roles: ['owner'],
};

const LISTE_VIDE = { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 50 } };

const UNE_ENTREPRISE = {
  data: [
    {
      id: 1,
      siren: '123456789',
      denomination: 'Acme Inc',
      naf: '6201Z',
      size_category: 'inconnue',
      quality_score: 42,
      city: 'Paris',
    },
  ],
  meta: { total: 1, last_page: 1, current_page: 1, per_page: 50 },
};

async function simulerApi(page: Page, charge: unknown): Promise<void> {
  await page.route('**/api/v1/auth/me', (route) => route.fulfill({ json: IDENTITE_UTILISATEUR }));
  await page.route('**/api/v1/**', (route) => route.fulfill({ json: charge }));
}

/**
 * Simule un navigateur qui avait choisi « sombre » AVANT le retrait du mode
 * sombre (lot 2 UX) : la cle `axion-theme` reste en stockage local. Sert au
 * seul test « CONSTAT » : cette ancienne preference ne doit plus rien produire.
 */
async function poserAnciennePreferenceSombre(page: Page): Promise<void> {
  await page.addInitScript(() => {
    window.localStorage.setItem('axion-theme', 'dark');
  });
}

interface Ecran {
  readonly url: string;
  readonly titre: string;
  readonly repere: string;
  readonly charge: unknown;
}

const ECRANS: readonly Ecran[] = [
  // Finitions P2 : la langue est FIXEE a `fr` (plus de detecteur). Le
  // navigateur de test, en anglais, affichait jusque-la « Sign in ».
  { url: '/login', titre: 'Connexion', repere: 'Se connecter', charge: LISTE_VIDE },
  { url: '/companies', titre: 'Entreprises', repere: 'Inconnue', charge: UNE_ENTREPRISE },
  // Lot 2 UX : « Couverture France » est devenu « Carte de France » (menu,
  // titre et fil d'Ariane disent le meme mot).
  { url: '/coverage', titre: 'Carte de France', repere: 'Aucune', charge: LISTE_VIDE },
  // Sous-chaine SANS lettre accentuee : le titre reel est « Demandes RGPD ».
  { url: '/rgpd/requests', titre: 'RGPD', repere: 'RGPD', charge: LISTE_VIDE },
  // V1-47 — les trois nouvelles pages de la section Collecte (états vides ; « Sites de commerciaux » et « Passages » : V1-34, V1-44).
  { url: '/collecte', titre: 'Vue d’ensemble', repere: 'aucun système', charge: LISTE_VIDE },
  { url: '/collecte/sites', titre: 'Sites de commerciaux', repere: 'Aucun site pour le moment', charge: LISTE_VIDE },
  { url: '/collecte/passages', titre: 'Passages', repere: 'Passages', charge: LISTE_VIDE },
];

interface Bilan {
  readonly bloquantes: ReadonlyArray<{ regle: string; impact: string; noeuds: number; extraits: string[] }>;
  readonly tolerees: readonly string[];
  readonly reglesEvaluees: number;
}

async function auditer(page: Page, url: string): Promise<Bilan> {
  const resultat = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag22aa']).analyze();

  const bloquantes = resultat.violations
    .filter((v) => IMPACTS_BLOQUANTS.has(v.impact ?? ''))
    .filter((v) => !estTolere(v.id, url, v.nodes.length))
    .map((v) => ({
      regle: v.id,
      impact: v.impact ?? 'inconnu',
      noeuds: v.nodes.length,
      extraits: v.nodes.slice(0, 3).map((n) => `${n.target.join(' ')} :: ${n.html.slice(0, 140)}`),
    }));

  const tolerees = resultat.violations
    .filter((v) => estTolere(v.id, url, v.nodes.length))
    .map((v) => `${v.id}(${v.nodes.length})`);

  return { bloquantes, tolerees, reglesEvaluees: resultat.passes.length + resultat.violations.length };
}

function decrire(bilan: Bilan): string {
  return bilan.bloquantes
    .map((v) => `  [${v.impact}] ${v.regle} — ${v.noeuds} noeud(s)\n${v.extraits.map((e) => `      ${e}`).join('\n')}`)
    .join('\n');
}

for (const ecran of ECRANS) {
  // Un seul theme : le clair (lot 2 UX — plus de mode sombre).
  const themes: ReadonlyArray<'light'> = ['light'];

  for (const theme of themes) {
    test(`${ecran.url} (${theme}) — aucune violation critical/serious hors socle`, async ({ page }) => {
      await simulerApi(page, ecran.charge);
      await page.goto(ecran.url);

      // Verrou 1 — l'ecran attendu est bien celui qui est rendu.
      await expect(page.getByRole('heading', { level: 1 })).toContainText(ecran.titre);
      // Verrou 2 — le contenu specifique de l'ecran est la (liste peuplee,
      // etat vide reel…), pas une coquille de chargement.
      await expect(page.getByText(ecran.repere).first()).toBeVisible();
      // Verrou 3 — le clair est bien applique (jamais de `html.dark`).
      await expect(page.locator('html')).not.toHaveClass(/dark/);

      const bilan = await auditer(page, ecran.url);

      // Verrou 4 — axe a bien eu de la matiere. Zero regle evaluee produirait
      // zero violation, c'est-a-dire un vert sans mesure.
      expect(
        bilan.reglesEvaluees,
        `axe n'a evalue que ${bilan.reglesEvaluees} regle(s) sur ${ecran.url} : la page n'a rien a analyser`,
      ).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);

      expect(
        bilan.bloquantes,
        `${bilan.bloquantes.length} violation(s) critical/serious hors socle sur ${ecran.url} (${theme}) `
          + `— socle tolere ici : ${bilan.tolerees.join(', ') || 'aucun'}\n${decrire(bilan)}`,
      ).toEqual([]);
    });
  }
}

// Recette, suites 9 : listes de reponses de plus de 100 lignes, aux deux largeurs. Donnees fictives.
for (const largeur of [1280, 360]) {
  for (const [url, file] of [['/envoi/reponses', 'a_traiter'], ['/envoi/reponses/a-rattacher', 'a_rattacher'], ['/envoi/reponses/traitees', 'traitees']] as const) {
    test(`${url} a ${largeur} px : page suivante au clavier, aucune violation critical/serious, aucun debordement`, async ({ page }) => {
      const reponse = (n: number) => ({
        id: String(n), recue_le: '2026-01-01T09:00:00Z', campagne_id: null, destinataire_id: null, boite_id: 'b', de: `essai-${n}@essai.example`, prenom: 'Essai', nom: String(n), organisation: 'Organisation fictive',
        objet: 'Objet', extrait: 'Texte fictif.', classement: file === 'traitees' ? 'stop' : file === 'a_rattacher' ? 'a_rattacher' : 'question', suggestion: { classement: 'question', confiance: 80 }, traitee: file === 'traitees',
        ...(file === 'traitees' ? { extension_stop: n === 101 ? { etat: 'inconnu', exclue: null, organisation: null } : { etat: 'possible', exclue: false, organisation: 'Organisation fictive' } } : {}),
      });
      await simulerApi(page, { data: [], collegues: [] });
      await page.route('**/api/v1/config/features', (route) => route.fulfill({ json: { console_v2: true, produits: { crm: 'actif', envoi: 'actif' } } }));
      await page.route(/\/api\/v1\/envoi\/reponses\/\d+$/, (route) => route.fulfill({ json: { reponse: reponse(Number(route.request().url().split('/').at(-1))), fil: [], suggestions_rattachement: [] } }));
      await page.route(/\/api\/v1\/envoi\/reponses\?/, (route) => {
        const n = Number(new URL(route.request().url()).searchParams.get('page'));
        return route.fulfill({ json: { data: n === 2 ? [reponse(101), reponse(102)] : Array.from({ length: 100 }, (_, i) => reponse(i + 1)), meta: { page: n, par_page: 100, total: 102, pages: 2 }, par_file: { a_traiter: 102, a_rattacher: 102, traitees: 102 } } });
      });
      await page.setViewportSize({ width: largeur, height: 800 });
      await page.goto(url);
      const pages = page.getByRole('navigation', { name: 'Pages des réponses' });
      await expect(pages).toContainText('Page 1 sur 2 · 102 réponses');
      await pages.getByRole('button', { name: 'Suivant' }).press('Enter');
      await expect(pages).toContainText('Page 2 sur 2 · 102 réponses');
      if (file === 'traitees') await expect(page.getByText(/État de l’entreprise inconnu/)).toHaveCount(1);

      const bilan = await auditer(page, url);
      expect(bilan.reglesEvaluees).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);
      expect(bilan.bloquantes, decrire(bilan)).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    });
  }
}

// Recette, suites 10 : page en echec, puis reponse affichee partie de la liste. Donnees fictives.
for (const largeur of [1280, 360]) {
  for (const [url, file] of [['/envoi/reponses', 'a_traiter'], ['/envoi/reponses/a-rattacher', 'a_rattacher'], ['/envoi/reponses/traitees', 'traitees']] as const) {
    test(`${url} a ${largeur} px : page 2 en echec, retour a la page 1 au clavier, aucune violation critical/serious, aucun debordement`, async ({ page }) => {
      const reponse = (n: number) => ({
        id: String(n), recue_le: '2026-01-01T09:00:00Z', campagne_id: null, destinataire_id: null, boite_id: 'b', de: `essai-${n}@essai.example`, prenom: 'Essai', nom: String(n), organisation: 'Organisation fictive',
        objet: 'Objet', extrait: 'Texte fictif.', classement: file === 'traitees' ? 'refus' : file === 'a_rattacher' ? 'a_rattacher' : 'question', suggestion: { classement: 'question', confiance: 80 }, traitee: file === 'traitees',
      });
      const ecritures: string[] = [];
      let partie = false;
      let repondre = () => {};
      const suivanteAffichee = new Promise<void>((ok) => { repondre = ok; });
      await simulerApi(page, { data: [], collegues: [] });
      await page.route('**/api/v1/config/features', (route) => route.fulfill({ json: { console_v2: true, produits: { crm: 'actif', envoi: 'actif' } } }));
      await page.route(/\/api\/v1\/envoi\/reponses\/\d+$/, (route) => route.fulfill({ json: { reponse: reponse(Number(route.request().url().split('/').at(-1))), fil: [], suggestions_rattachement: [] } }));
      await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }));
      await page.route(/\/api\/v1\/envoi\/reponses\/\d+\/classer$/, async (route) => {
        ecritures.push(route.request().url().split('/').at(-2)!);
        await suivanteAffichee;
        partie = true;
        return route.fulfill({ json: { ...reponse(3), resume_crm: null } });
      });
      await page.route(/\/api\/v1\/envoi\/reponses\?/, (route) => {
        if (new URL(route.request().url()).searchParams.get('page') === '2') return route.fulfill({ status: 403, json: {} });
        const data = Array.from({ length: 100 }, (_, i) => reponse(i + 1)).filter((r) => !partie || !['2', '3'].includes(r.id));
        return route.fulfill({ json: { data, meta: { page: 1, par_page: 100, total: 102, pages: 2 }, par_file: { a_traiter: 102, a_rattacher: 102, traitees: 102 } } });
      });
      const auditerIci = async () => {
        const bilan = await auditer(page, url);
        expect(bilan.reglesEvaluees).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);
        expect(bilan.bloquantes, decrire(bilan)).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
      };
      await page.setViewportSize({ width: largeur, height: 800 });
      await page.goto(url);
      const pages = page.getByRole('navigation', { name: 'Pages des réponses' });
      await pages.getByRole('button', { name: 'Suivant' }).press('Enter');
      const retour = page.getByRole('button', { name: 'Revenir à la page précédente' });
      await expect(retour).toBeVisible();
      await auditerIci();
      await retour.press('Enter');
      await expect(pages).toContainText('Page 1 sur 2');
      if (file !== 'a_traiter') return;

      // La 3 est classee ici, puis la 2 affichee aussitot ; la liste relue n'a plus ni l'une ni l'autre.
      await page.getByRole('button', { name: /Essai 3 Question/ }).press('Enter');
      await expect(page.getByRole('article', { name: 'Réponse de Essai 3' })).toBeVisible();
      await page.keyboard.press('1');
      await page.keyboard.press('k');
      await expect(page.getByRole('article', { name: 'Réponse de Essai 2' })).toBeVisible();
      repondre();
      await expect(page.getByText(/Cette réponse n’est plus dans cette liste/)).toBeVisible();
      await expect(page.getByRole('article')).toHaveAccessibleName('Réponse de Essai 2');
      await page.keyboard.press('1');
      await expect(page.getByText(/Rien n’a été classé/)).toBeVisible();
      await auditerIci();
      await page.getByRole('button', { name: 'Passer à la suivante' }).press('Enter');
      await expect(page.getByRole('article')).toHaveAccessibleName('Réponse de Essai 4');
      expect(ecritures).toEqual(['3']);
    });
  }
}

// Recette, suites 11 : fiche en echec (STOP possible, touche 1 muette), envoi a confirmer, fenetre « nouvelle fiche » gardee. Donnees fictives.
for (const largeur of [1280, 360]) {
  for (const url of ['/envoi/reponses', '/envoi/reponses/a-rattacher'] as const) {
    test(`${url} a ${largeur} px : rien ne se classe ni ne se perd sans etre dit, aucune violation critical/serious, aucun debordement`, async ({ page }) => {
      const classement = url === '/envoi/reponses' ? 'question' : 'a_rattacher';
      const reponse = (n: number) => ({
        id: String(n), recue_le: '2026-01-01T09:00:00Z', campagne_id: null, destinataire_id: null, boite_id: 'b', de: `essai-${n}@essai.example`, prenom: 'Essai', nom: String(n), organisation: 'Organisation fictive',
        objet: 'Objet', extrait: 'Texte fictif.', classement, suggestion: { classement: 'question', confiance: 80 }, traitee: false,
      });
      const ecritures: string[] = [];
      let partie = false;
      let listeCassee = false;
      // Un geste retenu, puis libere : sa reponse fait relire la liste, ecran suivant deja affiche.
      let liberer = () => {};
      const retenu = new Promise<void>((ok) => { liberer = ok; });
      await simulerApi(page, { data: [], collegues: [] });
      await page.route('**/api/v1/config/features', (route) => route.fulfill({ json: { console_v2: true, produits: { crm: 'actif', envoi: 'actif' } } }));
      await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }));
      await page.route(/\/api\/v1\/envoi\/reponses\/\d+$/, (route) => {
        const n = Number(route.request().url().split('/').at(-1));
        return n === 1 ? route.fulfill({ status: 403, json: {} }) : route.fulfill({ json: { reponse: reponse(n), fil: [], suggestions_rattachement: n === 3 ? [{ type: 'entreprise', reference: '9', libelle: 'Organisation fictive', raison: 'Essai' }] : [] } });
      });
      await page.route(/\/api\/v1\/envoi\/reponses\/\d+\/(classer|repondre|rattacher)$/, async (route) => {
        const [id, geste] = route.request().url().split('/').slice(-2);
        ecritures.push(`${geste} ${id}`);
        if (geste !== 'repondre') await retenu;
        return route.fulfill({ json: { ...reponse(Number(id)), resume_crm: null } });
      });
      await page.route(/\/api\/v1\/envoi\/reponses\?/, (route) => (listeCassee ? route.fulfill({ status: 403, json: {} })
        : route.fulfill({ json: { data: [1, 2, 3].map(reponse).filter((r) => !partie || r.id !== '2'), meta: { page: 1, par_page: 100, total: 3, pages: 1 }, par_file: { a_traiter: 3, a_rattacher: 3, traitees: 0 } } })));
      const auditerIci = async () => {
        // Fenetre encore en train d'apparaitre : ses couleurs seraient mesurees a demi transparentes.
        await page.evaluate(() => Promise.allSettled(document.getAnimations().filter((a) => a.effect?.getComputedTiming().endTime !== Infinity).map((a) => a.finished)));
        const bilan = await auditer(page, url);
        expect(bilan.reglesEvaluees).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);
        expect(bilan.bloquantes, decrire(bilan)).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
      };
      await page.setViewportSize({ width: largeur, height: 800 });
      await page.goto(url);
      const dialogue = page.getByRole('dialog');

      if (url === '/envoi/reponses/a-rattacher') {
        await page.getByRole('button', { name: 'Rattacher', exact: true }).press('Enter');
        await page.getByRole('article', { name: /essai-2@/ }).getByRole('button', { name: /Créer une nouvelle fiche/ }).press('Enter');
        await dialogue.getByLabel('Nom', { exact: true }).fill('Saisie');
        listeCassee = true;
        liberer();
        await expect(page.getByText(/L’état n’a pas pu être relu/)).toBeAttached();
        await expect(dialogue.getByLabel('Nom', { exact: true })).toHaveValue('Saisie');
        await auditerIci();
        return;
      }

      // La fiche de la 1 echoue : la touche 1 ne classe rien, le STOP s'ouvre, visible et nomme.
      const stop = page.getByRole('button', { name: 'STOP' });
      await expect(stop).toBeVisible();
      await page.keyboard.press('1');
      await expect(page.getByText(/la fiche de cette réponse n’est pas affichée/)).toBeVisible();
      await auditerIci();
      await page.keyboard.press('s');
      await expect(dialogue.getByRole('heading', { name: 'Mettre Essai 1 à l’écart des envois ?' })).toBeVisible();
      await auditerIci();
      await page.keyboard.press('Escape');
      await expect(dialogue).toHaveCount(0);
      expect(ecritures).toEqual([]);

      // La 2 est affichee ; elle part de la liste : l'envoi se confirme.
      await page.getByRole('button', { name: /Essai 3 Question/ }).press('Enter');
      await expect(page.getByRole('article')).toHaveAccessibleName('Réponse de Essai 3');
      await page.keyboard.press('1');
      await page.keyboard.press('k');
      await expect(page.getByRole('article')).toHaveAccessibleName('Réponse de Essai 2');
      await page.getByLabel('Votre réponse').fill('Texte fictif.');
      partie = true;
      liberer();
      await expect(page.getByText(/Cette réponse n’est plus dans cette liste/)).toBeVisible();
      await page.getByRole('button', { name: 'Envoyer la réponse' }).press('Enter');
      const confirmer = page.getByRole('button', { name: 'Envoyer quand même' });
      await expect(confirmer).toBeVisible();
      await auditerIci();
      expect(ecritures).toEqual(['classer 3']);
      await confirmer.press('Enter');
      await expect(page.getByLabel('Votre réponse')).toHaveValue('');
      expect(ecritures).toEqual(['classer 3', 'repondre 2']);
    });
  }
}

// Recette, suites 12 : ce qui echoue une fois passe a la suivante se dit, nomme, et le texte ecrit reste. Donnees fictives.
for (const largeur of [1280, 360]) {
  test(`/envoi/reponses a ${largeur} px : echecs tardifs nommes, texte garde, STOP sans liste dit, aucune violation critical/serious, aucun debordement`, async ({ page }) => {
    const reponse = (n: number) => ({
      id: String(n), recue_le: '2026-01-01T09:00:00Z', campagne_id: null, destinataire_id: null, boite_id: 'b', de: `essai-${n}@essai.example`, prenom: 'Essai', nom: String(n), organisation: 'Organisation fictive',
      objet: 'Objet', extrait: 'Texte fictif.', classement: 'question', suggestion: { classement: 'question', confiance: 80 }, traitee: false,
    });
    let liberer = () => {};
    const retenu = new Promise<void>((ok) => { liberer = ok; });
    let arriver = () => {};
    const listeFiltree = new Promise<void>((ok) => { arriver = ok; });
    await simulerApi(page, { data: [], collegues: [] });
    await page.route('**/api/v1/config/features', (route) => route.fulfill({ json: { console_v2: true, produits: { crm: 'actif', envoi: 'actif' } } }));
    await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }));
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+$/, (route) => route.fulfill({ json: { reponse: reponse(Number(route.request().url().split('/').at(-1))), fil: [], suggestions_rattachement: [] } }));
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+\/(classer|repondre)$/, async (route) => { await retenu; return route.fulfill({ status: 500, json: {} }); });
    await page.route(/\/api\/v1\/envoi\/reponses\?/, async (route) => {
      if (route.request().url().includes('classement=')) await listeFiltree;
      return route.fulfill({ json: { data: [1, 2, 3].map(reponse), meta: { page: 1, par_page: 100, total: 3, pages: 1 }, par_file: { a_traiter: 3, a_rattacher: 0, traitees: 0 }, par_classement: { question: 3 } } });
    });
    const auditerIci = async () => {
      const bilan = await auditer(page, '/envoi/reponses');
      expect(bilan.reglesEvaluees).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);
      expect(bilan.bloquantes, decrire(bilan)).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    };
    await page.setViewportSize({ width: largeur, height: 800 });
    await page.goto('/envoi/reponses');
    const fiche = page.getByRole('article');
    const champ = page.getByLabel('Votre réponse');

    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await champ.fill('Texte fictif garde.');
    await page.getByRole('button', { name: 'Envoyer la réponse' }).press('Enter');
    await page.getByRole('button', { name: /Essai 2 Question/ }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 2');
    await page.keyboard.press('1');
    await page.keyboard.press('j');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 3');
    liberer();
    await expect(page.getByRole('alert').filter({ hasText: 'Envoi à Essai 1 :' })).toBeVisible();
    await expect(page.getByRole('alert').filter({ hasText: 'Essai 2 : Le classement n’a pas pu être enregistré' })).toBeVisible();
    await expect(champ).toHaveValue('');
    await auditerIci();
    await page.getByRole('button', { name: 'Masquer ce message' }).last().press('Enter');
    await expect(page.getByRole('button', { name: 'Masquer ce message' })).toHaveCount(1);

    await page.getByRole('button', { name: /Essai 1 Question/ }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await expect(champ).toHaveValue('Texte fictif garde.');
    await auditerIci();

    await page.getByRole('button', { name: 'Question (3)' }).press('Enter');
    await expect(page.getByRole('status', { name: 'Chargement des réponses…' })).toBeVisible();
    await page.keyboard.press('s');
    await expect(page.getByText(/Aucun STOP n’est enregistré/)).toBeVisible();
    await auditerIci();
    arriver();
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await page.keyboard.press('s');
    await expect(page.getByRole('dialog').getByRole('heading', { name: 'Mettre Essai 1 à l’écart des envois ?' })).toBeVisible();
  });
}

// Recette, suites 13 : echanges deja envoyes et leur etat, texte garde d'une reponse sortie de la liste, echecs masques un par un. Donnees fictives.
for (const largeur of [1280, 360]) {
  test(`/envoi/reponses a ${largeur} px : etats des envois, texte lu a la demande, texte garde, aucune violation critical/serious, aucun debordement`, async ({ page }) => {
    const reponse = (n: number) => ({
      id: String(n), recue_le: '2026-01-05T09:00:00Z', campagne_id: null, destinataire_id: null, boite_id: 'b', de: `essai-${n}@essai.example`, prenom: 'Essai', nom: String(n), organisation: 'Organisation fictive',
      objet: 'Objet', extrait: 'Texte fictif.', classement: 'question', suggestion: { classement: 'question', confiance: 80 }, traitee: false,
    });
    const contenu = '11111111-1111-4111-8111-111111111111';
    const fil = ['parti', 'livre', 'non_remis', 'a_verifier', 'en_attente', 'non_parti'].map((etat, n) => ({
      id: etat, sens: 'envoye', de: 'une-boite-au-nom-assez-long@essai.example', le: `2026-01-0${n + 1}T09:00:00Z`, objet: '', corps: null, etape: n === 5 ? null : n + 1, etat, contenu_id: n === 0 ? contenu : null,
    }));
    const classees = new Set<number>();
    const lectures: unknown[] = [];
    await simulerApi(page, { data: [], collegues: [] });
    await page.route('**/api/v1/config/features', (route) => route.fulfill({ json: { console_v2: true, produits: { crm: 'actif', envoi: 'actif' } } }));
    await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }));
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+$/, (route) => route.fulfill({ json: { reponse: reponse(Number(route.request().url().split('/').at(-1))), fil, fil_complet: false, suggestions_rattachement: [] } }));
    await page.route(`**/api/v1/envoi/registre/contenus/${contenu}/lecture`, (route) => { lectures.push(route.request().postDataJSON()); return route.fulfill({ json: { data: { contenu_id: contenu, statut: 'ok', message: null, objet: 'Objet', texte: 'Texte parti fictif.' } } }); });
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+\/(classer|repondre)$/, (route) => {
      const [n, geste] = route.request().url().split('/').slice(-2);
      if (geste === 'repondre' || n !== '1') return route.fulfill({ status: 500, json: {} });
      classees.add(1);
      return route.fulfill({ json: { ...reponse(1), traitee: true, resume_crm: null } });
    });
    await page.route(/\/api\/v1\/envoi\/reponses\?/, (route) => {
      const data = [1, 2, 3].filter((n) => !classees.has(n)).map(reponse);
      return route.fulfill({ json: { data, meta: { page: 1, par_page: 100, total: data.length, pages: 1 }, par_file: { a_traiter: data.length, a_rattacher: 0, traitees: 0 }, par_classement: { question: data.length } } });
    });
    const auditerIci = async () => {
      const bilan = await auditer(page, '/envoi/reponses');
      expect(bilan.reglesEvaluees).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);
      expect(bilan.bloquantes, decrire(bilan)).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    };
    await page.setViewportSize({ width: largeur, height: 800 });
    await page.goto('/envoi/reponses');
    const fiche = page.getByRole('article');
    const champ = page.getByLabel('Votre réponse');

    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await expect(page.getByText('Départ non confirmé : nous ne savons pas s’il est parti')).toBeVisible();
    await expect(page.getByText(/ces échanges sont incomplets/)).toBeVisible();
    await page.getByRole('button', { name: 'Lire le texte envoyé' }).press('Enter');
    await expect(page.getByText('Texte parti fictif.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Masquer le texte envoyé' })).toBeFocused();
    expect(lectures).toHaveLength(1);
    await auditerIci();

    await champ.fill('Texte fictif garde.');
    await page.getByRole('button', { name: 'Envoyer la réponse' }).press('Enter');
    await expect(fiche.getByRole('alert')).toBeVisible();
    await fiche.getByRole('button', { name: 'Pas intéressé' }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 2');
    await expect(page.getByText(/Un texte écrit pour Essai 1 est gardé/)).toBeVisible();
    for (const suivante of [3, 2]) {
      await page.locator('body').press('1');
      await expect(page.getByRole('alert').filter({ hasText: 'Le classement n’a pas pu être enregistré' })).toHaveCount(suivante === 3 ? 1 : 2);
      await page.getByRole('button', { name: new RegExp(`Essai ${suivante} Question`) }).press('Enter');
      await expect(fiche).toHaveAccessibleName(`Réponse de Essai ${suivante}`);
      await page.getByRole('heading', { level: 1 }).click();
    }
    await expect(page.getByRole('button', { name: 'Masquer ce message (1 sur 2)' })).toBeVisible();
    await auditerIci();

    await page.getByRole('button', { name: 'Rouvrir la réponse de Essai 1' }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await expect(champ).toHaveValue('Texte fictif garde.');
    await auditerIci();
  });
}

// Recette, suites 13, seconde relecture : un STOP refuse reste dit d'un ecran a l'autre ; une reponse passee en STOP ailleurs se rouvre sans champ. Donnees fictives.
for (const largeur of [1280, 360]) {
  test(`/envoi/reponses a ${largeur} px : STOP refuse dit dans les deux ecrans, STOP pose ailleurs sans champ, aucune violation critical/serious, aucun debordement`, async ({ page }) => {
    const etats: Record<string, { traitee: boolean; classement: string }> = {};
    const reponse = (n: number) => ({
      id: String(n), recue_le: '2026-01-05T09:00:00Z', campagne_id: null, destinataire_id: null, boite_id: 'b', de: `essai-${n}@essai.example`, prenom: 'Essai', nom: String(n), organisation: 'Organisation fictive',
      objet: 'Objet', extrait: 'Texte fictif.', suggestion: { classement: 'question', confiance: 80 }, ...(etats[n] ?? { traitee: false, classement: 'question' }),
    });
    const envois: string[] = [];
    await simulerApi(page, { data: [], collegues: [] });
    await page.route('**/api/v1/config/features', (route) => route.fulfill({ json: { console_v2: true, produits: { crm: 'actif', envoi: 'actif' } } }));
    await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }));
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+$/, (route) => route.fulfill({ json: { reponse: reponse(Number(route.request().url().split('/').at(-1))), fil: [], suggestions_rattachement: [] } }));
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+\/repondre$/, (route) => { envois.push(route.request().url()); return route.fulfill({ status: 500, json: {} }); });
    await page.route(/\/api\/v1\/envoi\/reponses\/\d+\/classer$/, (route) => {
      const corps = route.request().postDataJSON() as { classement: string };
      const n = Number(route.request().url().split('/').at(-2));
      if (corps.classement === 'stop') return route.fulfill({ status: 500, json: {} });
      etats[n] = { traitee: true, classement: corps.classement };
      return route.fulfill({ json: { ...reponse(n), resume_crm: null } });
    });
    await page.route(/\/api\/v1\/envoi\/reponses\?/, (route) => {
      const traitees = route.request().url().includes('file=traitees');
      const data = [1, 2, 3].map(reponse).filter((r) => r.traitee === traitees);
      return route.fulfill({ json: { data, meta: { page: 1, par_page: 100, total: data.length, pages: 1 }, par_file: { a_traiter: 3, a_rattacher: 0, traitees: 0 }, par_classement: { question: data.length } } });
    });
    const auditerIci = async () => {
      const bilan = await auditer(page, '/envoi/reponses');
      expect(bilan.reglesEvaluees).toBeGreaterThanOrEqual(PLANCHER_REGLES_EVALUEES);
      expect(bilan.bloquantes, decrire(bilan)).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    };
    await page.setViewportSize({ width: largeur, height: 800 });
    await page.goto('/envoi/reponses');
    const fiche = page.getByRole('article');
    const dit = page.getByRole('alert').filter({ hasText: 'Essai 1 : Le STOP n’a pas été enregistré' });

    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await fiche.getByRole('button', { name: 'STOP', exact: true }).press('Enter');
    await page.getByRole('button', { name: 'Confirmer le STOP' }).press('Enter');
    await expect(page.getByRole('dialog').getByText('Le STOP n’a pas été enregistré')).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Annuler' }).press('Enter');
    await page.getByRole('link', { name: 'Traitées' }).press('Enter');
    await expect(page.getByRole('heading', { level: 1, name: 'Réponses traitées' })).toBeVisible();
    await expect(dit).toBeVisible();
    await auditerIci();
    await page.getByRole('link', { name: 'À traiter' }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 1');
    await expect(fiche.getByText('Le STOP n’a pas été enregistré')).toBeVisible();

    await page.getByRole('button', { name: /Essai 2 Question/ }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 2');
    await expect(dit).toBeVisible();
    await page.getByLabel('Votre réponse').fill('Texte fictif.');
    await fiche.getByRole('button', { name: 'Pas intéressé' }).press('Enter');
    const rouvrir = page.getByRole('button', { name: 'Rouvrir la réponse de Essai 2' });
    await expect(rouvrir).toBeVisible();
    await auditerIci();
    etats[2] = { traitee: true, classement: 'stop' };
    await rouvrir.press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 2');
    await expect(fiche.getByText('on ne lui écrit plus')).toBeVisible();
    await expect(page.getByLabel('Votre réponse')).toHaveCount(0);
    expect(envois).toEqual([]);
    await auditerIci();
    await page.getByRole('button', { name: /^Masquer ce message/ }).filter({ hasText: 'Masquer' }).last().press('Enter');
    await expect(dit).toHaveCount(0);

    // Envoi arrete par un STOP pose ailleurs : annonce, et le clavier reste dans la fiche.
    await page.getByRole('button', { name: /Essai 3 Question/ }).press('Enter');
    await expect(fiche).toHaveAccessibleName('Réponse de Essai 3');
    await page.getByLabel('Votre réponse').fill('Texte fictif.');
    etats[3] = { traitee: true, classement: 'stop' };
    await page.getByRole('button', { name: 'Envoyer la réponse' }).press('Enter');
    await expect(page.getByRole('alert').filter({ hasText: 'Envoi à Essai 3 arrêté avant de partir' })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Répondre' })).toBeFocused();
    expect(envois).toEqual([]);
    await auditerIci();
  });
}

// ───────────────────────────────────────────────────────────────────────────
// TEMOINS de la porte elle-meme
// ───────────────────────────────────────────────────────────────────────────

test('TEMOIN — la porte rougit bien sur une violation `serious` injectee', async ({ page }) => {
  await simulerApi(page, LISTE_VIDE);
  await page.goto('/companies');
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

  // #808080 sur #8a8a8a = 1,1:1. axe classe `color-contrast` en `serious` :
  // c'est EXACTEMENT l'impact que l'ancienne porte laissait passer.
  await page.evaluate(() => {
    const racine = document.querySelector('#root');
    if (!racine) throw new Error('#root absent');
    const p = document.createElement('p');
    p.style.cssText = 'color:#808080;background:#8a8a8a;font-size:14px';
    p.textContent = 'TEMOIN CONTRASTE INSUFFISANT';
    racine.append(p);
  });

  const bilan = await auditer(page, '/companies');
  const contraste = bilan.bloquantes.find((v) => v.regle === 'color-contrast');
  expect(contraste, "la porte n'a pas vu la violation `serious` injectee : son filtre est faux").toBeDefined();
  expect(contraste?.impact).toBe('serious');
});

test('TEMOIN — une page vide ne produit AUCUNE violation (donc le vert ne prouve rien seul)', async ({ page }) => {
  await simulerApi(page, LISTE_VIDE);
  await page.goto('/companies');
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

  await page.evaluate(() => {
    const racine = document.querySelector('#root');
    if (racine) racine.innerHTML = '';
  });

  const bilan = await auditer(page, '/companies');
  // C'est la raison d'etre des quatre verrous des tests ci-dessus : sans eux,
  // CE cas-la serait vert.
  expect(bilan.bloquantes).toEqual([]);
  expect(bilan.reglesEvaluees).toBeLessThan(PLANCHER_REGLES_EVALUEES);
});

test("CONSTAT — le mode sombre n'existe plus : une preference « dark » ancienne est ignoree et effacee", async ({ page }) => {
  await simulerApi(page, LISTE_VIDE);
  // Un navigateur qui avait choisi « sombre » avant le lot 2 UX garde cette
  // valeur en stockage local : elle ne doit plus rien produire.
  await poserAnciennePreferenceSombre(page);
  await page.goto('/companies');
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

  await expect(page.locator('html')).not.toHaveClass(/dark/);
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  // Aucun selecteur de theme a l'ecran.
  await expect(page.getByRole('button', { name: /theme/i })).toHaveCount(0);
});
