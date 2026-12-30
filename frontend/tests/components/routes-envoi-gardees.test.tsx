/**
 * DM0-COQ — LES ROUTES D'ENVOI SONT GARDÉES, ET LE MENU DE WILL NE BOUGE PAS.
 *
 * Chaque fusion sur `main` déploie le CRM réel. Tant que la console n'a pas
 * posé `produits.envoi`, RIEN d'Envoi ne doit se voir :
 *  1. chaque route `/envoi/…` répond « Page introuvable » (pas d'indice) ;
 *  2. la barre latérale et l'en-tête sont IDENTIQUES à aujourd'hui — liste des
 *     entrées (lisible) ET empreinte du HTML rendu (stricte) ;
 *  3. Envoi actif mais utilisateur sans accès (`acces_produits.envoi: false`) :
 *     introuvable aussi ;
 *  4. Envoi actif : chaque route rend sa page « en attente », au nom du lot
 *     qui la remplira — ou, une fois ce lot fusionné, SA VRAIE PAGE (titre
 *     attendu, ni « en attente » ni « introuvable ») ;
 *  5. la page publique de désinscription vit HORS coquille.
 *
 * Monte l'arbre de routes RÉEL (`src/app/routeTree.tsx`), comme
 * `ecran-introuvable.test.tsx` : le réécrire ici rendrait la garde vraie par
 * construction.
 */
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import {
  RouterProvider,
  createMemoryHistory,
  createRouter,
  type AnyRoute,
  type AnyRouter,
} from '@tanstack/react-router';
import { createHash } from 'node:crypto';

import { renderScreen } from '../helpers/renderScreen';
import { FEATURES_LES_DEUX_PRODUITS, ME_FIXTURE, apiUrl, getJson, handlersEnvoi, http, HttpResponse } from '../msw/handlers';
import { server } from '../msw/server';
import { cleRoute, handlers as handlersDemo } from '@/demo/handlers';

/** Les routes `/envoi/…` du faux serveur de la démo. */
const handlersDemoEnvoi = handlersDemo.filter((h) => cleRoute(h).includes('/envoi/'));

let arbre: AnyRoute;

beforeAll(async () => {
  // `maplibre-gl` appelle `URL.createObjectURL` au chargement (cf.
  // `ecran-introuvable.test.tsx`) : lacune de jsdom, pas défaut du produit.
  if (typeof window.URL.createObjectURL !== 'function') {
    Object.defineProperty(window.URL, 'createObjectURL', { writable: true, configurable: true, value: () => 'blob:bouchon-jsdom' });
    Object.defineProperty(window.URL, 'revokeObjectURL', { writable: true, configurable: true, value: () => {} });
  }
  const module = await import('@/app/routeTree');
  arbre = module.routeTree as AnyRoute;
}, 30_000);

beforeEach(() => {
  window.sessionStorage.clear();
});

async function monter(url: string) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  const router: AnyRouter = createRouter({
    routeTree: arbre,
    history: createMemoryHistory({ initialEntries: [url] }),
    context: { queryClient },
  });
  await router.load();
  const vue = render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return { ...vue, router };
}

/**
 * Une URL concrète par route d'Envoi, le lot qui remplit sa page et, dès que
 * ce lot a livré la page, le titre (h1) qu'elle doit afficher. Sans titre, la
 * route doit encore rendre sa page « en attente ».
 *
 * Filet modifié : pourquoi — un lot qui remplace sa page d'attente ajoute ici
 * le titre de la vraie page ; la garde reste aussi stricte (la page doit
 * s'afficher, avec son titre, sans « en attente » ni « introuvable »), et la
 * garde « Sans Envoi → introuvable » couvre toujours TOUTES les routes.
 */
