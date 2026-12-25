/** Avant l'ouverture des envois : suites du verdict de #1149. Rien ne part pendant un STOP ni sous une ancienne forme, et l'écran dit vrai. Données FICTIVES (dépôt public). */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient } from '@tanstack/react-query';
import type { HttpHandler } from 'msw';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() }, Toaster: () => null }));

import { demoDb } from '@/demo/base';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

type Vue = Awaited<ReturnType<typeof renderScreen>>;
type Reponse = ReturnType<typeof demoDb.reponses.tous>[number];

const recus: string[] = [];
const espion = http.post(apiUrl('/envoi/reponses/:id/:geste'), async ({ params, request }) => {
  const { corps } = await request.clone().json() as { corps?: string };
  recus.push(`${String(params['geste'])} ${String(params['id'])}${corps === undefined ? '' : ` ${corps}`}`);
  return undefined;
});
const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const LISTES = { '/envoi/reponses': <ReponsesPage />, '/envoi/reponses/traitees': <ReponsesTraiteesPage /> } as const;

const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const aller = async (vue: Vue, to: string) => { await act(async () => { await vue.router.navigate({ to }); }); };
const nom = (n: number) => `Zoe Test-00${n}`;
const fiche = (n: number) => screen.findByRole('article', { name: `Réponse de ${nom(n)}` });
const champ = () => screen.getByLabelText('Votre réponse');
const ecrire = async (texte: string) => { await userEvent.type(champ(), texte); };
const envoyer = () => cliquer('Envoyer la réponse');
const demanderStop = async () => { await cliquer(/^STOP$/); await cliquer('Confirmer le STOP'); };
const erreurServeur = () => HttpResponse.json({}, { status: 500 });
const stopAilleurs = (n: number) => { demoDb.reponses.modifier(`rep-t-${n}`, { traitee: true, classement: 'stop' }); };
const memoire = (vue: Vue) => JSON.stringify([vue.queryClient.getMutationCache().getAll().map((m) => m.state.variables), vue.queryClient.getQueryCache().getAll().map((q) => q.state.data)]);

const monter = (depart: keyof typeof LISTES = '/envoi/reponses', handlers: HttpHandler[] = []) => renderScreen(LISTES[depart], {
  queryClient: new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 30_000 } } }), path: depart, url: depart, handlers: [...handlers, espion, ...reponses, OWNER], consoleFeatures: 'open',
  landingRoutes: ['/', '/login', '/envoi/reponses/a-rattacher', ...(Object.keys(LISTES) as (keyof typeof LISTES)[]).filter((d) => d !== depart).map((d) => ({ path: d, element: LISTES[d] }))],
});

/** Une porte fermée : la réponse du serveur attend `ouvrir()`. */
function porte() {
  let ouvrir = () => {};
  const attente = new Promise<void>((ok) => { ouvrir = ok; });
  return { attente, ouvrir: async () => { ouvrir(); await pause(); } };
}
const retenir = (n: number, geste: string, p: ReturnType<typeof porte>, rendre: () => Response | undefined = () => undefined) =>
  http.post(apiUrl(`/envoi/reponses/rep-t-${n}/${geste}`), async () => { await p.attente; return rendre(); });
/** La fiche `n` se lit normalement, sauf la première lecture après `retenir()` : faite tout de suite, elle n'arrive qu'à `ouvrir()`. */
function relecture(n: number) {
  const p = porte();
  let tenue = false;
  return {
    handler: http.get(apiUrl(`/envoi/reponses/rep-t-${n}`), async () => {
      if (!tenue) return undefined;
      tenue = false;
      const lue = { reponse: { ...demoDb.reponses.trouver(`rep-t-${n}`)! }, fil: [], suggestions_rattachement: [] };
      await p.attente;
      return HttpResponse.json(lue);
    }),
    retenir: () => { tenue = true; },
    ouvrir: p.ouvrir,
  };
}

