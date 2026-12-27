/** Étape 1 — les retraits d'office portent un libellé lisible. */
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { http, HttpResponse } from 'msw';
import { server } from '../../../../tests/msw/server';
import { EtapeCible } from './EtapeCible';
import { SAISIE_INITIALE } from './saisie';

describe('EtapeCible — adresses écartées au choix', () => {
  it('le compte des sites non vérifiés est affiché avec son libellé', async () => {
    server.use(
      http.post('*/envoi/brouillons/bro-1/cible/estimation', () =>
        HttpResponse.json({ total: 5, exclus: 2, restant: 3, exclusions: { site_non_verifie: 2 }, estimation: true, exclusions_evaluees: true, complet: true }),
      ),
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const saisie = { ...SAISIE_INITIALE, cible: { type: 'etiquette' as const, reference: 'fictive', libelle: 'fictive' } };
    render(
      <QueryClientProvider client={client}>
        <EtapeCible saisie={saisie} modifier={() => {}} cibles={[]} brouillonId="bro-1" suite={() => {}} />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/Adresse ou site non vérifié \(2\)/)).toBeVisible();
    expect(screen.queryByText(/autres raisons/)).toBeNull();
  });
});
