/**
 * D28-012 — LE PLAN DE TITRES ET LES REPÈRES DE RÉGION.
 *
 * Mesure du 2026-08-22 : les quatre écrans d'authentification et le 404, rendus HORS de la coquille,
 * n'avaient aucun repère de région. Le menu, lui, doit nommer les siens.
 *
 * ⚠️ Le 404 est couvert ailleurs : `tests/components/ecran-introuvable.test.tsx`
 * le monte par le routeur réel, ce qui prouve en plus qu'il s'affiche.
 */
import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to }: { children?: ReactNode; to: string }) => <a href={to}>{children}</a>,
  useNavigate: () => () => {},
  useRouterState: ({ select }: { select: (s: { location: { pathname: string } }) => unknown }) =>
    select({ location: { pathname: '/companies' } }),
}));

vi.mock('@/lib/api', async () => {
  const { TOUS_LES_DROITS } = await import('../helpers/droits-menu');
  return { api: { get: () => Promise.resolve({ data: { permissions: TOUS_LES_DROITS } }), post: () => Promise.resolve({ data: {} }) } };
});

import { TOUS_LES_DROITS } from '../helpers/droits-menu';

const { MenuLateral } = await import('@/components/layout/MenuDeuxNiveaux');
const { AuthShell } = await import('@/features/auth/LoginPage');
const { CONSOLE_FEATURES_KEY } = await import('@/features/crm-console/useConsoleFeatures');

function afficherBarre() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  client.setQueryData(['auth', 'me'], { permissions: TOUS_LES_DROITS }); // V1-29 : menu filtré par droit, connus dès le premier rendu
  client.setQueryData(CONSOLE_FEATURES_KEY, {
    console_v2: true,
    universes: { business: true, vivier: false },
  });
  return render(
    <QueryClientProvider client={client}>
      <MenuLateral />
    </QueryClientProvider>,
  );
}

describe('D28-012 — le menu', () => {
  it('n’émet aucun titre devant le <h1> de la page (il est rendu avant le contenu)', () => {
    const { container } = afficherBarre();
    expect([...container.querySelectorAll('h1, h2, h3, h4, h5, h6')].map((t) => t.textContent)).toEqual([]);
  });

  it('nomme ses repères de région : la barre des rubriques et la rubrique de la page', () => {
    afficherBarre();
    for (const nom of ['Navigation principale', 'Ma base']) {
      expect(screen.getByRole('navigation', { name: nom })).toBeInTheDocument();
    }
  });
});

describe('D28-012 — la coquille des écrans d’authentification', () => {
  it('rend son contenu dans un <main>', () => {
    const { container } = render(
      <AuthShell title="Connexion" description="Coquille partagée par /login, /2fa, /magic-link et /password-reset.">
        <p>contenu</p>
      </AuthShell>,
    );

    expect(
      container.querySelector('main') !== null,
      'D28-012 : `AuthShell` ne rend plus de `<main>`. Les quatre écrans ' +
        'd’authentification vivent hors de la coquille (`rootRoute`, jamais ' +
        '`layoutRoute`) : sans cette balise, ils n’offrent AUCUN repère de ' +
        'région, sur les seuls écrans que tout utilisateur traverse. GESTE : ' +
        'rétablir le `<main>` racine d’`AuthShell` dans ' +
        '`src/features/auth/LoginPage.tsx` — un seul geste couvre les quatre.',
    ).toBe(true);
  });
});
