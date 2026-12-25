/** Recette, suites 7 : un STOP étendu ou un arrêt ne s'affirme jamais à tort, et son échec se dit toujours. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { demoDb } from '@/demo/base';
import { handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as messages } from '@/demo/handlers/envoi/creation.handlers';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { MessagesTypesPage } from '@/features/envoi/messages/MessagesTypesPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import { LienApporteurPage } from '@/features/apporteurs/LienApporteurPage';
import { ToutArreter } from '@/features/socle/ToutArreter';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

beforeEach(() => { demoDb.reinitialiser(); });
afterEach(() => { act(() => { onlineManager.setOnline(true); }); notes.success.mockReset(); notes.error.mockReset(); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const INCONNU = /nous ne savons pas si/;
const CLASSER = '/envoi/reponses/:id/classer';
const fenetre = () => within(screen.getByRole('dialog'));
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const cliquerDedans = async (nom: string | RegExp) => { await userEvent.click(fenetre().getByRole('button', { name: nom })); };
const dits = () => JSON.stringify([...notes.success.mock.calls, ...notes.error.mock.calls]);
const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });

/** Une demande dont le test choisit l'instant et le contenu de la réponse ; statut 0 : réponse perdue. */
function retenue(chemin: string) {
  const attente: ((r: Response) => void)[] = [];
  const recues: unknown[] = [];
  const handler = http.post(apiUrl(chemin), async ({ request }) => {
    const reponse = new Promise<Response>((ok) => { attente.push(ok); });
    recues.push(await request.clone().json().catch(() => null));
    return reponse;
  });
  const rendre = async (statut: number, corps: object = {}) => {
    await waitFor(() => { expect(attente).not.toHaveLength(0); });
    await act(async () => { attente.shift()!(statut === 0 ? HttpResponse.error() : HttpResponse.json(corps, { status: statut })); await Promise.resolve(); });
  };
  return { handler, recues, rendre };
}

let vueCourante: Awaited<ReturnType<typeof renderScreen>>;
const monter = async (ecran: ReactNode, path: string, handlers: HttpHandler[], url = path) =>
  vueCourante = await renderScreen(ecran, { path, url, handlers: [...handlers, OWNER], consoleFeatures: 'open', landingRoutes: ['/', '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees', '/envoi/campagnes', '/envoi/campagnes/messages', '/apporteurs', '/apporteurs/$apporteurId'].filter((d) => d !== path) });

