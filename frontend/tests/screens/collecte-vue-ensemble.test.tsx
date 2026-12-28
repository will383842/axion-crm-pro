/**
 * V1-32/33 — Collecte : un test par état de carte, la panne d'API (jamais « aucun système »), la fiche et son
 * bouton « Lancer » inactif. Données inventées.
 */
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';

import type { SystemeCollecte, SystemesReponse } from '@/features/collecte/types';

const etatRequete: { systemes: unknown; passages: unknown } = { systemes: undefined, passages: undefined };

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to, ...reste }: { children?: ReactNode; to: string } & Record<string, unknown>) => (
    <a href={to} {...reste}>
      {children}
    </a>
  ),
  useParams: () => ({ cle: 'signaux' }),
}));

vi.mock('@/features/collecte/useCollecte', () => ({
  useSystemesCollecte: () => etatRequete.systemes,
  usePassagesDuSysteme: () => etatRequete.passages,
}));

const { CollecteVueEnsemblePage } = await import('@/features/collecte/CollecteVueEnsemblePage');
const { CollecteSystemePage, MOTIF_LANCEMENT_FERME } = await import('@/features/collecte/CollecteSystemePage');
const { etatDeCarte } = await import('@/features/collecte/types');

const base: SystemeCollecte = {
  cle: 'signaux', libelle: 'Signaux de test', executeur: 'laravel', etat: 'en_marche', dernier_contact: '2026-12-16T10:00:00+00:00',
  version: '1.0.0', ferme_par_drapeau: false, anomalie: false,
  dernier_passage: { debut_le: '2026-12-16T09:00:00+00:00', fin_le: '2026-12-16T09:05:00+00:00', issue: 'reussi', mode: 'essai' },
  prochain_passage: '2026-12-17T02:00:00+00:00',
};

function reponse(systemes: SystemeCollecte[]): SystemesReponse {
  return { data: systemes, menu: { systemes: systemes.length, en_marche: 0, anomalies: 0, fermes: 0 } };
}

function ok(systemes: SystemeCollecte[]) {
  return { data: reponse(systemes), error: null, isLoading: false, refetch: vi.fn() };
}

function afficher(noeud: ReactNode) {
  return render(<QueryClientProvider client={new QueryClient()}>{noeud}</QueryClientProvider>);
}

describe('Collecte — vue d’ensemble : un test par état', () => {
  it('chargé : la carte montre le libellé et le dernier passage', () => {
    etatRequete.systemes = ok([base]);
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByTestId('carte-systeme-signaux')).toHaveAttribute('data-etat', 'charge');
    expect(screen.getByText('Signaux de test')).toBeInTheDocument();
  });

  it('exécuteur pas installé : aucun contact, jamais vu', () => {
    const s = { ...base, cle: 'navigateur', executeur: 'navigateur' as const, etat: 'arrete' as const, dernier_contact: null, dernier_passage: null };
    etatRequete.systemes = ok([s]);
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByTestId('carte-systeme-navigateur')).toHaveAttribute('data-etat', 'pas_installe');
    expect(screen.getByText('Programme pas installé')).toBeInTheDocument();
  });

  it('aucun passage enregistré : le journal est vide, on ne prétend pas « jamais lancé »', () => {
    etatRequete.systemes = ok([{ ...base, dernier_passage: null }]);
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByTestId('carte-systeme-signaux')).toHaveAttribute('data-etat', 'sans_passage');
    expect(screen.getByText('Aucun passage enregistré')).toBeInTheDocument();
    expect(screen.queryByText(/jamais lancé/i)).toBeNull();
  });

  it('anomalie : le dernier passage a échoué', () => {
    etatRequete.systemes = ok([{ ...base, anomalie: true }]);
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByTestId('carte-systeme-signaux')).toHaveAttribute('data-etat', 'anomalie');
  });

  it('panne de l’API : l’écran dit la panne, jamais « aucun système »', () => {
    etatRequete.systemes = { data: undefined, error: Object.assign(new Error('boom'), { isAxiosError: true, response: { status: 500, data: {} } }), isLoading: false, refetch: vi.fn() };
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByRole('alert')).toBeInTheDocument();
    expect(screen.queryByText(/aucun système/i)).toBeNull();
    expect(screen.queryByTestId(/carte-systeme/)).toBeNull();
  });

  it('un drapeau fermé est dit sur la carte', () => {
    etatRequete.systemes = ok([{ ...base, ferme_par_drapeau: true }]);
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByText(/Éteint par un réglage du serveur/)).toBeInTheDocument();
  });

  it('etatDeCarte : l’anomalie l’emporte sur tout', () => {
    expect(etatDeCarte({ ...base, anomalie: true, dernier_passage: null })).toBe('anomalie');
  });
});

