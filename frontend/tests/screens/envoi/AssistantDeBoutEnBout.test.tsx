/**
 * L'assistant entier, du choix de la cible aux contrôles, contre un faux serveur qui suit les règles du vrai (démo : If-Match,
 * clés de chaque étape, date). Les corps envoyés sont comparés à `backend/tests/fixtures/envoi/assistant-ecran.json`, que
 * `AssistantEcranServeurTest.php` rejoue sur les vraies routes : l'écran et le serveur ne peuvent plus diverger sans test rouge.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import type { Brouillon, ContenuEtape } from '@/features/envoi/creation/api';
import { renderScreen } from '../../helpers/renderScreen';

const CHEMIN = '/envoi/campagnes/nouvelle';
const JEU = JSON.parse(readFileSync(path.resolve(__dirname, '../../../../backend/tests/fixtures/envoi/assistant-ecran.json'), 'utf8')) as {
  capacites: Record<string, boolean>;
  etapes: Array<{ etape: number; corps: ContenuEtape & { nom_campagne?: string } }>;
};
/** Corps réellement envoyés : `nom_campagne` du fichier redevient `nom` (voir son `lisez_moi`). */
const ETAPES = JEU.etapes.map(({ etape, corps: { nom_campagne, ...corps } }) => ({ etape, corps: nom_campagne === undefined ? corps : { ...corps, nom: nom_campagne } }));
const [M1, M2, M3] = ['0a670dc9-9b95-48c3-935b-86c44317e248', '7c1f3a52-0d0e-4a0b-9a53-2f1f6f0c9b11', 'b3e0c1d4-5a6b-4c7d-8e9f-0a1b2c3d4e5f'] as const;

const MESSAGES = [M1, M2, M3].map((id, i) => ({
  id, nom: `Message ${'ABC'[i]!}`, version_courante: 1, utilise_par: 0,
  versions: [{ numero: 1, objet: 'Bonjour', objet_b: null, corps: `Bonjour ${'ABC'[i]!}`, modifie_le: '2027-01-11T10:00:00.000Z' }],
}));

type Envoi = { etape: number; corps: ContenuEtape; version: string | null };

/** Démo, aux capacités du vrai serveur ; `avant` peut retenir ou refuser un enregistrement. */
async function ouvrir(options: { url?: string; avant?: (e: Envoi) => Promise<Response | undefined> | Response | undefined; plus?: HttpHandler[] } = {}) {
  const envois: Envoi[] = [];
  const releve = http.put('*/envoi/brouillons/:id/etapes/:etape', async ({ request, params }) => {
    const e = { etape: Number(params['etape']), corps: (await request.clone().json()) as ContenuEtape, version: request.headers.get('If-Match') };
    envois.push(e);
    return options.avant?.(e);
  });
  const contexte = http.get('*/envoi/creation/contexte', () => HttpResponse.json({ maintenant: '2027-01-12T09:00:00.000Z', fuseau: 'Europe/Paris', capacites: JEU.capacites }));
  // Comme sur le vrai serveur : des identifiants UUID, jamais ceux de la démo.
  const messages = http.get('*/envoi/messages', () => HttpResponse.json({ data: MESSAGES.map((m) => ({ ...m, statut: 'valide', version_validee: 1, bloc_information: true })), blocs: [] }));
  const vue = await renderScreen(<NouvelleCampagnePage />, {
    path: CHEMIN, url: options.url ?? `${CHEMIN}?etiquette=salon-artisans-2026`,
    handlers: [...(options.plus ?? []), releve, contexte, messages, ...handlers], landingRoutes: ['/envoi/campagnes'],
  });
  await screen.findByRole('list', { name: 'Étapes' });
  return { ...vue, envois, user: userEvent.setup() };
}

const frise = (nom: string) => within(screen.getByRole('list', { name: 'Étapes' })).getByRole('button', { name: new RegExp(nom) });
const surEtape = (nom: string) => waitFor(() => { expect(frise(nom)).toHaveAttribute('aria-current', 'step'); }, { timeout: 3000 });
const serveur = () => demoDb.zone<Brouillon>('creation', 'brouillons').tous().at(-1)!;
const attendre = (ms: number) => act(() => new Promise((r) => { setTimeout(r, ms); }));
async function suite(user: ReturnType<typeof userEvent.setup>, nom: RegExp) {
  const b = await screen.findByRole('button', { name: nom });
  await waitFor(() => { expect(b).toBeEnabled(); });
  await user.click(b);
}
/** Jusqu'à « Vérification », départ programmé le 20 janvier à 14 h 30, fenêtre 10-16. */
async function jusquaVerification(user: ReturnType<typeof userEvent.setup>) {
  await suite(user, /Continuer : message/);
  await waitFor(() => { expect(screen.getByLabelText('Message 1')).toHaveValue(M1); });
  await suite(user, /Continuer : quand/);
  fireEvent.change(await screen.findByLabelText('Jour'), { target: { value: '2027-01-20' } });
  fireEvent.change(screen.getByLabelText('Heure'), { target: { value: '14:30' } });
  await user.selectOptions(screen.getByLabelText('Fenêtre d’envoi'), '10-16');
  await suite(user, /Continuer : vérification/);
  await surEtape('Vérification');
}

