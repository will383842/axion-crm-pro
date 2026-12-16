/**
 * PASTILLES « À TRAITER » DU MENU (audit UX du 02/10/2026, lot 8).
 *
 * Ce que ces gardes tiennent :
 *  1. rien n'est affiché pour un compteur inconnu (`null`, absent) ni pour 0 —
 *     jamais un « 0 » inventé à la place d'un échec ;
 *  2. le libellé lu par les lecteurs d'écran est une phrase complète, avec le
 *     nombre exact au format français (« 1 234 doublons à vérifier ») ;
 *  3. au-delà de 999, la pastille affiche « 999+ » ;
 *  4. la réponse du serveur est filtrée : tout ce qui n'est pas un entier
 *     positif ou nul devient « pas de pastille » ;
 *  5. dans le menu, la pastille est sur la bonne entrée, et seulement là.
 */
import { describe, it, expect, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';

let cheminCourant = '/a-traiter';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to, ...reste }: { children?: ReactNode; to: string } & Record<string, unknown>) => (
    <a href={to} {...reste}>
      {children}
    </a>
  ),
  useRouterState: ({ select }: { select: (s: { location: { pathname: string } }) => unknown }) =>
    select({ location: { pathname: cheminCourant } }),
}));

vi.mock('@/lib/api', async () => {
  const { TOUS_LES_DROITS } = await import('../helpers/droits-menu');
  return { api: { get: () => Promise.resolve({ data: { permissions: TOUS_LES_DROITS } }) } };
});

const { PastilleCompteur } = await import('@/features/a-traiter/PastilleCompteur');
const {
  LIBELLES_COMPTEUR,
  COMPTEURS_A_TRAITER_KEY,
  normaliserCompteurs,
  texteDePastille,
  formaterNombre,
  totalDesCompteurs,
  avecTotalATraiter,
  libelleTotalATraiter,
  totalATraiterCrm,
} = await import('@/features/a-traiter/compteurs');
import { TOUS_LES_DROITS } from '../helpers/droits-menu';

const { Sidebar } = await import('@/components/layout/Sidebar');
const { CONSOLE_FEATURES_KEY } = await import('@/features/crm-console/useConsoleFeatures');

describe('PastilleCompteur', () => {
  it.each([null, undefined, 0])('rien n’est affiché pour %s', (nombre) => {
    const { container } = render(<PastilleCompteur nombre={nombre} libelle={LIBELLES_COMPTEUR.doublons} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('affiche le nombre, et dit la phrase complète aux lecteurs d’écran', () => {
    render(<PastilleCompteur nombre={12} libelle={LIBELLES_COMPTEUR.doublons} />);
    const pastille = screen.getByRole('img', { name: '12 doublons à vérifier' });
    expect(pastille).toHaveTextContent('12');
    expect(pastille).toHaveAttribute('title', '12 doublons à vérifier');
  });

  it('accorde au singulier', () => {
    render(<PastilleCompteur nombre={1} libelle={LIBELLES_COMPTEUR.a_rattacher} />);
    expect(screen.getByRole('img', { name: '1 personne à rattacher' })).toHaveTextContent('1');
  });

  it('au-delà de 999 : « 999+ » à l’écran, le nombre exact au format français pour les lecteurs d’écran', () => {
    render(<PastilleCompteur nombre={1234} libelle={LIBELLES_COMPTEUR.doublons} />);
    const pastille = screen.getByRole('img', { name: /^1\s234 doublons à vérifier$/ });
    expect(pastille).toHaveTextContent('999+');
  });

  it('format des nombres', () => {
    expect(texteDePastille(999)).toBe('999');
    expect(texteDePastille(1000)).toBe('999+');
    // Séparateur des milliers : une espace (fine insécable), jamais une virgule.
    expect(formaterNombre(1234)).toMatch(/^1\s234$/);
    expect(formaterNombre(4300000)).toMatch(/^4\s300\s000$/);
  });
});

describe('normaliserCompteurs', () => {
  it('ne garde que des entiers positifs ou nuls ; le reste devient null (pas de pastille)', () => {
    expect(normaliserCompteurs({ doublons: 3, a_rattacher: 0 })).toEqual({ doublons: 3, a_rattacher: 0 });
    expect(normaliserCompteurs({})).toEqual({ doublons: null, a_rattacher: null });
    expect(normaliserCompteurs(null)).toEqual({ doublons: null, a_rattacher: null });
    expect(normaliserCompteurs({ doublons: '3', a_rattacher: -1 })).toEqual({ doublons: null, a_rattacher: null });
    expect(normaliserCompteurs({ doublons: 1.5, a_rattacher: null })).toEqual({ doublons: null, a_rattacher: null });
  });

  it('relances (accueil) : absent du serveur → absent (pas de carte) ; illisible → null ; entier → gardé', () => {
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2 })).not.toHaveProperty('relances');
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2, relances: 4 })).toEqual({ doublons: 1, a_rattacher: 2, relances: 4 });
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2, relances: null })).toEqual({ doublons: 1, a_rattacher: 2, relances: null });
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2, relances: 'x' })).toEqual({ doublons: 1, a_rattacher: 2, relances: null });
  });
});