describe('Collecte — fiche d’un système', () => {
  it('« Lancer » est inactif et le motif est écrit', () => {
    etatRequete.systemes = ok([base]);
    etatRequete.passages = { data: { data: [] }, error: null, isLoading: false, refetch: vi.fn() };
    afficher(<CollecteSystemePage />);
    expect(screen.getByTestId('bouton-lancer')).toBeDisabled();
    expect(screen.getByText(MOTIF_LANCEMENT_FERME)).toBeInTheDocument();
  });

  it('le journal liste les passages', () => {
    etatRequete.systemes = ok([base]);
    etatRequete.passages = {
      data: { data: [{ id: 'p1', mode: 'essai', moteur: 'http', declencheur: 'planifie', debut_le: '2026-12-16T09:00:00+00:00', fin_le: null, issue: 'echec', compteurs: {}, motif_arret: null }] },
      error: null, isLoading: false, refetch: vi.fn(),
    };
    afficher(<CollecteSystemePage />);
    expect(screen.getByTestId('journal-passages')).toHaveTextContent('Échec');
  });

  it('panne du journal : QueryErrorState, pas « aucun passage »', () => {
    etatRequete.systemes = ok([base]);
    etatRequete.passages = { data: undefined, error: Object.assign(new Error('x'), { isAxiosError: true, response: { status: 500, data: {} } }), isLoading: false, refetch: vi.fn() };
    afficher(<CollecteSystemePage />);
    expect(screen.getByRole('alert')).toBeInTheDocument();
    expect(screen.queryByText(/Aucun passage enregistré/)).toBeNull();
  });
});

describe('Collecte — états Arrêté et Fermé, issue en échec', () => {
  const worker = { ...base, cle: 'w', executeur: 'workers' as const };

  it('workers arrêtés (en contact) : état « arrete »', () => {
    expect(etatDeCarte({ ...worker, etat: 'arrete' })).toBe('arrete');
    expect(etatDeCarte({ ...worker, executeur: 'navigateur', etat: 'arrete' })).toBe('arrete');
  });

  it('une commande Laravel planifiée entre deux passages n’est pas « Arrêté »', () => {
    expect(etatDeCarte({ ...base, etat: 'arrete' })).toBe('charge');
  });

  it('fermé par drapeau : état « ferme »', () => {
    expect(etatDeCarte({ ...base, ferme_par_drapeau: true })).toBe('ferme');
  });

  it('la carte et la fiche disent Arrêté pour un worker, pas pour Laravel', () => {
    etatRequete.systemes = ok([{ ...worker, etat: 'arrete' }, { ...base, etat: 'arrete' }]);
    afficher(<CollecteVueEnsemblePage />);
    expect(screen.getByTestId('carte-systeme-w')).toHaveAttribute('data-etat', 'arrete');
    expect(screen.getByTestId('carte-systeme-signaux')).toHaveAttribute('data-etat', 'charge');
  });

  it('fiche : « Exécuteur » ne dit pas Arrêté pour une commande Laravel', () => {
    etatRequete.systemes = ok([{ ...base, etat: 'arrete' }]);
    etatRequete.passages = { data: { data: [] }, error: null, isLoading: false, refetch: vi.fn() };
    afficher(<CollecteSystemePage />);
    expect(screen.queryByText(/^Arrêté/)).toBeNull();
  });

  it('une issue « echec » est en ton danger', () => {
    etatRequete.systemes = ok([base]);
    etatRequete.passages = {
      data: { data: [{ id: 'p1', mode: 'essai', moteur: null, declencheur: 'commande', debut_le: '2026-12-16T09:00:00+00:00', fin_le: null, issue: 'echec', compteurs: {}, motif_arret: null }] },
      error: null, isLoading: false, refetch: vi.fn(),
    };
    afficher(<CollecteSystemePage />);
    expect(screen.getByText('Échec').className).toContain('text-rose-700');
  });
});
