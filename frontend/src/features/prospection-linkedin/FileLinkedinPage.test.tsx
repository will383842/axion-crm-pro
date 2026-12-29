/**
 * LI-D1 — écran de la file « prêt à cliquer ». Le fondateur clique lui-même sur LinkedIn : l'écran n'ouvre
 * aucun profil tout seul, ne contacte personne, et n'envoie que des gestes d'idempotence stable.
 */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FileLinkedinPage } from './FileLinkedinPage';
import { renderScreen } from '../../../tests/helpers/renderScreen';
import { apiUrl, getJson, getStatus, http, HttpResponse } from '../../../tests/msw/handlers';
import type { HttpHandler } from '../../../tests/msw/handlers';

const ID = '11111111-1111-4111-8111-111111111111';
const FILE = {
  prospects: [{ id: ID, profil: 'https://www.linkedin.com/in/exemple-test/', entreprise: 'Exemple SA', score: 80, texte: '[ESSAI] Bonjour, je souhaiterais vous ajouter à mon réseau professionnel.' }],
  raison: null,
  arret: false,
  restants: { jour: 9, semaine: 40 },
};

interface Appel { cle: string | null; corps: unknown }
function gestes(statut = 200, reponse: unknown = { etat: 'invite', sans_effet: false }): { handler: HttpHandler; appels: Appel[] } {
  const appels: Appel[] = [];
  return {
    appels,
    handler: http.post(apiUrl(`/prospection-linkedin/prospects/${ID}/gestes`), async ({ request }) => {
      appels.push({ cle: request.headers.get('Idempotency-Key'), corps: await request.json() });
      return HttpResponse.json(reponse as never, { status: statut });
    }),
  };
}
const monter = (handlers: HttpHandler[]) => renderScreen(<FileLinkedinPage />, { path: '/prospection-linkedin', handlers });

describe('FileLinkedinPage', () => {
  it('404 : page « module éteint », aucune carte', async () => {
    await monter([getStatus('/prospection-linkedin/file', 404)]);
    expect(await screen.findByText(/module éteint/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /copier/i })).toBeNull();
  });

  it('carte : lien du profil sécurisé, mention ESSAI, restants, jamais de navigation automatique', async () => {
    await monter([getJson('/prospection-linkedin/file', FILE)]);
    const lien = await screen.findByRole('link', { name: /ouvrir le profil/i });
    expect(lien).toHaveAttribute('href', 'https://www.linkedin.com/in/exemple-test/');
    expect(lien).toHaveAttribute('target', '_blank');
    expect(lien).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.getByText(/\[ESSAI\]/)).toBeInTheDocument();
    expect(screen.getByText(/9/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /arrêt/i })).toBeInTheDocument();
  });

  it('nouvel essai après une panne : la MÊME clé d’idempotence repart', async () => {
    const g = gestes(503, { refus: 'indisponible' });
    await monter([getJson('/prospection-linkedin/file', FILE), g.handler]);
    const bouton = await screen.findByRole('button', { name: /invitation faite/i });
    await userEvent.click(bouton);
    await waitFor(() => expect(g.appels).toHaveLength(1));
    await waitFor(() => expect(bouton).toBeEnabled());
    await userEvent.click(bouton);
    await waitFor(() => expect(g.appels).toHaveLength(2));
    expect(g.appels[0]?.cle).toMatch(/^.{16,128}$/);
    expect(g.appels[1]?.cle).toBe(g.appels[0]?.cle);
    expect(g.appels[0]?.corps).toEqual({ geste: 'invitation_faite' });
    // Un autre geste a sa propre clé.
    expect(screen.getByRole('link', { name: /ouvrir le profil/i })).toBeInTheDocument();
  });

  it('409 oppose : la carte est retirée et le bandeau d’arrêt apparaît', async () => {
    const g = gestes(409, { refus: 'oppose' });
    await monter([getJson('/prospection-linkedin/file', FILE), g.handler]);
    await userEvent.click(await screen.findByRole('button', { name: /invitation faite/i }));
    await waitFor(() => expect(screen.queryByRole('link', { name: /ouvrir le profil/i })).toBeNull());
    expect(await screen.findByRole('alert')).toHaveTextContent(/arrêt/i);
  });

  it('opposition : sans confirmation aucun appel ; confirmée, un seul appel « opposition »', async () => {
    const g = gestes(200, { etat: 'ecarte', sans_effet: false });
    await monter([getJson('/prospection-linkedin/file', FILE), g.handler]);
    await userEvent.click(await screen.findByRole('button', { name: /^opposition$/i }));
    await userEvent.click(await screen.findByRole('button', { name: /annuler/i }));
    expect(g.appels).toHaveLength(0);
    await userEvent.click(screen.getByRole('button', { name: /^opposition$/i }));
    await userEvent.click(await screen.findByRole('button', { name: /confirmer l’opposition/i }));
    await waitFor(() => expect(g.appels).toHaveLength(1));
    expect(g.appels[0]?.corps).toEqual({ geste: 'opposition' });
  });

  it('copier le texte : le texte prêt part dans le presse-papiers, aucun autre appel', async () => {
    await monter([getJson('/prospection-linkedin/file', FILE)]);
    const ecrits: string[] = [];
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: (t: string) => { ecrits.push(t); return Promise.resolve(); } } });
    await userEvent.click(await screen.findByRole('button', { name: /copier le texte/i }));
    await waitFor(() => expect(ecrits).toEqual([FILE.prospects[0]!.texte]));
  });
});