const ROUTES_ENVOI: ReadonlyArray<readonly [string, string, string?]> = [
  ['/envoi/campagnes', 'DM2-CAM', 'Campagnes'],
  ['/envoi/campagnes/calendrier', 'DM2-CAM', 'Calendrier'],
  ['/envoi/campagnes/cmp-01', 'DM2-CAM', 'Organisateurs Rhône-Alpes'],
  ['/envoi/campagnes/nouvelle', 'DM2-ASS', 'Nouvelle campagne'],
  ['/envoi/campagnes/messages', 'DM2-ASS', 'Messages types'],
  ['/envoi/campagnes/messages/msg-1', 'DM2-ASS', 'Une idée pour votre prochain salon'],
  ['/envoi/campagnes/destinataires', 'DM2-CNF', 'Destinataires'],
  ['/envoi/campagnes/resultats', 'DM2-PIL', 'Résultats'],
  ['/envoi/reponses', 'DM2-REP', 'Réponses'],
  ['/envoi/reponses/a-rattacher', 'DM2-REP', 'Réponses à rattacher'],
  ['/envoi/reponses/a-valider', 'DM2-REP', 'À valider à la main'],
  ['/envoi/reponses/traitees', 'DM2-REP', 'Réponses traitées'],
  ['/envoi/boites', 'DM2-INF', 'Boîtes d’envoi'],
  ['/envoi/boites/boi-camille', 'DM2-INF', 'camille@prospection-b.example'],
  ['/envoi/domaines', 'DM2-INF', 'Domaines'],
  ['/envoi/domaines/dom-b', 'DM2-INF', 'prospection-b.example'],
  ['/envoi/serveurs', 'DM2-INF', 'Serveurs et adresses IP'],
  ['/envoi/serveurs/configuration', 'DM2-INF', 'Configuration'],
  ['/envoi/chauffe', 'DM2-INF', 'Chauffe'],
  ['/envoi/desinscriptions', 'DM2-CNF', 'Désinscriptions'],
  ['/envoi/alertes', 'DM2-CNF', 'Alertes d’envoi'],
  ['/envoi/reglages', 'DM2-CNF', 'Réglages d’envoi'],
  ['/envoi/reglages/identite', 'DM2-CNF', 'Identité de l’expéditeur'],
  ['/envoi/reglages/alertes', 'DM2-CNF', 'Alertes et avis'],
  ['/envoi/reglages/regles', 'DM2-CNF', 'Règles et horaires'],
  ['/envoi/reglages/connexion-crm', 'DM2-CNF', 'Connexion au CRM'],
  ['/envoi/sante', 'DM2-PIL', 'Santé des envois'],
  ['/envoi/sante/chercher', 'DM2-PIL', 'Chercher un envoi'],
  ['/envoi/sante/feu-vert', 'DM2-PIL', 'Feu vert'],
  ['/envoi/sante/mise-en-route', 'C1B', 'Mise en route'],
  // S2-ROUTEUR : pages d'attente, remplies par F-SEQ et K14-ECRAN (livrées : titre en 3e élément).
  ['/envoi/sequences', 'F-SEQ', 'Séquences'],
  ['/envoi/sequences/seq-01', 'F-SEQ', 'Présentation en trois messages (démo)'],
  ['/envoi/sante/inscriptions', 'K14-ECRAN', 'Inscriptions'],
];

describe('Sans Envoi (défaut du serveur) — chaque route d’Envoi est introuvable', () => {
  it.each([['/envoi'], ...ROUTES_ENVOI.map(([url]) => [url])])('%s → « Page introuvable »', async (url) => {
    await monter(url);
    expect(await screen.findByText(/page introuvable/i)).toBeInTheDocument();
    expect(screen.queryByText(/en attente/i)).toBeNull();
  });
});

describe('Envoi actif mais utilisateur SANS accès — introuvable aussi', () => {
  it('/envoi/campagnes → « Page introuvable »', async () => {
    server.use(
      getJson('/config/features', FEATURES_LES_DEUX_PRODUITS),
      getJson('/auth/me', { ...ME_FIXTURE, acces_produits: { crm: true, envoi: false } }),
      ...handlersEnvoi(),
    );
    await monter('/envoi/campagnes');
    expect(await screen.findByText(/page introuvable/i)).toBeInTheDocument();
  });
});

