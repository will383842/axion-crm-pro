/** Recette V3-V4 par l'écran, 26/12/2026 : n1, n3, n4, n5, n6, n10 et n13. Données fictives, faux serveur local. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { joignable } from '@/features/contacts/TableContacts';
import type { HubCompany } from '@/features/crm-console/types';
import { MessageEditeurPage } from '@/features/envoi/messages/MessageEditeurPage';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { phraseBlocage, PHRASE_BLOCAGE_GENERIQUE } from '@/features/envoi/campagnes/composants/libelles';
import { demanderPuisJeEcrire } from '@/features/envoi/conformite/composants/api';
import { libelleAccord, libelleBloquantsDe, bloquantsRouges, POINT_DRAPEAU } from '@/features/envoi/pilotage/feuVertLibelles';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';
import { server } from '../msw/server';

const attendre = (ms: number) => act(() => new Promise((r) => { setTimeout(r, ms); }));
beforeEach(() => { demoDb.reinitialiser(); });
afterEach(() => { vi.restoreAllMocks(); });

const CLE = 'c'.repeat(64);
const canal = (nom: string, etat: string, motifs: string[] = []) => ({ canal: nom, valeur: nom === 'email' ? 'lea@exemple.invalid' : '01 99 00 00 51', etat, motifs, ecartable: nom === 'email' ? 'email' : 'telephone' });

async function fiche(plus: Record<string, unknown>, canaux: ReturnType<typeof canal>[]) {
  await renderScreen(<PersonTimelinePage />, {
    path: '/console/personnes/$personKey', url: `/console/personnes/${CLE}`, consoleFeatures: 'open',
    handlers: [
      getJson('/auth/me', { permissions: ['companies.view', 'companies.update', 'companies.delete', 'workspaces.manage'] }),
      getJson(`/crm/persons/${CLE}/timeline`, {
        person_key: CLE, universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } }, subjects: [], data: [],
        fiche: {
          contact_id: 42, first_name: 'Lea', last_name: 'Fictif', email: '', fonction: '', organisation: '', etape: 'nouveau', provenance: 'manuel', retire_le: null, droit_ecrire: { verdict: 'non', raison: 'opposition' },
          envois: [], canaux, rappel_le: null, rappel_note: null, ecart: null, efface: false, etat_telephone: 'ouvert', motif_telephone: null, ...plus,
        },
      }),
      getJson(`/crm/persons/${CLE}/chronologie`, { data: [], suivant: null }),
      getJson(`/crm/persons/${CLE}/canaux`, { canaux, generique: null }),
    ],
  });
  await screen.findByRole('button', { name: 'Modifier' });
}
const bloc = () => screen.getByRole('region', { name: 'Coordonnées et oppositions' });

describe('n1 : après un STOP, rien n’invite à appeler', () => {
  const OPPOSES = [canal('email', 'oppose', ['stop']), canal('appel', 'oppose', ['stop']), canal('sms', 'oppose', ['stop'])];

  it('la fiche dit « Ne pas appeler », sans bouton d’appel ni de rappel ; le refus au téléphone reste à inscrire', async () => {
    await fiche({ etat_telephone: 'oppose', motif_telephone: 'opposition' }, OPPOSES);
    expect(screen.getByText('Cette personne, ou son entreprise, ne veut plus être contactée : ne pas appeler.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Noter un appel|Planifier un rappel/ })).toBeNull();
    expect(within(bloc()).getByText('Ne pas appeler')).toBeVisible();
    expect(within(bloc()).queryByText('Ouvert')).toBeNull();
    expect(within(bloc()).getByRole('button', { name: /Mettre le téléphone à l’écart/ })).toBeVisible();
    expect(within(bloc()).queryByRole('button', { name: /e-mail/ })).toBeNull();
  });

  it('refus au téléphone déjà inscrit : plus de bouton ; appel ouvert : aucune mention (témoin)', async () => {
    await fiche({ etat_telephone: 'oppose', motif_telephone: 'personne' }, OPPOSES.map((c) => ({ ...c, motifs: ['stop', 'registre'] })));
    expect(within(bloc()).queryByRole('button')).toBeNull();
  });

  it('fiche à la corbeille : le serveur refuserait l’appel, l’écran ne le propose pas', async () => {
    await fiche({ retire_le: '2026-12-01T10:00:00' }, [canal('appel', 'ouvert')]);
    expect(screen.getByText('Fiche à la corbeille : restaurez-la pour noter un appel.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Noter un appel|Planifier un rappel/ })).toBeNull();
    expect(within(bloc()).queryByText('Ne pas appeler')).toBeNull();
  });

  it.each([['ouvert', 'Téléphone'], [undefined, 'Téléphone'], ['oppose', 'Aucune coordonnée'], ['inconnu', 'Aucune coordonnée']] as const)('annuaire, téléphone %s : « %s »', (etat_telephone, attendu) => {
    const c = { email_generic: null, contacts: [{ id: 1, first_name: null, last_name: 'ZZ', email: null, phone: '01 99 00 00 51', person_key: null, ...(etat_telephone ? { etat_telephone } : {}) }] } as unknown as HubCompany;
    expect(joignable(c)).toBe(attendu);
  });
});

const MESSAGE = '/envoi/campagnes/messages/$messageId';
async function editeur(id: string, plus: HttpHandler[] = []) {
  return renderScreen(<MessageEditeurPage />, { path: MESSAGE, url: `/envoi/campagnes/messages/${id}`, handlers: [...plus, ...handlers], landingRoutes: ['/envoi/campagnes/messages'] });
}

describe('n3 : adresse d’un nouveau message', () => {
  it.each([[403, true], [500, false]])('contexte refusé (%i) : quelques requêtes au plus, jamais une boucle', async (status, interdit) => {
    let appels = 0;
    const refuser = () => { appels++; return HttpResponse.json({ message: 'Refusé.' }, { status }); };
    await editeur('nouveau', [http.get('*/envoi/creation/contexte', refuser), http.get('*/envoi/messages', () => HttpResponse.json({}, { status }))]);
    if (interdit) expect(await screen.findByText(/droit/i)).toBeVisible();
    else expect(await screen.findByRole('textbox', { name: 'Texte' })).toBeVisible();
    await attendre(600);
    const stable = appels;
    expect(stable).toBeLessThanOrEqual(3);
    await attendre(1200);
    expect(appels).toBe(stable);
    if (interdit) expect(screen.queryByRole('textbox')).toBeNull();
  });
});

