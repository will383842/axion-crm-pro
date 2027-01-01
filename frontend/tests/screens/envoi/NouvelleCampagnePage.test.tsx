/**
 * DM2-ASS — l'assistant « Nouvelle campagne » en 5 étapes, contre le faux
 * serveur de démo (mêmes handlers que la démo et l'e2e).
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import userEvent from '@testing-library/user-event';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { IDENTIFIANTS_DEMO } from '@/demo/donnees';
import { definirEtatForce } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const CHEMIN = '/envoi/campagnes/nouvelle';

async function ouvrir(url = `${CHEMIN}?etiquette=salon-artisans-2026`) {
  const view = await renderScreen(<NouvelleCampagnePage />, {
    path: CHEMIN,
    url,
    handlers,
    landingRoutes: ['/envoi/campagnes/$campagneId'],
  });
  await screen.findByRole('heading', { level: 1, name: 'Nouvelle campagne' });
  return { ...view, user: userEvent.setup() };
}

type Utilisateur = ReturnType<typeof userEvent.setup>;

async function continuer(user: Utilisateur, nom: RegExp) {
  const bouton = await screen.findByRole('button', { name: nom });
  await waitFor(() => { expect(bouton).toBeEnabled(); });
  await user.click(bouton);
}

describe('NouvelleCampagnePage', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
  });

  it('« Continuer » affiche le motif du serveur si l’enregistrement échoue, au lieu de ne rien faire', async () => {
    const motif = 'Enregistrement refusé : brouillon verrouillé.';
    const refus = [
      http.post('*/envoi/brouillons', () => HttpResponse.json({ message: motif }, { status: 409 })),
      http.put('*/envoi/brouillons/*/etapes/*', () => HttpResponse.json({ message: motif }, { status: 409 })),
    ];
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [...refus, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const user = userEvent.setup();
    await continuer(user, /Continuer : message/);
    expect(await screen.findByRole('alert')).toHaveTextContent(motif);
    expect(screen.getByRole('button', { name: /Continuer : message/ })).toBeInTheDocument();
  });

  it('au moment de choisir qui reçoit, l’écran dit que les médias ne reçoivent pas de campagne', async () => {
    await ouvrir();
    const etape = await screen.findByRole('region', { name: 'Étape 1' });
    expect(within(etape).getByText('Les médias ne reçoivent pas de campagne : contactez-les un par un.')).toBeVisible();
  });

  it('?etiquette=salon-artisans-2026 pré-remplit la cible, avec ses joignables', async () => {
    const { user } = await ouvrir();
    const radio = await screen.findByRole('radio', { name: /salon-artisans-2026/ });
    expect(radio).toBeChecked();
    // Le compte arrive au premier vrai changement : ouvrir le lien n'enregistre rien.
    await user.type(screen.getByLabelText('Nom de la campagne'), ' bis');
    // 434 adresses, 46 retirées d'office : 388 joignables (maquette validée).
    expect(await screen.findByText(/46 adresses retirées d’office/, {}, { timeout: 3000 })).toBeVisible();
    expect(screen.getByText('388')).toBeVisible();
  });

  it('un message au champ mal écrit ne se choisit pas ; déjà choisi, il bloque l’étape 2 et l’écran dit quoi écrire', async () => {
    demoDb.messagesTypes.ajouter({
      id: 'msg-test-rdv',
      nom: 'Prise de rendez-vous',
      version_courante: 1,
      utilise_par: 0,
      versions: [{ numero: 1, objet: 'Un rendez-vous ?', objet_b: null, corps: 'Bonjour {prénom},\n\nPrenez rendez-vous : {lien_rdv}\n\nClaire', modifie_le: '2027-01-11T10:00:00.000Z' }],
    });
    // Brouillon d'avant la règle : le premier message y est déjà choisi, et le serveur le refuse.
    const refus = http.post('*/envoi/creation/champs', async ({ request }) => {
      const { sequence } = (await request.json()) as { sequence: Array<{ message_id: string }> };
      return HttpResponse.json({ champs: [], bloquants: 0, a_corriger: sequence[0]!.message_id === 'msg-1' ? ['Champ à corriger : “{prénom}”. Écrivez {{prenom|Madame, Monsieur}} à la place.'] : [] });
    });
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [refus, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const user = userEvent.setup();
    await continuer(user, /Continuer : message/);
    expect(await screen.findByRole('option', { name: 'Prise de rendez-vous (champ à corriger)' })).toBeDisabled();
    expect(await screen.findByText(/Écrivez \{\{prenom\|Madame, Monsieur\}\} à la place/)).toBeVisible();
    await continuer(user, /Continuer : quand/);
    expect(await screen.findByRole('alert')).toHaveTextContent('Un champ de vos messages est mal écrit');
    expect(screen.queryByRole('heading', { name: 'Quand et par où ?' })).not.toBeInTheDocument();

    await user.selectOptions(screen.getByLabelText('Message 1'), 'msg-2');
    await waitFor(() => { expect(screen.queryByText(/ne peuvent pas partir/)).not.toBeInTheDocument(); });
    await continuer(user, /Continuer : quand/);
    expect(await screen.findByRole('heading', { name: 'Quand et par où ?' })).toBeVisible();
  });

  it('la valeur de repli montrée est celle écrite dans le message, sans case qui n’aurait aucun effet', async () => {
    const { user } = await ouvrir();
    await continuer(user, /Continuer : message/);
    expect(await screen.findByText('Valeur de repli, écrite dans le message : « Madame, Monsieur ».')).toBeVisible();
    expect(screen.queryByRole('textbox', { name: /repli/i })).not.toBeInTheDocument();
  });

  it('m8 : messages types illisibles, l’étape 1 le dit et « Réessayer » les relit sans perdre la saisie', async () => {
    let panne = true;
    const lecture = http.get('*/envoi/messages', () => (panne ? HttpResponse.json({ message: 'panne' }, { status: 500 }) : undefined));
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [lecture, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const user = userEvent.setup();
    const alerte = await screen.findByText(/Vos messages types n’ont pas pu être lus/, {}, { timeout: 5000 });
    expect(alerte.closest('[role="alert"]')).not.toBeNull();
    await user.type(screen.getByLabelText('Nom de la campagne'), ' bis');
    panne = false;
    screen.getByRole('button', { name: 'Réessayer' }).focus();
    await user.keyboard('{Enter}');
    await waitFor(() => { expect(screen.queryByText(/n’ont pas pu être lus/)).not.toBeInTheDocument(); });
    expect(screen.getByLabelText('Nom de la campagne')).toHaveValue('Campagne salon-artisans-2026 bis');
  });

  it('« Demain 9:00 » règle le départ', async () => {
    const { user } = await ouvrir();
    await continuer(user, /Continuer : message/);
    await continuer(user, /Continuer : quand/);
    await user.click(await screen.findByRole('button', { name: 'Demain 9:00' }));
    expect(screen.getByLabelText('Jour')).toHaveValue('2027-01-13');
    expect(screen.getByLabelText('Heure')).toHaveValue('09:00');
  });

  it('un contrôle rouge empêche l’étape 5', async () => {
    const { user } = await ouvrir();
    await continuer(user, /Continuer : message/);
    await continuer(user, /Continuer : quand/);
    await user.click(await screen.findByRole('button', { name: 'Demain 9:00' }));
    // Une boîte suspendue choisie : le contrôle « Boîtes prêtes » est bloquant.
    const domaine = await screen.findByRole('combobox', { name: 'Domaine d’envoi' });
    await screen.findByRole('option', { name: 'prospection-d.example' });
    await user.selectOptions(domaine, 'prospection-d.example');
    await user.click(screen.getByRole('checkbox', { name: /marc@prospection-d/ }));
    await continuer(user, /Continuer : vérification/);
    const controles = await screen.findByRole('list', { name: 'Contrôles avant lancement' });
    expect(await within(controles).findByText(/Boîtes prêtes/)).toBeVisible();
    expect(await screen.findByText(/à corriger/i)).toBeVisible();
    expect(screen.getByRole('button', { name: /Continuer : lancement/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /Envoi/ })).toBeDisabled();
  });

  it('le code faux est refusé ; le bon programme la campagne ; « Annuler » la remet en brouillon', async () => {
    const { user } = await ouvrir();
    await continuer(user, /Continuer : message/);
    await continuer(user, /Continuer : quand/);
    await user.click(await screen.findByRole('button', { name: 'Demain 9:00' }));
    await continuer(user, /Continuer : vérification/);
    await continuer(user, /Continuer : lancement/);

    await user.click(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' }));
    const champ = await screen.findByLabelText('Code reçu par e-mail');

    await user.type(champ, '000000');
    await user.click(screen.getByRole('button', { name: 'Valider et programmer' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/code/i);
    expect(demoDb.campagnes.filtrer((c) => c.nom.includes('salon-artisans-2026'))).toHaveLength(0);

    await user.clear(champ);
    await user.type(champ, IDENTIFIANTS_DEMO.code);
    await user.click(screen.getByRole('button', { name: 'Valider et programmer' }));
    expect(await screen.findByText(/Campagne programmée/)).toBeVisible();
    const creees = demoDb.campagnes.filtrer((c) => c.cible.reference === 'salon-artisans-2026' && c.statut === 'programmee');
    expect(creees.length).toBeGreaterThan(0);

    await user.click(screen.getByRole('button', { name: /Annuler la validation/ }));
    expect(await screen.findByText(/remise en brouillon/)).toBeVisible();
    const campagneId = creees[creees.length - 1]!.id;
    expect(demoDb.campagnes.trouver(campagneId)?.statut).toBe('brouillon');
  });

  it('ni case de suivi, ni texte d’ouverture, ni pixel : à l’étape message comme au récapitulatif', async () => {
    const { user, container } = await ouvrir();
    await continuer(user, /Continuer : message/);
    await screen.findByLabelText('Message 1');
    expect(screen.queryByRole('switch', { name: /ouverture/i })).not.toBeInTheDocument();
    expect(container.textContent ?? '').not.toMatch(/ouverture|pixel|estimation/i);
    await continuer(user, /Continuer : quand/);
    await user.click(await screen.findByRole('button', { name: 'Demain 9:00' }));
    await continuer(user, /Continuer : vérification/);
    await continuer(user, /Continuer : lancement/);
    await screen.findByRole('button', { name: 'Valider et programmer' });
    expect(container.textContent ?? '').not.toMatch(/ouverture|pixel/i);
  });

  it('sans cible dans l’espace : état vide', async () => {
    definirEtatForce('vide');
    try {
      await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: CHEMIN, handlers });
      expect(await screen.findByText('Rien à cibler')).toBeVisible();
    } finally {
      definirEtatForce(null);
    }
  });
});

describe('NouvelleCampagnePage, contrat du vrai serveur', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
  });

  const brouillon = (version: number) => ({
    id: 'bro-t', nom: 'Essai', version, etape_courante: 1, etapes_faites: [], contenu: {},
    mis_a_jour_le: '2027-01-11T10:00:00.000Z', campagne_id: null, annulable_jusqua: null,
  });

  it('chaque enregistrement envoie If-Match (version lue), et aucune estimation sans brouillon', async () => {
    const versions: Array<string | null> = [];
    const estimations: string[] = [];
    let version = 1;
    const serveur = [
      http.post('*/envoi/brouillons', () => HttpResponse.json(brouillon(1), { status: 201 })),
      http.post('*/envoi/brouillons/:id/cible/estimation', ({ params }) => {
        estimations.push(String(params['id']));
        return HttpResponse.json({ total: 4, exclus: 0, restant: 4, exclusions: {}, exclusions_evaluees: true });
      }),
      // Comme le serveur réel : 428 sans en-tête, 409 si la version est périmée.
      http.put('*/envoi/brouillons/*/etapes/*', ({ request }) => {
        const lue = request.headers.get('If-Match');
        versions.push(lue);
        if (lue === null) return HttpResponse.json({ message: 'If-Match obligatoire.' }, { status: 428 });
        if (lue !== String(version)) return HttpResponse.json({ message: 'Version périmée.' }, { status: 409 });
        version += 1;
        return HttpResponse.json(brouillon(version));
      }),
    ];
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [...serveur, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const user = userEvent.setup();
    await continuer(user, /Continuer : message/);
    await continuer(user, /Continuer : quand/);
    expect(await screen.findByRole('heading', { name: 'Quand et par où ?' })).toBeVisible();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(versions.slice(0, 2)).toEqual(['1', '2']);
    expect(estimations).not.toContain('nouveau');
  });

  it('les identifiants de message du serveur : le premier message validé est choisi, jamais un identifiant inconnu', async () => {
    const champs: string[] = [];
    const id = '0a670dc9-9b95-48c3-935b-86c44317e248';
    const message = {
      id, nom: 'Message réel', statut: 'valide', version_courante: 1, version_validee: 1, utilise_par: 0, bloc_information: true,
      versions: [{ numero: 1, objet: 'Bonjour', objet_b: null, corps: 'Bonjour', modifie_le: '2027-01-11T10:00:00.000Z' }],
    };
    const serveur = [
      http.get('*/envoi/messages', () => HttpResponse.json({ data: [message], blocs: [] })),
      http.post('*/envoi/creation/champs', async ({ request }) => {
        champs.push(((await request.json()) as { sequence: Array<{ message_id: string }> }).sequence[0]!.message_id);
        return HttpResponse.json({ champs: [], bloquants: 0 });
      }),
    ];
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [...serveur, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const user = userEvent.setup();
    await continuer(user, /Continuer : message/);
    await waitFor(() => { expect(champs).toContain(id); });
    expect(champs).not.toContain('msg-1');
    await continuer(user, /Continuer : quand/);
    expect(await screen.findByRole('heading', { name: 'Quand et par où ?' })).toBeVisible();
  });

  it('étape Message, segment incomplet : la phrase du serveur s’affiche, pas un tableau absent sans raison', async () => {
    const message = 'Le segment choisi est en cours de calcul : son nombre de membres est provisoire.';
    const refus = http.post('*/envoi/creation/champs', () => HttpResponse.json({ error: 'segment_incomplet', message }, { status: 409 }));
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [refus, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    await continuer(userEvent.setup(), /Continuer : message/);
    expect(await screen.findByText(message, {}, { timeout: 5000 })).toBeVisible();
  }, 10_000);

  it('l’estimation est relue après l’enregistrement de la cible (le serveur ne l’évalue qu’ensuite)', async () => {
    let enregistre = false;
    const serveur = [
      http.post('*/envoi/brouillons/:id/cible/estimation', () =>
        HttpResponse.json({ total: 6, exclus: enregistre ? 2 : 0, restant: enregistre ? 4 : 6, exclusions: {}, exclusions_evaluees: enregistre })),
      http.put('*/envoi/brouillons/*/etapes/1', () => {
        enregistre = true;
        return HttpResponse.json({ id: 'bro-0001', nom: 'x', version: 2, etape_courante: 1, etapes_faites: [1], contenu: {}, mis_a_jour_le: '2027-01-11T10:00:00.000Z', campagne_id: null, annulable_jusqua: null });
      }),
    ];
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: CHEMIN, handlers: [...serveur, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const user = userEvent.setup();
    await user.click(await screen.findByRole('radio', { name: /salon-artisans-2026/ }));
    await waitFor(() => { expect(screen.getByTestId('joignables-estimes')).toHaveTextContent('Joignables : 4'); }, { timeout: 4000 });
  });

  /** Brouillon rouvert à l'étape 2, sur un serveur qui note chaque enregistrement. */
  async function rouvrir(message: string, repondre: (n: number) => Response, plus: Partial<{ sequence: unknown }> = {}) {
    const envois: Array<{ etape: string; corps: { sequence?: Array<{ message_id: string }> } }> = [];
    const lectures: number[] = [];
    const sequence = 'sequence' in plus ? plus.sequence : [{ etape: 1, message_id: message, delai_jours: 0 }];
    const cible = { type: 'etiquette', reference: 'salon-artisans-2026', libelle: 'salon-artisans-2026' };
    const serveur = [
      http.get('*/envoi/brouillons/bro-t', () => {
        lectures.push(lectures.length);
        return HttpResponse.json({ ...brouillon(5 + 2 * (lectures.length - 1)), etape_courante: 2, nom: `Lecture ${lectures.length}`, contenu: { cible, ...(sequence === undefined ? {} : { sequence }) } });
      }),
      http.put('*/envoi/brouillons/*/etapes/:etape', async ({ request, params }) => {
        envois.push({ etape: String(params['etape']), corps: (await request.json()) as { sequence?: Array<{ message_id: string }> } });
        return repondre(envois.length);
      }),
    ];
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?brouillon=bro-t`, handlers: [...serveur, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    await screen.findByLabelText('Message 1');
    return { envois, lectures, user: userEvent.setup() };
  }
  const accepter = (n: number) => HttpResponse.json(brouillon(5 + n));
  const attendre = (ms: number) => act(() => new Promise((r) => { setTimeout(r, ms); }));
  const messagesEnvoyes = (envois: Array<{ corps: { sequence?: Array<{ message_id: string }> } }>) => envois.flatMap((e) => (e.corps.sequence ?? []).map((l) => l.message_id));

  it('brouillon rouvert avec un message archivé ou inconnu : jamais remplacé en silence, on demande de choisir', async () => {
    const { envois, user } = await rouvrir('msg-archive', accepter);
    expect(await screen.findByText(/n’est plus proposé/)).toBeVisible();
    const choix = screen.getByLabelText('Message 1');
    expect(choix).toHaveValue('msg-archive');
    expect(choix).toHaveAttribute('aria-invalid', 'true');
    expect(within(choix).getByRole('option', { name: 'Message à choisir' })).toBeDisabled();
    await attendre(900);
    expect(messagesEnvoyes(envois).filter((id) => id !== 'msg-archive')).toEqual([]);

    await user.click(screen.getByRole('button', { name: /Continuer : quand/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('message validé');
    await user.selectOptions(choix, 'msg-1');
    expect(screen.queryByText(/n’est plus proposé/)).not.toBeInTheDocument();
    await waitFor(() => { expect(messagesEnvoyes(envois)).toContain('msg-1'); }, { timeout: 3000 });
  });

  it('étape encore neuve : le premier message validé est proposé, sans alerte', async () => {
    await rouvrir('', accepter, { sequence: undefined });
    await waitFor(() => { expect(screen.getByLabelText('Message 1')).toHaveValue('msg-1'); });
    expect(screen.queryByText(/n’est plus proposé/)).not.toBeInTheDocument();
  });

  it('modifié ailleurs (409) : bandeau, plus aucun enregistrement automatique, et « Recharger » relit le brouillon', async () => {
    const { envois, lectures, user } = await rouvrir('msg-1', () => HttpResponse.json({ error: 'conflit_version', message: 'Version périmée.' }, { status: 409 }));
    const delai = async () => { await user.click(screen.getByRole('button', { name: /Ajouter une relance/ })); };
    await delai();
    const bandeau = await screen.findByRole('alert', {}, { timeout: 3000 });
    expect(bandeau).toHaveTextContent('Modifié ailleurs, rechargez');
    const avant = envois.length;
    // Plus rien ne se saisit ni ne part : ce qui serait tapé ici serait perdu.
    expect(screen.getByLabelText('Message 1')).toBeDisabled();
    expect(screen.getByRole('button', { name: /Continuer : quand/ })).toBeDisabled();
    await attendre(900);
    expect(envois).toHaveLength(avant);
    // Le bandeau reste visible d'une étape à l'autre.
    await user.click(screen.getByRole('button', { name: /Cible/ }));
    expect(screen.getByRole('alert')).toHaveTextContent('Modifié ailleurs');

    await user.click(screen.getByRole('button', { name: 'Recharger' }));
    await waitFor(() => { expect(lectures).toHaveLength(2); });
    expect(await screen.findByLabelText('Message 1')).toBeEnabled();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('deux enregistrements en file : après un 409, le second ne part pas ; « Continuer » reste sur l’étape', async () => {
    const { envois, user } = await rouvrir('msg-1', () => HttpResponse.json({ error: 'conflit_version', message: 'Version périmée.' }, { status: 409 }));
    const suite = screen.getByRole('button', { name: /Continuer : quand/ });
    await waitFor(() => { expect(suite).toBeEnabled(); });
    act(() => { suite.click(); suite.click(); });
    expect(await screen.findByText(/Modifié ailleurs, rechargez/)).toBeVisible();
    await user.click(suite);
    await attendre(700);
    expect(envois).toHaveLength(1);
    expect(screen.queryByRole('heading', { name: 'Quand et par où ?' })).not.toBeInTheDocument();
  });
});