/** `combien` réponses fictives, et elles seules. */
function semer(combien: number, valeurs: Partial<Reponse> = { traitee: false, classement: 'question' }): void {
  const modele = demoDb.reponses.tous()[0]!;
  // La démo les ajoute à la première lecture : déjà là, elles ne s'ajoutent pas.
  for (const id of ['rep-morin-autre', 'rep-demo-costa', 'rep-demo-perrin', 'rep-demo-meyer']) if (!demoDb.reponses.trouver(id)) demoDb.reponses.ajouter({ ...modele, id });
  for (const r of demoDb.reponses.tous()) demoDb.reponses.modifier(r.id, valeurs.traitee === true ? { traitee: false } : { traitee: true, classement: 'refus' });
  for (let n = 1; n <= combien; n++) {
    demoDb.reponses.ajouter({ ...modele, id: `rep-t-${n}`, prenom: 'Zoe', nom: `Test-00${n}`, de: `z${n}@essai.example`, organisation: demoDb.entreprises.tous().find((e) => e.siren)!.denomination, destinataire_id: null, suggestion: { classement: 'question', confiance: 80 }, recue_le: new Date(Date.UTC(2026, 0, 1) - n * 60_000).toISOString(), ...valeurs });
  }
}

beforeEach(() => { demoDb.reinitialiser(); recus.length = 0; });

