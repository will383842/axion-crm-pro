/** Le dernier lancement d'une collecte se lit en français simple, jamais avec un code du serveur. Données fictives. */
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { LancerCollecte } from '@/features/collecte/LancerCollecte';
import type { PassageJournal } from '@/features/collecte/types';

const fiche = (conclusion: string) => ({
  cle: 'k', libelle: 'Collecte de test', description: 'Test.', duree_max_minutes: 10, cout_estime: null, erreur: null, parametres: {},
  runs: [{ statut: 'completed', conclusion, cree_le: null, branche: 'main' }],
});
let conclusion = 'success';
vi.mock('@/lib/api', async (importer) => ({
  ...(await importer<object>()),
  api: { get: (u: string) => Promise.resolve({ data: u === '/auth/me' ? { roles: ['owner'] } : { disponible: true, motif: null, explication: null, data: [fiche(conclusion)] } }) },
}));
const { CollectesGithub } = await import('@/features/collecte-github/CollectesGithub');

const passage = (motif: string | null): PassageJournal => ({
  id: 'p', mode: 'reel', moteur: null, declencheur: 'ecran', debut_le: null, fin_le: null, issue: 'echec', compteurs: {}, motif_arret: motif,
});
const monter = (noeud: React.ReactNode) => render(<QueryClientProvider client={new QueryClient()}>{noeud}</QueryClientProvider>);

describe('dernier lancement d’une collecte du serveur', () => {
  it.each([
    ['code de sortie 1', 'la collecte s’est arrêtée sur une erreur'],
    ['exception RuntimeException', 'erreur technique'],
    ['pivot_42P01', 'motif inconnu'],
    [null, 'motif inconnu'],
    ['interrupteur_ferme', 'collecte éteinte par son interrupteur'],
  ])('motif « %s »', (motif, phrase) => {
    monter(<LancerCollecte cle="k" lancements={[]} enCours={false} passages={[passage(motif)]} />);
    expect(screen.getByRole('status')).toHaveTextContent(`Échec du dernier lancement : ${phrase}.`);
  });
});

describe('dernier passage d’une collecte GitHub', () => {
  it.each([['startup_failure', 'échec au démarrage'], ['skipped', 'non exécuté'], ['neutral', 'terminé sans résultat connu']])('%s', async (code, mot) => {
    conclusion = code;
    monter(<CollectesGithub />);
    expect(await screen.findByText(new RegExp(`Dernier passage : ${mot} `))).toBeInTheDocument();
  });
});
