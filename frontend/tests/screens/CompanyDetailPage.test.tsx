/**
 * ÉCRAN `/companies/$companyId` — `src/features/companies/CompanyDetailPage.tsx`.
 *
 * Famille : écran de DÉTAIL — paramètre de route, panneaux dépliables,
 * mutation d'écriture.
 *
 * Ce que ce fichier apporte et qu'un mock de module n'aurait pas pu :
 *  - « Enrichir maintenant » fait un `api.post`, donc passe par `ensureCsrf()`.
 *    Ici le cookie Sanctum est réellement demandé avant l'écriture.
 *  - Le 404 : `useParams` + `isError` doivent produire un écran honnête, pas
 *    une page en chargement perpétuel.
 *
 * ⚠️ L'écran lit `useParams({ strict: false })` : il ne DÉCLARE pas son
 * identifiant de route. Un paramètre mal nommé dans `routeTree.tsx` le laisserait
 * silencieusement à `undefined` (et `enabled: !!companyId` couperait la requête
 * sans rien afficher). Le premier test ci-dessous vérifie l'identifiant
 * jusqu'à l'URL requêtée, ce qui referme ce trou.
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { toast } from 'sonner';

import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { lienSite } from '@/features/evenements/libelles';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, getStatus, postStatus, recordGet, recordPost } from '../msw/handlers';

const PATH = '/companies/$companyId';
const URL_VISITEE = '/companies/42';

const FICHE = {
  id: 42,
  siren: '812345678',
  denomination: 'ACME GRENOBLE',
  naf: '62.01Z',
  naf_label: 'Programmation informatique',
  legal_form: 'SAS',
  effectif_range: '10 à 19 salariés',
  size_category: 'tpe',
  address: '12 rue des Alpes',
  postcode: '38000',
  city: 'Grenoble',
  department_code: '38',
  website: 'https://acme-grenoble.fr',
  phone: '04 76 00 00 00',
  linkedin_url: null,
  quality_score: 78,
  quality_breakdown: { email: 30, phone: 20, website: 20, contact: 8 },
  priority: 'haute',
  signals: { insee: { ok: true }, site: { emails: 2 } },
  created_at: '2024-03-01T00:00:00Z',
  enriched_at: '2026-08-10T09:15:00Z',
  contacts: [],
};

const LANDING = [{ path: '/companies' }];

describe('CompanyDetailPage — rendu', () => {
  it('n’offre aucun bouton sans effet : ni « Exporter », ni menu « Plus d’actions »', async () => {
    await renderScreen(<CompanyDetailPage />, { path: PATH, url: URL_VISITEE, landingRoutes: LANDING, handlers: [recordGet('/companies/42', FICHE).handler] });

    expect(await screen.findByText('SIREN 812345678')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Exporter' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Plus d.actions/ })).toBeNull();
  });

  it('charge la fiche de l’entreprise DE L’URL et affiche son identité légale', async () => {
    const { handler, urls } = recordGet('/companies/42', FICHE);

    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [handler],
    });

    expect(await screen.findByRole('heading', { name: 'ACME GRENOBLE' })).toBeVisible();
    expect(new URL(urls[0] as string).pathname).toBe('/api/v1/companies/42');

    expect(screen.getByText('SIREN 812345678')).toBeVisible();
    expect(screen.getByText('SAS')).toBeVisible();
    expect(screen.getByText('Programmation informatique')).toBeVisible();
    expect(screen.getByText('12 rue des Alpes, 38000, Grenoble')).toBeVisible();
    expect(screen.getByRole('link', { name: 'https://acme-grenoble.fr' })).toHaveAttribute(
      'target',
      '_blank',
    );
  });

  it('le département est celui du serveur, pas le début du code postal (Corse)', async () => {
    await renderScreen(<CompanyDetailPage />, { path: PATH, url: URL_VISITEE, landingRoutes: LANDING, handlers: [getJson('/companies/42', { ...FICHE, postcode: '20000', department_code: '2A' })] });
    expect(await screen.findByText('Département 2A')).toBeVisible();
  });

  it('un site masqué se lit sans être un lien', async () => {
    await renderScreen(<CompanyDetailPage />, { path: PATH, url: URL_VISITEE, landingRoutes: LANDING, handlers: [getJson('/companies/42', { ...FICHE, website: 'linkedin.com/in/***' })] });
    expect((await screen.findByText('linkedin.com/in/***')).closest('a')).toBeNull();
  });

  it('un site écrit sans « https:// » est cliquable, et s’affiche tel qu’il est écrit', async () => {
    await renderScreen(<CompanyDetailPage />, { path: PATH, url: URL_VISITEE, landingRoutes: LANDING, handlers: [getJson('/companies/42', { ...FICHE, website: 'zz-societe.example.test' })] });
    expect(await screen.findByRole('link', { name: 'zz-societe.example.test' })).toHaveAttribute('href', 'https://zz-societe.example.test');
  });

  it.each([
    ['https://zz.example.test/a', 'https://zz.example.test/a'],
    [' www.zz-societe.example.test ', 'https://www.zz-societe.example.test'],
    ['linkedin.com/in/***', null], ['p***@example.test', null], ['***.example.test', null], ['zz@example.test', null],
    ['javascript:alert(1)', null], ['zz.example.test/page', null], ['non communiqué', null], ['', null], [null, null],
  ])('lien d’un site « %s » : %s', (site, lien) => {
    expect(lienSite(site)).toBe(lien);
  });

  it('le panneau « Données brutes » est REPLIÉ à l’arrivée', async () => {
    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [getJson('/companies/42', FICHE)],
    });

    await screen.findByRole('heading', { name: 'ACME GRENOBLE' });
    const bascule = screen.getByRole('button', { name: /Données brutes/ });
    expect(bascule).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByText(/"insee"/)).not.toBeInTheDocument();
  });

  it('404 : écran honnête, pas un chargement perpétuel', async () => {
    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: '/companies/99999',
      landingRoutes: LANDING,
      handlers: [getStatus('/companies/99999', 404)],
    });

    expect(await screen.findByText('Cette entreprise n\'existe pas ou a été supprimée.')).toBeVisible();
    expect(screen.queryByText('Chargement de la fiche entreprise…')).not.toBeInTheDocument();
  });

  /**
   * Audit UX du 02/10/2026 (P0-3) — l'écran titrait « 404 » / « Entreprise
   * introuvable » pour TOUTE erreur, y compris une panne serveur : on croyait
   * la fiche supprimée alors que le serveur était tombé.
   */
  it('panne (500) : état d’erreur avec « Réessayer », JAMAIS « introuvable »', async () => {
    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [getStatus('/companies/42', 500)],
    });

    expect(await screen.findByText('Le serveur est en panne')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(document.body.textContent).not.toMatch(/introuvable|n'existe pas|404/);
  });
});

