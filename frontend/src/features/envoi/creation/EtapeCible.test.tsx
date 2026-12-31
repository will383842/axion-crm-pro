/** Étape 1 — les retraits d'office portent un libellé lisible. */
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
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
    await userEvent.setup().click(await screen.findByText(/Adresse non vérifiée :/));
    expect(screen.getByText('Adresse ou site non vérifié (2)')).toBeVisible();
    expect(screen.queryByText(/autres raisons/)).toBeNull();
  });

  it('les apporteurs écartés ont leur libellé', async () => {
    server.use(
      http.post('*/envoi/brouillons/bro-2/cible/estimation', () =>
        HttpResponse.json({ total: 5, exclus: 1, restant: 4, exclusions: { adresse_hors_prospection: 1 }, estimation: true, exclusions_evaluees: true, complet: true }),
      ),
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const saisie = { ...SAISIE_INITIALE, cible: { type: 'etiquette' as const, reference: 'fictive', libelle: 'fictive' } };
    render(
      <QueryClientProvider client={client}>
        <EtapeCible saisie={saisie} modifier={() => {}} cibles={[]} brouillonId="bro-2" suite={() => {}} />
      </QueryClientProvider>,
    );
    await userEvent.setup().click(await screen.findByText(/Cliente ou protégée \(presse comprise\) :/));
    expect(screen.getByText('apporteurs du réseau, jamais démarchés (1)')).toBeVisible();
    expect(screen.queryByText(/autres raisons/)).toBeNull();
  });

  it('les messages à l’adresse générale montrent le plafond et le pied tel qu’il partira', async () => {
    server.use(
      http.post('*/envoi/brouillons/bro-3/cible/estimation', () =>
        HttpResponse.json({
          total: 9, exclus: 1, restant: 8, exclusions: { personne_joignable: 1 }, estimation: true, exclusions_evaluees: true, complet: true,
          adresse_generale: { retenues: 8, par_jour: 3, pieds: ['Expéditeur Fictif\nNous écrivons à l’adresse générale de votre entreprise.'], pied_manquant: false },
        }),
      ),
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const saisie = { ...SAISIE_INITIALE, cible: { type: 'etiquette' as const, reference: 'fictive', libelle: 'fictive' } };
    render(
      <QueryClientProvider client={client}>
        <EtapeCible saisie={saisie} modifier={() => {}} cibles={[]} brouillonId="bro-3" suite={() => {}} />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/3 par jour : les suivants partiront les jours d’après\./)).toBeVisible();
    expect(screen.getByText(/Nous écrivons à l’adresse générale de votre entreprise\./)).toBeInTheDocument();
    expect(screen.getByText(/« Se désinscrire » s’ajoute à la fin/)).toBeInTheDocument();
    await userEvent.setup().click(screen.getByText(/Pas d’adresse utilisable :/));
    expect(screen.getByText('une personne peut être jointe : pas de message à l’adresse générale (1)')).toBeVisible();
  });

  const afficher = (id: string, corps: Record<string, unknown>) => {
    server.use(http.post(`*/envoi/brouillons/${id}/cible/estimation`, () => HttpResponse.json({ total: 20, exclus: 12, restant: 8, exclusions: { information_a_donner: 12 }, estimation: true, exclusions_evaluees: true, complet: true, ...corps })));
    const saisie = { ...SAISIE_INITIALE, cible: { type: 'etiquette' as const, reference: 'fictive', libelle: 'fictive' } };
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <EtapeCible saisie={saisie} modifier={() => {}} cibles={[]} brouillonId={id} suite={() => {}} />
      </QueryClientProvider>,
    );
  };

  it('dit combien de personnes sont à informer d’abord, et ce qui leur arrive', async () => {
    afficher('bro-4', { a_informer: { ecartees: 12, attendront: 1 } });
    expect(await screen.findByText('13 personnes à informer d’abord (15 jours)')).toBeVisible();
    expect(screen.getByText(/^12 ne sont pas inscrites à cette campagne/)).toBeVisible();
    expect(screen.getByText('1 est inscrite : son message attendra la fin de ces 15 jours.')).toBeVisible();
  });

  it('cible lue en partie : « Au moins » ; personne à informer : rien ne s’affiche', async () => {
    afficher('bro-5', { complet: false, a_informer: { ecartees: 1, attendront: 0 } });
    expect(await screen.findByText('Au moins 1 personne à informer d’abord (15 jours)')).toBeVisible();
    afficher('bro-6', { exclusions: {}, a_informer: { ecartees: 0, attendront: 0 } });
    await screen.findAllByTestId('joignables-estimes');
    expect(screen.getAllByText(/à informer d’abord/)).toHaveLength(1);
  });
});
