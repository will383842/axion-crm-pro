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
});

describe('EtapeCible — étiquettes', () => {
  const etiquette = (reference: string, libelle: string, total: number | null, provisoire = false) =>
    ({ type: 'etiquette' as const, reference, libelle, total, joignables: null, provisoire });

  const rendre = (cibles: Parameters<typeof EtapeCible>[0]['cibles'], saisie = SAISIE_INITIALE) =>
    render(
      <QueryClientProvider client={new QueryClient()}>
        <EtapeCible saisie={{ ...saisie, public: 'segment' }} modifier={() => {}} cibles={cibles} brouillonId={null} suite={() => {}} />
      </QueryClientProvider>,
    );

  it('un nombre pas encore connu s’annonce « Calcul en cours », jamais zéro', () => {
    rendre([etiquette('departement-07', 'Département 07', null)]);
    expect(screen.getByText(/Calcul en cours/)).toBeVisible();
    expect(screen.queryByText(/membres? non calculé/)).toBeNull();
  });

  it('un nombre ancien dit qu’il se met à jour, sans parler de segment', () => {
    rendre([etiquette('departement-07', 'Département 07', 12, true)]);
    expect(screen.getByText('Mise à jour du nombre en cours.')).toBeVisible();
    expect(screen.queryByText(/segment n’est pas complet/)).toBeNull();
  });

  it('les étiquettes de collecte vides sont repliées, les autres restent', async () => {
    rendre([
      etiquette('src:scraping-insee', 'Collecte — INSEE — Sirene', 4),
      etiquette('src:scraping-bodacc', 'Collecte — BODACC — annonces légales', 0),
      etiquette('departement-07', 'Département 07', 0),
    ]);
    const repli = screen.getByText('Voir aussi les étiquettes vides (1)').closest('details');
    expect(repli).not.toHaveAttribute('open');
    expect(repli).toHaveTextContent('Annonces légales');
    expect(repli).not.toHaveTextContent('Département 07');
    await userEvent.setup().click(screen.getByText('Voir aussi les étiquettes vides (1)'));
    expect(screen.getByRole('radio', { name: /Annonces légales/ })).toBeVisible();
  });

  it('une étiquette vide déjà choisie reste visible', () => {
    const cible = { type: 'etiquette' as const, reference: 'src:scraping-bodacc', libelle: 'Collecte — Annonces légales' };
    rendre([etiquette(cible.reference, cible.libelle, 0)], { ...SAISIE_INITIALE, cible });
    expect(screen.queryByText(/Voir aussi les étiquettes vides/)).toBeNull();
    expect(screen.getByRole('radio', { name: /Annonces légales/ })).toBeChecked();
  });
});