const premiere = () => demoDb.reponses.tous().find((r) => !r.traitee && r.classement !== 'a_rattacher')!;
const resume = (extension?: string) => ({ ...premiere(), traitee: true, classement: 'stop', resume_crm: { classement: 'stop', le: '2026-12-24T09:00:00Z', lien: '/x', tache: null, opposition: true, ...(extension ? { extension_organisation: extension } : {}) } });
const ouvrirStop = async (page: 'recues' | 'traitees', handlers: HttpHandler[], etendre = true) => {
  if (page === 'recues') {
    await monter(<ReponsesPage />, '/envoi/reponses', [...handlers, ...reponses]);
  } else {
    demoDb.reponses.modifier(premiere().id, { traitee: true, classement: 'refus' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', [...handlers, ...reponses]);
    await userEvent.click((await screen.findAllByRole('button', { name: /^Corriger le classement/ }))[0]!);
  }
  await (page === 'recues' ? cliquer('STOP') : cliquerDedans('STOP'));
  if (etendre) await userEvent.click(fenetre().getByRole('checkbox', { name: /^Étendre à toute l’organisation/ }));
  await cliquerDedans('Confirmer le STOP');
};

describe('1. STOP étendu à toute l’organisation : l’écran dit ce que le serveur a vraiment enregistré', () => {
  it.each([
    ['recues', 'enregistree', /L’entreprise n’est plus à démarcher/], ['recues', 'entreprise_inconnue', /n’a pas pu être enregistrée : aucune entreprise certaine/], ['recues', 'sans_siren', /n’a pas pu être enregistrée : cette entreprise n’a pas de SIREN/],
    ['traitees', 'enregistree', /L’entreprise n’est plus à démarcher/], ['traitees', 'sans_siren', /n’a pas pu être enregistrée : cette entreprise n’a pas de SIREN/],
  ] as const)('%s, %s', async (page, etat, texte) => {
    const envoi = retenue(CLASSER);
    await ouvrirStop(page, [envoi.handler]);
    await envoi.rendre(200, resume(etat));
    expect((await screen.findByText(texte)).closest('[role="status"]')).not.toBeNull();
    expect(envoi.recues[0]).toMatchObject({ classement: 'stop', toute_organisation: true });
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('sans extension demandée, l’écran n’en parle pas', async () => {
    await ouvrirStop('recues', [http.post(apiUrl(CLASSER), () => HttpResponse.json(resume()))], false);
    expect(await screen.findByText(/La personne est mise à l’écart/)).toBeVisible();
    expect(screen.queryByText(/entreprise/)).toBeNull();
  });

  it.each(['recues', 'traitees'] as const)('réponse perdue, STOP relu (%s) : l’extension reste inconnue, la fenêtre reste et se confirme de nouveau', async (page) => {
    let n = 0;
    await ouvrirStop(page, [http.post(apiUrl(CLASSER), ({ params }) => {
      n += 1;
      demoDb.reponses.modifier(String(params['id']), { traitee: true, classement: 'stop' });
      return n === 1 ? HttpResponse.error() : HttpResponse.json(resume('sans_siren'));
    })]);
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    await pause();
    expect(fenetre().getByRole('checkbox')).toBeChecked();
    expect(notes.success).not.toHaveBeenCalled();
    await cliquerDedans('Confirmer le STOP');
    expect(await screen.findByText(/n’a pas pu être enregistrée/)).toBeVisible();
    expect(n).toBe(2);
  });

  it('la démo suit le serveur : l’entreprise sans fiche n’est pas étendue, et le registre des personnes ne change pas pour les autres', async () => {
    const avant = demoDb.opposition.compter();
    // La fiche disparaît quand la demande arrive : la case n'est plus proposée si l'entreprise est inconnue dès l'ouverture (suites 8).
    await ouvrirStop('recues', [http.post(apiUrl(CLASSER), ({ params }) => { demoDb.reponses.modifier(String(params['id']), { organisation: 'Organisation sans fiche', destinataire_id: null }); return undefined; })]);
    expect(await screen.findByText(/n’a pas pu être enregistrée/)).toBeVisible();
    expect(demoDb.opposition.compter()).toBe(avant + 1);
  });
});

describe('2. « Tout arrêter »', () => {
  const ACTIF = { etat: 'actif', feu: 'vert', depuis: '2026-12-24T09:00:00Z', par: null, motif: null };
  const ouvrir = async (handlers: HttpHandler[]) => {
    await monter(<ToutArreter />, '/x', handlers);
    await cliquer('Tout arrêter');
    await cliquerDedans('Arrêter tous les envois');
  };

  it('la fenêtre ne se ferme pas pendant l’envoi ; réponse perdue : ni « arrêté » ni « pas arrêté », et on redemande', async () => {
    const envoi = retenue('/envoi/arret-general');
    let lectures = 0;
    await ouvrir([envoi.handler, http.get(apiUrl('/envoi/etat'), () => { lectures += 1; return HttpResponse.json(ACTIF); })]);
    await userEvent.keyboard('{Escape}');
    await cliquerDedans('Ne rien changer');
    expect(fenetre().getByRole('status')).toHaveTextContent(/cette fenêtre reste ouverte/);
    const avant = lectures;
    await envoi.rendre(0);
    const alerte = await fenetre().findByRole('alert');
    expect(alerte).toHaveTextContent(INCONNU);
    expect(alerte).toHaveTextContent(/sans risque/);
    expect(dits()).not.toMatch(/n’ont pas pu être arrêtés/);
    await waitFor(() => { expect(lectures).toBeGreaterThan(avant); });
    expect(notes.success).not.toHaveBeenCalled();
    await cliquerDedans('Arrêter tous les envois');
    await envoi.rendre(200, { ...ACTIF, etat: 'arrete', feu: 'rouge' });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(envoi.recues).toHaveLength(2);
  });

  it('réponse perdue mais envois arrêtés : l’état relu le confirme', async () => {
    let arrete = false;
    await ouvrir([http.post(apiUrl('/envoi/arret-general'), () => { arrete = true; return HttpResponse.error(); }), http.get(apiUrl('/envoi/etat'), () => HttpResponse.json(arrete ? { ...ACTIF, etat: 'arrete', feu: 'rouge' } : ACTIF))]);
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(notes.success).toHaveBeenCalledWith(expect.stringMatching(/^C’est confirmé/));
  });

  it.each([['relecture perdue aussi : rien n’est confirmé, la fenêtre reste', false], ['témoin, relecture réussie après la demande : confirmé', true]])('état « arrêté » déjà en cache, demande perdue ; %s', async (_nom, relecture) => {
    let coupe = false;
    const vue = await monter(<ToutArreter />, '/x', [
      http.get(apiUrl('/envoi/etat'), () => (coupe && !relecture ? HttpResponse.error() : HttpResponse.json({ ...ACTIF, etat: 'arrete', feu: 'rouge' }))),
      http.post(apiUrl('/envoi/arret-general'), () => { coupe = true; return HttpResponse.error(); }),
    ]);
    await cliquer('Tout arrêter');
    await waitFor(() => { expect(vue.queryClient.getQueryData(['envoi', 'etat'])).toMatchObject({ etat: 'arrete' }); });
    await pause();
    await cliquerDedans('Arrêter tous les envois');
    if (relecture) {
      await waitFor(() => { expect(notes.success).toHaveBeenCalledTimes(1); });
      expect(screen.queryByRole('dialog')).toBeNull();
      return;
    }
    await waitFor(() => { expect(coupe).toBe(true); });
    await pause();
    expect(notes.success).not.toHaveBeenCalled();
    expect(fenetre().getByRole('alert')).toHaveTextContent(INCONNU);
  });

  it('refus du serveur : dit comme avant, la fenêtre reste', async () => {
    await ouvrir([http.post(apiUrl('/envoi/arret-general'), () => HttpResponse.json({}, { status: 500 })), getJson('/envoi/etat', ACTIF)]);
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(/n’ont pas pu être arrêtés/)); });
    expect(fenetre().queryByText(INCONNU)).toBeNull();
  });

  it('hors ligne : dit que l’arrêt n’est pas encore demandé', async () => {
    const envoi = retenue('/envoi/arret-general');
    await monter(<ToutArreter />, '/x', [envoi.handler, getJson('/envoi/etat', ACTIF)]);
    await cliquer('Tout arrêter');
    act(() => { onlineManager.setOnline(false); });
    await cliquerDedans('Arrêter tous les envois');
    expect(await fenetre().findByRole('status')).toHaveTextContent(/l’arrêt n’est pas encore demandé, les envois continuent/);
    expect(envoi.recues).toHaveLength(0);
    act(() => { onlineManager.setOnline(true); });
    await envoi.rendre(200, { ...ACTIF, etat: 'arrete', feu: 'rouge' });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  });
});

const suivi = (statut: 'programmee' | 'en_cours', handlers: HttpHandler[]) => {
  const c = demoDb.campagnes.tous().find((x) => x.statut === 'en_cours')!;
  demoDb.campagnes.modifier(c.id, { statut });
  return monter(<CampagneSuiviPage />, '/envoi/campagnes/$campagneId', [...handlers, ...campagnes], `/envoi/campagnes/${String(c.id)}`);
};

it('3. « Lancer » hors ligne : rien ne part, c’est dit, et rien ne part tout seul au retour du réseau', async () => {
  const envoi = retenue('/envoi/campagnes/:id/lancer');
  await suivi('programmee', [envoi.handler]);
  await screen.findByRole('button', { name: 'Lancer' });
  act(() => { onlineManager.setOnline(false); });
  await cliquer('Lancer');
  expect(await screen.findByText(/Vous êtes hors ligne : rien n’est parti/)).toHaveAttribute('role', 'alert');
  expect(screen.queryByText(INCONNU)).toBeNull();
  act(() => { onlineManager.setOnline(true); });
  await pause();
  expect(envoi.recues).toHaveLength(0);
  await cliquer('Lancer');
  await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
  await envoi.rendre(500);
});

it('2 bis. pause d’une campagne : un état déjà en cache avant la demande perdue ne confirme rien', async () => {
  let coupe = false;
  const vue = await suivi('en_cours', [
    http.get(apiUrl('/envoi/campagnes/:id'), () => (coupe ? HttpResponse.error() : undefined)),
    http.post(apiUrl('/envoi/campagnes/:id/pause'), () => { coupe = true; return HttpResponse.error(); }),
  ]);
  await cliquer('Mettre en pause');
  const c = demoDb.campagnes.tous().find((x) => x.statut === 'en_cours' && vue.router.state.location.pathname.endsWith(String(x.id)))!;
  demoDb.campagnes.modifier(c.id, { statut: 'en_pause' });
  await act(async () => { await vue.queryClient.refetchQueries({ queryKey: ['envoi'] }); });
  await pause();
  await cliquerDedans('Mettre en pause');
  await waitFor(() => { expect(coupe).toBe(true); });
  await pause();
  expect(notes.success).not.toHaveBeenCalled();
  expect(fenetre().getByRole('alert')).toHaveTextContent(INCONNU);
});

describe('4. la réussite se dit sans attendre la relecture de la liste', () => {
  /** Lectures servies jusqu'au geste, puis sans réponse. */
  const figer = (chemin: string) => {
    const etat = { fige: false };
    return { etat, handler: http.get(apiUrl(chemin), () => (etat.fige ? new Promise<Response>(() => undefined) : undefined)) };
  };
  it('pause d’une campagne', async () => {
    const lecture = figer('/envoi/campagnes/:id');
    await suivi('en_cours', [lecture.handler]);
    await cliquer('Mettre en pause');
    lecture.etat.fige = true;
    await cliquerDedans('Mettre en pause');
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(notes.success).toHaveBeenCalledTimes(1);
  });
  it('lancement : dit tout de suite, et « Lancer » ne se rejoue pas tant que la page n’est pas relue', async () => {
    const lecture = figer('/envoi/campagnes/:id');
    await suivi('programmee', [lecture.handler]);
    await screen.findByRole('button', { name: 'Lancer' });
    lecture.etat.fige = true;
    await cliquer('Lancer');
    await waitFor(() => { expect(notes.success).toHaveBeenCalledTimes(1); });
    expect(screen.getByRole('button', { name: 'Lancer' })).toBeDisabled();
  });
  it('archivage d’un message', async () => {
    const lecture = figer('/envoi/messages');
    await monter(<MessagesTypesPage />, '/envoi/campagnes/messages', [lecture.handler, ...messages]);
    await userEvent.click((await screen.findAllByRole('button', { name: /^Archiver / }))[0]!);
    lecture.etat.fige = true;
    await cliquerDedans('Archiver le message');
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  });
});

it('5. répondre : réponse perdue, on ne dit pas « réessayez », le texte reste', async () => {
  await monter(<ReponsesPage />, '/envoi/reponses', [http.post(apiUrl('/envoi/reponses/:id/repondre'), () => HttpResponse.error()), ...reponses]);
  await userEvent.type(await screen.findByRole('textbox', { name: 'Votre réponse' }), 'Bonjour');
  await cliquer('Envoyer la réponse');
  const alerte = await screen.findByRole('alert');
  expect(alerte).toHaveTextContent(INCONNU);
  expect(alerte).toHaveTextContent(/deux fois/);
  expect(alerte).not.toHaveTextContent(/n’a pas pu partir|réessayez/);
  expect(screen.getByRole('textbox', { name: 'Votre réponse' })).toHaveValue('Bonjour');
});

describe('6. STOP ouvert : la fenêtre reste sur la personne choisie', () => {
  const titre = () => screen.getByRole('dialog').textContent;
  it.each([['une nouvelle réponse arrive en tête', false], ['la réponse quitte la liste', true]])('%s', async (_nom, partie) => {
    const vue = await monter(<ReponsesPage />, '/envoi/reponses', reponses);
    await cliquer('STOP');
    const avant = titre();
    const lignes = () => within(screen.getByRole('list', { name: 'Réponses à traiter', hidden: true })).getAllByRole('button', { hidden: true }).length;
    const nombre = lignes();
    act(() => {
      if (partie) for (const r of demoDb.reponses.tous()) demoDb.reponses.modifier(r.id, { traitee: true });
      else demoDb.reponses.ajouter({ ...premiere(), id: 'rep-zz', prenom: 'ZZ', nom: 'Nouvelle', recue_le: '2030-01-01T00:00:00Z', suggestion: { classement: 'interesse', confiance: 99 } });
    });
    await act(async () => { await vue.queryClient.refetchQueries({ queryKey: ['envoi', 'reponses', 'liste'] }); });
    await pause();
    if (!partie) expect(lignes()).toBe(nombre + 1);
    expect(titre()).toBe(avant);
    await cliquerDedans('Annuler');
    expect(screen.queryByRole('dialog')).toBeNull();
    if (!partie) expect(screen.getByRole('article')).not.toHaveAccessibleName(/ZZ/);
  });
});

describe('7. page quittée pendant un geste : l’échec ou l’inconnu se dit, sans nommer personne', () => {
  const quitter = async () => { await act(async () => { await vueCourante.router.navigate({ to: '/' }); }); };
  it.each([
    ['recues', 500, /^Le STOP n’a pas été enregistré/], ['recues', 0, /STOP.*nous ne savons pas/], ['traitees', 500, /^Le STOP n’a pas été enregistré/], ['traitees', 0, /STOP.*nous ne savons pas/],
  ] as const)('STOP (%s), statut %i', async (page, statut, texte) => {
    const envoi = retenue(CLASSER);
    const { nom } = premiere();
    await ouvrirStop(page, [envoi.handler], false);
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    await quitter();
    await envoi.rendre(statut);
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(texte)); });
    expect(dits()).not.toContain(String(nom));
  });
  it('STOP enregistré mais extension impossible : dit aussi', async () => {
    const envoi = retenue(CLASSER);
    await ouvrirStop('recues', [envoi.handler]);
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    await quitter();
    await envoi.rendre(200, resume('sans_siren'));
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(/n’a pas pu être enregistrée/)); });
  });
  it.each([[500, /^La campagne n’a pas été arrêtée/], [0, /campagne.*nous ne savons pas/]] as const)('arrêt d’une campagne, statut %i', async (statut, texte) => {
    const envoi = retenue('/envoi/campagnes/:id/arreter');
    await suivi('en_cours', [envoi.handler]);
    await cliquer('Arrêter');
    await cliquerDedans('Arrêter la campagne');
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    await quitter();
    await envoi.rendre(statut);
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(texte)); });
  });
  it('page restée ouverte : l’échec ne se dit qu’une fois, dans la fenêtre', async () => {
    await ouvrirStop('recues', [http.post(apiUrl(CLASSER), () => HttpResponse.json({}, { status: 500 }))], false);
    expect(await fenetre().findByRole('alert')).toBeVisible();
    expect(notes.error).not.toHaveBeenCalled();
  });
});

it('8. lien apporteur, console fermée : le 404 général n’est pas « pas encore dans le CRM »', async () => {
  const uuid = '00000000-0000-4000-8000-000000000001';
  await monter(<LienApporteurPage />, '/reseau/lien/$uuid', [http.get(apiUrl(`/crm/reseau/lien/${uuid}`), () => HttpResponse.json({ message: 'Not Found' }, { status: 404 }))], `/reseau/lien/${uuid}`);
  expect(await screen.findByText(/Ce lien ne peut pas être ouvert pour le moment/)).toHaveAttribute('role', 'alert');
  expect(screen.queryByText(/pas encore dans le CRM/)).toBeNull();
});
