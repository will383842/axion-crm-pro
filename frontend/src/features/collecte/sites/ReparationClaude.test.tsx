/** V2-16b — « Réparer avec Claude » : inactif avec motif, en cours, erreur, réussi, validation, alerte, clavier. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { SiteDetailPage } from './SiteDetailPage';
import { renderScreen } from '../../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../../tests/msw/handlers';

const ID = '11111111-1111-4111-8111-111111111111';
const REC = '22222222-2222-4222-8222-222222222222';
const site = { id: ID, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'brouillon', clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00' };
const etat = (o = {}) => ({ disponible: true, motif: null, a_reparer: false, depense_micro: 1250000, plafond_micro: 20000000, proposition: null, ...o });

const monter = (etatCourant: () => unknown, extra: HttpHandler[] = [], permissions = ['companies.view', 'scraping.config', 'scraping.assist']) =>
  renderScreen(<SiteDetailPage />, {
    path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`,
    handlers: [
      ...extra,
      http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions, roles: ['owner'] })),
      http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: site })),
      http.get(apiUrl(`/collecte/sites/${ID}/recette`), () => HttpResponse.json({ data: { id: REC, version: 1, etat: 'brouillon', moteur: 'http', origine: 'ecran', definition: {}, cree_le: '2027-01-01T10:00:00Z' } })),
      http.get(apiUrl(`/collecte/recettes/${REC}/reparation`), () => HttpResponse.json({ data: etatCourant() })),
    ],
  });

async function remplir(u: ReturnType<typeof userEvent.setup>) {
  await u.type(await screen.findByLabelText('Fiche de référence'), 'https://exemple.test/agence/1');
  await u.type(screen.getByLabelText('Fiche actuelle 1'), 'https://exemple.test/agence/2');
  await u.type(screen.getByLabelText('Fiche actuelle 2'), 'https://exemple.test/agence/3');
}

describe('V2-16b — réparer une recette avec Claude', () => {
  it('inactif : le bouton est grisé et dit pourquoi ; la dépense du mois est affichée', async () => {
    await monter(() => etat({ disponible: false, motif: 'plafond de dépense Claude atteint' }));
    expect(await screen.findByText(/plafond de dépense Claude atteint/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Réparer avec Claude' })).toBeDisabled();
    expect(screen.getByText(/Dépense Claude ce mois-ci : 1,25\s\$ sur 20,00\s\$/)).toBeInTheDocument();
  });

  it('sans la permission scraping.assist : grisé avec son motif', async () => {
    await monter(() => etat(), [], ['companies.view', 'scraping.config']);
    expect(await screen.findByText(/Votre rôle ne permet pas d’utiliser Claude/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Réparer avec Claude' })).toBeDisabled();
  });

  it('au clavier : saisir, envoyer par Entrée, en cours puis réussi', async () => {
    let corps: unknown;
    let repondre: () => void = () => {};
    const attente = new Promise<void>((r) => { repondre = r; });
    await monter(() => etat(), [http.post(apiUrl(`/collecte/recettes/${REC}/reparer-avec-claude`), async ({ request }) => {
      corps = await request.json();
      await attente;
      return HttpResponse.json({ data: { version: 2, essai: 'demande' } }, { status: 201 });
    })]);
    const u = userEvent.setup();
    await remplir(u);
    await u.keyboard('{Enter}');
    expect(await screen.findByText(/Réparation en cours/)).toBeInTheDocument();
    repondre();
    expect(await screen.findByText(/Version 2 proposée/)).toBeInTheDocument();
    expect(corps).toEqual({ url_reference: 'https://exemple.test/agence/1', urls_actuelles: ['https://exemple.test/agence/2', 'https://exemple.test/agence/3'] });
  });

  it('erreur : le motif du serveur est affiché', async () => {
    await monter(() => etat(), [http.post(apiUrl(`/collecte/recettes/${REC}/reparer-avec-claude`), () => HttpResponse.json({ message: 'Réparation refusée.', motif: 'page_illisible' }, { status: 422 }))]);
    const u = userEvent.setup();
    await remplir(u);
    await u.click(screen.getByRole('button', { name: 'Réparer avec Claude' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('une page du site n’a pas pu être lue');
  });

  it('proposition : validation impossible sans essai réussi, puis envoyée avec le numéro de version', async () => {
    let essai = 'echec';
    let corps: unknown;
    const vue = await monter(() => etat({ proposition: { version: 2, essai, definition: {}, champs: [] } }), [
      http.post(apiUrl(`/collecte/recettes/${REC}/valider-reparation`), async ({ request }) => { corps = await request.json(); return HttpResponse.json({ data: { version: 3 } }, { status: 201 }); }),
    ]);
    expect(await screen.findByRole('button', { name: 'Valider la version 2' })).toBeDisabled();
    essai = 'reussi';
    await vue.queryClient.invalidateQueries({ queryKey: ['collecte-reparation', REC] });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Valider la version 2' })).toBeEnabled());
    await userEvent.setup().click(screen.getByRole('button', { name: 'Valider la version 2' }));
    await waitFor(() => expect(corps).toEqual({ version: 2 }));
  });

  it('avant de valider : les champs à 0 % et en baisse sont affichés et signalés', async () => {
    const champs = [
      { champ: 'nom', taux: 1, reference: 1, alerte: null },
      { champ: 'telephone', taux: 0, reference: 0.9, alerte: 'vide' },
      { champ: 'ville', taux: 0.4, reference: 0.8, alerte: 'baisse' },
    ];
    await monter(() => etat({ proposition: { version: 2, essai: 'reussi', definition: {}, champs } }));
    const lignes = within(await screen.findByRole('list', { name: 'Champs remplis à l’essai' })).getAllByRole('listitem').map((l) => l.textContent);
    expect(lignes).toEqual(['nom : 100 % (référence 100 %)', 'telephone : 0 % (référence 90 %) · aucune fiche remplie', 'ville : 40 % (référence 80 %) · en baisse']);
    expect(screen.getByRole('alert')).toHaveTextContent('À vérifier avant de valider : telephone, ville.');
  });

  it('alerte « recette à réparer » : son bouton ramène à la réparation depuis un autre onglet', async () => {
    await monter(() => etat({ a_reparer: true }), [http.get(apiUrl(`/collecte/sites/${ID}/passages`), () => HttpResponse.json({ data: [] }))]);
    const u = userEvent.setup();
    expect(await screen.findByRole('alert')).toHaveTextContent('Recette à réparer');
    await u.click(screen.getByRole('tab', { name: 'Passages' }));
    await u.click(screen.getByRole('button', { name: 'Voir la réparation avec Claude' }));
    expect(await screen.findByLabelText('Fiche de référence')).toHaveFocus();
  });
});