beforeEach(() => {
  demoDb.reinitialiser();
  for (const m of MESSAGES) demoDb.messagesTypes.ajouter(m);
});
afterEach(() => { vi.restoreAllMocks(); });

describe('assistant de bout en bout', () => {
  it('envoie exactement les corps que le vrai serveur rejoue, et retrouve tout en rouvrant le brouillon', async () => {
    const { envois, user, unmount } = await ouvrir();
    await user.type(await screen.findByLabelText('Exclure aussi (facultatif)'), 'societe-fictive.example');
    await user.click(screen.getByRole('checkbox', { name: /Exclure ceux qui ont déjà reçu/ }));
    await suite(user, /Continuer : message/);
    await user.click(await screen.findByRole('button', { name: /Ajouter une relance/ }));
    await suite(user, /Continuer : quand/);
    fireEvent.change(await screen.findByLabelText('Jour'), { target: { value: '2027-01-20' } });
    fireEvent.change(screen.getByLabelText('Heure'), { target: { value: '14:30' } });
    await user.selectOptions(screen.getByLabelText('Fenêtre d’envoi'), '10-16');
    await suite(user, /Continuer : vérification/);
    await surEtape('Vérification');
    // Retour sur le message, puis départ immédiat : la date d'avant doit partir du serveur aussi.
    await user.click(frise('Message'));
    await user.selectOptions(await screen.findByLabelText('Message 1'), M3); // M2 est déjà la relance : même texte, donc grisé
    await user.click(frise('Quand'));
    await user.click(await screen.findByRole('button', { name: 'Au clic sur « Lancer »' }));
    await user.click(frise('Vérification'));
    await surEtape('Vérification');

    // L'enregistrement automatique peut couper une étape en deux : seul compte le dernier corps de chaque passage.
    const passages = envois.filter((e, i) => envois[i + 1]?.etape !== e.etape).map(({ etape, corps }) => ({ etape, corps }));
    expect(passages).toEqual(ETAPES);
    expect(envois.map((e) => Number(e.version))).toEqual(envois.map((_e, i) => i + 1));
    const id = serveur().id;
    unmount();

    await ouvrir({ url: `${CHEMIN}?brouillon=${id}` });
    await user.click(frise('Quand'));
    expect(await screen.findByLabelText('Fenêtre d’envoi')).toHaveValue('10-16');
    expect(screen.getByRole('button', { name: 'Au clic sur « Lancer »' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('date, heure et fenêtre de départ relues telles quelles à la réouverture', async () => {
    const { user, unmount } = await ouvrir();
    await jusquaVerification(user);
    const id = serveur().id;
    unmount();
    await ouvrir({ url: `${CHEMIN}?brouillon=${id}` });
    await user.click(frise('Quand'));
    expect(await screen.findByLabelText('Jour')).toHaveValue('2027-01-20');
    expect(screen.getByLabelText('Heure')).toHaveValue('14:30');
    expect(screen.getByLabelText('Fenêtre d’envoi')).toHaveValue('10-16');
  });
});

describe('aucune saisie perdue en silence', () => {
  it.each([['la frise', 'Vérification'], ['« Retour »', 'Cible']])('message changé puis étape quittée aussitôt par %s : l’étape 2 part, avec le nouveau message', async (_nom, vers) => {
    const { envois, user } = await ouvrir();
    await jusquaVerification(user);
    await user.click(frise('Message'));
    await screen.findByLabelText('Message 1');
    envois.length = 0;
    await user.selectOptions(screen.getByLabelText('Message 1'), M2);
    await user.click(vers === 'Cible' ? screen.getByRole('button', { name: 'Retour' }) : frise(vers));
    await surEtape(vers);
    await attendre(800);
    expect(envois.map((e) => e.etape)).toEqual([2]);
    expect(serveur().contenu.sequence![0]!.message_id).toBe(M2);
  });

  it('saisie faite pendant un enregistrement lent : elle repart, à son étape, avant le changement d’étape', async () => {
    let retenir: Promise<void> | null = null;
    const { user } = await ouvrir({ avant: async () => { await retenir; return undefined; } });
    await jusquaVerification(user);
    await user.click(frise('Quand'));
    let liberer = () => {};
    retenir = new Promise((r) => { liberer = r; });
    await user.selectOptions(await screen.findByLabelText('Fenêtre d’envoi'), '09-17');
    await user.click(screen.getByRole('button', { name: 'Retour' }));
    fireEvent.change(screen.getByLabelText('Heure'), { target: { value: '11:15' } });
    liberer();
    retenir = null;
    await surEtape('Message');
    expect(serveur().contenu).toMatchObject({ debut_le: '2027-01-20T10:15:00.000Z', heures: { de: '09:00', a: '17:00' } });
  });

  it('enregistrement automatique refusé (409 autre qu’une version) : motif affiché sans rien cliquer, pas de faux « modifié ailleurs »', async () => {
    let refuser = true;
    const { envois, user } = await ouvrir({ avant: (e) => (e.etape === 2 && refuser ? HttpResponse.json({ error: 'campagne_figee', message: 'Seul un brouillon se modifie.' }, { status: 409 }) : undefined) });
    await suite(user, /Continuer : message/);
    const alerte = await screen.findByRole('alert', {}, { timeout: 3000 });
    expect(alerte).toHaveTextContent('Seul un brouillon se modifie.');
    expect(screen.queryByText(/Modifié ailleurs/)).not.toBeInTheDocument();
    expect(screen.getByLabelText('Message 1')).toBeEnabled();
    // Quitter l'étape avec une vraie saisie : refusé aussi, et dit.
    await user.selectOptions(screen.getByLabelText('Message 1'), M2);
    await user.click(screen.getByRole('button', { name: 'Retour' }));
    await waitFor(() => { expect(envois.filter((e) => e.etape === 2).length).toBeGreaterThan(1); });
    await surEtape('Message');
    expect(await screen.findByRole('alert')).toHaveTextContent('Seul un brouillon se modifie.');
    refuser = false;
    await user.click(screen.getByRole('button', { name: 'Réessayer' }));
    await waitFor(() => { expect(screen.queryByRole('alert')).not.toBeInTheDocument(); });
    expect(serveur().contenu.sequence![0]!.message_id).toBe(M2);
  });

  it('refus qui dure : « Reprendre la version enregistrée » relit le serveur ; une valeur seulement proposée n’empêche pas de revenir en arrière', async () => {
    const { user } = await ouvrir({ avant: (e) => (e.etape === 2 ? HttpResponse.json({ message: 'Refus fictif.' }, { status: 422 }) : undefined) });
    await suite(user, /Continuer : message/);
    await screen.findByRole('alert', {}, { timeout: 3000 });
    await user.click(screen.getByRole('button', { name: 'Reprendre la version enregistrée' }));
    await waitFor(() => { expect(screen.queryByRole('alert')).not.toBeInTheDocument(); });
    await surEtape('Cible');
    await user.click(frise('Message'));
    await screen.findByRole('alert', {}, { timeout: 3000 });
    await user.click(frise('Cible'));
    await surEtape('Cible');
    expect(screen.getByRole('radio', { name: /salon-artisans-2026/ })).toBeChecked();
  });

  it('heure effacée : dit aussitôt, l’étape ne se quitte pas, puis tout s’enregistre', async () => {
    const { user } = await ouvrir();
    await jusquaVerification(user);
    await user.click(frise('Quand'));
    fireEvent.change(await screen.findByLabelText('Heure'), { target: { value: '' } });
    await user.click(frise('Vérification'));
    expect(await screen.findByRole('alert')).toHaveTextContent('Indiquez l’heure de départ');
    await surEtape('Quand');
    fireEvent.change(screen.getByLabelText('Heure'), { target: { value: '08:45' } });
    await user.click(frise('Vérification'));
    await surEtape('Vérification');
    expect(serveur().contenu.debut_le).toBe('2027-01-20T07:45:00.000Z');
  });

  it('jour effacé : la date enregistrée part aussi, et la vérification le bloque', async () => {
    const { user } = await ouvrir();
    await jusquaVerification(user);
    await user.click(frise('Quand'));
    fireEvent.change(await screen.findByLabelText('Jour'), { target: { value: '' } });
    await user.click(frise('Vérification'));
    expect(await screen.findByText('Jour de départ')).toBeVisible();
    expect(serveur().contenu.debut_le).toBeUndefined();
  });

  it('page cachée ou fermée : la saisie en attente part aussitôt, et le navigateur prévient tant qu’elle n’est pas enregistrée', async () => {
    const { envois, user } = await ouvrir();
    await jusquaVerification(user);
    await user.click(frise('Message'));
    await screen.findByLabelText('Message 1');
    const quitter = () => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };
    expect(quitter()).toBe(false);
    envois.length = 0;
    await user.selectOptions(screen.getByLabelText('Message 1'), M2);
    expect(quitter()).toBe(true);
    await waitFor(() => { expect(envois.map((e) => e.etape)).toEqual([2]); }, { timeout: 400 });
    await waitFor(() => { expect(serveur().contenu.sequence![0]!.message_id).toBe(M2); });

    await user.selectOptions(screen.getByLabelText('Message 1'), M1);
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    document.dispatchEvent(new Event('visibilitychange'));
    await waitFor(() => { expect(envois).toHaveLength(2); }, { timeout: 400 });
    await waitFor(() => { expect(quitter()).toBe(false); });
  });

  it('autre page du menu ouverte aussitôt : enregistré d’abord ; refusé, on demande avant de perdre la saisie', async () => {
    let refuser = false;
    const { router, user } = await ouvrir({ avant: () => (refuser ? HttpResponse.json({ message: 'Refus fictif.' }, { status: 422 }) : undefined) });
    await jusquaVerification(user);
    await user.click(frise('Message'));
    const confirmer = vi.spyOn(window, 'confirm').mockReturnValue(false);
    refuser = true;
    await user.selectOptions(await screen.findByLabelText('Message 1'), M2);
    await act(async () => { void router.navigate({ to: '/envoi/campagnes' }); await Promise.resolve(); });
    await waitFor(() => { expect(confirmer).toHaveBeenCalledOnce(); });
    expect(await screen.findByRole('alert')).toHaveTextContent('Refus fictif.');
    expect(router.state.location.pathname).toBe(CHEMIN);
    refuser = false;
    await act(async () => { void router.navigate({ to: '/envoi/campagnes' }); await Promise.resolve(); });
    await screen.findByTestId('landing');
    expect(confirmer).toHaveBeenCalledOnce();
    expect(serveur().contenu.sequence![0]!.message_id).toBe(M2);
  });

  it('liste des cibles relue en panne : l’assistant et sa saisie restent à l’écran', async () => {
    let panne = false;
    const { queryClient, user } = await ouvrir({ plus: [http.get('*/envoi/creation/cibles', () => (panne ? HttpResponse.json({}, { status: 500 }) : undefined))] });
    await user.type(await screen.findByRole('textbox', { name: 'Nom de la campagne' }), ' bis');
    panne = true;
    await act(() => queryClient.refetchQueries({ queryKey: ['envoi', 'creation', 'cibles'] }));
    await attendre(50);
    expect(queryClient.getQueryState(['envoi', 'creation', 'cibles', null, null])?.status).toBe('error');
    expect(screen.getByRole('textbox', { name: 'Nom de la campagne' })).toHaveValue('Campagne salon-artisans-2026 bis');
  });
});

describe('version du brouillon', () => {
  async function jusquauCode(plus: HttpHandler[] = []) {
    const vue = await ouvrir({ plus: [http.get('*/envoi/brouillons/*/controles', () => HttpResponse.json({ controles: [], bloquants: 0 })), ...plus] });
    await jusquaVerification(vue.user);
    await suite(vue.user, /Continuer : lancement/);
    return vue;
  }

  it('la demande de code envoie la version lue ; périmée, le bandeau le dit', async () => {
    const versions: Array<string | null> = [];
    const { user } = await jusquauCode([http.post('*/envoi/brouillons/*/validation/code', ({ request }) => {
      versions.push(request.headers.get('If-Match'));
      return HttpResponse.json({ error: 'conflit_version', message: 'Ce brouillon a changé.' }, { status: 409 });
    })]);
    const lue = String(serveur().version);
    await user.click(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' }));
    expect(await screen.findByText(/Modifié ailleurs, rechargez/)).toBeVisible();
    expect(versions).toEqual([lue]);
  });

  it('après le code, une version au contenu changé ailleurs n’est pas adoptée : bandeau', async () => {
    const { user } = await jusquauCode([http.post('*/envoi/brouillons/:id/validation/code', ({ params }) => {
      // Un collègue change le message juste après la demande.
      const b = serveur();
      demoDb.zone<Brouillon>('creation', 'brouillons').modifier(String(params['id']), { version: b.version! + 2, contenu: { ...b.contenu, sequence: [{ etape: 1, message_id: M2, delai_jours: 0 }] } });
      return HttpResponse.json({ envoye_a: 'v***@exemple.test', expire_le: '2027-01-12T09:10:00.000Z' });
    })]);
    await user.click(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' }));
    expect(await screen.findByText(/Modifié ailleurs, rechargez/)).toBeVisible();
  });
});
