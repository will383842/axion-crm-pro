/**
 * LOT 2 — l'état d'ERREUR de la liste des contacts reste celui d'avant le tableau :
 * un message, jamais « aucun contact » ni un tableau vide. Données fictives.
 */
import type { ReactNode } from 'react';
import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import type * as ApiModule from '@/lib/api';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

vi.mock('@tanstack/react-router', () => ({
  useNavigate: () => () => undefined, useMatch: () => ({ pathname: '/', search: {} }), useRouterState: () => undefined,
  Link: ({ children }: { children: ReactNode }) => <span>{children}</span>,
}));

const get = vi.fn<(url: string) => Promise<{ data: unknown }>>();
vi.mock('@/lib/api', async (importOriginal) => ({
  ...(await importOriginal<typeof ApiModule>()),
  api: { get: (url: string) => get(url) },
}));

const { ContactsHubPage } = await import('@/features/crm-console/ContactsHubPage');
const { CONSOLE_FEATURES_KEY } = await import('@/features/crm-console/useConsoleFeatures');

describe('ContactsHubPage — erreur de la liste', () => {
  it('affiche l’erreur, ni « aucun contact » ni tableau', async () => {
    get.mockImplementation((url: string) =>
      url.includes('/counts')
        ? Promise.resolve({ data: { total: 3, by_relation_type: { client: 0, prospect: 3 }, by_lifecycle_stage: { nouveau: 3 } } })
        : Promise.reject(new Error('panne')),
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    client.setQueryData(CONSOLE_FEATURES_KEY, { console_v2: true, universes: { business: true, vivier: false } });
    render(
      <QueryClientProvider client={client}>
        <ContactsHubPage />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/la liste des fiches/i)).toBeInTheDocument();
    expect(screen.queryByText('Aucun contact dans cette vue')).not.toBeInTheDocument();
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
  });
});
