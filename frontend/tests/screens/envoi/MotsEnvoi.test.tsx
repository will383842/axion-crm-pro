/**
 * Lot 7 — les mots des écrans d'Envoi : ni code interne, ni « (s) », un seul export,
 * une action qui mène quelque part, et un arrêt général qui se dit une fois fait.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { QueryClient } from '@tanstack/react-query';
import { ResultatsPage } from '@/features/envoi/pilotage/ResultatsPage';
import { TableauControles, type DonneesControles } from '@/features/envoi/pilotage/composants/TableauControles';
import { MessageEnvoiFerme } from '@/features/envoi/pilotage/composants/EnvoiFerme';
import { SequencesPage } from '@/features/envoi/sequences/SequencesPage';
import { ToutArreter } from '@/features/socle/ToutArreter';
import { CLE_ETAT_ENVOIS, FeuDesEnvois } from '@/features/socle/EtatEnvois';
import { ReglagesEnvoiPage } from '@/features/envoi/reglages/ReglagesEnvoiPage';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import adresses from '@/features/envoi/conformite/AdressesEcarteesPage.tsx?raw';
import desinscriptions from '@/features/envoi/conformite/DesinscriptionsPage.tsx?raw';
import publicReseau from '@/features/envoi/creation/PublicReseau.tsx?raw';
import prudence from '@/features/envoi/reglages/ReglesPrudencePage.tsx?raw';
import lot from '@/features/envoi/pilotage/ReputationLotPage.tsx?raw';
import chauffe from '@/features/envoi/infrastructure/ChauffePage.tsx?raw';
import { handlers as pilotage } from '@/demo/handlers/envoi/pilotage.handlers';
import { demoDb } from '@/demo/base';
import { definirEtatForce } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const api = (chemin: string) => `https://api.localhost/api/v1${chemin}`;

beforeEach(() => {
  demoDb.reinitialiser();
  definirEtatForce(null);
});
afterEach(() => definirEtatForce(null));

describe('Résultats', () => {
  it('n’a qu’un bouton d’export', async () => {
    await renderScreen(<ResultatsPage />, { path: '/envoi/campagnes/resultats', handlers: pilotage });
    await screen.findByRole('table', { name: 'Par boîte' });
    expect(screen.getAllByRole('button', { name: /Exporter/ })).toHaveLength(1);
  });
});

describe('Contrôles de santé', () => {
  const donnees: DonneesControles = {
    feu: 'rouge', alertes: 0, test_du_matin: { temoins_ok: 3, temoins_total: 3, etat: 'vert' },
    domaines: [{ nom: 'a.example.test', etat: 'vert', chauffe: null, listes_noires: 0 }],
  };

  it('l’action à faire est un lien vers l’écran qui la traite ; « Rien » reste un texte', async () => {
    await renderScreen(<TableauControles donnees={donnees} />, { path: '/envoi/sante' });
    expect(await screen.findByRole('link', { name: 'Ouvrir le feu vert' })).toHaveAttribute('href', '/envoi/sante/feu-vert');
    expect(screen.queryByRole('link', { name: 'Rien' })).toBeNull();
    expect(screen.getAllByText('Rien').length).toBeGreaterThan(0);
  });
});

describe('Envois fermés', () => {
  it('ne montre aucun code interne', async () => {
    const erreur = { isAxiosError: true, response: { status: 409, data: { error: 'envoi_ferme_palier_0' } } };
    await renderScreen(<MessageEnvoiFerme erreur={erreur} />, { path: '/envoi/sante' });
    expect((await screen.findByRole('alert')).textContent).not.toMatch(/palier/i);
  });
});

// Comme dans l'en-tête : le feu lit l'état, le bouton le partage.
const entete = <><FeuDesEnvois /><ToutArreter /></>;

describe('Tout arrêter, une fois arrêté', () => {
  const etat = (e: 'actif' | 'arrete') => http.get(api('/envoi/etat'), () =>
    HttpResponse.json({ etat: e, feu: e === 'arrete' ? 'rouge' : 'vert', depuis: '2027-01-12T10:42:00+01:00', par: null, motif: null }));

  it('état « arrêté » lu à l’instant : « Arrêté », et le bouton est inactif', async () => {
    await renderScreen(entete, { path: '/envoi/campagnes', handlers: [etat('arrete')] });
    const bouton = await screen.findByRole('button', { name: 'Arrêté' });
    expect(bouton).toHaveAttribute('aria-disabled', 'true');
    expect(screen.queryByRole('button', { name: 'Tout arrêter' })).toBeNull();
  });

  it.each([
    ['état actif', [etat('actif')]],
    ['état illisible', [http.get(api('/envoi/etat'), () => HttpResponse.json({}, { status: 500 }))]],
  ])('%s : le bouton reste', async (_nom, handlers) => {
    await renderScreen(entete, { path: '/envoi/campagnes', handlers });
    await new Promise((r) => setTimeout(r, 50));
    expect(screen.getByRole('button', { name: 'Tout arrêter' })).not.toHaveAttribute('aria-disabled');
  });

  it('« arrêté » lu il y a plus d’une minute : dans le doute, le bouton reste', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 0 } } });
    client.setQueryData(CLE_ETAT_ENVOIS, { etat: 'arrete', feu: 'rouge', depuis: '2027-01-12T10:42:00+01:00', par: null, motif: null }, { updatedAt: Date.now() - 120_000 });
    const attente = http.get(api('/envoi/etat'), () => new Promise<never>(() => {}));
    await renderScreen(<ToutArreter />, { path: '/envoi/campagnes', handlers: [attente], queryClient: client });
    expect(screen.getByRole('button', { name: 'Tout arrêter' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Arrêté' })).toBeNull();
  });
});

describe('Tout arrêter, juste après une reprise', () => {
  const lu = (e: 'actif' | 'arrete') => ({ etat: e, feu: e === 'arrete' ? 'rouge' : 'vert', depuis: '2027-01-12T10:42:00+01:00', par: null, motif: null });

  it.each([
    ['les envois ont repris', () => HttpResponse.json(lu('actif'))],
    ['l’état ne se lit plus', () => HttpResponse.json({}, { status: 500 })],
  ])('« Arrêté » affiché mais %s : un clic relit l’état et ouvre la confirmation', async (_nom, ensuite) => {
    let lectures = 0;
    const etat = http.get(api('/envoi/etat'), () => (++lectures === 1 ? HttpResponse.json(lu('arrete')) : ensuite()));
    await renderScreen(entete, { path: '/envoi/campagnes', handlers: [etat] });
    await userEvent.click(await screen.findByRole('button', { name: 'Arrêté' }));
    expect(await screen.findByRole('button', { name: 'Arrêter tous les envois' })).toBeEnabled();
  });

  it('toujours arrêtés : un clic n’ouvre rien', async () => {
    let lectures = 0;
    const etat = http.get(api('/envoi/etat'), () => { lectures += 1; return HttpResponse.json(lu('arrete')); });
    await renderScreen(entete, { path: '/envoi/campagnes', handlers: [etat] });
    await userEvent.click(await screen.findByRole('button', { name: 'Arrêté' }));
    await waitFor(() => expect(lectures).toBe(2));
    await new Promise((r) => setTimeout(r, 50));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.getByRole('button', { name: 'Arrêté' })).toBeInTheDocument();
  });

  it('après une minute sans nouvelle lecture, « Tout arrêter » revient seul', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 0 } } });
    client.setQueryData(CLE_ETAT_ENVOIS, lu('arrete'), { updatedAt: Date.now() - 59_500 });
    await renderScreen(<ToutArreter />, { path: '/envoi/campagnes', handlers: [], queryClient: client });
    expect(screen.getByRole('button', { name: 'Arrêté' })).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: 'Tout arrêter' }, { timeout: 2_000 })).toBeInTheDocument();
  });

  it('minuteur réveillé un instant trop tôt : il se relance, et « Tout arrêter » revient', async () => {
    const maintenant = Date.now();
    const horloge = vi.spyOn(Date, 'now').mockReturnValue(maintenant);
    try {
      const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 0 } } });
      client.setQueryData(CLE_ETAT_ENVOIS, lu('arrete'), { updatedAt: maintenant - 59_950 });
      await renderScreen(<ToutArreter />, { path: '/envoi/campagnes', handlers: [], queryClient: client });
      await new Promise((r) => setTimeout(r, 200)); // le minuteur a sonné, l'horloge n'a pas encore passé la minute
      expect(screen.getByRole('button', { name: 'Arrêté' })).toBeInTheDocument();
    } finally {
      horloge.mockRestore();
    }
    expect(await screen.findByRole('button', { name: 'Tout arrêter' }, { timeout: 2_000 })).toBeInTheDocument();
  });
});

describe('Séquences : le mot de la campagne', () => {
  const sequence = (campagne: string) => ({
    id: '1', nom: 'Suite de campagne', statut: 'en_pause', motif_pause: 'manuelle', reservee_aux_temoins: false, nb_etapes: 1,
    campagne: { id: '2', nom: 'Campagne', statut: campagne },
    inscriptions: { total: 0, en_cours: 0, terminees: 0, arretees: 0, reportees: 0 }, prochain_envoi: null, creee_le: '2027-01-12T10:00:00Z',
  });

  it.each([['programmee', 'Programmée'], ['en_cours', 'En pause'], ['en_pause', 'En pause']])('campagne %s : « %s »', async (statut, mot) => {
    await renderScreen(<SequencesPage />, {
      path: '/envoi/sequences',
      handlers: [http.get(api('/envoi/sequences'), () => HttpResponse.json({ sequences: [sequence(statut)] }))],
    });
    expect(within(await screen.findByRole('row', { name: /Suite de campagne/ })).getByText(mot)).toBeInTheDocument();
  });
});

describe('Mots des écrans', () => {
  it.each([['adresses écartées', adresses], ['désinscriptions', desinscriptions], ['public réseau', publicReseau], ['règles de prudence', prudence], ['constats en lot', lot]])(
    '%s : aucun pluriel « (s) »', (_nom, source) => { expect(source).not.toMatch(/\p{L}\(s\)/u); });

  it('la chauffe ne parle pas de « V0 »', () => { expect(chauffe).not.toMatch(/en V0/); });

  it('des boucles de retour « à faire » mènent au feu vert', async () => {
    await renderScreen(<ReglagesEnvoiPage />, { path: '/envoi/reglages', handlers: conformite });
    expect(await screen.findByRole('link', { name: 'Voir le feu vert' })).toHaveAttribute('href', '/envoi/sante/feu-vert');
  });
});
