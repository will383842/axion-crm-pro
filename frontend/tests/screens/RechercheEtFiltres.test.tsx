/**
 * Recette V1-V2, F3, F4 et F5 : la recherche trouve la personne et le dit quand elle est hors de la vue ; les filtres par secteur lisent
 * la vraie liste. Fixtures FICTIVES.
 */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { GlobalSearch } from '@/components/ui/GlobalSearch';
import { criteresLisibles } from '@/features/audiences/criteres-lisibles';
import { EditeurCriteres, etatVide } from '@/features/audiences/EditeurCriteres';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { JournalistsListPage } from '@/features/media/JournalistsListPage';
import { SecteursPage } from '@/features/reglages/SecteursPage';
import { SECTEURS } from '@/lib/referentiels.generated';
import { listeSecteurs, secteursAvecChoisis, useSecteurs } from '@/lib/secteurs';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, dynamicGet, getJson, getStatus, http, HttpResponse, postJson, recordGet } from '../msw/handlers';

const FICHE = {
  id: 3, siren: '900000003', denomination: 'Société fictive', relation_type: 'prospect', lifecycle_stage: 'qualifie', legal_basis: null, city_name: null,
  department_code: '69', size_category: 'tpe', email_generic: null, updated_at: '2026-12-01T00:00:00Z', tags: [], contacts: [],
};
const META = { per_page: 50, next_cursor: null, prev_cursor: null, has_more: false };

describe('F4 — Contacts dit ce que la vue ne montre pas', () => {
  const ouvrir = async (nombre: number | null, lignes: unknown[] = [FICHE]) => {
    const urls: URL[] = [];
    await renderScreen(<ContactsHubPage />, {
      path: '/console/contacts',
      consoleFeatures: 'open',
      handlers: [
        getJson('/crm/contacts-hub/counts', { total: 130, by_relation_type: {}, by_lifecycle_stage: {} }),
        http.get(apiUrl('/crm/contacts-hub'), ({ request }) => {
          const url = new URL(request.url);
          urls.push(url);
          const cherche = url.searchParams.has('q');
          const partout = url.searchParams.get('temperature') === 'tous';
          return HttpResponse.json({ data: cherche && !partout ? lignes : [FICHE], meta: { ...META, ...(cherche && !partout ? { hors_vue: { nombre } } : {}) } });
        }),
      ],
    });
    await screen.findByText('Société fictive');
    return urls;
  };
  const chercher = () => userEvent.type(screen.getByLabelText(/Rechercher une entreprise/), 'temoin');

  it('la vue de départ dit qu’elle n’est pas complète, et mène à toute la base', async () => {
    const urls = await ouvrir(0);
    expect(screen.getByText(/Cette vue n’est pas toute la base.*nombres des onglets comptent toute la base/)).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Montrer toute la base' }));
    await waitFor(() => expect(urls.at(-1)?.searchParams.get('temperature')).toBe('tous'));
    await waitFor(() => expect(screen.queryByText(/Cette vue n’est pas toute la base/)).toBeNull());
  });

  it('une recherche vide dans la vue annonce les réponses hors de la vue ; le bouton garde la recherche', async () => {
    const urls = await ouvrir(1200, []);
    await chercher();
    expect(await screen.findByText(/1\s200 autres fiches répondent à cette recherche hors de la vue « Contacts actifs »/)).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Montrer ces résultats' }));
    await waitFor(() => expect(urls.at(-1)?.searchParams.get('temperature')).toBe('tous'));
    expect(urls.at(-1)?.searchParams.get('q')).toBe('temoin');
  });

  it('nombre inconnu (terme trop large, trop court ou comptage en panne) : le dit sans inventer de nombre ; aucune réponse ailleurs : ne dit rien', async () => {
    await ouvrir(null);
    await chercher();
    expect(await screen.findByText(/D’autres fiches peuvent répondre.*« Contacts actifs » : impossible de les compter ici\./)).toBeVisible();
    expect(screen.queryByText(/trop large/)).toBeNull();
  });

  it('aucune réponse hors de la vue : rien à montrer', async () => {
    const urls = await ouvrir(0);
    await chercher();
    await waitFor(() => expect(urls.at(-1)?.searchParams.get('q')).toBe('temoin'));
    await waitFor(() => expect(screen.queryByRole('button', { name: /Montrer/ })).toBeNull());
  });
});