describe('Le menu', () => {
  function afficher(compteurs: { doublons: number | null; a_rattacher: number | null }) {
    cheminCourant = '/a-traiter';
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } });
    client.setQueryData(['auth', 'me'], { permissions: TOUS_LES_DROITS }); // V1-29 : menu filtré par droit, connus dès le premier rendu
    client.setQueryData(CONSOLE_FEATURES_KEY, { console_v2: true, universes: { business: true, vivier: false } });
    client.setQueryData(COMPTEURS_A_TRAITER_KEY, compteurs);
    return render(
      <QueryClientProvider client={client}>
        <Sidebar collapsed={false} onToggleCollapse={() => {}} />
      </QueryClientProvider>,
    );
  }

  // V1-30 : une seule entrée « À traiter » ; sa pastille est la SOMME des files (doublons, personnes à rattacher, propositions, effacements).
  it('la pastille de l’entrée « À traiter » est la somme des files connues', () => {
    afficher({ doublons: 12, a_rattacher: null });

    const entree = screen.getByRole('link', { name: /À traiter/ });
    expect(within(entree).getByRole('img', { name: '12 éléments à traiter' })).toHaveTextContent('12');

    // Une seule pastille dans tout le menu.
    expect(document.querySelectorAll('[data-pastille-compteur]')).toHaveLength(1);
  });

  it('zéro partout : aucune pastille', () => {
    afficher({ doublons: 0, a_rattacher: 0 });
    expect(document.querySelectorAll('[data-pastille-compteur]')).toHaveLength(0);
  });

  it('les personnes à rattacher entrent dans la somme', () => {
    afficher({ doublons: 4, a_rattacher: 3 });
    const entree = screen.getByRole('link', { name: /À traiter/ });
    expect(within(entree).getByRole('img', { name: '7 éléments à traiter' })).toBeInTheDocument();
  });

  it('la somme compte aussi les propositions et les demandes d’effacement', () => {
    expect(avecTotalATraiter({ doublons: 1, a_rattacher: 2, propositions: 3, demandes_rgpd: 4, taches_en_retard: 50 })?.a_traiter).toBe(10);
    expect(avecTotalATraiter({ doublons: null, a_rattacher: null })?.a_traiter).toBeNull();
    expect(avecTotalATraiter(undefined)).toBeUndefined();
  });
});

