/**
 * RECETTE V1-V2 — une vue vide dit POURQUOI elle l'est et comment en sortir ; une puce choisie s'annonce.
 *  - Contacts : « Contacts actifs » est la vue par défaut ; une base fraîchement collectée y paraît vide.
 *  - Journalistes : les lignes « à vérifier » sont écartées par défaut, sans que la liste vide le dise ;
 *    à 360 px, le champ de recherche tombait à 44 px de large, écrasé par la liste déroulante.
 *  - Segments : les puces choisies n'étaient dites que par leur couleur.
 * Fixtures FICTIVES.
 */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { JournalistsListPage } from '@/features/media/JournalistsListPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const VIDE = { data: [], meta: { per_page: 50, next_cursor: null, prev_cursor: null, has_more: false } };
const FICHE = {
  id: 3, siren: '900000003', denomination: 'Société fictive', relation_type: 'prospect', lifecycle_stage: 'nouveau', legal_basis: null, city_name: null,
  department_code: '69', size_category: 'tpe', email_generic: null, updated_at: '2026-12-01T00:00:00Z', tags: [], contacts: [],
};

describe('Contacts — vue vide', () => {
  const ouvrir = () =>
    renderScreen(<ContactsHubPage />, {
      path: '/console/contacts',
      consoleFeatures: 'open',
      handlers: [
        getJson('/crm/contacts-hub/counts', { total: 1, by_relation_type: { prospect: 1 }, by_lifecycle_stage: { nouveau: 1 } }),
        http.get(apiUrl('/crm/contacts-hub'), ({ request }) => {
          const p = new URL(request.url).searchParams;
          return HttpResponse.json(p.get('temperature') === 'tous' && !p.has('q') ? { ...VIDE, data: [FICHE] } : VIDE);
        }),
      ],
    });

  it('« Contacts actifs » vide : dit ce que la vue montre, et mène à toute la base', async () => {
    const user = userEvent.setup();
    await ouvrir();
    expect(await screen.findByText(/fiches collectées.*n’apparaissent pas/)).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Voir toute la base' }));
    expect(await screen.findByText('Société fictive')).toBeVisible();
  });

  it('une recherche sans résultat propose d’effacer les filtres', async () => {
    const user = userEvent.setup();
    await ouvrir();
    await user.type(await screen.findByLabelText(/Rechercher une entreprise/), 'zzz');
    await user.click(await screen.findByRole('button', { name: 'Effacer les filtres' }));
    expect(screen.getByLabelText(/Rechercher une entreprise/)).toHaveValue('');
  });
});

describe('Journalistes — vue vide', () => {
  const ouvrir = (ecartees: number, attente: Promise<void> = Promise.resolve()) =>
    renderScreen(<JournalistsListPage />, {
      path: '/journalists',
      landingRoutes: ['/journalists/$journalistId'],
      handlers: [
        http.get(apiUrl('/journalists'), async ({ request }) => {
          const aVerifier = new URL(request.url).searchParams.get('filter[personne_reelle]') === 'false';
          if (aVerifier) await attente;
          const data = aVerifier ? [{ id: 9, first_name: null, last_name: 'Émission fictive', role: null, beat: null, email: null, phone: null, opt_out: false, media: null }] : [];
          return HttpResponse.json({ data, meta: { total: data.length, last_page: 1, stats: { total: data.length, avec_email: 0, opt_out: 0, ecartees } } });
        }),
      ],
    });

  it('des lignes à vérifier existent : la liste vide le dit et les ouvre', async () => {
    const user = userEvent.setup();
    await ouvrir(3);
    expect(await screen.findByText(/3 ligne\(s\) à vérifier ne sont pas montrées/)).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Voir les lignes à vérifier' }));
    expect(await screen.findByText('Émission fictive')).toBeVisible();
  });

  it('réponse lente après le clic : dit le chargement, jamais « Aucun journaliste »', async () => {
    const user = userEvent.setup();
    let repondre = () => {};
    await ouvrir(3, new Promise<void>((r) => { repondre = r; }));
    await user.click(await screen.findByRole('button', { name: 'Voir les lignes à vérifier' }));
    expect(await screen.findByText('Chargement…')).toBeVisible();
    expect(screen.queryByText('Aucun journaliste')).toBeNull();
    repondre();
    expect(await screen.findByText('Émission fictive')).toBeVisible();
  });

  it('une recherche sans résultat parle de la recherche, pas des lignes à vérifier', async () => {
    const user = userEvent.setup();
    await ouvrir(3);
    await user.type(await screen.findByLabelText('Rechercher un journaliste par nom'), 'zzz');
    expect(await screen.findByText('Aucun journaliste ne porte ce nom.')).toBeVisible();
    expect(screen.queryByText(/ne sont pas montrées/)).toBeNull();
  });

  it('aucune ligne écartée : aucun bouton trompeur', async () => {
    await ouvrir(0);
    expect(await screen.findByText('Aucun journaliste')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Voir les lignes à vérifier' })).toBeNull();
  });
});

describe('Segment sans membre', () => {
  const ouvrir = (refreshed_at: string | null) =>
    renderScreen(<AudienceDetailPage />, {
      path: '/audiences/$audienceId',
      url: '/audiences/4',
      landingRoutes: ['/audiences'],
      handlers: [
        getJson('/audiences/4', { data: { id: 4, name: 'Segment fictif', description: null, criteria: { all: [] }, is_active: true, auto_refresh: true, member_count: 0, refreshed_at, created_at: '2026-12-01T00:00:00Z' } }),
        getJson('/audiences/4/members', { data: [], meta: { total: 0 } }),
      ],
    });

  it('déjà calculé : aucune fiche ne correspond, recalculer n’y changerait rien', async () => {
    await ouvrir('2026-12-20T04:00:00Z');
    expect(await screen.findByText(/aucune fiche ne correspond aux critères/)).toBeVisible();
    expect(screen.queryByText(/pour calculer la liste/)).toBeNull();
  });

  it('jamais calculé : invite à calculer', async () => {
    await ouvrir(null);
    expect(await screen.findByText(/pour calculer la liste/)).toBeVisible();
  });
});

describe('Constructeur de segment — puces', () => {
  it('chaque groupe est nommé, chaque puce dit si elle est choisie', async () => {
    const user = userEvent.setup();
    await renderScreen(<AudienceBuilderPage />, { path: '/audiences/new', landingRoutes: ['/audiences'] });

    const groupe = await screen.findByRole('group', { name: 'Départements' });
    // La première puce portait le nom du groupe entier (elle était dans un <label>).
    const paris = within(groupe).getByRole('button', { name: '75 Paris' });
    expect(paris).toHaveAttribute('aria-pressed', 'false');
    await user.click(paris);
    expect(within(groupe).getByRole('button', { name: '75 Paris' })).toHaveAttribute('aria-pressed', 'true');
  });
});