/**
 * La garde est FERMÉE PAR DÉFAUT (`exigerProduit.ts`) : un état des droits
 * qu'on ne sait pas lire n'ouvre jamais Envoi. Sans ces deux cas, remplacer
 * `return false` par `return true` dans le `catch` laissait tout vert.
 */
describe('Garde fermée par défaut — un état illisible n’ouvre jamais Envoi', () => {
  // Filet modifié : pourquoi — recette V3-V4, R8. L'état illisible reste FERMÉ (aucune page d'Envoi), mais il se dit comme une panne, avec
  // « Réessayer », au lieu d'une « Page introuvable » trompeuse. La garde est plus stricte : elle refuse aussi le faux 404.
  it.each([
    ['`/config/features` en 500', '/config/features', () => HttpResponse.json({ message: 'Erreur serveur' }, { status: 500 })],
    ['`/config/features` sans réponse', '/config/features', () => HttpResponse.error()],
    ['`/auth/me` en 503', '/auth/me', () => HttpResponse.json({ message: 'Erreur serveur' }, { status: 503 })],
  ])('%s → panne dite, Envoi reste fermé, puis « Réessayer » l’ouvre', async (_nom, chemin, reponse) => {
    let panne = true;
    server.use(
      http.get(apiUrl('/envoi/campagnes'), ({ request }) => { if (panne) throw new Error(`Envoi ouvert pendant la panne : ${request.url}`); return undefined; }),
      http.get(apiUrl(chemin), () => (panne ? reponse() : undefined)),
      getJson('/config/features', FEATURES_LES_DEUX_PRODUITS),
      ...handlersEnvoi(), ...handlersDemoEnvoi,
    );
    await monter('/envoi/campagnes');
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent(/les droits de votre espace/);
    expect(screen.queryByText(/page introuvable/i)).toBeNull();
    expect(screen.queryByRole('heading', { level: 1, name: 'Campagnes' })).toBeNull();
    expect(alerte.textContent).not.toMatch(/envoi/i); // toujours aucun indice sur un produit peut-être absent

    panne = false;
    await userEvent.click(screen.getByRole('button', { name: 'Réessayer' }));
    expect(await screen.findByRole('heading', { level: 1, name: 'Campagnes' }, { timeout: 5_000 })).toBeInTheDocument();
  });

  it.each([403, 404])('`/config/features` en %i : le serveur a répondu « non » → « Page introuvable », comme avant', async (status) => {
    server.use(http.get(apiUrl('/config/features'), () => HttpResponse.json({}, { status })), ...handlersEnvoi());
    await monter('/envoi/campagnes');
    expect(await screen.findByText(/page introuvable/i)).toBeInTheDocument();
  });

  it('`produits.envoi: \'oui\'` (valeur inconnue) → « Page introuvable »', async () => {
    server.use(
      getJson('/config/features', { ...FEATURES_LES_DEUX_PRODUITS, produits: { crm: 'actif', envoi: 'oui' } }),
      ...handlersEnvoi(),
    );
    await monter('/envoi/campagnes');
    expect(await screen.findByText(/page introuvable/i)).toBeInTheDocument();
    expect(screen.queryByTestId('page-en-attente')).toBeNull();
  });
});

/** Routes dont le lot n'a pas encore livré la page. */
const ROUTES_EN_ATTENTE = ROUTES_ENVOI.filter(([, , titre]) => titre === undefined).map(([url, lot]) => [url, lot] as const);
/** Routes dont le lot a livré la vraie page, avec le titre attendu. */
const ROUTES_LIVREES = ROUTES_ENVOI.flatMap(([url, lot, titre]) => (titre === undefined ? [] : [[url, lot, titre] as const]));

describe('Envoi actif — chaque route livrée rend sa VRAIE page', () => {
  it.each(ROUTES_LIVREES)('%s → vraie page du lot %s (« %s »)', async (url, _lot, titre) => {
    // Le faux serveur de la démo (le même que celui des e2e) répond aux appels
    // de la page ; droits et compte restent ceux du test (Envoi actif).
    server.use(getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), ...handlersEnvoi(), ...handlersDemoEnvoi);
    await monter(url);
    expect(await screen.findByRole('heading', { level: 1, name: titre }, { timeout: 5_000 })).toBeInTheDocument();
    expect(screen.queryByTestId('page-en-attente')).toBeNull();
    expect(screen.queryByText(/page introuvable/i)).toBeNull();
  });
});

