/**
 * « Créer > Nouveau contact » depuis la liste Contacts elle-même : la page est déjà montée,
 * seule son adresse change (`?ajouter=1`). Le formulaire doit s’ouvrir quand même.
 */
import type { ReactNode } from 'react';
import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

let adresse = '';
vi.mock('@tanstack/react-router', () => ({
  useNavigate: () => () => undefined, useMatch: () => ({ pathname: '/', search: {} }),
  useRouterState: (o?: { select?: (s: { location: { searchStr: string; state: object } }) => unknown }) => o?.select?.({ location: { searchStr: adresse, state: {} } }),
  Link: ({ children }: { children: ReactNode }) => <span>{children}</span>,
}));
vi.mock('@/lib/api', () => ({ api: { get: () => new Promise(() => {}), post: () => new Promise(() => {}) } }));
vi.mock('@/features/contacts/ajout-rapide/AjoutRapideContact', () => ({
  AjoutRapideContact: ({ open }: { open: boolean }) => (open ? <div role="dialog" aria-label="Ajouter un contact" /> : null),
}));

const { ContactsHubPage } = await import('@/features/crm-console/ContactsHubPage');
const { CONSOLE_FEATURES_KEY } = await import('@/features/crm-console/useConsoleFeatures');

describe('liste Contacts — Créer > Nouveau contact', () => {
  it('ouvre le formulaire quand on y est déjà', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    client.setQueryData(CONSOLE_FEATURES_KEY, { console_v2: true, universes: { business: true, vivier: false } });
    client.setQueryData(['crm', 'contacts-hub', 'counts'], { total: 0, by_relation_type: {}, by_lifecycle_stage: {}, gestes_fiches: true });
    const page = () => (
      <QueryClientProvider client={client}>
        <ContactsHubPage />
      </QueryClientProvider>
    );
    const { rerender } = render(page());
    expect(screen.queryByRole('dialog', { name: 'Ajouter un contact' })).toBeNull();

    adresse = '?ajouter=1';
    window.location.assign(`/console/contacts${adresse}`);
    rerender(page());
    expect(await screen.findByRole('dialog', { name: 'Ajouter un contact' })).toBeInTheDocument();
  });
});
