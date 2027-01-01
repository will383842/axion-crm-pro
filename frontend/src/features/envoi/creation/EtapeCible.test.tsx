/** Étape 1 — les retraits d'office portent un libellé lisible. */
import { describe, expect, it } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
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

describe('EtapeCible — recherche', () => {
  const etiquette = (reference: string, libelle: string, total: number) => ({ type: 'etiquette' as const, reference, libelle, total, joignables: null });
  const segment = (reference: string, libelle: string) => ({ type: 'audience' as const, reference, libelle, total: 3, joignables: null });
  const choisie = { type: 'etiquette' as const, reference: 'aa-premiere', libelle: 'Première' };

  const rendre = (cibles: Parameters<typeof EtapeCible>[0]['cibles'], saisie = SAISIE_INITIALE) =>
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <EtapeCible saisie={{ ...saisie, public: 'segment' }} modifier={() => {}} cibles={cibles} brouillonId={null} suite={() => {}} />
      </QueryClientProvider>,
    );

  /** Le faux serveur note chaque demande et répond selon `q`. */
  const repondre = (selon: (q: string | null) => unknown[]) => {
    const demandes: URLSearchParams[] = [];
    server.use(
      http.get('*/envoi/creation/cibles', ({ request }) => {
        const p = new URL(request.url).searchParams;
        demandes.push(p);
        return HttpResponse.json({ data: selon(p.get('q')) });
      }),
    );
    return demandes;
  };

  it('la recherche est faite par le serveur, et l’étiquette choisie reste visible', async () => {
    const demandes = repondre(() => [etiquette(choisie.reference, choisie.libelle, 2), etiquette('departement-07', 'Département 07', 9)]);
    rendre([etiquette(choisie.reference, choisie.libelle, 2)], { ...SAISIE_INITIALE, cible: choisie });
    await userEvent.setup().type(screen.getByRole('searchbox', { name: 'Chercher une étiquette' }), 'depart');
    expect(await screen.findByRole('radio', { name: /Département 07/ })).toBeVisible();
    expect(screen.getByRole('radio', { name: /Première/ })).toBeChecked();
    const derniere = demandes.at(-1);
    expect([derniere?.get('q'), derniere?.get('type'), derniere?.get('etiquette')]).toEqual(['depart', 'etiquette', 'aa-premiere']);
  });

  it('sans résultat, l’écran le dit et garde le choix ; les vides trouvées ne sont pas repliées', async () => {
    repondre((q) => (q === 'annonces' ? [etiquette('src:scraping-bodacc', 'Collecte — BODACC', 0)] : []));
    rendre([etiquette(choisie.reference, choisie.libelle, 2)], { ...SAISIE_INITIALE, cible: choisie });
    const champ = screen.getByRole('searchbox', { name: 'Chercher une étiquette' });
    const u = userEvent.setup();
    await u.type(champ, 'zzz');
    expect(await screen.findByText('Aucune étiquette ne correspond à votre recherche.')).toBeVisible();
    expect(screen.getByRole('radio', { name: /Première/ })).toBeChecked();
    await u.clear(champ);
    await u.type(champ, 'annonces');
    expect(await screen.findByRole('radio', { name: /Annonces légales/ })).toBeVisible();
    expect(screen.queryByText(/Voir aussi les étiquettes vides/)).toBeNull();
  });

  it('une étiquette choisie hors de la première liste est redemandée au serveur', async () => {
    const demandes = repondre(() => [etiquette('departement-07', 'Département 07', 9)]);
    const cible = { type: 'etiquette' as const, reference: 'departement-07', libelle: 'Département 07' };
    rendre([etiquette(choisie.reference, choisie.libelle, 2)], { ...SAISIE_INITIALE, cible });
    expect(await screen.findByRole('radio', { name: /Département 07/ })).toBeChecked();
    expect(demandes[0]?.get('etiquette')).toBe('departement-07');
  });

  it('une recherche qui ne trouve que l’étiquette choisie ne dit pas « aucune ne correspond »', async () => {
    const demandes = repondre(() => [etiquette('departement-07', 'Département 07', 9)]);
    const cible = { type: 'etiquette' as const, reference: 'departement-07', libelle: 'Département 07' };
    rendre([etiquette(cible.reference, cible.libelle, 9)], { ...SAISIE_INITIALE, cible });
    await userEvent.setup().type(screen.getByRole('searchbox', { name: 'Chercher une étiquette' }), 'DEPARTEMENT');
    await waitFor(() => { expect(demandes.at(-1)?.get('q')).toBe('DEPARTEMENT'); });
    await waitFor(() => { expect(screen.queryByText('Recherche en cours…')).toBeNull(); });
    expect(screen.queryByText('Aucune étiquette ne correspond à votre recherche.')).toBeNull();
  });

  it('les segments ont la même recherche', async () => {
    const demandes = repondre(() => [segment('12', 'Écoles fictives')]);
    rendre([segment('1', 'Premier segment')]);
    await userEvent.setup().type(screen.getByRole('searchbox', { name: 'Chercher un segment' }), 'ecoles');
    expect(await screen.findByRole('radio', { name: /Écoles fictives/ })).toBeVisible();
    expect(demandes.at(-1)?.get('type')).toBe('audience');
  });
});
