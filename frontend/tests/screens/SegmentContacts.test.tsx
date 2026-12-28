/** V2-14 — segment de contacts avec choix du canal. Fixtures FICTIVES (dépôt public). */
import { describe, it, expect } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { SegmentContactsCarte, motifCreationInactive, type ApercuSegment } from '@/features/audiences/SegmentContactsCarte';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse } from '../msw/handlers';

const APERCU = (compte: number, canal: ApercuSegment['canal'] = 'email'): { data: ApercuSegment } => ({
  data: { canal, compte, exclus: 2, correspondants: compte + 2, partiel: false, prepare: canal === 'sms', appels_plus_tard: canal === 'appel' },
});

describe('segment de contacts', () => {
  it('« Créer » est inactif avec son motif tant que le compte est inconnu ou nul', () => {
    expect(motifCreationInactive('', null)).toMatch(/nom/);
    expect(motifCreationInactive('Mon segment', null)).toMatch(/aperçu/);
    expect(motifCreationInactive('Mon segment', APERCU(0).data)).toMatch(/vide/);
    expect(motifCreationInactive('Mon segment', APERCU(3).data)).toBeNull();
  });

  it('le canal « appel » affiche le bandeau « appels plus tard » ; l’aperçu donne un nombre et les exclus', async () => {
    await renderScreen(<SegmentContactsCarte />, {
      path: '/audiences/nouvelle',
      handlers: [http.post(apiUrl('/prospects-segments/apercu'), () => HttpResponse.json(APERCU(4, 'appel')))],
    });
    expect(screen.queryByText(/appels viendront plus tard/)).not.toBeInTheDocument();
    await userEvent.click(screen.getByLabelText('Appel (plus tard)'));
    expect(screen.getByText(/appels viendront plus tard/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Créer le segment de contacts' })).toBeDisabled();
    await userEvent.click(screen.getByRole('button', { name: 'Aperçu' }));
    expect(await screen.findByTestId('apercu-segment')).toHaveTextContent('4 contacts joignables');
    expect(screen.getByTestId('apercu-segment')).toHaveTextContent('2 exclus');
  });

  it('un segment à 0 membre ne se crée pas : bouton inactif avec le motif', async () => {
    await renderScreen(<SegmentContactsCarte />, {
      path: '/audiences/nouvelle',
      handlers: [http.post(apiUrl('/prospects-segments/apercu'), () => HttpResponse.json(APERCU(0)))],
    });
    await userEvent.type(screen.getByLabelText('Nom du segment'), 'Vide');
    await userEvent.click(screen.getByRole('button', { name: 'Aperçu' }));
    expect(await screen.findByText(/un segment vide ne se crée pas/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Créer le segment de contacts' })).toBeDisabled();
  });

  it('un critère refusé par le serveur (422) est affiché', async () => {
    await renderScreen(<SegmentContactsCarte />, {
      path: '/audiences/nouvelle',
      handlers: [http.post(apiUrl('/prospects-segments/apercu'), () => HttpResponse.json({ message: 'Critère inconnu.' }, { status: 422 }))],
    });
    await userEvent.click(screen.getByRole('button', { name: 'Aperçu' }));
    expect(await screen.findByRole('alert')).toBeInTheDocument();
  });
});
