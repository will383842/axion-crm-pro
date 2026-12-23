/**
 * ENV-L5B (écran) — messages retenus par le contrôle des liens : motifs en français simple, sites concernés,
 * geste « Autoriser ces liens » (droit, motif, confirmation forte), trace, et les cinq états.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { ConfirmationForte } from '@/features/settings/securite/ConfirmationForte';
import { handlers } from '@/demo/handlers/envoi/campagnes.handlers';
import { liensDemo, oublierAutorisationsDemo } from '@/demo/handlers/envoi/liens-campagne';
import { demoDb } from '@/demo/base';
import { api, definirEtatForce } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const LIENS = api('/envoi/campagnes/:id/liens');

async function ouvrir(id = 'cmp-01', surcharges: HttpHandler[] = []) {
  const user = userEvent.setup();
  await renderScreen(<><CampagneSuiviPage /><ConfirmationForte /></>, {
    path: '/envoi/campagnes/$campagneId', url: `/envoi/campagnes/${id}`, handlers: [...surcharges, ...handlers],
    landingRoutes: ['/envoi/campagnes', '/envoi/campagnes/nouvelle'],
  });
  await user.click(await screen.findByRole('tab', { name: /^Liens/ }));
  return user;
}

const groupes = async () => within(await screen.findByRole('list', { name: 'Messages retenus à cause de leurs liens' })).getAllByRole('listitem', { name: /messages? retenus?$/ });

describe('Suivi de campagne — liens retenus', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
    definirEtatForce(null);
    oublierAutorisationsDemo();
  });

  it('rempli : motif simple, sites, mention du serveur d’envoi, site principal toujours refusé, trace', async () => {
    await ouvrir();
    const [a, b, c] = await groupes();
    expect(a).toHaveTextContent('12 messages retenus');
    expect(a).toHaveTextContent('partenaire.example, qui n’est pas votre domaine d’envoi');
    expect(a).toHaveTextContent('premier message');
    expect(within(a!).getByRole('button', { name: /^Autoriser ces liens/ })).toBeEnabled();
    for (const g of [b!, c!]) expect(within(g).queryByRole('button', { name: /^Autoriser/ })).toBeNull();
    expect(b).toHaveTextContent('raccourcit les liens');
    expect(c).toHaveTextContent('reste refusé, même autorisé');
    expect(screen.getByText(/sans effet tant que l’hôte n’est pas autorisé sur le serveur d’envoi \(limites\.json\)/i)).toBeInTheDocument();
    const trace = screen.getByRole('list', { name: 'Autorisations passées' });
    expect(trace).toHaveTextContent('Claire Martin');
    expect(trace).toHaveTextContent('Page du salon demandée par le partenaire');
    expect(trace).toHaveTextContent('Ne vaut plus');
    expect(document.body.textContent).not.toMatch(/premier_message|hors_domaine|motif_interdit/);
  });

  it('autoriser : motif exigé, code demandé, hôtes exacts envoyés, puis « Autorisés » et trace', async () => {
    const user = await ouvrir();
    const vus: Array<{ corps: unknown; code: string | null }> = [];
    const { server } = await import('../../msw/server');
    server.events.on('request:start', ({ request }) => {
      if (request.method === 'POST' && request.url.endsWith('/forcer-liens')) {
        const code = request.headers.get('X-Code-Confirmation');
        void request.clone().json().then((corps: unknown) => vus.push({ corps, code }));
      }
    });
    await user.click(within((await groupes())[0]!).getByRole('button', { name: /^Autoriser ces liens/ }));
    const dialogue = await screen.findByRole('dialog', { name: 'Autoriser ces liens ?' });
    expect(dialogue).toHaveTextContent('partenaire.example');
    expect(dialogue).toHaveTextContent('limites.json');
    expect(dialogue).toHaveTextContent('site-principal.example');
    const valider = within(dialogue).getByRole('button', { name: 'Autoriser ces liens' });
    await user.type(within(dialogue).getByRole('textbox', { name: /Pourquoi/ }), 'trop peu');
    expect(valider).toBeDisabled();
    await user.type(within(dialogue).getByRole('textbox', { name: /Pourquoi/ }), ' mais voulu');
    await user.click(valider);
    await user.type(await screen.findByRole('textbox', { name: /Code de l’application/ }), '123456');
    await user.click(screen.getByRole('button', { name: 'Confirmer' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(async () => expect((await groupes())[0]).toHaveTextContent('Autorisés'));
    expect(within((await groupes())[0]!).queryByRole('button', { name: /^Autoriser/ })).toBeNull();
    expect(screen.getByRole('list', { name: 'Autorisations passées' })).toHaveTextContent('trop peu mais voulu');
    expect(vus.map((v) => v.code)).toEqual([null, '123456']);
    expect(vus[1]!.corps).toEqual({ motif: 'trop peu mais voulu', hotes: ['envoi-demo.example', 'partenaire.example'] });
    // Le bouton a disparu : le clavier repart du titre de la section, jamais du vide.
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Messages retenus à cause de leurs liens' })).toHaveFocus());
  });

  it('code abandonné : rien n’est autorisé, la raison reste dans la fenêtre', async () => {
    const user = await ouvrir();
    await user.click(within((await groupes())[0]!).getByRole('button', { name: /^Autoriser ces liens/ }));
    const dialogue = await screen.findByRole('dialog', { name: 'Autoriser ces liens ?' });
    await user.type(within(dialogue).getByRole('textbox', { name: /Pourquoi/ }), 'Lien voulu par le responsable');
    await user.click(within(dialogue).getByRole('button', { name: 'Autoriser ces liens' }));
    await screen.findByRole('textbox', { name: /Code de l’application/ });
    await user.keyboard('{Escape}');
    expect(await within(dialogue).findByRole('alert')).toHaveTextContent('Rien n’a été autorisé');
    expect(within(dialogue).getByRole('textbox', { name: /Pourquoi/ })).toHaveValue('Lien voulu par le responsable');
    expect(liensDemo('cmp-01').retenus[0]!.autorise).toBe(false);
  });

  it('sans le droit : aucun bouton, et l’écran dit qui peut autoriser', async () => {
    await ouvrir('cmp-02');
    expect(await groupes()).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /^Autoriser/ })).toBeNull();
    expect(screen.getByText(/propriétaire de l’espace.*opérateur de la plateforme/)).toBeInTheDocument();
  });

  it('un bandeau annonce les messages retenus dès l’ouverture et mène à l’onglet', async () => {
    const user = userEvent.setup();
    await renderScreen(<CampagneSuiviPage />, { path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-01', handlers });
    const bandeau = await screen.findByTestId('bandeau-liens');
    expect(bandeau).toHaveTextContent('17 messages retenus à cause de leurs liens');
    await user.click(within(bandeau).getByRole('button', { name: 'Voir les liens' }));
    expect(screen.getByRole('tab', { name: /^Liens/ })).toHaveAttribute('aria-selected', 'true');
  });

  it('vide, et mode « avertir » expliqué', async () => {
    await ouvrir('cmp-03', [http.get(LIENS, () => HttpResponse.json({ ...liensDemo('cmp-03'), mode: 'avertir' }))]);
    expect(await screen.findByText('Aucun message retenu')).toBeInTheDocument();
    expect(screen.getByText('Aucune autorisation donnée pour cette campagne.')).toBeInTheDocument();
    expect(screen.getByText(/signale les liens à risque sans retenir/)).toBeInTheDocument();
    expect(screen.queryByTestId('bandeau-liens')).toBeNull();
  });

  it('chargement', async () => {
    await ouvrir('cmp-01', [http.get(LIENS, () => new Promise<never>(() => {}))]);
    expect(await screen.findByRole('status', { name: 'Chargement des liens' })).toHaveAttribute('aria-busy', 'true');
  });

  it('erreur, puis « Réessayer »', async () => {
    let panne = true;
    const user = await ouvrir('cmp-01', [http.get(LIENS, () => (panne ? HttpResponse.json({ message: 'x' }, { status: 500 }) : HttpResponse.json(liensDemo('cmp-01'))))]);
    const bouton = await screen.findByRole('button', { name: 'Réessayer' });
    panne = false;
    await user.click(bouton);
    expect(await groupes()).toHaveLength(3);
  });

  it('refusé (403) : aucun message ni bouton', async () => {
    await ouvrir('cmp-01', [http.get(LIENS, () => HttpResponse.json({ error: 'forbidden', message: 'non' }, { status: 403 }))]);
    expect(await screen.findByText('code HTTP 403')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Autoriser/ })).toBeNull();
  });
});
