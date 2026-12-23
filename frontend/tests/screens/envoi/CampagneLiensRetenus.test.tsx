/**
 * ENV-L5B (écran) — messages retenus par le contrôle des liens : motifs en français simple, sites concernés,
 * geste « Autoriser ces liens » (droit, motif, confirmation forte), trace, et les cinq états.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { toast } from 'sonner';
import { MESSAGE_REFUS } from '@/lib/api';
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
  afterEach(() => vi.restoreAllMocks());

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

  // --- relecture de #1046 ---

  it('hôte suspendu, muet ou pas encore contrôlé : phrase propre, rien à corriger ni à autoriser', async () => {
    await ouvrir('cmp-04');
    const [suspendu, mort, attente] = await groupes();
    expect(suspendu).toHaveTextContent('Départs suspendus');
    expect(suspendu).toHaveTextContent('liste-noire.example est sur une liste noire');
    expect(suspendu).toHaveTextContent('opérateur de la plateforme');
    expect(mort).toHaveTextContent('desinscription.example ne répond pas');
    expect(mort).toHaveTextContent('repartiront seuls');
    expect(attente).toHaveTextContent('envoi-demo.example n’a pas de contrôle récent');
    expect(attente).toHaveTextContent('repartiront seuls');
    for (const g of [suspendu!, mort!, attente!]) {
      expect(within(g).queryByRole('button', { name: /^Autoriser/ })).toBeNull();
      expect(g).not.toHaveTextContent(/Corrigez le message|Non autorisables|défaut qui ne vient pas/);
    }
    expect(document.body.textContent).not.toMatch(/hote_suspendu|lien_injoignable|controle_en_attente/);
  });

  it('mode « avertir » : dit aussi ce qui est retenu quand même', async () => {
    await ouvrir('cmp-04', [http.get(LIENS, () => HttpResponse.json({ ...liensDemo('cmp-04'), mode: 'avertir' }))]);
    expect(await screen.findByText(/signale les liens à risque sans retenir.*sauf.*liste noire.*désinscription/)).toBeInTheDocument();
  });

  async function autoriserPremier(user: ReturnType<typeof userEvent.setup>) {
    await user.click(within((await groupes())[0]!).getByRole('button', { name: /^Autoriser ces liens/ }));
    const dialogue = await screen.findByRole('dialog', { name: 'Autoriser ces liens ?' });
    await user.type(within(dialogue).getByRole('textbox', { name: /Pourquoi/ }), 'Lien voulu par le responsable');
    await user.click(within(dialogue).getByRole('button', { name: 'Autoriser ces liens' }));
    return dialogue;
  }

  it('autorisation réussie mais rechargement en échec : le succès est annoncé, la fenêtre ne se rouvre pas', async () => {
    const succes = vi.spyOn(toast, 'success');
    let panne = false;
    const user = await ouvrir('cmp-01', [
      http.get(LIENS, () => (panne ? HttpResponse.json({ message: 'x' }, { status: 500 }) : HttpResponse.json(liensDemo('cmp-01')))),
    ]);
    await autoriserPremier(user);
    await user.type(await screen.findByRole('textbox', { name: /Code de l’application/ }), '123456');
    panne = true;
    await user.click(screen.getByRole('button', { name: 'Confirmer' }));
    const reessayer = await screen.findByRole('button', { name: 'Réessayer' });
    expect(succes).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole('dialog')).toBeNull();
    panne = false;
    await user.click(reessayer);
    await waitFor(async () => expect((await groupes())[0]).toHaveTextContent('Autorisés'));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('autorisation réussie, rechargement sans fin : succès annoncé tout de suite, groupe déjà « Autorisés »', async () => {
    const succes = vi.spyOn(toast, 'success');
    let bloque = false;
    const user = await ouvrir('cmp-01', [http.get(LIENS, () => (bloque ? new Promise<never>(() => {}) : HttpResponse.json(liensDemo('cmp-01'))))]);
    await autoriserPremier(user);
    await user.type(await screen.findByRole('textbox', { name: /Code de l’application/ }), '123456');
    bloque = true;
    await user.click(screen.getByRole('button', { name: 'Confirmer' }));
    await waitFor(() => expect(succes).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect((await groupes())[0]).toHaveTextContent('Autorisés');
    expect(within((await groupes())[0]!).queryByRole('button', { name: /^Autoriser/ })).toBeNull();
  });

  it.each([
    ['anglais inconnu', { error: 'forbidden', message: 'Forbidden for this team.' }, MESSAGE_REFUS],
    ['refus propre au geste', { error: 'operateur_requis', message: 'Le forçage est réservé à l’opérateur de la plateforme.' }, 'Le forçage est réservé à l’opérateur de la plateforme.'],
  ])('403 au geste (%s) : toujours en français', async (_cas, corps, attendu) => {
    const user = await ouvrir('cmp-01', [http.post(api('/envoi/campagnes/:id/forcer-liens'), () => HttpResponse.json(corps, { status: 403 }))]);
    const dialogue = await autoriserPremier(user);
    expect(await within(dialogue).findByRole('alert')).toHaveTextContent(attendu);
    expect(dialogue).not.toHaveTextContent('Forbidden');
  });

  // --- finitions ---

  /** Un seul groupe, tenu par l'état d'un site, avec d'autres motifs au besoin. */
  const unGroupe = (raison: 'hote_suspendu' | 'lien_injoignable' | 'controle_en_attente', autres: Array<{ code: 'hors_domaine' | 'premier_message' | 'site_principal'; hote: string | null }>, extra: Partial<ReturnType<typeof liensDemo>> = {}) => {
    const base = liensDemo('cmp-04');
    const modele = base.retenus.find((g) => g.raison_refus === raison)!;
    return http.get(LIENS, () => HttpResponse.json({ ...base, ...extra, retenus: [{ ...modele, motifs: [...autres, ...modele.motifs] }] }));
  };

  it('lien hors domaine ET injoignable : il faudra encore l’autoriser, jamais « repartiront seuls »', async () => {
    await ouvrir('cmp-04', [unGroupe('lien_injoignable', [{ code: 'hors_domaine', hote: 'desinscription.example' }])]);
    const [g] = await groupes();
    expect(g).toHaveTextContent('n’est pas votre domaine d’envoi');
    expect(g).toHaveTextContent('ne répond pas');
    expect(g).toHaveTextContent(/une fois .*il faudra encore autoriser ces liens/i);
    expect(g).not.toHaveTextContent(/repartiront seuls|Rien à autoriser/);
  });

  it('lien vers le site principal ET injoignable : il faut le retirer, jamais « repartiront seuls »', async () => {
    await ouvrir('cmp-04', [unGroupe('lien_injoignable', [{ code: 'site_principal', hote: 'site-principal.example' }])]);
    const [g] = await groupes();
    expect(g).toHaveTextContent('reste refusé, même autorisé. Retirez-le du message.');
    expect(g).not.toHaveTextContent(/repartiront seuls|encore autoriser/);
  });

  it('hôte suspendu, listes éteintes : dit que la surveillance est éteinte et que la reprise attend son rallumage', async () => {
    await ouvrir('cmp-04', [unGroupe('hote_suspendu', [], { surveillance_active: false })]);
    const [g] = await groupes();
    expect(g).toHaveTextContent('Départs suspendus');
    expect(g).toHaveTextContent(/surveillance des listes noires est éteinte/);
    expect(g).toHaveTextContent(/reprise attend .*rallumée/);
  });

  it('hôte suspendu, listes allumées : ne parle pas de surveillance éteinte', async () => {
    await ouvrir('cmp-04', [unGroupe('hote_suspendu', [], { surveillance_active: true })]);
    expect((await groupes())[0]).not.toHaveTextContent('éteinte');
  });

  it('409 au geste (site retenu entre-temps) : la phrase du serveur s’affiche, rien n’est autorisé', async () => {
    const message = 'Rien n’a été autorisé. Un site ne répond pas : partenaire.example. Réessayez quand il répondra.';
    const user = await ouvrir('cmp-01', [http.post(api('/envoi/campagnes/:id/forcer-liens'), () => HttpResponse.json({ error: 'lien_injoignable', message }, { status: 409 }))]);
    const dialogue = await autoriserPremier(user);
    expect(await within(dialogue).findByRole('alert')).toHaveTextContent(message);
    expect(screen.queryByRole('textbox', { name: /Code de l’application/ })).toBeNull();
  });
});
