/** Recette, suites 8 : étendre un STOP après coup, confirmer après deux réponses perdues, dire un échec au clavier. Données FICTIVES (dépôt public). */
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
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import { FilMessages } from '@/features/envoi/reponses/composants/FilMessages';
import { ToutArreter } from '@/features/socle/ToutArreter';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

beforeEach(() => { demoDb.reinitialiser(); });
afterEach(() => { act(() => { onlineManager.setOnline(true); }); notes.success.mockReset(); notes.error.mockReset(); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const INCONNU = /nous ne savons pas si/;
const CLASSER = '/envoi/reponses/:id/classer';
const ETENDRE = /^Étendre à toute l’organisation/;
const fenetre = () => within(screen.getByRole('dialog'));
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const cliquerDedans = async (nom: string | RegExp) => { await userEvent.click(fenetre().getByRole('button', { name: nom })); };
const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });
const fermee = () => waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });

/** Des demandes dont le test choisit l'instant et le contenu de la réponse ; statut 0 : réponse perdue. */
function retenue(chemin: string, methode: 'get' | 'post' = 'post') {
  const attente: ((r: Response) => void)[] = [];
  const recues: unknown[] = [];
  const handler = http[methode](apiUrl(chemin), async ({ request }) => {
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

const monter = (ecran: ReactNode, path: string, handlers: HttpHandler[], url = path) =>
  renderScreen(ecran, { path, url, handlers: [...handlers, OWNER], consoleFeatures: 'open', landingRoutes: ['/', '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees', '/envoi/campagnes', '/envoi/campagnes/messages'].filter((d) => d !== path) });

const premiere = () => demoDb.reponses.tous().find((r) => !r.traitee && r.classement !== 'a_rattacher')!;
const connue = () => demoDb.entreprises.tous().find((e) => e.siren)!;
const exclues = () => demoDb.zone<{ id: string; siren: string }>('reponses', 'ne_pas_demarcher').tous().map((x) => x.siren);
const resume = (extension: string) => ({ ...premiere(), traitee: true, classement: 'stop', resume_crm: { classement: 'stop', le: '2026-12-24T09:00:00Z', lien: '/x', tache: null, opposition: true, extension_organisation: extension } });

/** Une seule ligne « STOP » dans les réponses traitées, jamais étendue. */
const traitees = async (organisation: string | null, handlers: HttpHandler[] = []) => {
  for (const r of demoDb.reponses.tous()) demoDb.reponses.modifier(r.id, { traitee: false });
  demoDb.reponses.modifier(premiere().id, { traitee: true, classement: 'stop', prenom: 'Zoe', nom: 'Test', organisation, destinataire_id: null });
  const vue = await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', [...handlers, ...reponses]);
  await screen.findByRole('listitem', { name: 'Réponse de Zoe Test' });
  return vue;
};
const ligne = () => within(screen.getByRole('listitem', { name: 'Réponse de Zoe Test', hidden: true }));

describe('1. réponses traitées : un STOP déjà classé s’étend à toute l’organisation', () => {
  it('le geste existe, l’état de l’entreprise est dit avant et après, et le STOP n’est ni annulé ni corrigé', async () => {
    const corps: unknown[] = [];
    await traitees(connue().denomination, [http.post(apiUrl(CLASSER), async ({ request }) => { corps.push(await request.clone().json()); return undefined; })]);
    expect(ligne().getByText(/pas encore exclue/)).toBeVisible();
    await cliquer(ETENDRE);
    expect(fenetre().getByText(new RegExp(connue().denomination))).toBeVisible();
    expect(corps).toHaveLength(0);
    await cliquerDedans(ETENDRE);
    expect(await screen.findByText(/L’entreprise n’est plus à démarcher/)).toBeVisible();
    await fermee();
    expect(corps).toEqual([{ classement: 'stop', toute_organisation: true }]);
    expect(await ligne().findByText(/Entreprise déjà exclue/)).toBeVisible();
    expect(ligne().queryByRole('button')).toBeNull();
    expect(exclues()).toEqual([connue().siren]);
  });

  it.each([['Organisation sans fiche', /aucune entreprise certaine/], [null, /aucune entreprise certaine/]])('extension impossible (%s) : pas de bouton, et la raison', async (organisation, raison) => {
    await traitees(organisation);
    expect(ligne().getByText(raison)).toHaveTextContent(/impossible/);
    expect(ligne().queryByRole('button')).toBeNull();
  });

  it('exclusion qui peut prendre fin : dite, et le geste reste', async () => {
    const r = premiere();
    await traitees(connue().denomination, [http.get(apiUrl('/envoi/reponses'), () => HttpResponse.json({ data: [{ ...r, prenom: 'Zoe', nom: 'Test', classement: 'stop', traitee: true, extension_stop: { etat: 'possible', exclue: true, organisation: 'X' } }], par_file: { a_traiter: 0, a_rattacher: 0, traitees: 1 } }))]);
    expect(ligne().getByText(/peut prendre fin/)).toBeVisible();
    expect(ligne().getByRole('button', { name: ETENDRE })).toBeVisible();
  });

  it('le serveur ne peut plus étendre : dit, jamais une réussite', async () => {
    await traitees(connue().denomination, [http.post(apiUrl(CLASSER), () => HttpResponse.json(resume('sans_siren')))]);
    await cliquer(ETENDRE);
    await cliquerDedans(ETENDRE);
    expect(await screen.findByText(/n’a pas pu être enregistrée : cette entreprise n’a pas de SIREN/)).toBeVisible();
  });

  it('réponse perdue, rien d’enregistré : la fenêtre reste et l’extension se redemande ; hors ligne : dit que rien n’est parti', async () => {
    const envoi = retenue(CLASSER);
    await traitees(connue().denomination, [envoi.handler]);
    await cliquer(ETENDRE);
    await cliquerDedans(ETENDRE);
    await userEvent.keyboard('{Escape}');
    expect(fenetre().getByRole('status')).toHaveTextContent(/cette fenêtre reste ouverte/);
    await envoi.rendre(0);
    const alerte = await fenetre().findByRole('alert');
    expect(alerte).toHaveTextContent(INCONNU);
    expect(alerte).toHaveTextContent(/Redemandez l’extension/);
    act(() => { onlineManager.setOnline(false); });
    await cliquerDedans(ETENDRE);
    expect(await fenetre().findByRole('status')).toHaveTextContent(/hors ligne : rien n’est encore parti/);
    act(() => { onlineManager.setOnline(true); });
    await envoi.rendre(200, resume('enregistree'));
    expect(await screen.findByText(/L’entreprise n’est plus à démarcher/)).toBeVisible();
    expect(envoi.recues).toHaveLength(2);
  });

  it('réponse perdue mais extension enregistrée : l’état relu le confirme', async () => {
    await traitees(connue().denomination, [http.post(apiUrl(CLASSER), () => {
      demoDb.zone<{ id: string; siren: string }>('reponses', 'ne_pas_demarcher').ajouter({ id: connue().siren, siren: connue().siren });
      return HttpResponse.error();
    })]);
    await cliquer(ETENDRE);
    await cliquerDedans(ETENDRE);
    expect(await screen.findByText(/L’entreprise n’est plus à démarcher/)).toBeVisible();
    await fermee();
  });

  it.each([[500, /^L’extension à toute l’organisation n’a pas été enregistrée/], [0, /extension.*nous ne savons pas/i]] as const)('page quittée, statut %i : l’échec se dit, sans mettre en doute le STOP de la personne', async (statut, texte) => {
    const envoi = retenue(CLASSER);
    const vue = await traitees(connue().denomination, [envoi.handler]);
    await cliquer(ETENDRE);
    await cliquerDedans(ETENDRE);
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    await act(async () => { await vue.router.navigate({ to: '/' }); });
    await envoi.rendre(statut);
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(texte)); });
    expect(JSON.stringify(notes.error.mock.calls)).not.toMatch(/n’est pas encore à l’écart|Zoe/);
  });
});

