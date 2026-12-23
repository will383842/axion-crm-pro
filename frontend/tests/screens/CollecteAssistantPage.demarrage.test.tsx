/**
 * « Créer et lancer » quand la création réussit et que le démarrage échoue : la collecte existe déjà. L'assistant ouvre sa fiche
 * avec le message d'erreur ; il n'en recrée jamais une au clic suivant. Données fictives.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import type * as Api from '@/lib/api';

const { navigate, post, toast } = vi.hoisted(() => ({
  navigate: vi.fn(),
  post: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('@tanstack/react-router', () => ({
  useNavigate: () => navigate,
  Link: ({ children, to }: { children?: ReactNode; to?: string }) => <a href={to}>{children}</a>,
}));
vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof Api>()),
  api: { get: () => Promise.resolve({ data: { cells: [] } }), post },
}));
vi.mock('sonner', () => ({ toast }));

const { CollecteAssistantPage } = await import('@/features/collectes/CollecteAssistantPage');

const FICHE = { to: '/collectes/$collecteId', params: { collecteId: '7' } };
const refus = (message?: string) => Object.assign(new Error('refus'), { response: { status: 503, data: { error: 'mise_en_file_impossible', message } } });

async function creerEtLancer() {
  const utilisateur = userEvent.setup();
  render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><CollecteAssistantPage /></QueryClientProvider>);
  await utilisateur.type(screen.getByPlaceholderText(/Prospection PME Paris IT/i), 'Collecte Exemple');
  await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));
  await utilisateur.click(screen.getByRole('button', { name: /75\s+Paris/ }));
  await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));
  await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));
  await utilisateur.click(screen.getByRole('button', { name: 'Créer et lancer' }));
}
const creations = () => post.mock.calls.filter(([url]) => url === '/collectes').length;

beforeEach(() => { vi.clearAllMocks(); });

describe('assistant de collecte : démarrage en échec après une création réussie', () => {
  it.each([
    ['message du serveur', refus('La file de travail ne répond pas.'), 'La file de travail ne répond pas.'],
    ['réponse sans message', new Error('réseau coupé'), 'état'],
  ])('ouvre la fiche déjà créée et dit l’erreur (%s)', async (_cas, erreur, attendu) => {
    post.mockImplementation((url: string) => (url === '/collectes' ? Promise.resolve({ data: { id: 7 } }) : Promise.reject(erreur)));
    await creerEtLancer();

    await waitFor(() => expect(navigate).toHaveBeenCalledWith(FICHE));
    expect(navigate).toHaveBeenCalledTimes(1);
    expect(creations()).toBe(1);
    expect(toast.success).not.toHaveBeenCalled();
    const dit = JSON.stringify(toast.error.mock.calls);
    expect(toast.error).toHaveBeenCalledTimes(1);
    expect(dit).toContain('Collecte créée, mais pas lancée');
    expect(dit).toContain(attendu);
  });

  it('création refusée : on reste sur l’assistant, sans rien démarrer', async () => {
    post.mockRejectedValue(refus('Nom déjà pris.'));
    await creerEtLancer();

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Nom déjà pris.'));
    expect(navigate).not.toHaveBeenCalled();
    expect(post).toHaveBeenCalledTimes(1);
  });

  it('tout réussit : la fiche s’ouvre avec « Collecte lancée »', async () => {
    post.mockResolvedValue({ data: { id: 7 } });
    await creerEtLancer();

    await waitFor(() => expect(navigate).toHaveBeenCalledWith(FICHE));
    expect(toast.success).toHaveBeenCalledWith('Collecte lancée');
    expect(toast.error).not.toHaveBeenCalled();
  });
});
