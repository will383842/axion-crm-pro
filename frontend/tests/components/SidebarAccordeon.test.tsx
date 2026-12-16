/**
 * LA BARRE LATÉRALE EN ACCORDÉON.
 *
 * V1-28 (décision de l'équipe du 16/12) : PLUSIEURS sections restent ouvertes ensemble (le menu intermédiaire
 * tient en 7 sections courtes) ; seule celle que le registre marque `repliee` (Administration technique) est
 * fermée à l'arrivée. Chaque section se plie et se déplie seule, sans toucher aux autres.
 *
 * Ces tests portent sur le COMPORTEMENT, pas sur l'apparence : qu'une section
 * s'ouvre est visible à l'œil, mais que la précédente se referme VRAIMENT ne
 * se vérifie qu'ici. Et la règle qui compte le plus est la dernière : la
 * section de la page courante doit être ouverte à l'arrivée, sinon on croit
 * avoir quitté l'application.
 */
import { describe, it, expect, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

let cheminCourant = '/';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to }: { children: React.ReactNode; to: string }) => <span data-to={to}>{children}</span>,
  // `useRouterState` applique un sélecteur : le simuler sans lui rendrait un
  // objet là où le composant attend une chaîne.
  useRouterState: ({ select }: { select: (s: { location: { pathname: string } }) => unknown }) =>
    select({ location: { pathname: cheminCourant } }),
}));

vi.mock('@/lib/api', async () => {
  const { TOUS_LES_DROITS } = await import('../helpers/droits-menu');
  return { api: { get: () => Promise.resolve({ data: { permissions: TOUS_LES_DROITS } }) } };
});

import { TOUS_LES_DROITS } from '../helpers/droits-menu';

const { Sidebar } = await import('@/components/layout/Sidebar');
const { CONSOLE_FEATURES_KEY } = await import('@/features/crm-console/useConsoleFeatures');

function afficher(chemin = '/') {
  cheminCourant = chemin;
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  client.setQueryData(['auth', 'me'], { permissions: TOUS_LES_DROITS }); // V1-29 : menu filtré par droit, connus dès le premier rendu
  client.setQueryData(CONSOLE_FEATURES_KEY, {
    console_v2: true,
    universes: { business: true, vivier: false },
  });

  return render(
    <QueryClientProvider client={client}>
      <Sidebar collapsed={false} onToggleCollapse={() => {}} />
    </QueryClientProvider>,
  );
}

/**
 * Une section est ouverte si sa liste d'entrées est RÉELLEMENT affichée — et
 * si l'attribut ARIA le dit aussi.
 *
 * ⚠️ Ne vérifier que `aria-expanded` ne garderait presque rien : cet attribut
 * suit l'état React, il resterait juste même si les entrées s'affichaient
 * toutes en permanence. La preuve par la rougeur l'a montré — en neutralisant
 * le repli, un seul test sur cinq rougissait. On exige donc les deux : ce que
 * l'écran MONTRE, et ce que la technologie d'assistance ANNONCE.
 */
function estOuverte(titre: string): boolean {
  const bouton = screen.getByRole('button', { name: new RegExp(titre, 'i') });
  const idListe = bouton.getAttribute('aria-controls');
  const liste = idListe === null ? null : document.getElementById(idListe);

  const annonceeOuverte = bouton.getAttribute('aria-expanded') === 'true';
  const reellementVisible = liste !== null && !liste.className.includes('hidden');

  // Une divergence entre les deux est un défaut en soi : l'écran et le lecteur
  // d'écran ne doivent jamais raconter deux histoires différentes.
  expect(annonceeOuverte).toBe(reellementVisible);

  return annonceeOuverte;
}

// Lot 2 UX (2026-10-02) : « Entreprises » vit dans le groupe « Ma base »
// (id `ma-base`) ; « Pilotage » est devenu « Ciblage ».
describe('Barre latérale — accordéon', () => {
  it('ouvre la section de la PAGE COURANTE à l’arrivée', () => {
    afficher('/companies');

    // Arriver sur « Entreprises » avec sa section repliée donnerait
    // l'impression d'avoir quitté l'application.
    expect(estOuverte('Ma base')).toBe(true);
  });

  it('plusieurs sections sont ouvertes ensemble à l’arrivée ; seule Administration technique est repliée', () => {
    afficher('/companies');

    for (const titre of ['À traiter', 'Ma base', 'Presse et réseaux', 'Collecte', 'Ciblage', 'Réglages et conformité']) {
      expect(estOuverte(titre), titre).toBe(true);
    }
    expect(estOuverte('Administration technique')).toBe(false);
  });

  it('plier une section ne touche pas aux autres', async () => {
    const user = userEvent.setup();
    afficher('/companies');

    await user.click(screen.getByRole('button', { name: /Ciblage/i }));

    // ⬇️ La règle demandée : chaque section vit seule.
    expect(estOuverte('Ciblage')).toBe(false);
    expect(estOuverte('Ma base')).toBe(true);

    await user.click(screen.getByRole('button', { name: /Administration technique/i }));
    expect(estOuverte('Administration technique')).toBe(true);
    expect(estOuverte('Ma base')).toBe(true);
  });

  it('recliquer sur la section ouverte la referme', async () => {
    const user = userEvent.setup();
    afficher('/companies');

    await user.click(screen.getByRole('button', { name: /^Ma base$/ }));

    // Aucune section n'est alors ouverte : refermer doit rester possible,
    // sinon le repli n'est pas un vrai repli.
    expect(estOuverte('Ma base')).toBe(false);
  });

  it('les entrées d’une section fermée ne sont pas atteignables au clavier', async () => {
    const user = userEvent.setup();
    afficher('/companies');

    await user.click(screen.getByRole('button', { name: /^Ma base$/ }));

    // `hidden` retire du flux ET de l'ordre de tabulation : une entrée
    // invisible mais focusable est un piège pour la navigation au clavier.
    const listeContacts = document.getElementById('nav-section-ma-base');
    expect(listeContacts).not.toBeNull();
    expect(listeContacts?.className).toContain('hidden');
  });

  it('la section ouverte affiche bien ses entrées', () => {
    const { container } = afficher('/companies');

    const listeContacts = container.querySelector('#nav-section-ma-base');
    expect(listeContacts).not.toBeNull();
    expect(listeContacts?.className).not.toContain('hidden');
    expect(within(listeContacts as HTMLElement).getByText('Entreprises')).toBeInTheDocument();
  });
});