describe('CompanyDetailPage — IDCC et OPCO (lot O14)', () => {
  it('affiche IDCC, OPCO et la SOURCE France compétences, en lecture seule', async () => {
    const { handler } = recordGet('/companies/42', {
      ...FICHE,
      opco: {
        idcc: '1486',
        opco: 'atlas',
        opco_libelle: 'ATLAS',
        opco_gestion: 'atlas',
        opco_gestion_libelle: 'ATLAS',
        source: 'siro',
        releve_le: '2026-07-01',
        mention: 'source : France compétences (DSN de juillet 2026)',
      },
    });

    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [handler],
    });

    expect(await screen.findByText('1486')).toBeVisible();
    expect(screen.getByText('ATLAS')).toBeVisible();
    expect(screen.getByText('source : France compétences (DSN de juillet 2026)')).toBeVisible();
    // Lecture seule : aucun champ de saisie pour l'IDCC ou l'OPCO.
    expect(screen.queryByRole('textbox', { name: /IDCC|OPCO/i })).toBeNull();
  });

  it('sans donnée connue : un tiret, et aucune mention de source', async () => {
    const { handler } = recordGet('/companies/42', { ...FICHE, opco: null });

    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [handler],
    });

    expect(await screen.findByText('Convention collective (IDCC)')).toBeVisible();
    expect(screen.queryByText(/France compétences/)).toBeNull();
  });
});

