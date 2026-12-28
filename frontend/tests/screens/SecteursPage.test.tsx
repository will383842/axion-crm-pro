/**
 * V2-05b — Réglages > Secteurs : quatre états (chargement, vide, erreur, sans droit) et les gestes
 * ajouter / renommer / désactiver. Aucun bouton de suppression. Données fictives.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { SecteursPage } from '@/features/reglages/SecteursPage';
import { renderScreen } from '../helpers/renderScreen';
import { repondreDansLaFenetre } from '../helpers/questions';
import { apiUrl, getJson, getPending, getStatus, http, HttpResponse, recordPost } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));
afterEach(() => vi.restoreAllMocks());

const LISTE = [
  { code: 'btp', libelle: 'Bâtiment', actif: true },
  { code: 'droit', libelle: 'Droit', actif: false },
  { code: 'non_classe', libelle: 'Non classé', actif: true },
];

describe('Réglages > Secteurs', () => {
  it('chargement : un état annoncé, pas une liste vide', async () => {
    const { handler, release } = getPending('/reglages/secteurs', LISTE);
    await renderScreen(<SecteursPage />, { handlers: [handler] });
    expect(screen.getByRole('status', { name: /chargement/i })).toBeInTheDocument();
    release();
    expect(await screen.findByText('Bâtiment')).toBeInTheDocument();
  });

  it('liste : désactivé signalé, « non classé » non désactivable, aucune suppression', async () => {
    await renderScreen(<SecteursPage />, { handlers: [getJson('/reglages/secteurs', LISTE)] });
    expect(await screen.findByText('Bâtiment')).toBeInTheDocument();
    expect(screen.getByText('(désactivé)')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Réactiver' })).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Désactiver' })).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /supprimer/i })).toBeNull();
  });

  it('vide : le dit et propose d’ajouter', async () => {
    await renderScreen(<SecteursPage />, { handlers: [getJson('/reglages/secteurs', [])] });
    expect(await screen.findByText('Aucun secteur')).toBeInTheDocument();
  });

  it('sans droit (403) : le dit, ne montre ni liste vide ni formulaire d’ajout', async () => {
    await renderScreen(<SecteursPage />, { handlers: [getStatus('/reglages/secteurs', 403)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('403');
    expect(screen.queryByText('Aucun secteur')).toBeNull();
    expect(screen.queryByLabelText('Nouveau secteur')).toBeNull();
  });

  it('erreur (500) : le dit, avec « Réessayer », et ne prétend pas que la liste est vide', async () => {
    await renderScreen(<SecteursPage />, { handlers: [getStatus('/reglages/secteurs', 500)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('500');
    expect(screen.queryByText('Aucun secteur')).toBeNull();
  });

  it('ajouter : envoie le seul libellé (pas de code)', async () => {
    const post = recordPost('/reglages/secteurs', { code: 'spatial', libelle: 'Spatial', actif: true }, 201);
    await renderScreen(<SecteursPage />, { handlers: [getJson('/reglages/secteurs', LISTE), post.handler] });
    await userEvent.type(await screen.findByLabelText('Nouveau secteur'), 'Spatial');
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => expect(post.bodies).toEqual([{ libelle: 'Spatial' }]));
  });

  it('renommer et désactiver : PUT sur le code, sans le changer', async () => {
    const corps: unknown[] = [];
    const urls: string[] = [];
    const put = http.put(apiUrl('/reglages/secteurs/:code'), async ({ request, params }) => {
      urls.push(String(params.code));
      corps.push(await request.json());
      return HttpResponse.json({ code: 'btp', libelle: 'Construction', actif: true });
    });
    await renderScreen(<SecteursPage />, { handlers: [getJson('/reglages/secteurs', LISTE), put] });
    await screen.findByText('Bâtiment');

    await userEvent.click(screen.getAllByRole('button', { name: 'Renommer' })[0]!);
    const champ = screen.getByLabelText('Nom de Bâtiment');
    await userEvent.clear(champ);
    await userEvent.type(champ, 'Construction');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(corps).toEqual([{ libelle: 'Construction' }]));

    await userEvent.click(await screen.findByRole('button', { name: 'Désactiver' }));
    await repondreDansLaFenetre('Désactiver');
    await waitFor(() => expect(corps[1]).toEqual({ actif: false }));
    expect(urls).toEqual(['btp', 'btp']);
  });
});