// DM0-COQ — l'espace Envoi : dix entrées sous une seule liste toujours
// dépliée (maquettes validées) ; l'accordéon du CRM n'y a pas cours.
describe('Barre latérale — espace Envoi', () => {
  function afficherEnvoi(chemin: string) {
    cheminCourant = chemin;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    client.setQueryData(['auth', 'me'], { permissions: TOUS_LES_DROITS }); // V1-29 : menu filtré par droit, connus dès le premier rendu
    client.setQueryData(CONSOLE_FEATURES_KEY, {
      console_v2: false,
      universes: { business: false, vivier: false },
      produits: { crm: 'actif', envoi: 'actif' },
    });
    client.setQueryData(['envoi', 'compteurs'], { reponses_a_traiter: 7, alertes_ouvertes: 2 });
    client.setQueryData(['envoi', 'etat'], { etat: 'actif', feu: 'vert', depuis: '2027-01-12T08:00:00+01:00', par: null, motif: null });
    return render(
      <QueryClientProvider client={client}>
        <Sidebar collapsed={false} onToggleCollapse={() => {}} />
      </QueryClientProvider>,
    );
  }

  it('aucune section à déplier : les dix entrées sont visibles d’un coup', () => {
    afficherEnvoi('/envoi/campagnes');
    const nav = screen.getByRole('navigation', { name: 'Navigation principale' });
    expect(within(nav).queryAllByRole('button')).toEqual([]);
    expect(nav.querySelectorAll('[data-to]').length).toBe(10);
  });

  it('les compteurs de Réponses et d’Alertes d’envoi viennent de `/envoi/compteurs`', () => {
    afficherEnvoi('/envoi/campagnes');
    expect(screen.getByRole('img', { name: '7 réponses à traiter' })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: '2 alertes d’envoi ouvertes' })).toBeInTheDocument();
  });

  it('« Santé des envois » porte le point de feu, dit en toutes lettres', () => {
    afficherEnvoi('/envoi/campagnes');
    expect(screen.getByRole('img', { name: 'État des envois : normaux' })).toBeInTheDocument();
  });
});

// V1-28 — l'état des sections ouvertes n'est pas gardé d'un espace à l'autre (CRM → Envoi → CRM).
describe('Barre latérale — changement d’espace', () => {
  it('revenir d’Envoi au CRM repart de l’état de départ (les sections repliées par l’utilisateur se rouvrent)', async () => {
    const user = userEvent.setup();
    cheminCourant = '/companies';
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    client.setQueryData(['auth', 'me'], { permissions: TOUS_LES_DROITS }); // V1-29 : menu filtré par droit, connus dès le premier rendu
    client.setQueryData(CONSOLE_FEATURES_KEY, {
      console_v2: true,
      universes: { business: true, vivier: false },
      produits: { crm: 'actif', envoi: 'actif' },
    });
    client.setQueryData(['envoi', 'compteurs'], { reponses_a_traiter: 0, alertes_ouvertes: 0 });
    client.setQueryData(['envoi', 'etat'], { etat: 'actif', feu: 'vert', depuis: '2027-01-12T08:00:00+01:00', par: null, motif: null });
    // Un élément NEUF à chaque rendu : rendre deux fois la même référence ferait sauter le rendu à React, et le
    // changement d'adresse (simulé par `cheminCourant`) ne serait jamais lu par la barre.
    const arbre = () => (
      <QueryClientProvider client={client}>
        <Sidebar collapsed={false} onToggleCollapse={() => {}} />
      </QueryClientProvider>
    );
    const { rerender } = render(arbre());

    await user.click(screen.getByRole('button', { name: /^Ma base$/ }));
    expect(estOuverte('Ma base')).toBe(false);

    cheminCourant = '/envoi/campagnes';
    rerender(arbre());
    expect(screen.queryByRole('button', { name: /^Ma base$/ })).toBeNull();

    cheminCourant = '/companies';
    rerender(arbre());
    expect(estOuverte('Ma base')).toBe(true);
    expect(estOuverte('Presse et réseaux')).toBe(true);
    expect(estOuverte('Administration technique')).toBe(false);
  });
});