describe('Envoi actif — chaque route rend sa page « en attente »', () => {
  it.each(ROUTES_EN_ATTENTE)('%s → page en attente du lot %s', async (url, lot) => {
    server.use(getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), ...handlersEnvoi());
    await monter(url);
    const page = await screen.findByTestId('page-en-attente');
    expect(page).toHaveAttribute('data-lot', lot);
    expect(page.textContent).toContain(lot);
    expect(screen.queryByText(/page introuvable/i)).toBeNull();
  });

  it('/envoi redirige vers /envoi/campagnes', async () => {
    server.use(getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), ...handlersEnvoi());
    const { router } = await monter('/envoi');
    await waitFor(() => expect(router.state.location.pathname).toBe('/envoi/campagnes'));
  });
});

describe('S2-ROUTEUR — les onglets mènent aux bonnes routes', () => {
  it('« Séquences » (campagnes) et « Inscriptions » (santé) pointent vers leurs routes', async () => {
    const { ongletsCampagnes } = await import('@/features/envoi/campagnes/OngletsCampagnes');
    const { ONGLETS } = await import('@/features/envoi/pilotage/OngletsSante');
    expect(ongletsCampagnes(true).find((o) => o.libelle === 'Séquences')?.to).toBe('/envoi/sequences');
    expect(ongletsCampagnes(false).find((o) => o.libelle === 'Séquences')?.to).toBe('/envoi/sequences');
    expect(ONGLETS.find((o) => o.libelle === 'Inscriptions')?.to).toBe('/envoi/sante/inscriptions');
  });
});

describe('Routes du CRM et des écrans communs créées « en attente »', () => {
  // Filet modifié : pourquoi. Lots G2-B et G2-D : /taches et /affaires ne sont plus « en attente » (le serveur
  // a leurs routes) ; voir G2bMesTachesHorsDemo.test.tsx. Cette vérification positive remplace la liste, aussi
  // stricte : plus aucune route du CRM n'est « en attente », et le texte neutre reste prouvé par PageEnAttente.
  it('/affaires n\'est plus une page « en attente » (G2-D)', async () => {
    await monter('/affaires');
    expect(await screen.findByRole('heading', { level: 1, name: 'Affaires' })).toBeInTheDocument();
    expect(screen.queryByTestId('page-en-attente')).toBeNull();
  });

  // Filet modifié : pourquoi. /compte quitte la liste « en attente » (DM1-COM l'a livrée) : cette
  // vérification positive la remplace, aussi stricte. Avec le serveur d'aujourd'hui (pas de
  // `two_factor_method: 'email'`), la vraie page s'affiche sans appeler de route absente : MSW
  // refuse tout appel non servi (`onUnhandledRequest: 'error'`), dont `/compte/appareils`.
  it('/compte → vraie page « Mon compte et sécurité » (DM1-COM), rien qui appelle une route absente', async () => {
    server.use(...handlersDemo.filter((h) => cleRoute(h).includes('/auth/password/change')));
    await monter('/compte');
    expect(await screen.findByRole('heading', { level: 1, name: 'Mon compte et sécurité' }, { timeout: 5_000 })).toBeInTheDocument();
    expect(screen.queryByTestId('page-en-attente')).toBeNull();
    expect(screen.queryByText(/page introuvable/i)).toBeNull();
    expect(await screen.findByText('Raccourcis clavier')).toBeInTheDocument();
    expect(screen.queryByText('Appareils de confiance')).toBeNull();
    expect(screen.queryByText('Codes de secours')).toBeNull();
  });

  it('/desinscription/$jeton n\'est PLUS une route du SPA (servie par le backend, que le SPA ne doit pas masquer)', async () => {
    await monter('/desinscription/jeton-de-test');
    expect(screen.queryByTestId('page-en-attente')).toBeNull();
    expect(document.querySelector('[data-coquille]')).toBeNull();
  });
});

