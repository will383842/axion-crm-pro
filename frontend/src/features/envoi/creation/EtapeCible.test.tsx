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

  it.each([
    { cas: 'nombre connu', si_ouvert: 1200, texte: /S’il était ouvert : 1\s200 messages de plus\./ },
    { cas: 'un seul', si_ouvert: 1, texte: /S’il était ouvert : 1 message de plus\./ },
    { cas: 'nombre non calculé', si_ouvert: null, texte: /Le nombre s’il était ouvert n’a pas pu être calculé\./ },
  ])('type « entreprises » fermé : rien ne partirait, et le nombre supposé est dit à part ($cas)', async ({ si_ouvert, texte }) => {
    server.use(
      http.post('*/envoi/brouillons/bro-4/cible/estimation', () =>
        HttpResponse.json({
          total: 1300, exclus: 1300, restant: 0, exclusions: { segment_ferme: 1300 }, estimation: true, exclusions_evaluees: true, complet: true,
          type_ferme: { partiraient: 0, si_ouvert },
        }),
      ),
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const saisie = { ...SAISIE_INITIALE, cible: { type: 'etiquette' as const, reference: 'fictive', libelle: 'fictive' } };
    render(
      <QueryClientProvider client={client}>
        <EtapeCible saisie={saisie} modifier={() => {}} cibles={[]} brouillonId="bro-4" suite={() => {}} />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/Type « entreprises » fermé : 0 partirait\./)).toBeVisible();
    expect(screen.getByText(texte)).toBeVisible();
    expect(screen.getByTestId('joignables-estimes')).toHaveTextContent('Joignables : 0');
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
});