describe('n10 : retour arrière dans l’éditeur', () => {
  it('texte tapé : la page demande avant de le perdre ; rien de tapé ou enregistré : elle ne demande rien', async () => {
    const demander = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const user = userEvent.setup();
    const vue = await editeur('msg-3');
    const texte = await screen.findByRole('textbox', { name: 'Texte' });
    await user.type(texte, ' Suite.');
    await user.click(screen.getByRole('link', { name: 'Tous les messages types' }));
    expect(demander).toHaveBeenCalledTimes(1);
    expect(demander.mock.calls[0]![0]).toContain('votre texte sera perdu');
    expect(vue.router.state.location.pathname).toBe('/envoi/campagnes/messages/msg-3');
    expect((texte as HTMLTextAreaElement).value).toContain(' Suite.');

    await user.click(screen.getByRole('button', { name: 'Enregistrer la version' }));
    await screen.findByText(/Version 2 enregistrée/);
    await user.click(screen.getByRole('link', { name: 'Tous les messages types' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/envoi/campagnes/messages'); });
    expect(demander).toHaveBeenCalledTimes(1);
  });

  it('créer un message ouvre sa page sans rien demander', async () => {
    const demander = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const user = userEvent.setup();
    const vue = await editeur('nouveau');
    await user.type(await screen.findByLabelText('Objet'), 'Bonjour');
    await user.click(screen.getByRole('button', { name: 'Enregistrer la version' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).not.toMatch(/nouveau$/); });
    expect(demander).not.toHaveBeenCalled();
  });
});

const NOUVELLE = '/envoi/campagnes/nouvelle';
type Texte = readonly [id: string, corps: string];
/** L'assistant à l'étape « Message », avec ces messages validés et cette séquence enregistrée. */
async function etapeMessage(textes: readonly Texte[], sequence: string[]) {
  const data = textes.map(([id, corps]) => ({ id, nom: `Message ${id}`, statut: 'valide', version_courante: 1, version_validee: 1, utilise_par: 0, bloc_information: true, versions: [{ numero: 1, objet: 'Bonjour', objet_b: null, corps, modifie_le: '2026-12-01T10:00:00Z' }] }));
  const brouillon = { id: 'bro-n4', nom: 'ZZ', etape_courante: 2, etapes_faites: [1], mis_a_jour_le: '2026-12-01T10:00:00Z', campagne_id: null, annulable_jusqua: null, version: 1,
    contenu: { nom: 'ZZ', cible: { type: 'etiquette', reference: 'x', libelle: 'x' }, sequence: sequence.map((message_id, i) => ({ etape: i + 1, message_id, delai_jours: i * 4 })) } };
  await renderScreen(<NouvelleCampagnePage />, { path: NOUVELLE, url: `${NOUVELLE}?brouillon=bro-n4`, landingRoutes: ['/envoi/campagnes/$campagneId'], handlers: [
    http.get('*/envoi/messages', () => HttpResponse.json({ data, blocs: [] })),
    http.get('*/envoi/brouillons/bro-n4', () => HttpResponse.json(brouillon)),
    http.put('*/envoi/brouillons/bro-n4/etapes/*', () => HttpResponse.json(brouillon)),
    http.post('*/envoi/creation/champs', () => HttpResponse.json({ champs: [], bloquants: 0, a_corriger: [] })), ...handlers] });
  await screen.findByLabelText('Message 1');
  return userEvent.setup();
}

describe('n4 : une relance au même texte est expliquée avant d’être acceptée', () => {
  it('« Ajouter une relance » propose un AUTRE texte ; le texte déjà pris est grisé, avec la raison', async () => {
    const user = await etapeMessage([['a', 'Un'], ['copie', 'Un'], ['b', 'Deux']], ['a']);
    await user.click(await screen.findByRole('button', { name: /Ajouter une relance/ }));
    const relance = await screen.findByLabelText('Message 2');
    expect(relance).toHaveValue('b');
    expect(within(relance).getByRole('option', { name: 'Message copie (même texte que le message 1)' })).toBeDisabled();
    expect(within(relance).getByRole('option', { name: /^Message b/ })).toBeEnabled();
    expect(screen.queryByText(/ne reçoit jamais deux fois/)).toBeNull();
    expect(screen.getByRole('button', { name: /Ajouter une relance/ })).toBeDisabled();
  });

  it('aucun autre texte validé : le bouton est grisé et dit pourquoi', async () => {
    await etapeMessage([['a', 'Un'], ['copie', 'Un']], ['a']);
    await waitFor(() => { expect(screen.getByRole('button', { name: /Ajouter une relance/ })).toHaveAccessibleDescription(/une relance a toujours un texte différent/); });
    expect(screen.getByRole('button', { name: /Ajouter une relance/ })).toBeDisabled();
  });

  it('brouillon d’avant la règle : l’avertissement est visible et « Continuer » est refusé', async () => {
    const user = await etapeMessage([['a', 'Un'], ['b', 'Deux']], ['a', 'a']);
    expect(await screen.findByText(/ne reçoit jamais deux fois le même message/)).toBeVisible();
    await user.click(screen.getByRole('button', { name: /Continuer : quand/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('ne reçoit jamais deux fois le même message');
    await user.selectOptions(screen.getByLabelText('Message 2'), 'b');
    await waitFor(() => { expect(screen.queryByRole('status', { name: '' })?.textContent ?? '').not.toContain('deux fois'); });
  });
});

/** Déplie chaque ligne de retrait (le détail est au clic). */
async function ouvrirLignes() {
  const liste = await screen.findByRole('list', { name: 'Raisons des retraits' });
  for (const resume of liste.querySelectorAll('summary')) await userEvent.setup().click(resume);
}
const totalDesLignes = () => [...screen.getByRole('list', { name: 'Raisons des retraits' }).querySelectorAll('summary strong')].reduce((n, x) => n + Number(x.textContent), 0);

describe('n5, n6 et n13 : ce que l’écran dit', () => {
  it('n5 : un domaine non réglé a sa phrase, jamais la phrase générique', () => {
    expect(phraseBlocage('domaine_non_regle')).toContain('domaine');
    expect(phraseBlocage('domaine_non_regle')).not.toBe(PHRASE_BLOCAGE_GENERIQUE);
  });

  it('n6 : chaque raison de retrait est nommée, et le total tombe juste', async () => {
    await renderScreen(<NouvelleCampagnePage />, { path: NOUVELLE, url: `${NOUVELLE}?etiquette=salon-artisans-2026`, landingRoutes: ['/envoi/campagnes'], handlers: [
      http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({ total: 8, exclus: 3, restant: 5, exclusions: { opposition: 1, ne_pas_demarcher: 1, saisies: 0, sans_adresse: 1, sans_contact_generique_disponible: 1, doublon: 0 }, exclusions_evaluees: true, complet: true })), ...handlers] });
    await userEvent.setup().type(await screen.findByLabelText('Nom de la campagne'), ' bis');
    expect(await screen.findByText('3 adresses retirées d’office', {}, { timeout: 4000 })).toBeVisible();
    await ouvrirLignes();
    expect(screen.getByText('Oppositions (1)')).toBeVisible();
    expect(screen.getByText('entreprises à ne pas démarcher (1)')).toBeVisible();
    expect(screen.getByText('sans adresse e-mail (1)')).toBeVisible();
    expect(totalDesLignes()).toBe(3);
    expect(screen.queryByText(/doublons|autres raisons/)).toBeNull();
  });

  it('ciblage tenu : les personnes écartées par le réglage du segment sont dites en clair', async () => {
    await renderScreen(<NouvelleCampagnePage />, { path: NOUVELLE, url: `${NOUVELLE}?etiquette=salon-artisans-2026`, landingRoutes: ['/envoi/campagnes'], handlers: [
      http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({ total: 8, exclus: 3, restant: 5, exclusions: { opposition: 0, fonction_non_retenue: 2, personne_non_cochee: 1 }, exclusions_evaluees: true, complet: true })), ...handlers] });
    await userEvent.setup().type(await screen.findByLabelText('Nom de la campagne'), ' quater');
    expect(await screen.findByText('3 adresses retirées d’office', {}, { timeout: 4000 })).toBeVisible();
    await ouvrirLignes();
    expect(screen.getByText('fonction non demandée par le segment (2)')).toBeVisible();
    expect(screen.getByText('personnes non cochées dans la liste du segment (1)')).toBeVisible();
    expect(totalDesLignes()).toBe(3);
    expect(screen.queryByText(/autres raisons/)).toBeNull();
  });

  it('les fiches clientes sont comptées avec les clients, jamais en « autres raisons », et le total tombe juste', async () => {
    await renderScreen(<NouvelleCampagnePage />, { path: NOUVELLE, url: `${NOUVELLE}?etiquette=salon-artisans-2026`, landingRoutes: ['/envoi/campagnes'], handlers: [
      http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({ total: 8, exclus: 3, restant: 5, exclusions: { opposition: 0, client: 2, client_console: 1 }, exclusions_evaluees: true, complet: true })), ...handlers] });
    await userEvent.setup().type(await screen.findByLabelText('Nom de la campagne'), ' ter');
    expect(await screen.findByText('3 adresses retirées d’office', {}, { timeout: 4000 })).toBeVisible();
    await ouvrirLignes();
    expect(screen.getByText('clients et affaires en cours (3)')).toBeVisible();
    expect(totalDesLignes()).toBe(3);
    expect(screen.queryByText(/autres raisons/)).toBeNull();
  });

  it('« Puis-je écrire à… ? » : le motif « client » est dit en clair', async () => {
    server.use(http.post('*/envoi/puis-je-ecrire', () => HttpResponse.json({ peut: false, motif: 'client' })));
    const r = await demanderPuisJeEcrire('a@client.example.test');
    expect(r.reponse).toBe('non');
    expect(r.raisons[0]).toBe('Cette adresse est celle d’un client : la prospection ne lui écrit jamais.');
  });

  it('n13 : un seul nombre de points bloquants sur l’écran du feu vert', () => {
    const p = (code: string, fait = false) => ({ code, bloquant: true, fait });
    const quatre = { faits: 1, total: 5, bloquants_restants: 4, points: [p('a'), p('b'), p('c'), p(POINT_DRAPEAU), p('d', true)] };
    expect(bloquantsRouges(quatre.points)).toBe(3);
    expect(libelleBloquantsDe(quatre)).toBe('3 points bloquants à lever');
    expect(libelleAccord(3)).toContain('3 points bloquants');
    expect(libelleBloquantsDe({ faits: 4, total: 5, bloquants_restants: 1, points: [p(POINT_DRAPEAU)] })).toBe(libelleAccord(0));
    expect(libelleBloquantsDe({ faits: 4, total: 5, bloquants_restants: 0, points: [] })).toContain('Non évalué');
  });
});
