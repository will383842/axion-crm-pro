/**
 * V1-30 — L'écran « À traiter » à onglets : les CINQ ÉTATS (chargement, vide, erreur, données, refus de droit).
 *
 * Les cinq écrans d'onglet sont remplacés par des repères : leurs propres états et leurs boutons sont gardés par
 * leurs tests d'avant (DoublonsPage, PropositionsPage, arbitrage…), inchangés. Ici on garde la COQUILLE :
 * l'onglet vient de l'adresse, les chiffres sont ceux du menu, un refus de droit ne monte pas l'écran protégé.
 *
 * Fixtures FICTIVES (dépôt public).
 */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';

vi.mock('@/features/doublons/DoublonsPage', async () => {
  // Comme le vrai écran : il monte un `PageHeader` (donc un titre).
  const { PageHeader } = await import('@/components/ui');
  return { DoublonsPage: () => (<><PageHeader title="Doublons à vérifier" /><p>[écran des doublons]</p></>) };
});
vi.mock('@/features/crm-console/PersonnesPage', () => ({ PersonnesPage: () => <p>[écran des personnes]</p> }));
vi.mock('@/features/propositions/PropositionsPage', () => ({ PropositionsPage: () => <p>[écran des propositions]</p> }));
vi.mock('@/features/rgpd/EffacementsDemandesPage', () => ({ EffacementsDemandesPage: () => <p>[écran des effacements]</p> }));
vi.mock('@/features/crm-console/ArbitragePage', () => ({ ArbitragePage: () => <p>[écran du rattachement]</p> }));

import { ATraiterPage, ongletDeLAdresse } from '@/features/a-traiter/ATraiterPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getStatus } from '../msw/handlers';

const COMPTEURS = { doublons: 12, a_rattacher: 3, propositions: 2, demandes_rgpd: 1, relances: 9, taches_en_retard: 40 };
const OWNER = { id: 1, name: 'Test', roles: ['owner'] };
const VIEWER = { id: 2, name: 'Lecture', roles: ['viewer'] };

async function monter(opts: { url?: string; handlers?: NonNullable<Parameters<typeof renderScreen>[1]>["handlers"]; console?: 'open' | 'closed' } = {}) {
  return renderScreen(<ATraiterPage />, {
    path: '/a-traiter',
    url: opts.url ?? '/a-traiter',
    consoleFeatures: opts.console ?? 'open',
    handlers: opts.handlers ?? [getJson('/crm/a-traiter/compteurs', COMPTEURS), getJson('/auth/me', OWNER)],
  });
}

