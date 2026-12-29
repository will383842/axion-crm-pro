/** Filtres ajoutés : périodicité et région des médias, étape des candidats, adresse et opposition des journalistes. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CandidatesPage } from '@/features/crm-console/CandidatesPage';
import { JournalistsListPage } from '@/features/media/JournalistsListPage';
import { MediaListPage } from '@/features/media/MediaListPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const demandes: string[] = [];
const noter = (chemin: string, corps: object) => http.get(apiUrl(chemin), ({ request }) => {
  demandes.push(decodeURIComponent(new URL(request.url).search));
  return HttpResponse.json(corps);
});
const derniere = () => demandes.at(-1) ?? '';

describe('filtres', () => {
  it('médias : toutes les périodicités, et la région', async () => {
    demandes.length = 0;
    await renderScreen(<MediaListPage />, { path: '/media', handlers: [noter('/media', { data: [], meta: { total: 0, last_page: 1 } }), getJson('/media/stats', { total: 0, avec_site_fiable: 0, avec_email: 0, top_type: null })] });
    const periodicite = await screen.findByLabelText('Périodicité');
    for (const mot of ['Bimestriel', 'Semestriel', 'Annuel', 'Autre']) expect(periodicite).toHaveTextContent(mot);
    await userEvent.selectOptions(screen.getByLabelText('Région'), '53');
    await waitFor(() => expect(derniere()).toContain('filter[region_code]=53'));
  });

  it('journalistes : avec adresse, opposés', async () => {
    demandes.length = 0;
    await renderScreen(<JournalistsListPage />, { path: '/journalists', handlers: [noter('/journalists', { data: [], meta: { total: 0, last_page: 1 } })] });
    await userEvent.selectOptions(await screen.findByLabelText('Adresse e-mail connue'), 'true');
    await waitFor(() => expect(derniere()).toContain('filter[has_email]=true'));
    await userEvent.selectOptions(screen.getByLabelText('Opposition'), 'true');
    await waitFor(() => expect(derniere()).toContain('filter[opt_out]=true'));
    expect(screen.getByText('L’export suit aussi les filtres « adresse » et « opposition ».')).toBeInTheDocument();
    expect(screen.getByText('Une personne opposée n’est jamais exportée : ce fichier serait vide.')).toBeInTheDocument();
  });

  it('candidats : par étape', async () => {
    demandes.length = 0;
    await renderScreen(<CandidatesPage />, {
      path: '/console/candidates',
      handlers: [getJson('/config/features', { console_v2: true, universes: { business: true, vivier: true } }), getJson('/crm/candidates/counts', { total: 0, by_relation_type: {}, by_lifecycle_stage: {} }), noter('/crm/candidates', { data: [], meta: { per_page: 50, next_cursor: null, prev_cursor: null, has_more: false } })],
    });
    await userEvent.selectOptions(await screen.findByLabelText('Étape'), 'entretien');
    await waitFor(() => expect(derniere()).toContain('lifecycle_stage=entretien'));
  });
});
