/** V4-18 — collectes GitHub : propriétaire seul, boutons gris avec explication, confirmation avant tout envoi. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import type { CollectesGithubReponse } from '@/features/collecte-github/types';

const etat: { roles: string[]; reponse: CollectesGithubReponse } = { roles: [], reponse: { disponible: true, motif: null, explication: null, data: [] } };
const get = vi.fn((url: string) => Promise.resolve({ data: url === '/auth/me' ? { roles: etat.roles } : etat.reponse }));
const post = vi.fn(() => Promise.resolve({ data: {} }));
vi.mock('@/lib/api', async (importer) => ({ ...(await importer<object>()), api: { get: (u: string) => get(u), post: (...a: unknown[]) => post(...(a as [])) } }));

const { CollectesGithub } = await import('@/features/collecte-github/CollectesGithub');

const fiche = {
  cle: 'prospection-find-websites', libelle: 'Collecte de test', description: 'Test.', duree_max_minutes: 180, cout_estime: null, erreur: null, runs: [],
  parametres: { department: { type: 'departement' as const, libelle: 'Département', defaut: null }, limit: { type: 'entier' as const, libelle: 'Limite', defaut: '0' } },
};

const afficher = (client = new QueryClient()) =>
  render(
    <QueryClientProvider client={client}>
      <CollectesGithub />
    </QueryClientProvider>,
  );

describe('Collectes GitHub', () => {
  beforeEach(() => {
    get.mockClear();
    post.mockClear();
    etat.roles = ['owner'];
    etat.reponse = { disponible: true, motif: null, explication: null, data: [fiche] };
  });

  it('non-propriétaire : rien n’est affiché ni demandé', async () => {
    etat.roles = ['admin'];
    afficher();
    await waitFor(() => expect(get).toHaveBeenCalledWith('/auth/me'));
    expect(screen.queryByTestId('collectes-github')).toBeNull();
    expect(get).not.toHaveBeenCalledWith('/collecte/github');
  });

  it('jeton absent : bouton gris et explication, sans alerte d’erreur', async () => {
    etat.reponse = { disponible: false, motif: 'jeton_absent', explication: 'Aucun jeton sur le serveur.', data: [fiche] };
    afficher();
    expect(await screen.findByText('Aucun jeton sur le serveur.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Lancer : Collecte de test' })).toBeDisabled();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('run en cours : bouton gris', async () => {
    etat.reponse.data = [{ ...fiche, runs: [{ statut: 'in_progress', conclusion: null, cree_le: null, branche: 'main' }] }];
    afficher();
    expect(await screen.findByRole('button', { name: 'Lancer : Collecte de test' })).toBeDisabled();
  });

  it('rien ne part avant la confirmation ; un champ obligatoire non saisi n’est pas envoyé', async () => {
    afficher();
    fireEvent.click(await screen.findByRole('button', { name: 'Lancer : Collecte de test' }));
    expect(post).not.toHaveBeenCalled();
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Confirmer le lancement' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/collecte/github/prospection-find-websites/lancer', { parametres: { limit: '0' } }));
    expect(post).toHaveBeenCalledTimes(1);
  });

  it('un champ vidé est envoyé vide (le serveur le refuse), jamais remplacé par « tout »', async () => {
    afficher();
    fireEvent.change(await screen.findByLabelText('Limite'), { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: 'Lancer : Collecte de test' }));
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Confirmer le lancement' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/collecte/github/prospection-find-websites/lancer', { parametres: { limit: '' } }));
  });

  it('propriétaire d’un autre espace : la vraie raison, pas « il vous manque un rôle »', async () => {
    get.mockImplementation((url: string) =>
      url === '/auth/me'
        ? Promise.resolve({ data: { roles: ['owner'] } })
        : Promise.reject(Object.assign(new Error('403'), { isAxiosError: true, response: { status: 403, data: { message: 'Réservé à l’espace de prospection.' } } })),
    );
    afficher(new QueryClient({ defaultOptions: { queries: { retry: false } } })); // l'application ne réessaie jamais un 403
    expect(await screen.findByText(/Réservé à l’espace de prospection\./)).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Actualiser les états' })).toBeNull();
  });
});