describe('CompanyDetailPage — parcours', () => {
  it('déplier « Données brutes » RÉVÈLE les signaux, replier les cache', async () => {
    const user = userEvent.setup();
    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [getJson('/companies/42', FICHE)],
    });

    await screen.findByRole('heading', { name: 'ACME GRENOBLE' });
    const bascule = screen.getByRole('button', { name: /Données brutes/ });

    await user.click(bascule);

    expect(bascule).toHaveAttribute('aria-expanded', 'true');
    // Le JSON des signaux apparaît RÉELLEMENT — et il vient de la réponse.
    expect(screen.getByText(/"insee"/)).toBeVisible();
    expect(screen.getByText(/"emails": 2/)).toBeVisible();

    await user.click(bascule);

    expect(bascule).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByText(/"insee"/)).not.toBeInTheDocument();
  });

  it('« Enrichir maintenant » POSTe (cookie CSRF compris) puis RECHARGE la fiche', async () => {
    const user = userEvent.setup();
    const lecture = recordGet('/companies/42', FICHE);
    const ecriture = recordPost('/companies/42/enrich', { queued: true });

    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [lecture.handler, ecriture.handler],
    });

    await screen.findByRole('heading', { name: 'ACME GRENOBLE' });
    expect(lecture.urls).toHaveLength(1);

    // Deux boutons portent ce libellé (en-tête + colonne « Actions rapides ») —
    // c'est voulu côté produit ; on prend celui de l'en-tête.
    const enTete = screen.getByRole('heading', { name: 'ACME GRENOBLE' }).closest('header');
    await user.click(
      within(enTete as HTMLElement).getByRole('button', { name: 'Enrichir maintenant' }),
    );

    await waitFor(() => {
      expect(ecriture.bodies).toHaveLength(1);
    });

    // `onSuccess` invalide `['company', companyId]` : la fiche est REDEMANDÉE.
    // Sans ça, l'écran afficherait éternellement l'état d'avant l'enrichissement.
    await waitFor(() => {
      expect(lecture.urls.length).toBeGreaterThan(1);
    });
  });

  it('enrichissement refusé : le message du serveur est montré', async () => {
    const user = userEvent.setup();
    const erreur = vi.spyOn(toast, 'error');
    const message = 'Cette fiche est protégée : elle n’est pas enrichie.';
    await renderScreen(<CompanyDetailPage />, { path: PATH, url: URL_VISITEE, landingRoutes: LANDING, handlers: [getJson('/companies/42', FICHE), postStatus('/companies/42/enrich', 409, { error: 'fiche_protegee', message })] });
    await screen.findByRole('heading', { name: 'ACME GRENOBLE' });
    await user.click(screen.getAllByRole('button', { name: 'Enrichir maintenant' })[0] as HTMLElement);
    await waitFor(() => expect(erreur).toHaveBeenCalledWith(message));
    erreur.mockRestore();
  });

  it('le fil d’Ariane ramène à la liste des entreprises', async () => {
    const user = userEvent.setup();
    const view = await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: URL_VISITEE,
      landingRoutes: LANDING,
      handlers: [getJson('/companies/42', FICHE)],
    });

    await screen.findByRole('heading', { name: 'ACME GRENOBLE' });
    await user.click(screen.getByRole('link', { name: 'Entreprises' }));

    await waitFor(() => {
      expect(view.router.state.location.pathname).toBe('/companies');
    });
    expect(screen.getByTestId('landing')).toHaveAttribute('data-path', '/companies');
  });
});