// ---------------------------------------------------------------------------
// Le menu de Will, IDENTIQUE à aujourd'hui quand Envoi est absent
// ---------------------------------------------------------------------------

/**
 * Le menu à deux niveaux (CRM2-01, structure validée le 20/12), console fermée — la configuration servie par
 * défaut, Envoi absent. Une entrée de plus, de moins ou renommée fait rougir.
 *
 * Filet modifié : pourquoi — le nouveau menu fait foi (décision du responsable du projet). La garde est la même :
 * sans Envoi, le menu est figé (liste exacte des rubriques et des adresses, puis empreinte du HTML), et RIEN
 * d'Envoi ne s'y voit (ni rubrique « E-mails », ni « Envoi » dans les réglages, ni « Nouvelle campagne »,
 * ni « Tout arrêter »). Ancienne liste : 27 adresses à plat ; nouvelle liste : rubriques puis adresses de chaque panneau.
 */
const RUBRIQUES_D_AUJOURD_HUI = ['accueil', 'a-faire', 'ma-base', 'presse', 'collecte', 'rapports', 'reglages'];
const MENU_D_AUJOURD_HUI: Readonly<Record<string, ReadonlyArray<readonly [string, string]>>> = {
  accueil: [['/', 'Accueil']],
  'a-faire': [['/a-traiter', 'À traiter']],
  'ma-base': [
    ['/companies', 'Entreprises'],
    ['/contacts', 'Contacts'],
    ['/prospects-apporteurs', 'Prospects apporteurs d’affaires'],
    ['/audiences', 'Segments'],
    ['/listes', 'Listes'],
  ],
  presse: [
    ['/medias', 'Médias'],
    ['/journalists', 'Journalistes'],
    ['/presse/envois', 'Envois et retombées'],
    ['/federations', 'Fédérations et ordres'],
    ['/evenements', 'Événements'],
  ],
  collecte: [
    ['/collecte', 'Vue d’ensemble'],
    ['/collectes', 'Collectes d’entreprises'],
    ['/collecte/passages', 'Passages'],
    ['/collecte/sites', 'Sites de commerciaux'],
  ],
  rapports: [['/coverage', 'Carte de France']],
  reglages: [
    ['/settings', 'Paramètres'],
    ['/reglages/secteurs', 'Secteurs'],
    ['/users', 'Utilisateurs'],
    ['/tags', 'Étiquettes'],
    ['/rgpd/requests', 'Demandes RGPD'],
    ['/rgpd/ai-act', 'Registre de l’IA'],
    ['/audit-logs', 'Journal des actions'],
    ['/admin/observability', 'État des serveurs du CRM'],
  ],
};

/** Lit TOUT le menu : les rubriques de la barre, puis les adresses de chaque panneau (on ouvre chaque rubrique). */
async function lireLeMenu(): Promise<{ rubriques: string[]; entrees: Record<string, Array<[string | null, string | undefined]>> }> {
  const nav = screen.getByRole('navigation', { name: 'Navigation principale' });
  const lignes = [...nav.querySelectorAll('li[data-niveau1]')];
  const entrees: Record<string, Array<[string | null, string | undefined]>> = {};
  for (const li of lignes) {
    const id = li.getAttribute('data-niveau1') as string;
    const lien = li.querySelector('a');
    if (lien) {
      entrees[id] = [[lien.getAttribute('href'), lien.textContent?.trim()]];
      continue;
    }
    await userEvent.click(li.querySelector('button') as HTMLElement);
    const panneau = document.getElementById(`menu-niveau2-${id}`) as HTMLElement;
    entrees[id] = [...panneau.querySelectorAll('a')].map((a) => [a.getAttribute('href'), a.textContent?.trim()]);
  }
  return { rubriques: lignes.map((li) => li.getAttribute('data-niveau1') as string), entrees };
}

