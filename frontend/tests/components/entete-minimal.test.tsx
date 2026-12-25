/**
 * CRM2-01 — en-tête minimal : titre de la page à gauche, UN SEUL bouton « Nouvelle campagne » à droite,
 * seule porte de création de campagne de l'interface.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';

const etat = { chemin: '/envoi/reponses', envoi: true };

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to, ...reste }: { children?: ReactNode; to: string }) => (
    <a href={to} {...reste}>
      {children}
    </a>
  ),
  useRouterState: ({ select }: { select: (s: { location: { pathname: string } }) => unknown }) => select({ location: { pathname: etat.chemin } }),
}));
vi.mock('@/components/ui', async (importOriginal) => ({ ...(await importOriginal<object>()), GlobalSearch: () => <div /> }));
vi.mock('@/components/layout/NotificationsBell', () => ({ NotificationsBell: () => <span /> }));
vi.mock('@/components/layout/UserMenu', () => ({ UserMenu: () => <span /> }));
vi.mock('@/features/socle/produits/useProduits', () => ({
  useProduitsVisibles: () => ({ crm: true, envoi: etat.envoi }),
}));
vi.mock('@/features/socle/produit/useProduitCourant', () => ({ useProduitCourant: () => (etat.chemin.startsWith('/envoi') ? 'envoi' : 'crm') }));
// La vraie règle `montrerToutArreter` est gardée : seul le bouton (réseau) est remplacé.
vi.mock('@/features/socle/ToutArreter', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ToutArreter: () => <button type="button">Tout arrêter</button>,
}));
vi.mock('@/features/socle/EtatEnvois', () => ({ FeuDesEnvois: () => <span data-feu /> }));

const { Header } = await import('@/components/layout/Header');

/** `moi` : la réponse de `/auth/me`. Absente : droits pas encore lus. */
const monter = (moi?: { permissions: string[] }) => {
  const client = new QueryClient({ defaultOptions: { queries: { enabled: false } } });
  if (moi !== undefined) client.setQueryData(['auth', 'me'], moi);
  return render(<QueryClientProvider client={client}><Header onOpenMobileSidebar={() => {}} onOpenMobileSearch={() => {}} /></QueryClientProvider>);
};

describe('CRM2-01 — en-tête minimal', () => {
  beforeEach(() => {
    etat.chemin = '/envoi/reponses';
    etat.envoi = true;
  });

  it('montre le titre de la page courante', () => {
    monter();
    expect(screen.getByText('Réponses')).toHaveAttribute('data-titre-page');
  });

  it('porte UN SEUL « Nouvelle campagne », qui mène à l’assistant', () => {
    monter();
    const boutons = screen.getAllByRole('link', { name: 'Nouvelle campagne' });
    expect(boutons).toHaveLength(1);
    expect(boutons[0]).toHaveAttribute('href', '/envoi/campagnes/nouvelle');
  });

  it('« Nouvelle campagne » est masqué sans le droit d’en créer, visible avec', () => {
    const { unmount } = monter({ permissions: ['companies.view', 'users.manage'] });
    expect(screen.queryByRole('link', { name: 'Nouvelle campagne' })).toBeNull();
    unmount();
    monter({ permissions: ['workspaces.manage'] });
    expect(screen.getByRole('link', { name: 'Nouvelle campagne' })).toBeInTheDocument();
  });

  it('garde « Tout arrêter » et le feu des envois visibles dans l’en-tête d’Envoi, sur toute page', () => {
    for (const chemin of ['/envoi/reponses', '/envoi/domaines', '/envoi/serveurs']) {
      etat.chemin = chemin;
      const { container, unmount } = monter();
      expect(screen.getByRole('button', { name: 'Tout arrêter' })).toBeInTheDocument();
      expect(container.querySelector('[data-feu]')).not.toBeNull();
      unmount();
    }
  });

  it('garde « Tout arrêter » et le feu aussi depuis le CRM, dès que l’espace Envoi est visible', () => {
    for (const chemin of ['/companies', '/contacts', '/']) {
      etat.chemin = chemin;
      const { container, unmount } = monter();
      expect(screen.getByRole('button', { name: 'Tout arrêter' })).toBeInTheDocument();
      expect(container.querySelector('[data-feu]')).not.toBeNull();
      unmount();
    }
  });

  it('sans l’espace Envoi : ni « Tout arrêter » ni feu', () => {
    etat.envoi = false;
    etat.chemin = '/companies';
    const { container } = monter();
    expect(screen.queryByRole('button', { name: 'Tout arrêter' })).toBeNull();
    expect(container.querySelector('[data-feu]')).toBeNull();
  });

  it('sans l’espace Envoi, pas de bouton (la route n’existe pas pour ce compte)', () => {
    etat.envoi = false;
    etat.chemin = '/companies';
    monter();
    expect(screen.queryByRole('link', { name: 'Nouvelle campagne' })).toBeNull();
  });
});
