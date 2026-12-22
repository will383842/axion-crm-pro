/**
 * CRM2-01 — en-tête minimal : titre de la page à gauche, UN SEUL bouton « Nouvelle campagne » à droite,
 * seule porte de création de campagne de l'interface.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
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
vi.mock('@/features/socle/produit/useProduitCourant', () => ({ useProduitCourant: () => 'crm' }));

const { Header } = await import('@/components/layout/Header');

const monter = () => render(<Header onOpenMobileSidebar={() => {}} onOpenMobileSearch={() => {}} />);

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

  it('ne porte ni « Tout arrêter » ni le feu des envois (ils vivent dans le panneau E-mails)', () => {
    monter();
    expect(screen.queryByRole('button', { name: 'Tout arrêter' })).toBeNull();
  });

  it('sans l’espace Envoi, pas de bouton (la route n’existe pas pour ce compte)', () => {
    etat.envoi = false;
    etat.chemin = '/companies';
    monter();
    expect(screen.queryByRole('link', { name: 'Nouvelle campagne' })).toBeNull();
  });
});