describe('Section « À traiter » repliée (03/10/2026)', () => {
  it('total des compteurs connus ; null ignoré ; rien de connu → null', () => {
    expect(totalDesCompteurs({ doublons: 275, a_rattacher: 3 }, ['doublons', 'a_rattacher'])).toBe(278);
    expect(totalDesCompteurs({ doublons: null, a_rattacher: 3 }, ['doublons', 'a_rattacher'])).toBe(3);
    expect(totalDesCompteurs({ doublons: null, a_rattacher: null }, ['doublons', 'a_rattacher'])).toBeNull();
    expect(totalDesCompteurs(undefined, ['doublons'])).toBeNull();
    // Seules les entrées présentes dans la section comptent.
    expect(totalDesCompteurs({ doublons: 5, a_rattacher: 9 }, ['doublons'])).toBe(5);
    expect(libelleTotalATraiter(1)).toBe('1 élément à traiter');
    expect(libelleTotalATraiter(1234)).toMatch(/^1\s234 éléments à traiter$/);
  });

  function afficherAilleurs(
    compteurs: { doublons: number | null; a_rattacher: number | null },
    chemin = '/companies',
  ) {
    cheminCourant = chemin;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } });
    client.setQueryData(['auth', 'me'], { permissions: TOUS_LES_DROITS }); // V1-29 : menu filtré par droit, connus dès le premier rendu
    client.setQueryData(CONSOLE_FEATURES_KEY, { console_v2: true, universes: { business: true, vivier: false } });
    client.setQueryData(COMPTEURS_A_TRAITER_KEY, compteurs);
    return render(
      <QueryClientProvider client={client}>
        <Sidebar collapsed={false} onToggleCollapse={() => {}} />
      </QueryClientProvider>,
    );
  }

  // V1-28 : les sections sont ouvertes à l'arrivée ; on plie d'abord « À traiter » pour voir le total sur son titre.
  it('repliée : le titre porte le total (doublons + à rattacher)', () => {
    afficherAilleurs({ doublons: 275, a_rattacher: 3 });
    fireEvent.click(screen.getByRole('button', { name: /À traiter/ }));
    const titre = screen.getByRole('button', { name: /À traiter/ });
    expect(titre).toHaveAttribute('aria-expanded', 'false');
    expect(within(titre).getByRole('img', { name: '278 éléments à traiter' })).toHaveTextContent('278');
  });

  it('repliée, un compteur inconnu est ignoré', () => {
    afficherAilleurs({ doublons: null, a_rattacher: 4 });
    fireEvent.click(screen.getByRole('button', { name: /À traiter/ }));
    const titre = screen.getByRole('button', { name: /À traiter/ });
    expect(within(titre).getByRole('img', { name: '4 éléments à traiter' })).toBeInTheDocument();
  });

  it('repliée, rien de connu ou zéro : pas de pastille sur le titre', () => {
    const { unmount } = afficherAilleurs({ doublons: null, a_rattacher: null });
    expect(within(screen.getByRole('button', { name: /À traiter/ })).queryByRole('img')).toBeNull();
    unmount();
    afficherAilleurs({ doublons: 0, a_rattacher: 0 });
    expect(within(screen.getByRole('button', { name: /À traiter/ })).queryByRole('img')).toBeNull();
  });

  it('dépliée : pas de total sur le titre, les pastilles sont sur les entrées', () => {
    afficherAilleurs({ doublons: 275, a_rattacher: 3 }, '/a-traiter');
    const titre = screen.getByRole('button', { name: /À traiter/ });
    expect(titre).toHaveAttribute('aria-expanded', 'true');
    expect(within(titre).queryByRole('img')).toBeNull();
    expect(screen.getByRole('img', { name: '278 éléments à traiter' })).toBeInTheDocument();
  });
});

describe('Total « À traiter » du CRM (DM1-ATR)', () => {
  it('additionne les quatre files du CRM : doublons, personnes à rattacher, propositions, tâches en retard', () => {
    expect(
      totalATraiterCrm({ doublons: 12, a_rattacher: 7, propositions: 4, taches_en_retard: 3 }),
    ).toBe(26);
  });

  it('ne compte AUCUNE file d’Envoi, même si le serveur en glisse dans la réponse', () => {
    const avecEnvoi = normaliserCompteurs({
      doublons: 1,
      a_rattacher: 1,
      propositions: 1,
      taches_en_retard: 1,
      reponses_a_traiter: 40,
      envoi: 99,
    });
    expect(totalATraiterCrm(avecEnvoi)).toBe(4);
  });

  it('un compteur inconnu vaut « rien », pas zéro ; aucun connu : pas de total', () => {
    expect(totalATraiterCrm({ doublons: 5, a_rattacher: null })).toBe(5);
    expect(totalATraiterCrm({ doublons: null, a_rattacher: null })).toBeNull();
    expect(totalATraiterCrm(undefined)).toBeNull();
  });

  it('la tâche en retard a sa phrase pour les lecteurs d’écran, au pluriel et au singulier', () => {
    expect(LIBELLES_COMPTEUR.taches_en_retard(1)).toBe('1 tâche en retard');
    expect(LIBELLES_COMPTEUR.taches_en_retard(3)).toBe('3 tâches en retard');
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2, taches_en_retard: 3 })).toHaveProperty('taches_en_retard', 3);
  });
});

describe('Pastille « Demandes RGPD » (L3c-0)', () => {
  it('la demande d’effacement a sa phrase, et le compteur est normalisé', () => {
    expect(LIBELLES_COMPTEUR.demandes_rgpd(1)).toBe('1 demande d’effacement à traiter');
    expect(LIBELLES_COMPTEUR.demandes_rgpd(2)).toBe('2 demandes d’effacement à traiter');
    expect(normaliserCompteurs({ doublons: 0, a_rattacher: 0, demandes_rgpd: 2 })).toHaveProperty('demandes_rgpd', 2);
    expect(normaliserCompteurs({ doublons: 0, a_rattacher: 0, demandes_rgpd: null })).toHaveProperty('demandes_rgpd', null);
  });

  it('n’entre pas dans le total « À traiter » du CRM', () => {
    expect(totalATraiterCrm({ doublons: 1, a_rattacher: 1, demandes_rgpd: 5 })).toBe(2);
  });
});
