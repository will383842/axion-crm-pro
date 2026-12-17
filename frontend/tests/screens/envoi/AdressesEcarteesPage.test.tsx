import { describe, it, expect } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { AdressesEcarteesPage } from '@/features/envoi/conformite/AdressesEcarteesPage';
import { renderScreen } from '../../helpers/renderScreen';

const ligne = (id: number, motif: string, extra: object = {}) => ({
  id: `${id}:${motif}`, contact_id: id, company_id: 100 + id, entreprise: `Société fictive ${id}`, adresse: null,
  adresse_masquee: `c***${id}@societe.example.test`, motif, survenue_le: '2026-12-10T09:00:00+01:00', ...extra,
});
const resume = { rebond_definitif: 1, plainte: 1, stop: 1, opposition: 1 };
const reponse = (data: unknown[], r = resume) => ({ data, meta: { page: 1, par_page: 25, total: data.length, pages: 1 }, resume: r });
const monter = (h: ReturnType<typeof http.get>[]) => renderScreen(<AdressesEcarteesPage />, { path: '/envoi/desinscriptions/ecartees', handlers: h });

describe('AdressesEcarteesPage — adresses écartées (lecture seule)', () => {
  it('montre chaque motif en français, le lien vers la fiche et aucun bouton d’écriture', async () => {
    await monter([http.get('*/api/v1/envoi/adresses-ecartees', () => HttpResponse.json(reponse([
      ligne(1, 'rebond_definitif'), ligne(2, 'plainte'), ligne(3, 'stop'), ligne(4, 'opposition'),
    ])))]);
    const tableau = await screen.findByRole('table');
    for (const m of ['Rebond définitif', 'Plainte', 'STOP', 'Opposition']) expect(within(tableau).getAllByText(m).length).toBeGreaterThan(0);
    const lien = within(tableau).getAllByRole('link', { name: /fiche/i })[0]!;
    expect(lien.getAttribute('href')).toContain('/companies/101');
    expect(screen.queryByRole('button', { name: /supprimer|retirer|réactiver|effacer|lever/i })).toBeNull();
    expect(screen.getByText(/rien n’est supprimé/i)).toBeVisible();
  });

  it('filtrer par motif relance la lecture avec ce motif', async () => {
    const vus: string[] = [];
    await monter([http.get('*/api/v1/envoi/adresses-ecartees', ({ request }) => {
      vus.push(new URL(request.url).searchParams.get('motif') ?? '');
      return HttpResponse.json(reponse([ligne(2, 'plainte')]));
    })]);
    await screen.findByRole('table');
    await userEvent.selectOptions(screen.getByLabelText('Motif'), 'plainte');
    await screen.findByRole('table');
    expect(vus).toContain('plainte');
  });

  it('état vide et état de panne distincts', async () => {
    const { unmount } = await monter([http.get('*/api/v1/envoi/adresses-ecartees', () => HttpResponse.json(reponse([])))]);
    expect(await screen.findByText(/aucune adresse écartée/i)).toBeVisible();
    unmount();
    await monter([http.get('*/api/v1/envoi/adresses-ecartees', () => HttpResponse.json({}, { status: 500 }))]);
    expect(await screen.findByRole('alert')).toBeVisible();
  });
});