describe('À traiter — les cinq états', () => {
  it('DONNÉES : cinq onglets, les chiffres du menu, et le total en toutes lettres', async () => {
    await monter();
    const onglets = within(screen.getByRole('tablist'));
    expect(onglets.getAllByRole('tab').map((t) => t.textContent?.replace(/\d+$/, '').trim())).toEqual([
      'Doublons', 'Personnes', 'Propositions', 'Effacements', 'Personnes à rattacher',
    ]);
    await waitFor(() => expect(onglets.getByRole('tab', { name: /^Doublons\s*12$/ })).toBeInTheDocument());
    expect(onglets.getByRole('tab', { name: /^Personnes à rattacher\s*3$/ })).toBeInTheDocument();
    expect(onglets.getByRole('tab', { name: /^Propositions\s*2$/ })).toBeInTheDocument();
    expect(onglets.getByRole('tab', { name: /^Effacements\s*1$/ })).toBeInTheDocument();
    // 12 + 3 + 2 + 1 : ni les relances ni les tâches en retard n'y entrent.
    expect(await screen.findByText('18 éléments à traiter.')).toBeInTheDocument();
    expect(screen.getByText('[écran des doublons]')).toBeInTheDocument();
  });

  it('CHARGEMENT : les onglets sont là, sans chiffre inventé', async () => {
    await monter({
      handlers: [http.get(apiUrl('/crm/a-traiter/compteurs'), () => new Promise(() => {})), getJson('/auth/me', OWNER)],
    });
    expect(screen.getAllByRole('tab')).toHaveLength(5);
    expect((await screen.findAllByText('Lecture des chiffres…')).length).toBeGreaterThan(0);
    for (const t of screen.getAllByRole('tab')) expect(t.textContent).not.toMatch(/\d/);
  });

  it('VIDE : « rien à traiter », et les onglets restent ouverts', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { doublons: 0, a_rattacher: 0, propositions: 0, demandes_rgpd: 0 }), getJson('/auth/me', OWNER)] });
    expect(await screen.findByText('Rien à traiter')).toBeInTheDocument();
    expect(screen.getByText('Rien à traiter pour le moment.')).toBeInTheDocument();
    expect(screen.getByText('[écran des doublons]')).toBeInTheDocument();
  });

  it('ERREUR : on dit que les chiffres manquent, on ne montre pas « rien à traiter »', async () => {
    await monter({ handlers: [getStatus('/crm/a-traiter/compteurs', 500), getJson('/auth/me', OWNER)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('Impossible de charger');
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeInTheDocument();
    expect(screen.queryByText('Rien à traiter')).toBeNull();
    // L'écran de l'onglet reste utilisable malgré les chiffres manquants.
    expect(screen.getByText('[écran des doublons]')).toBeInTheDocument();
  });

  it('REFUS DE DROIT : « Propositions » n’est pas monté pour qui n’est pas propriétaire', async () => {
    await monter({
      url: '/a-traiter?onglet=propositions',
      handlers: [getJson('/crm/a-traiter/compteurs', COMPTEURS), getJson('/auth/me', VIEWER)],
    });
    expect(await screen.findByText(/réservées au propriétaire/)).toBeInTheDocument();
    expect(screen.queryByText('[écran des propositions]')).toBeNull();
  });
});

describe('À traiter — compteur illisible et titres', () => {
  it('COMPTEUR NULL : pas de « Rien à traiter », on dit que la pastille est partielle', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { doublons: 0, a_rattacher: null, propositions: 0, demandes_rgpd: 0 }), getJson('/auth/me', OWNER)] });
    expect(await screen.findByText(/Un compteur n’a pas pu être lu : rien dans les files lues, la pastille du menu est partielle\./)).toBeInTheDocument();
    expect(screen.getByRole('alert')).toHaveTextContent('la pastille du menu est partielle');
    expect(screen.queryByText('Rien à traiter')).toBeNull();
    expect(screen.queryByText('Rien à traiter pour le moment.')).toBeNull();
  });

  it('COMPTEUR NULL avec des éléments : le total est donné « au moins »', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { doublons: 5, a_rattacher: null, propositions: 0, demandes_rgpd: 0 }), getJson('/auth/me', OWNER)] });
    expect(await screen.findByText(/5 éléments à traiter au moins, la pastille du menu est partielle/)).toBeInTheDocument();
  });

  it('UN SEUL h1 : « À traiter » ; le titre de l’écran monté passe en h2', async () => {
    await monter();
    expect(await screen.findByRole('heading', { level: 2, name: 'Doublons à vérifier' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('À traiter');
  });
});

describe('À traiter — compteurs réservés au propriétaire', () => {
  // Le serveur rend `null` pour ces deux compteurs à tout autre rôle : ce n'est pas une panne de lecture.
  const RESERVES = { doublons: 0, a_rattacher: 0, propositions: null, demandes_rgpd: null };

  it('NON PROPRIÉTAIRE : « Rien à traiter », sans alerte de compteur illisible', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', RESERVES), getJson('/auth/me', VIEWER)] });
    expect(await screen.findByText('Rien à traiter pour le moment.')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByText(/pastille du menu est partielle/)).toBeNull();
  });

  it('NON PROPRIÉTAIRE : un compteur de SES files en échec reste signalé', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { ...RESERVES, doublons: null }), getJson('/auth/me', VIEWER)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('la pastille du menu est partielle');
  });

  it('PROPRIÉTAIRE : un compteur réservé en panne est signalé', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', RESERVES), getJson('/auth/me', OWNER)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('la pastille du menu est partielle');
    expect(screen.queryByText('Rien à traiter pour le moment.')).toBeNull();
  });

  it('RÔLE ILLISIBLE (panne de /auth/me) : le doute est signalé, jamais « Rien à traiter »', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', RESERVES), getStatus('/auth/me', 500)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('la pastille du menu est partielle');
    expect(screen.queryByText('Rien à traiter pour le moment.')).toBeNull();
  });

  it('RÔLE ENCORE ATTENDU : « Lecture des chiffres… », ni alerte ni « Rien à traiter »', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { ...RESERVES, doublons: 4 }), http.get(apiUrl('/auth/me'), () => new Promise(() => {}))] });
    // La pastille de l'onglet prouve que les compteurs, eux, sont arrivés.
    expect(await screen.findByRole('tab', { name: /^Doublons\s*4$/ })).toBeInTheDocument();
    expect(screen.getAllByText('Lecture des chiffres…').length).toBeGreaterThan(0);
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByText(/éléments à traiter/)).toBeNull();
  });
});