const SUIVI = {
  prospects: [{ id: ID, profil: 'https://www.linkedin.com/in/exemple-test/', entreprise: 'Exemple SA', etat: 'invite', relance_le: null, ne_pas_demarcher: false, gestes: ['invitation_acceptee', 'interesse', 'rdv_pris', 'non', 'invitation_retiree'] }],
  raison: null,
  arret: false,
  tronque: false,
};

describe('FileLinkedinPage — en cours', () => {
  it('après l’invitation, la suite a ses boutons : ceux que le serveur annonce, sans texte à copier', async () => {
    const g = gestes(200, { etat: 'humain', sans_effet: false });
    await monter([getJson('/prospection-linkedin/file', FILE), getJson('/prospection-linkedin/en-cours', SUIVI), g.handler]);
    await userEvent.click(await screen.findByRole('tab', { name: /en cours/i }));
    expect(await screen.findByText(/invitation envoyée/i)).toBeInTheDocument();
    for (const nom of [/invitation acceptée/i, /rendez-vous pris/i, /^non$/i, /invitation retirée/i, /^opposition$/i]) {
      expect(screen.getByRole('button', { name: nom })).toBeInTheDocument();
    }
    expect(screen.queryByRole('button', { name: /message fait/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /copier/i })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: /intéressé/i }));
    await waitFor(() => expect(g.appels).toHaveLength(1));
    expect(g.appels[0]?.corps).toEqual({ geste: 'interesse' });
  });

  it('contrôle illisible : l’onglet le dit, sans annoncer « personne »', async () => {
    await monter([getJson('/prospection-linkedin/file', FILE), getJson('/prospection-linkedin/en-cours', { prospects: [], raison: 'controle_illisible', arret: false, tronque: false })]);
    await userEvent.click(await screen.findByRole('tab', { name: /en cours/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/n’a pas pu être lu/i);
    expect(screen.queryByText(/personne en cours/i)).toBeNull();
  });
});

describe('FileLinkedinPage — bandeau et arrêt', () => {
  it('409 « ne pas démarcher » : le bandeau s’affiche et « Arrêt d’urgence » reste là', async () => {
    const g = gestes(409, { refus: 'ne_pas_demarcher' });
    await monter([getJson('/prospection-linkedin/file', FILE), g.handler]);
    await userEvent.click(await screen.findByRole('button', { name: /invitation faite/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/ne pas démarcher/i);
    expect(screen.getByRole('button', { name: /arrêt d’urgence/i })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /reprendre/i })).toBeNull();
  });

  it.each(['oppose', 'arret'])('409 « %s » : l’arrêt est posé côté serveur, la reprise est proposée', async (refus) => {
    const g = gestes(409, { refus });
    await monter([getJson('/prospection-linkedin/file', FILE), g.handler]);
    await userEvent.click(await screen.findByRole('button', { name: /invitation faite/i }));
    expect(await screen.findByRole('button', { name: /arrêt actif — reprendre/i })).toBeInTheDocument();
  });

  it('la file ne répond pas (500) : « Arrêt d’urgence » reste là et s’enregistre', async () => {
    const arrets: unknown[] = [];
    await monter([
      http.get(apiUrl('/prospection-linkedin/file'), () => HttpResponse.json({}, { status: 500 })),
      http.post(apiUrl('/prospection-linkedin/arret'), async ({ request }) => { arrets.push(await request.json()); return HttpResponse.json({ arret: true }); }),
    ]);
    await userEvent.type(await screen.findByLabelText(/motif/i), 'arrêt de test volontaire');
    await userEvent.click(screen.getByRole('button', { name: /arrêt d’urgence/i }));
    await waitFor(() => expect(arrets).toEqual([{ motif: 'arrêt de test volontaire' }]));
    expect(await screen.findByRole('button', { name: /arrêt actif — reprendre/i })).toBeInTheDocument();
  });

  it('un arrêt posé depuis « En cours » relit la liste : « Message fait » disparaît', async () => {
    let arret = false;
    await monter([
      http.get(apiUrl('/prospection-linkedin/file'), () => HttpResponse.json({ ...FILE, arret })),
      http.get(apiUrl('/prospection-linkedin/en-cours'), () => HttpResponse.json({ ...SUIVI, arret, prospects: [{ ...SUIVI.prospects[0], etat: 'connecte', gestes: arret ? ['interesse'] : ['message_fait', 'interesse'] }] })),
      http.post(apiUrl('/prospection-linkedin/arret'), () => { arret = true; return HttpResponse.json({ arret }); }),
    ]);
    await userEvent.click(await screen.findByRole('tab', { name: /en cours/i }));
    expect(await screen.findByRole('button', { name: /message fait/i })).toBeInTheDocument();
    await userEvent.type(screen.getByLabelText(/motif/i), 'arrêt de test volontaire');
    await userEvent.click(screen.getByRole('button', { name: /arrêt d’urgence/i }));
    await waitFor(() => expect(screen.queryByRole('button', { name: /message fait/i })).toBeNull());
  });

  it('file « controle_illisible » : l’écran le dit, au lieu de « Rien à faire »', async () => {
    await monter([getJson('/prospection-linkedin/file', { ...FILE, prospects: [], raison: 'controle_illisible', restants: { jour: 0, semaine: 0 } })]);
    expect(await screen.findByRole('alert')).toHaveTextContent(/n’a pas pu être lu/i);
    expect(screen.queryByText(/rien à faire/i)).toBeNull();
    expect(screen.queryByText(/restants aujourd’hui/i)).toBeNull();
    expect(screen.getByRole('button', { name: /arrêt d’urgence/i })).toBeInTheDocument();
  });
});