describe('F3 — journalistes et Ctrl K', () => {
  it('Journalistes envoie prénom et nom', async () => {
    const { handler, urls } = recordGet('/journalists', { data: [], meta: { total: 0, last_page: 1 } });
    await renderScreen(<JournalistsListPage />, { path: '/journalists', handlers: [handler] });
    await userEvent.type(await screen.findByLabelText('Rechercher un journaliste par nom'), 'Zoé Témoin');
    await waitFor(() => expect(new URL(urls.at(-1) ?? '').searchParams.get('filter[nom]')).toBe('Zoé Témoin'));
  });

  it('Ctrl K montre les journalistes et les médias, et ouvre la fiche', async () => {
    const { router } = await renderScreen(<GlobalSearch />, {
      landingRoutes: ['/journalists/$journalistId', '/media/$mediaId'],
      handlers: [getJson('/search', { companies: [], contacts: [], tags: [], journalistes: [{ id: 7, first_name: 'Zoé', last_name: 'Témoin', media: 'Radio fictive' }], medias: [{ id: 9, name: 'Écho fictif' }] })],
    });
    await userEvent.click(screen.getByRole('button', { name: 'Recherche globale' }));
    await userEvent.type(screen.getByRole('combobox'), 'fictif');
    expect(await screen.findByText('Écho fictif')).toBeVisible();
    expect(screen.queryByText(/Aucun résultat/)).toBeNull();
    await userEvent.click(screen.getByText('Zoé Témoin'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journalists/7'));
  });
});

describe('F5 — la vraie liste des secteurs', () => {
  const LUS = [
    { code: 'essai_zz', libelle: 'Essai ZZ', actif: true },
    { code: 'btp', libelle: 'Chantiers ZZ', actif: true },
    { code: 'ancien_zz', libelle: 'Ancien ZZ', actif: false },
  ];
  const entreprises = (secteurs: ReturnType<typeof getJson>, adresse = '/companies') =>
    renderScreen(<CompaniesListPage />, {
      path: '/companies',
      url: adresse,
      handlers: [secteurs, getJson('/companies', { data: [], meta: { total: 0, last_page: 1 } }), getJson('/companies/pays', { data: [] }), getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/saved-views', { data: [] })],
    });
  const options = () => within(screen.getByLabelText('Secteur d’activité')).getAllByRole('option').map((o) => o.textContent);

  it('Entreprises propose les secteurs ajoutés et renommés, pas les désactivés', async () => {
    await entreprises(getJson('/secteurs', LUS));
    await waitFor(() => expect(options()).toEqual(['Tous secteurs', 'Essai ZZ', 'Chantiers ZZ']));
  });

  it('un secteur ajouté, ou désactivé depuis, reste choisi quand l’adresse le porte', async () => {
    await entreprises(getJson('/secteurs', LUS), '/companies?sector_main=ancien_zz');
    await waitFor(() => expect(options()).toContain('Ancien ZZ'));
    expect(screen.getByLabelText('Secteur d’activité')).toHaveValue('ancien_zz');
  });

  it('serveur en panne : la liste figée', async () => {
    await entreprises(getStatus('/secteurs', 500));
    await waitFor(() => expect(options()).toEqual(['Tous secteurs', ...SECTEURS.map((s) => s.libelle)]));
  });

  it('segments : l’éditeur propose la vraie liste, le résumé porte le nouveau nom', async () => {
    await renderScreen(<EditeurCriteres valeur={{ ...etatVide(), lignes: [{ id: 'l1', bloc: 'et', champ: 'sector_main', valeur: 'btp' }] }} onChange={() => undefined} />, {
      handlers: [getJson('/secteurs', LUS), postJson('/audiences/preview', { companies: 1, contacts: 1 })],
    });
    expect(await screen.findByRole('option', { name: 'Essai ZZ' })).toBeInTheDocument();
    expect(screen.getByText('Secteur est Chantiers ZZ')).toBeVisible();
    expect(criteresLisibles({ all: [{ field: 'sector_main', op: 'in', value: ['essai_zz', 'sante'] }] }, {}, listeSecteurs(LUS).connus)[0]?.valeur).toBe('Essai ZZ, Santé humaine et vétérinaire');
    expect(secteursAvecChoisis(listeSecteurs(LUS), ['disparu']).at(-1)).toEqual({ code: 'disparu', libelle: 'disparu' });
  });

  it('ajouter un secteur dans les réglages fait relire la liste des filtres', async () => {
    const secteurs = dynamicGet('/secteurs', (appel) => (appel === 1 ? LUS : [...LUS, { code: 'neuf', libelle: 'Neuf', actif: true }]));
    const Filtre = () => <p data-testid="proposes">{useSecteurs().proposes.map((s) => s.libelle).join(' · ')}</p>;
    await renderScreen(<><SecteursPage /><Filtre /></>, { handlers: [secteurs.handler, getJson('/reglages/secteurs', LUS), postJson('/reglages/secteurs', { code: 'neuf', libelle: 'Neuf', actif: true }, 201)] });
    await waitFor(() => expect(screen.getByTestId('proposes')).toHaveTextContent('Essai ZZ · Chantiers ZZ'));
    await userEvent.type(await screen.findByLabelText('Nouveau secteur'), 'Neuf');
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => expect(screen.getByTestId('proposes')).toHaveTextContent('Essai ZZ · Chantiers ZZ · Neuf'));
  });
});