describe('À traiter — files sans objet (univers vivier)', () => {
  // Le serveur nomme les files qui n'existent pas dans cet univers : leur `null` n'est pas une panne.
  const VIVIER = { doublons: 0, a_rattacher: null, propositions: null, demandes_rgpd: 0, sans_objet: ['a_rattacher', 'propositions'] };

  it.each([['propriétaire', OWNER], ['lecteur', VIEWER]])('SANS OBJET, %s : « Rien à traiter », sans alerte', async (_role, moi) => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { ...VIVIER, ...(moi === VIEWER ? { demandes_rgpd: null } : {}) }), getJson('/auth/me', moi)] });
    expect(await screen.findByText('Rien à traiter pour le moment.')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('PANNE dans le même univers : l’alerte reste', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { ...VIVIER, doublons: null }), getJson('/auth/me', OWNER)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('la pastille du menu est partielle');
    expect(screen.queryByText('Rien à traiter pour le moment.')).toBeNull();
  });

  it('ANCIEN SERVEUR ou liste illisible : le doute reste signalé', async () => {
    await monter({ handlers: [getJson('/crm/a-traiter/compteurs', { ...VIVIER, sans_objet: 'a_rattacher' }), getJson('/auth/me', OWNER)] });
    expect(await screen.findByRole('alert')).toHaveTextContent('la pastille du menu est partielle');
  });
});

describe('À traiter — les onglets', () => {
  it('l’adresse choisit l’onglet ; une valeur inconnue retombe sur « Doublons »', async () => {
    expect(ongletDeLAdresse('arbitrage')).toBe('arbitrage');
    expect(ongletDeLAdresse('nimporte')).toBe('doublons');
    expect(ongletDeLAdresse(undefined)).toBe('doublons');
    await monter({ url: '/a-traiter?onglet=effacements' });
    expect(await screen.findByText('[écran des effacements]')).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: /Effacements/ })).toHaveAttribute('aria-selected', 'true');
  });

  it('un clic ouvre l’onglet et le met dans l’adresse ; le propriétaire voit les propositions', async () => {
    const vue = await monter();
    await userEvent.click(screen.getByRole('tab', { name: /Personnes à rattacher/ }));
    expect(await screen.findByText('[écran du rattachement]')).toBeInTheDocument();
    expect(vue.router.state.location.search).toMatchObject({ onglet: 'arbitrage' });
    await userEvent.click(screen.getByRole('tab', { name: /Propositions/ }));
    expect(await screen.findByText('[écran des propositions]')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('tab', { name: /Personnes$/ }));
    expect(await screen.findByText('[écran des personnes]')).toBeInTheDocument();
  });

  it('console fermée : l’écran s’ouvre, sans demander les chiffres', async () => {
    await monter({ console: 'closed', handlers: [getJson('/auth/me', OWNER)] });
    expect(screen.getAllByRole('tab')).toHaveLength(5);
    expect(screen.getByText(/console n’est pas ouverte/)).toBeInTheDocument();
  });
});