describe('1. un STOP est en cours pour cette personne', () => {
  const EN_COURS = /Rien n’est parti : un STOP est en cours pour cette personne/;

  it.each([['la même réponse', 1], ['une autre réponse de la même adresse', 2]])('demandé depuis %s : rien ne part ; refusé, le texte est encore là', async (_nom, n) => {
    semer(2);
    demoDb.reponses.modifier('rep-t-2', { de: 'Z1@essai.example' });
    const [lecture, stop] = [relecture(1), porte()];
    await monter('/envoi/reponses', [lecture.handler, retenir(n, 'classer', stop, erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    lecture.retenir();
    await envoyer();
    if (n === 2) { await userEvent.click(screen.getByRole('button', { name: new RegExp(`${nom(2)}.*Question`) })); await fiche(2); }
    await demanderStop();
    await lecture.ouvrir();
    expect(recus).toEqual([]);
    await stop.ouvrir();
    await cliquer('Annuler');
    if (n === 2) { await userEvent.click(screen.getByRole('button', { name: new RegExp(`${nom(1)}.*Question`) })); await fiche(1); }
    expect(await screen.findByText(EN_COURS)).toHaveAttribute('role', 'alert');
    expect(champ()).toHaveValue('Texte fictif');
  });

  it('témoin : un autre classement en cours, ou le STOP d’une autre personne, n’arrête pas l’envoi', async () => {
    semer(2);
    const [lecture, stop] = [relecture(1), porte()];
    await monter('/envoi/reponses', [lecture.handler, retenir(2, 'classer', stop)]);
    await fiche(1);
    await ecrire('Texte fictif');
    lecture.retenir();
    await envoyer();
    await userEvent.click(screen.getByRole('button', { name: new RegExp(`${nom(2)}.*Question`) }));
    await fiche(2);
    await demanderStop();
    await lecture.ouvrir();
    await waitFor(() => { expect(recus).toEqual(['repondre rep-t-1 Texte fictif']); });
    await stop.ouvrir();
  });
});

describe('2. le texte change pendant la relecture', () => {
  const CHANGE = /Rien n’est parti : votre texte a changé/;

  it.each([['vidé', '', ''], ['complété', ' suite', 'Texte fictif suite']])('%s : l’ancien ne part pas, c’est dit ; le nouveau part ensuite', async (_nom, ajout, reste) => {
    semer(1);
    const lecture = relecture(1);
    await monter('/envoi/reponses', [lecture.handler]);
    await fiche(1);
    await ecrire('Texte fictif');
    lecture.retenir();
    await envoyer();
    if (ajout === '') await userEvent.clear(champ()); else await ecrire(ajout);
    await lecture.ouvrir();
    expect(recus).toEqual([]);
    expect(screen.getByText(CHANGE)).toHaveAttribute('role', 'alert');
    expect(champ()).toHaveValue(reste);
    if (reste === '') await ecrire('Nouveau');
    await envoyer();
    await waitFor(() => { expect(recus).toEqual([`repondre rep-t-1 ${reste || 'Nouveau'}`]); });
  });

  it('témoin : des blancs ajoutés autour ne changent rien', async () => {
    semer(1);
    const lecture = relecture(1);
    await monter('/envoi/reponses', [lecture.handler]);
    await fiche(1);
    await ecrire('Texte fictif');
    lecture.retenir();
    await envoyer();
    await ecrire('  ');
    await lecture.ouvrir();
    await waitFor(() => { expect(recus).toEqual(['repondre rep-t-1 Texte fictif']); });
  });
});

describe('3. STOP confirmé alors que l’envoi est déjà en route', () => {
  const EFFACE = /texte a été effacé/;

  it.each([
    ['il est parti', () => undefined, /votre texte est parti juste avant/],
    ['sans réponse', () => HttpResponse.error(), /nous ne savons pas si votre texte est parti/],
    ['erreur du serveur', erreurServeur, /nous ne savons pas si votre texte est parti/],
    ['déjà tenté, jamais confirmé', () => HttpResponse.json({ error: 'depart_non_confirme', message: 'Fictif.' }, { status: 409 }), /nous ne savons pas si votre texte est parti/],
    ['refusé', () => HttpResponse.json({ error: 'personne_opposee', message: 'Fictif.' }, { status: 409 }), /arrêté avant de partir/],
  ])('%s : l’écran dit d’abord qu’il attend, puis ce qui est arrivé, même après « Masquer »', async (_nom, rendre, dit) => {
    semer(2);
    const p = porte();
    const vue = await monter('/envoi/reponses', [retenir(1, 'repondre', p, rendre)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await pause();
    await demanderStop();
    await fiche(2);
    expect(await screen.findByText(/déjà en cours d’envoi/)).toHaveTextContent(nom(1));
    expect(screen.queryByText(EFFACE)).toBeNull();
    await cliquer('Masquer ce message');
    await p.ouvrir();
    expect(await screen.findByText(dit)).toHaveTextContent(nom(1));
    expect(memoire(vue)).not.toContain('Texte fictif');
  });

  it('déconnecté entre-temps : personne n’est nommé', async () => {
    semer(1);
    const p = porte();
    const vue = await monter('/envoi/reponses', [retenir(1, 'repondre', p)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await pause();
    await demanderStop();
    await pause();
    await aller(vue, '/login');
    vue.queryClient.clear();
    await p.ouvrir();
    await aller(vue, '/envoi/reponses/traitees');
    await screen.findByRole('heading', { level: 1 });
    expect(screen.queryByText(/votre texte/)).toBeNull();
  });
});

describe('4. le clavier n’est jamais déplacé à tort', () => {
  const PLUS = /à l’écart des envois : on ne lui écrit plus/;
  const stopRelu = async (vue: Vue) => {
    stopAilleurs(1);
    await act(async () => { await vue.queryClient.refetchQueries({ queryKey: ['envoi', 'reponses', 'detail'] }); });
    expect(await screen.findByText(PLUS)).toBeVisible();
    await pause();
  };

  it('clic dans le vide, puis un autre bouton de la fiche : il y reste ; témoin : encore dans le champ, il reste dans « Répondre »', async () => {
    semer(1);
    let vue = await monter();
    await fiche(1);
    await ecrire('Texte fictif');
    await userEvent.click(document.body);
    act(() => { screen.getByRole('button', { name: /Pas intéressé/ }).focus(); });
    await stopRelu(vue);
    expect(screen.getByRole('button', { name: /Pas intéressé/ })).toHaveFocus();
    vue.unmount();

    demoDb.reinitialiser();
    semer(1);
    vue = await monter();
    await fiche(1);
    await ecrire('Texte fictif');
    await stopRelu(vue);
    expect(screen.getByRole('region', { name: 'Répondre' })).toHaveFocus();
  });

  it('clic dans le vide, rien d’autre : la page ne bouge pas', async () => {
    semer(1);
    const vue = await monter();
    await fiche(1);
    await ecrire('Texte fictif');
    await userEvent.click(document.body);
    expect(document.body).toHaveFocus();
    await stopRelu(vue);
    expect(document.body).toHaveFocus();
  });
});

describe('5. extension à l’organisation, abandonnée ou impossible', () => {
  const NON_CONFIRMEE = /n’est pas confirmée/;
  const etendre = async () => { await cliquer(/^STOP$/); await userEvent.click(within(await screen.findByRole('dialog')).getByRole('checkbox')); await cliquer('Confirmer le STOP'); };

  it('STOP étendu refusé, puis STOP réussi sans la case : plus rien à dire', async () => {
    semer(2);
    let casse = true;
    await monter('/envoi/reponses', [http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => (casse ? erreurServeur() : undefined))]);
    await fiche(1);
    await etendre();
    await within(screen.getByRole('dialog')).findByText(/Le STOP n’a pas été enregistré/);
    casse = false;
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('checkbox'));
    await cliquer('Confirmer le STOP');
    await fiche(2);
    await pause();
    expect(screen.queryByText(NON_CONFIRMEE)).toBeNull();
    expect(screen.queryByText(/Le STOP n’a pas été enregistré/)).toBeNull();
  });

  it.each([['sans_siren', /pas de SIREN/], ['entreprise_inconnue', /aucune entreprise certaine/]] as const)('réponse perdue, extension impossible (%s) : la raison est dite, sans renvoyer vers un bouton absent', async (etat, raison) => {
    semer(2);
    const impossible = (r: Reponse) => ({ ...r, extension_stop: { etat, exclue: false, organisation: null } });
    let perdu = false;
    const vue = await monter('/envoi/reponses', [
      http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => { stopAilleurs(1); perdu = true; return HttpResponse.error(); }),
      http.get(apiUrl('/envoi/reponses/rep-t-1'), () => (perdu ? HttpResponse.json({ reponse: impossible(demoDb.reponses.trouver('rep-t-1')!), fil: [], suggestions_rattachement: [] }) : undefined)),
      http.get(apiUrl('/envoi/reponses'), ({ request }) => {
        if (!request.url.includes('file=traitees')) return undefined;
        const data = [impossible(demoDb.reponses.trouver('rep-t-1')!)];
        return HttpResponse.json({ data, meta: { page: 1, par_page: 100, total: 1, pages: 1 }, par_file: { a_traiter: 1, a_rattacher: 0, traitees: 1 } });
      }),
    ]);
    await fiche(1);
    await etendre();
    await pause();
    await cliquer('Annuler');
    await fiche(2);
    const dit = await screen.findByText(raison);
    expect(dit).toHaveTextContent(`${nom(1)} : Le STOP de la personne est enregistré`);
    expect(dit).not.toHaveTextContent(/Redemandez/);
    await aller(vue, '/envoi/reponses/traitees');
    expect(await screen.findByText(new RegExp(`${nom(1)} : .*${raison.source}`))).toBeVisible();
    expect(screen.queryByText(NON_CONFIRMEE)).toBeNull();
  });
});

describe('3 bis. un premier envoi a perdu sa réponse : il est peut-être parti', () => {
  const NE_SAIT_PAS = /nous ne savons pas si votre texte est parti/;
  const premierPerdu = async () => {
    semer(2);
    await monter('/envoi/reponses', [http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), () => { recus.push('repondre perdu'); return HttpResponse.error(); })]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    expect(await screen.findByText(/pourrait partir deux fois/)).toBeVisible();
  };

  it('STOP posé ailleurs, puis renvoi : jamais « arrêté avant de partir »', async () => {
    await premierPerdu();
    stopAilleurs(1);
    await envoyer();
    expect(await screen.findByText(NE_SAIT_PAS)).toHaveTextContent(nom(1));
    await pause();
    expect(screen.queryByText(/arrêté avant de partir/)).toBeNull();
    expect(recus).toEqual(['repondre perdu']);
  });

  it('STOP posé ici : jamais seulement « effacé »', async () => {
    await premierPerdu();
    await demanderStop();
    expect(await screen.findByText(NE_SAIT_PAS)).toHaveTextContent(nom(1));
    expect(screen.queryByText(/texte a été effacé/)).toBeNull();
  });

  it('renvoi retenu, sans STOP enregistré : le doute sur le premier reste dit', async () => {
    semer(1);
    const lecture = relecture(1);
    await monter('/envoi/reponses', [lecture.handler, http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), () => HttpResponse.error())]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await screen.findByText(/pourrait partir deux fois/);
    await pause();
    lecture.retenir();
    await envoyer();
    await ecrire(' suite');
    await lecture.ouvrir();
    expect(screen.getByText(/votre texte a changé/)).toHaveTextContent(/envoi précédent est peut-être parti/);
  });
});

describe('6 bis. adresse d’origine introuvable', () => {
  const message = 'Reliez cette réponse à la bonne fiche et confirmez, puis renvoyez-la.';
  const corps: Array<Record<string, unknown>> = [];
  const LEVER = 'Relier et lever le contrôle';
  const refuser = async (valeurs: Partial<Reponse> = {}, doutesLeves: boolean[] = []) => {
    const rendus = [...doutesLeves];
    corps.length = 0;
    semer(1, { traitee: false, classement: 'question', ...valeurs });
    await monter('/envoi/reponses', [
      http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), () => (corps.length > 0 ? undefined : HttpResponse.json({ error: 'origine_introuvable', message }, { status: 409 }))),
      http.post(apiUrl('/envoi/reponses/rep-t-1/creer-fiche'), async ({ request }) => { corps.push(await request.json() as Record<string, unknown>); return HttpResponse.json({ ...demoDb.reponses.trouver('rep-t-1')!, resume_crm: null, doute_leve: rendus.shift() ?? true }); }),
    ]);
    await fiche(1);
    expect(screen.queryByRole('button', { name: 'Relier à une fiche' })).toBeNull();
    await ecrire('Texte fictif');
    await envoyer();
    expect(await screen.findByText(message)).toHaveAttribute('role', 'alert');
    await cliquer('Relier à une fiche');
    return within(await screen.findByRole('dialog'));
  };

  it('la fenêtre dit que ce geste lève un contrôle, et rien ne part sans confirmation ; confirmé, le texte est encore là et part', async () => {
    const fenetre = await refuser();
    expect(fenetre.getByText(/Ce geste lève un contrôle/)).toHaveTextContent(/à votre nom/);
    expect(fenetre.getByRole('button', { name: LEVER })).toBeDisabled();
    expect(fenetre.getByLabelText('Nom')).toBeVisible();
    await userEvent.click(fenetre.getByRole('checkbox', { name: /Je sais qui est cette personne/ }));
    await userEvent.click(fenetre.getByRole('button', { name: LEVER }));
    expect(await screen.findByText(/Fiche reliée/)).toHaveAttribute('role', 'status');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(corps).toEqual([expect.objectContaining({ lever_doute: true })]);
    expect(recus).toEqual([]);
    expect(champ()).toHaveValue('Texte fictif');
    await envoyer();
    await waitFor(() => { expect(recus).toEqual(['repondre rep-t-1 Texte fictif']); });
  });

  it('déjà reliée : le doute est montré, seule la confirmation est demandée', async () => {
    const fenetre = await refuser({ destinataire_id: '12' });
    expect(fenetre.queryByRole('textbox')).toBeNull();
    expect(fenetre.getByText(/déjà reliée à la fiche de Zoe Test-001/)).toBeVisible();
    await userEvent.click(fenetre.getByRole('checkbox', { name: /Je sais qui est cette personne/ }));
    await userEvent.click(fenetre.getByRole('button', { name: LEVER }));
    expect(await screen.findByText(/Fiche reliée/)).toBeVisible();
    expect(corps).toEqual([expect.objectContaining({ lever_doute: true })]);
  });

  it('la réponse a changé entre-temps : l’écran ne dit pas que la confirmation est enregistrée, et permet de confirmer de nouveau', async () => {
    const confirmer = async (fenetre: Awaited<ReturnType<typeof refuser>>) => {
      await userEvent.click(fenetre.getByRole('checkbox', { name: /Je sais qui est cette personne/ }));
      await userEvent.click(fenetre.getByRole('button', { name: LEVER }));
    };
    await confirmer(await refuser({}, [false, true]));
    expect(await screen.findByText('Cette réponse a changé entre-temps : vérifiez-la, puis renvoyez-la. Si l’envoi est encore refusé, reliez-la à une fiche.')).toHaveAttribute('role', 'alert');
    expect(screen.queryByText(/Fiche reliée/)).toBeNull();
    expect(screen.queryByText(message)).toBeNull();
    expect(champ()).toHaveValue('Texte fictif');
    await cliquer('Relier à une fiche');
    await confirmer(within(await screen.findByRole('dialog')));
    expect(await screen.findByText(/Fiche reliée/)).toHaveAttribute('role', 'status');
    expect(screen.queryByText(/a changé entre-temps/)).toBeNull();
    expect(corps).toHaveLength(2);
  });
});

it('6. le serveur refuse : l’écran dit sa raison, et le texte reste', async () => {
  semer(1);
  const message = 'L’organisation de cette personne est à ne pas démarcher. Votre réponse n’est pas partie.';
  await monter('/envoi/reponses', [http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), () => HttpResponse.json({ error: 'organisation_ecartee', message }, { status: 409 }))]);
  await fiche(1);
  await ecrire('Texte fictif');
  await envoyer();
  expect(await screen.findByText(message)).toHaveAttribute('role', 'alert');
  expect(champ()).toHaveValue('Texte fictif');
});