/**
 * Empreintes SHA-256 du HTML du menu (barre étroite + panneau ouvert, rendus sur `/companies` avec les handlers par
 * défaut) et de l'en-tête (`<header role="banner">`). Sans Envoi, rien d'Envoi ne doit y apparaître — pas une classe,
 * pas un attribut.
 *
 * Filet modifié : pourquoi — le menu à deux niveaux (CRM2-01) et l'en-tête minimal remplacent la barre latérale et
 * l'ancien en-tête : empreintes recalées sur le nouveau rendu (valeurs relevées). 24/12/2026 — recalées encore : le menu
 * dit désormais le NOM DE L'ÉCRAN (titre, menu, fil d'Ariane et onglet identiques, demandé) ; mêmes entrées, même ordre.
 * 27/12/2026 — en-tête seul recalé : le titre de page est masqué au téléphone quand la place manque, au lieu d'être
 * réduit à une lettre (son conteneur et ses classes changent, rien d'autre).  28/12/2026 — menu recalé : entrées ajoutées (Vue d’ensemble, Passages, Fédérations,
 * Segments, Prospects, Secteurs, Registre de l’IA…) et « Médias » mène à /medias (décision du responsable du projet).
 * 29/12/2026 — menu recalé : les initiales du petit avatar passent de 10 à 12 px (une seule classe ; l'ancienne remise, les anciennes empreintes reviennent).
 * 29/12/2026 — couleurs de la charte : la cloche et la loupe de l'en-tête forcent leur couleur claire, l'entrée active
 * du menu porte une barre à gauche et la teinte des avatars change (vérifié : rien d'autre ne diffère).
 * 30/12/2026 — recalées : le nom de la rubrique n'est plus un titre `h2` (il passait avant le `h1` de la page) ; dans
 * l'en-tête, titre de page et nom du compte masqués sous 1280 px quand la place manque, rond du compte jamais écrasé
 * (vérifié : ces changements annulés, les anciennes empreintes reviennent).
 * Le principe est inchangé : tout
 * changement du menu ou de l'en-tête sans Envoi fait rougir ce test et doit être écrit dans la PR.
 */
const EMPREINTE_BARRE = 'c9a5b204b19581e6b046f84b3d0978a41dcb95cf5a1cd503431957824bfbd228';
const EMPREINTE_EN_TETE = '2a418ff047f3ce159508fc9956a533c96689b872365a889e5e6eb85b04498104';

/** Le bloc de menu : la barre étroite et son panneau (le parent de la `nav` principale). */
const blocMenu = () => screen.getByRole('navigation', { name: 'Navigation principale' }).parentElement?.outerHTML ?? '';