describe('2. réponse sans fiche liée : la case suit ce que le serveur sait', () => {
  const sansFiche = (rattachee: boolean) => {
    const envoi = demoDb.destinataires.tous().find((d) => demoDb.entreprises.tous().some((e) => e.denomination === d.organisation && e.siren))!;
    const r = premiere();
    demoDb.reponses.modifier(r.id, { organisation: null, prenom: null, nom: null, destinataire_id: rattachee ? envoi.id : null });
    return { r, organisation: envoi.organisation! };
  };
  it('réponses reçues : l’envoi rattaché donne l’entreprise, la case la nomme et l’extension s’enregistre', async () => {
    const { r, organisation } = sansFiche(true);
    await monter(<ReponsesPage />, '/envoi/reponses', reponses);
    await userEvent.click(await screen.findByRole('button', { name: new RegExp(r.de.replace('.', '\\.')) }));
    await cliquer('STOP');
    await userEvent.click(await fenetre().findByRole('checkbox', { name: `Étendre à toute l’organisation (${organisation})` }));
    await cliquerDedans('Confirmer le STOP');
    expect(await screen.findByText(/L’entreprise n’est plus à démarcher/)).toBeVisible();
    expect(exclues()).toHaveLength(1);
  });
  it('réponses traitées, « Corriger » puis « STOP » : la case aussi', async () => {
    const { r, organisation } = sansFiche(true);
    demoDb.reponses.modifier(r.id, { traitee: true, classement: 'refus' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', reponses);
    await cliquer(`Corriger le classement de ${r.de}`);
    await cliquerDedans('STOP');
    expect(await fenetre().findByRole('checkbox', { name: `Étendre à toute l’organisation (${organisation})` })).not.toBeChecked();
  });
  it('aucune entreprise : pas de case, la raison est dite, et le STOP de la personne reste possible', async () => {
    const { r } = sansFiche(false);
    await monter(<ReponsesPage />, '/envoi/reponses', reponses);
    await userEvent.click(await screen.findByRole('button', { name: new RegExp(r.de.replace('.', '\\.')) }));
    await cliquer('STOP');
    expect(await fenetre().findByText(/impossible.*aucune entreprise certaine/)).toBeVisible();
    expect(fenetre().queryByRole('checkbox')).toBeNull();
    await cliquerDedans('Confirmer le STOP');
    expect(await screen.findByText(/La personne est mise à l’écart/)).toBeVisible();
  });
});

describe('3. deux réponses perdues de suite : une réussite relue se confirme quand même', () => {
  const ACTIF = { etat: 'actif', feu: 'vert', depuis: '2026-12-24T09:00:00Z', par: null, motif: null };
  const ARRETE = { ...ACTIF, etat: 'arrete', feu: 'rouge' };
  it.each([['confirmé', true], ['témoin, envois toujours actifs : rien n’est confirmé', false]])('« Tout arrêter », relecture arrivée pendant le second envoi : %s', async (_nom, arrete) => {
    const envoi = retenue('/envoi/arret-general');
    const lecture = retenue('/envoi/etat', 'get');
    await monter(<ToutArreter />, '/x', [envoi.handler, lecture.handler]);
    await cliquer('Tout arrêter');
    await lecture.rendre(200, ACTIF);
    await cliquerDedans('Arrêter tous les envois');
    await envoi.rendre(0);
    await fenetre().findByRole('alert');
    await cliquerDedans('Arrêter tous les envois');
    await waitFor(() => { expect(envoi.recues).toHaveLength(2); });
    await lecture.rendre(200, arrete ? ARRETE : ACTIF);
    await pause();
    expect(notes.success).not.toHaveBeenCalled();
    await envoi.rendre(0);
    await lecture.rendre(200, arrete ? ARRETE : ACTIF);
    await pause();
    expect(notes.success).toHaveBeenCalledTimes(arrete ? 1 : 0);
    expect(screen.queryByRole('dialog') === null).toBe(arrete);
  });
  it('pause d’une campagne', async () => {
    const envoi = retenue('/envoi/campagnes/:id/pause');
    const c = demoDb.campagnes.tous().find((x) => x.statut === 'en_cours')!;
    const vue = await monter(<CampagneSuiviPage />, '/envoi/campagnes/$campagneId', [envoi.handler, ...campagnes], `/envoi/campagnes/${String(c.id)}`);
    await cliquer('Mettre en pause');
    await cliquerDedans('Mettre en pause');
    await envoi.rendre(0);
    await fenetre().findByRole('alert');
    await cliquerDedans('Mettre en pause');
    demoDb.campagnes.modifier(c.id, { statut: 'en_pause' });
    await act(async () => { await vue.queryClient.refetchQueries({ queryKey: ['envoi'] }); });
    await pause();
    expect(notes.success).not.toHaveBeenCalled();
    await envoi.rendre(0);
    await waitFor(() => { expect(notes.success).toHaveBeenCalledWith('C’est confirmé : la campagne est en pause.'); });
  });
});

it.each([['liste', '/envoi/reponses'], ['fiche', '/envoi/reponses/:id']])('4. STOP étendu à la réponse perdue, puis relecture de la %s en erreur : la case cochée et le message restent', async (_nom, chemin) => {
  let casse = false;
  await monter(<ReponsesPage />, '/envoi/reponses', [
    http.get(apiUrl(chemin), () => (casse ? HttpResponse.json({}, { status: 500 }) : undefined)),
    http.post(apiUrl(CLASSER), () => { casse = true; return HttpResponse.error(); }), ...reponses,
  ]);
  await cliquer('STOP');
  await userEvent.click(await fenetre().findByRole('checkbox', { name: ETENDRE }));
  await cliquerDedans('Confirmer le STOP');
  expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
  await pause();
  expect(fenetre().getByRole('checkbox', { name: ETENDRE })).toBeChecked();
  expect(fenetre().getByRole('alert')).toHaveTextContent(INCONNU);
  // Témoin : fenêtre fermée, l'erreur de lecture se dit comme avant.
  await cliquerDedans('Annuler');
  expect(await screen.findByRole('button', { name: /Réessayer/ })).toBeVisible();
});

it('réponse reçue, STOP étendu à la réponse perdue mais enregistré : la relecture confirme le STOP et l’extension', async () => {
  const organisation = connue();
  demoDb.reponses.modifier(premiere().id, { organisation: organisation.denomination });
  await monter(<ReponsesPage />, '/envoi/reponses', [http.post(apiUrl(CLASSER), ({ params }) => {
    demoDb.reponses.modifier(String(params['id']), { traitee: true, classement: 'stop', organisation: organisation.denomination });
    demoDb.zone<{ id: string; siren: string }>('reponses', 'ne_pas_demarcher').ajouter({ id: organisation.siren, siren: organisation.siren });
    return HttpResponse.error();
  }), ...reponses]);
  await cliquer('STOP');
  await userEvent.click(await fenetre().findByRole('checkbox', { name: ETENDRE }));
  await cliquerDedans('Confirmer le STOP');
  await waitFor(() => { expect(notes.success).toHaveBeenCalledWith('C’est confirmé : le STOP est enregistré, et l’entreprise n’est plus à démarcher.'); });
  await fermee();
});

describe('7. fil des messages et classement au clavier', () => {
  it('adresse et date d’un message envoyé : gris assez foncé sur le fond teinté ; un message reçu garde le sien', () => {
    const message = (id: string, sens: 'envoye' | 'recu') => ({ id, sens, de: 'a@b.example', le: '2026-12-24T09:00:00Z', objet: 'o', corps: 'c' });
    return monter(<FilMessages fil={[message('1', 'envoye'), message('2', 'recu')]} />, '/x', []).then(() => {
      const [envoye, recu] = screen.getAllByRole('listitem').map((li) => li.querySelector('p')!.className);
      expect(envoye).toContain('text-slate-700');
      expect(envoye).not.toContain('text-slate-500');
      expect(recu).toContain('text-slate-500');
    });
  });

  it.each([[500, /n’a pas pu être enregistré/], [0, INCONNU]] as const)('classement au clavier en échec, statut %i : dit, et effacé au geste suivant', async (statut, texte) => {
    const envoi = retenue(CLASSER);
    const nom = `${premiere().prenom} ${premiere().nom}`;
    demoDb.reponses.modifier(premiere().id, { suggestion: { classement: 'interesse', confiance: 99 }, recue_le: '2030-01-01T00:00:00Z' });
    await monter(<ReponsesPage />, '/envoi/reponses', [envoi.handler, ...reponses]);
    await screen.findByRole('article', { name: `Réponse de ${nom}` });
    await userEvent.keyboard('1');
    await envoi.rendre(statut);
    const alerte = await screen.findByText(texte);
    expect(alerte).toHaveAttribute('role', 'alert');
    expect(alerte).toHaveTextContent(nom);
    await userEvent.keyboard('1');
    expect(screen.queryByText(texte)).toBeNull();
    await envoi.rendre(200, { ...premiere(), resume_crm: { classement: 'refus', le: '2026-12-24T09:00:00Z', lien: '/x', tache: null } });
    expect(await screen.findByText(/Résumé envoyé au CRM/)).toBeVisible();
  });
});
