/**
 * Recette par l'écran, 2e tournée : défauts de l'Envoi (N1, N8 à N13, N18). Faux serveur de démo, données fictives.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { toast } from 'sonner';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { DomainePage } from '@/features/envoi/infrastructure/DomainePage';
import { ReputationPage } from '@/features/envoi/pilotage/ReputationPage';
import { ReputationLotPage } from '@/features/envoi/pilotage/ReputationLotPage';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as creation } from '@/demo/handlers/envoi/creation.handlers';
import { handlers as infrastructure } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { IDENTIFIANTS_DEMO } from '@/demo/donnees';
import { demoDb } from '@/demo/base';
import { api, definirEtatForce } from '@/demo/outils';
import { api as client } from '@/lib/api';
import { maintenant } from '@/demo/horloge';
import { renderScreen } from '../../helpers/renderScreen';

vi.mock('sonner', () => ({ toast: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }) }));

beforeEach(() => {
  demoDb.reinitialiser();
  definirEtatForce(null);
  vi.mocked(toast.success).mockClear();
});

const dansMinutes = (m: number) => new Date(maintenant().getTime() + m * 60_000).toISOString();

async function suivi(id: string, ...surcharges: HttpHandler[]) {
  return renderScreen(<CampagneSuiviPage />, {
    path: '/envoi/campagnes/$campagneId', url: `/envoi/campagnes/${id}`,
    handlers: [...surcharges, ...campagnes], landingRoutes: ['/envoi/campagnes', '/envoi/campagnes/nouvelle'],
  });
}

const brouillon = (annulable: string | null) =>
  http.get(api('/envoi/brouillons/:id'), ({ params }) => HttpResponse.json({ id: params['id'], statut: 'programmee', annulable_jusqua: annulable }));

describe('N1 — annuler la validation depuis la fiche de la campagne', () => {
  it('dans le délai du serveur : le bouton, le temps restant et la même route que l’assistant', async () => {
    let appelee = '';
    const route = http.post(api('/envoi/campagnes/:id/annuler-validation'), ({ request }) => { appelee = new URL(request.url).pathname; return HttpResponse.json({}); });
    await suivi('cmp-02', brouillon(dansMinutes(3)), route);
    const bouton = await screen.findByRole('button', { name: /Annuler la validation \((3 min 00|2 min 5\d) s\)/ });
    await userEvent.setup().click(bouton);
    await waitFor(() => { expect(appelee).toMatch(/\/envoi\/campagnes\/cmp-02\/annuler-validation$/); });
  });

  it('un double clic n’envoie qu’une annulation', async () => {
    let envois = 0;
    const route = http.post(api('/envoi/campagnes/:id/annuler-validation'), () => { envois += 1; return HttpResponse.json({}); });
    await suivi('cmp-02', brouillon(dansMinutes(3)), route);
    await userEvent.setup().dblClick(await screen.findByRole('button', { name: /Annuler la validation/ }));
    await waitFor(() => { expect(toast.success).toHaveBeenCalled(); });
    await new Promise((r) => setTimeout(r, 200));
    expect(envois).toBe(1);
  });

  it('hors délai : jamais proposé', async () => {
    await suivi('cmp-02', brouillon(dansMinutes(-1)));
    await screen.findByRole('button', { name: 'Changer la date' });
    await new Promise((r) => setTimeout(r, 200));
    expect(screen.queryByRole('button', { name: /Annuler la validation/ })).toBeNull();
  });
});

describe('N9 — changer la date', () => {
  it('borne le jour à 90 jours et n’annonce aucun premier envoi possible', async () => {
    const route = http.post(api('/envoi/campagnes/:id/date'), () => HttpResponse.json({ premier_envoi_possible_le: '2027-02-15T08:00:00Z' }));
    await suivi('cmp-02', route);
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Changer la date' }));
    const dialogue = await screen.findByRole('dialog');
    await user.click(within(dialogue).getByRole('button', { name: 'Autre…' }));
    const jour = within(dialogue).getByLabelText('Jour');
    const max = jour.getAttribute('max')!;
    expect(max).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    await user.clear(jour);
    await user.type(jour, '2030-01-01');
    expect(within(dialogue).getByRole('button', { name: 'Reprogrammer' })).toBeDisabled();
    expect(within(dialogue).getByText(/90 jours au plus/)).toBeVisible();
    await user.clear(jour);
    await user.type(jour, max);
    await user.clear(within(dialogue).getByLabelText('Heure'));
    await user.type(within(dialogue).getByLabelText('Heure'), '00:00');
    await user.click(within(dialogue).getByRole('button', { name: 'Reprogrammer' }));
    await waitFor(() => { expect(toast.success).toHaveBeenCalledWith(expect.stringMatching(/^Nouvelle date enregistrée : /)); });
    expect(vi.mocked(toast.success).mock.calls[0]![0]).not.toMatch(/premier envoi/i);
  });

  it('dit « date demandée », sans rien promettre ; la démo non plus', async () => {
    await suivi('cmp-02');
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Changer la date' }));
    const dialogue = await screen.findByRole('dialog');
    expect(within(dialogue).getByText(/^Date demandée : /)).toBeVisible();
    expect(dialogue).not.toHaveTextContent(/premier envoi possible/i);
    const r = await client.post('/envoi/campagnes/cmp-02/date', { le: dansMinutes(60 * 24 * 3) });
    expect(r.data).not.toHaveProperty('premier_envoi_possible_le');
  });
});

const CHEMIN = '/envoi/campagnes/nouvelle';

async function assistant(url = `${CHEMIN}?etiquette=salon-artisans-2026`, ...surcharges: HttpHandler[]) {
  const vue = await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url, handlers: [...surcharges, ...creation], landingRoutes: ['/envoi/campagnes/$campagneId'] });
  return { ...vue, user: userEvent.setup() };
}

async function continuer(user: ReturnType<typeof userEvent.setup>, nom: RegExp) {
  const bouton = await screen.findByRole('button', { name: nom });
  await waitFor(() => { expect(bouton).toBeEnabled(); });
  await user.click(bouton);
}

const REFUS_DELAI = 'Une relance part au moins 1 jour ouvré après le message précédent.';

describe('N8 — bornes de l’assistant', () => {
  it('avertit sur place d’un plafond au-dessus des boîtes ou non entier', async () => {
    const transport = http.get(api('/envoi/creation/contexte'), () =>
      HttpResponse.json({ maintenant: maintenant().toISOString(), fuseau: 'Europe/Paris', capacites: { ab: true, boites: true, plafond: true }, champs: [] }));
    const { user } = await assistant(undefined, transport);
    await continuer(user, /Continuer : message/);
    await continuer(user, /Continuer : quand/);
    const domaine = await screen.findByRole('combobox', { name: 'Domaine d’envoi' });
    await screen.findByRole('option', { name: 'prospection-d.example' });
    await user.selectOptions(domaine, 'prospection-d.example');
    await user.click(screen.getByRole('checkbox', { name: /marc@prospection-d/ }));
    const plafond = screen.getByLabelText('Plafond de cette campagne');
    await user.clear(plafond);
    await user.type(plafond, '100000');
    expect(screen.getByRole('alert')).toHaveTextContent(/dépasse la capacité des boîtes/);
    fireEvent.change(plafond, { target: { value: '1.5' } });
    expect(screen.getByRole('alert')).toHaveTextContent(/nombre entier/);
  });

  it('borne le délai d’une relance (1 à 60), sans réécrire une valeur valable', async () => {
    const { user } = await assistant();
    await continuer(user, /Continuer : message/);
    await user.click(await screen.findByRole('button', { name: /Ajouter une relance/ }));
    const delai = screen.getByLabelText('Délai en jours ouvrés');
    expect(delai).toHaveAttribute('min', '1');
    expect(delai).toHaveAttribute('max', '60');
    const remplacer = (v: string) => user.type(delai, v, { initialSelectionStart: 0, initialSelectionEnd: 5 });
    await remplacer('45');
    expect(delai).toHaveValue(45);
    await remplacer('0');
    expect(delai).toHaveValue(0);
    await remplacer('99');
    expect(delai).toHaveValue(60);
  });

  it('un délai de relance vidé ne passe pas à l’étape 3, et le refus est relié au champ', async () => {
    const { user } = await assistant();
    await continuer(user, /Continuer : message/);
    await user.click(await screen.findByRole('button', { name: /Ajouter une relance/ }));
    const delai = screen.getByLabelText('Délai en jours ouvrés');
    await user.clear(delai);
    await continuer(user, /Continuer : quand/);
    expect(screen.getByRole('alert')).toHaveTextContent(REFUS_DELAI);
    expect(delai).toHaveAccessibleDescription(REFUS_DELAI);
    expect(delai).toHaveAttribute('aria-invalid', 'true');
    expect(screen.queryByRole('combobox', { name: 'Domaine d’envoi' })).not.toBeInTheDocument();
    await user.type(delai, '60', { initialSelectionStart: 0, initialSelectionEnd: 5 });
    expect(screen.queryByText(REFUS_DELAI)).not.toBeInTheDocument();
    await continuer(user, /Continuer : quand/);
    expect(await screen.findByRole('combobox', { name: 'Domaine d’envoi' })).toBeVisible();
  });
});

describe('N10 et M4 — rechargement', () => {
  async function jusquauCode() {
    const vue = await assistant();
    await continuer(vue.user, /Continuer : message/);
    await continuer(vue.user, /Continuer : quand/);
    await vue.user.click(await screen.findByRole('button', { name: 'Demain 9:00' }));
    await continuer(vue.user, /Continuer : vérification/);
    await continuer(vue.user, /Continuer : lancement/);
    await vue.user.click(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' }));
    await screen.findByLabelText('Code reçu par e-mail');
    const id = vue.router.state.location.search as { brouillon: string };
    return { ...vue, id: id.brouillon };
  }

  it('N10 : après rechargement d’une campagne validée, l’assistant mène à sa fiche, qui porte l’annulation', async () => {
    const { user, id, unmount } = await jusquauCode();
    await user.type(screen.getByLabelText('Code reçu par e-mail'), IDENTIFIANTS_DEMO.code);
    await user.click(screen.getByRole('button', { name: 'Valider et programmer' }));
    await screen.findByText(/Campagne programmée/);
    unmount();
    const { router } = await assistant(`${CHEMIN}?brouillon=${id}`);
    await waitFor(() => { expect(router.state.location.pathname).toMatch(/^\/envoi\/campagnes\/(?!nouvelle)/); });
  });

  it('M4 : après « Envoyer le code », recharger rouvre comme le serveur et laisse redemander un code', async () => {
    const { id, unmount } = await jusquauCode();
    unmount();
    const { user } = await assistant(`${CHEMIN}?brouillon=${id}`);
    await continuer(user, /Continuer : lancement/);
    expect(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' })).toBeEnabled();
    expect(screen.queryByText(/Seul un brouillon se modifie/)).toBeNull();
  });
});

describe('N11 — vérification DNS', () => {
  it('dit le résultat et la date du dernier contrôle', async () => {
    const route = http.post(api('/envoi/domaines/:id/dns/verifier'), () =>
      HttpResponse.json({ dns: [], pret: false, pause: false, controle: 'ko', controle_le: '2027-01-12T08:30:00Z', message: 'Un point bloquant est en échec.' }));
    await renderScreen(<DomainePage />, { path: '/envoi/domaines/$domaineId', url: '/envoi/domaines/dom-c', handlers: [route, ...infrastructure] });
    await userEvent.setup().click(await screen.findByRole('button', { name: 'Relire le dernier contrôle DNS' }));
    const statut = await screen.findByText(/Un point bloquant est en échec\./);
    expect(statut).toHaveTextContent(/Dernier contrôle : .*12 janv/);
  });

  it('sur la réponse de la démo : message et date du contrôle, comme le contrat', async () => {
    await renderScreen(<DomainePage />, { path: '/envoi/domaines/$domaineId', url: '/envoi/domaines/dom-c', handlers: infrastructure });
    await userEvent.setup().click(await screen.findByRole('button', { name: 'Relire le dernier contrôle DNS' }));
    const statut = await screen.findByRole('status');
    expect(statut).toHaveTextContent(/Dernier contrôle : /);
    expect(statut).not.toHaveTextContent(/Aucun contrôle/);
    const { data } = await client.post<Record<string, unknown>>('/envoi/domaines/dom-c/dns/verifier');
    expect(data).toMatchObject({ pret: true, pause: false, controle: 'ok', message: expect.any(String) as string, controle_le: expect.stringMatching(/^\d{4}-\d{2}-\d{2}T/) as string });
  });
});

describe('N12 — saisie de réputation', () => {
  it('vide le formulaire après succès et garde la même clé de rejeu pour la même saisie', async () => {
    const cles: string[] = [];
    await renderScreen(<ReputationPage />, {
      path: '/envoi/sante/reputation',
      handlers: [
        http.get(api('/envoi/reputation'), () => HttpResponse.json({ data: [] })),
        http.post(api('/envoi/reputation/constats'), ({ request }) => { cles.push(request.headers.get('Idempotency-Key')!); return HttpResponse.json({}, { status: 201 }); }),
      ],
    });
    const user = userEvent.setup();
    const saisir = async () => {
      await user.selectOptions(await screen.findByLabelText('Source'), 'google_postmaster');
      await user.type(screen.getByLabelText('Ressource'), 'envoi-1.example.invalid');
      await user.type(screen.getByLabelText(/Ce qui a été lu/), 'Lu dans Postmaster : bonne.');
      await user.click(screen.getByRole('button', { name: 'Enregistrer la réputation' }));
    };
    await saisir();
    await screen.findByText(/Réputation enregistrée/);
    expect(screen.getByLabelText('Ressource')).toHaveValue('');
    expect(screen.getByLabelText(/Ce qui a été lu/)).toHaveValue('');
    expect(screen.getByRole('button', { name: 'Enregistrer la réputation' })).toBeDisabled();
    await saisir();
    await waitFor(() => { expect(cles).toHaveLength(2); });
    expect(cles[1]).toBe(cles[0]);
  });
});

describe('N12 — retour en arrière', () => {
  it.each([['bonne', 'mauvaise'], ['mauvaise', 'bonne']])('%s, %s, puis de nouveau : la troisième saisie a une clé neuve', async (premiere, deuxieme) => {
    const cles: string[] = [];
    await renderScreen(<ReputationPage />, {
      path: '/envoi/sante/reputation',
      handlers: [
        http.get(api('/envoi/reputation'), () => HttpResponse.json({ data: [] })),
        http.post(api('/envoi/reputation/constats'), ({ request }) => { cles.push(request.headers.get('Idempotency-Key')!); return HttpResponse.json({}, { status: 201 }); }),
      ],
    });
    const user = userEvent.setup();
    for (const [rang, valeur] of [premiere, deuxieme, premiere].entries()) {
      await user.selectOptions(await screen.findByLabelText('Source'), 'google_postmaster');
      await user.type(screen.getByLabelText('Ressource'), 'envoi-1.example.invalid');
      await user.selectOptions(screen.getByLabelText('Niveau constaté'), valeur);
      await user.type(screen.getByLabelText(/Ce qui a été lu/), 'Lu dans Postmaster ce matin.');
      await user.click(screen.getByRole('button', { name: 'Enregistrer la réputation' }));
      await waitFor(() => { expect(cles).toHaveLength(rang + 1); expect(screen.getByLabelText('Ressource')).toHaveValue(''); });
    }
    expect(new Set(cles).size).toBe(3);
  });
});

describe('N13 — nouvelle fiche', () => {
  it('signale les champs obligatoires et grise le bouton tant qu’il en manque un', async () => {
    await renderScreen(<ReponsesARattacherPage />, { path: '/envoi/reponses/a-rattacher', url: '/envoi/reponses/a-rattacher', handlers: reponses });
    const user = userEvent.setup();
    await user.click((await screen.findAllByRole('button', { name: 'Créer une nouvelle fiche dans le CRM' }))[0]!);
    const dialogue = await screen.findByRole('dialog');
    for (const nom of ['Prénom', 'Nom', 'Provenance']) expect(within(dialogue).getByRole('textbox', { name: nom })).toBeRequired();
    expect(within(dialogue).getByRole('combobox', { name: 'Organisation' })).not.toBeRequired();
    expect(within(dialogue).getByText(/obligatoires/)).toBeVisible();
    await user.clear(within(dialogue).getByRole('textbox', { name: 'Prénom' }));
    expect(within(dialogue).getByRole('button', { name: 'Créer la fiche' })).toBeDisabled();
  });
});

describe('N18 — saisie groupée au téléphone', () => {
  it('le tableau ne force plus 640 px sous 768 px et chaque champ porte son libellé', async () => {
    await renderScreen(<ReputationLotPage />, { path: '/envoi/sante/reputation/lot' });
    const table = await screen.findByRole('table');
    expect(table.className.split(' ')).not.toContain('min-w-[640px]');
    expect(table.className).toContain('max-md:block');
    expect(within(screen.getAllByRole('row', { name: 'Ligne 1' })[0]!).getByText(/^Ce qui a été lu/)).toBeInTheDocument();
  });
});