describe('Sans Envoi — le menu est IDENTIQUE à aujourd’hui (instantané)', () => {
  it('mêmes rubriques, mêmes entrées, même ordre, mêmes libellés', async () => {
    const vue = await renderScreen(<p>Contenu</p>, { path: '/companies', withLayout: true });
    await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
    const menu = await lireLeMenu();
    expect(menu.rubriques).toEqual(RUBRIQUES_D_AUJOURD_HUI);
    expect(menu.entrees).toEqual(Object.fromEntries(Object.entries(MENU_D_AUJOURD_HUI).map(([id, l]) => [id, l.map(([to, libelle]) => [to, libelle])])));
    expect(screen.queryByRole('navigation', { name: 'Choisir le produit' })).toBeNull();
    expect(screen.queryByRole('button', { name: /tout arrêter/i })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Nouvelle campagne' })).toBeNull();
    expect(document.querySelector('a[href^="/envoi"]')).toBeNull();
  });

  it('le menu et l’en-tête rendent le MÊME HTML qu’à la livraison du menu à deux niveaux', async () => {
    const vue = await renderScreen(<p>Contenu</p>, { path: '/companies', withLayout: true });
    await screen.findAllByText('Will Test');
    await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
    const barre = blocMenu();
    const enTete = document.querySelector('header[role="banner"]')?.outerHTML ?? '';
    expect(createHash('sha256').update(barre).digest('hex'), 'Menu modifié sans Envoi').toBe(EMPREINTE_BARRE);
    expect(createHash('sha256').update(enTete).digest('hex'), 'En-tête modifié sans Envoi').toBe(EMPREINTE_EN_TETE);
  });
});

/**
 * Même garde, console v2 OUVERTE (`console_v2`, deux univers) : les trois
 * entrées de la console s'ajoutent, rien d'autre. Liste et empreinte de la
 * barre relevées sur `main` (6dddcf1) avant DM0-COQ ; l'en-tête est le même
 * que console fermée.
 */
/**
 * Les entrées que la console ouvre, à leur place, puis le reste à l'identique.
 * Filet modifié : pourquoi — même passage au menu à deux niveaux ; la console ajoute « Affaires » (lien direct),
 * « Tâches », le contact de la console, « Apporteurs » et « Origines » ; rien d'Envoi.
 */
const MENU_CONSOLE_OUVERTE: Readonly<Record<string, ReadonlyArray<readonly [string, string]>>> = {
  ...MENU_D_AUJOURD_HUI,
  'a-faire': [
    ['/taches', 'Mes tâches'],
    ['/a-traiter', 'À traiter'],
  ],
  'ma-base': [
    ['/companies', 'Entreprises'],
    ['/console/contacts', 'Contacts'],
    ['/console/relations-linkedin', 'Mes relations LinkedIn'],
    ['/console/lettre-et-guide', 'Newsletter et guide'],
    ['/apporteurs', 'Apporteurs'],
    ['/prospects-apporteurs', 'Prospects apporteurs d’affaires'],
    ['/audiences', 'Segments'],
    ['/listes', 'Listes'],
  ],
  affaires: [['/affaires', 'Affaires']],
  rapports: [
    ['/coverage', 'Carte de France'],
    ['/origines', 'D’où viennent les contacts'],
  ],
};
const RUBRIQUES_CONSOLE_OUVERTE = ['accueil', 'a-faire', 'ma-base', 'affaires', 'presse', 'collecte', 'rapports', 'reglages'];
// Filet modifié : pourquoi — 28/12/2026, l'entrée « Apporteurs sous contrat » s'appelle « Apporteurs » (ADR V2-61) ; aucune autre différence.
// Filet modifié : pourquoi — 30/12/2026, l'entrée « Mes relations LinkedIn » (propriétaire) s'ajoute sous « Contacts » ; vérifié :
// cette seule ligne retirée du HTML, l'ancienne empreinte revient.
const EMPREINTE_BARRE_CONSOLE_OUVERTE = '1eb1b10e37b061857a2b09d34ed011c24200a60183baa5bffe6e151557841488';

describe('Sans Envoi, console ouverte — le menu est IDENTIQUE à aujourd’hui (instantané)', () => {
  it('mêmes rubriques, entrées et libellés ; même HTML du menu et de l’en-tête', async () => {
    const vue = await renderScreen(<p>Contenu</p>, { path: '/companies', withLayout: true, consoleFeatures: 'open' });
    await screen.findAllByText('Will Test');
    await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
    // L'empreinte se prend AVANT d'ouvrir les rubriques une à une.
    const barre = blocMenu();
    const enTete = document.querySelector('header[role="banner"]')?.outerHTML ?? '';
    expect(createHash('sha256').update(barre).digest('hex'), 'Menu modifié sans Envoi').toBe(EMPREINTE_BARRE_CONSOLE_OUVERTE);
    expect(createHash('sha256').update(enTete).digest('hex'), 'En-tête modifié sans Envoi').toBe(EMPREINTE_EN_TETE);
    const menu = await lireLeMenu();
    expect(menu.rubriques).toEqual(RUBRIQUES_CONSOLE_OUVERTE);
    expect(menu.entrees).toEqual(Object.fromEntries(Object.entries(MENU_CONSOLE_OUVERTE).map(([id, l]) => [id, l.map(([to, libelle]) => [to, libelle])])));
    expect(screen.queryByRole('navigation', { name: 'Choisir le produit' })).toBeNull();
    expect(screen.queryByRole('button', { name: /tout arrêter/i })).toBeNull();
    expect(document.querySelector('a[href^="/envoi"]')).toBeNull();
  });
});
