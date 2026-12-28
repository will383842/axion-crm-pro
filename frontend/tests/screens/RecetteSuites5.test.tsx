/** Recette, suites 5 : une réponse tardive ne ferme, ne vide et n'affirme rien à tort. Données FICTIVES (dépôt public). */
import { useLayoutEffect, useState, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { GlobalSearch } from '@/components/ui';
import { demoDb } from '@/demo/base';
import { handlers as taches } from '@/demo/handlers/crm/accueil.handlers';
import { handlers as affaires } from '@/demo/handlers/crm/affaires.handlers';
import { cleDePersonne } from '@/demo/donnees/crm/contacts';
import { handlers as contacts } from '@/demo/handlers/crm/contacts.handlers';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { handlers as messages } from '@/demo/handlers/envoi/creation.handlers';
import { ConfirmerDeconnexion } from '@/features/auth/sessions/ConfirmerDeconnexion';
import { AjouterSiteModal } from '@/features/collecte/sites/AjouterSiteModal';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { CanauxFiche } from '@/features/crm-console/fiche/CanauxFiche';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { NoteFiche } from '@/features/crm-console/fiche/NoteFiche';
import { DestinatairesPage } from '@/features/envoi/conformite/DestinatairesPage';
import { DialogueAjouterDomaine } from '@/features/envoi/infrastructure/composants/DialogueAjouterDomaine';
import { DialogueAjouterIp } from '@/features/envoi/infrastructure/composants/DialogueAjouterIp';
import { MessageEditeurPage } from '@/features/envoi/messages/MessageEditeurPage';
import { TestMessage } from '@/features/envoi/messages/composants/TestMessage';
import { SaisieDecision } from '@/features/envoi/pilotage/composants/DecisionFeuVert';
import { ModaleStop } from '@/features/envoi/reponses/composants/ModaleStop';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import type { Reponse } from '@/features/envoi/reponses/composants/libelles';
import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { UsersPage } from '@/features/users/UsersPage';
import { ouiEtCompter } from '../helpers/questions';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

// F1 : quitter une saisie pose la question ; ici on répond « OK, abandonner », comme le fait la personne.
ouiEtCompter({
  'tâche : page quittée pendant l’envoi, l’échec se dit sans donnée personnelle': 1,
});

beforeEach(() => { demoDb.reinitialiser(); });
afterEach(() => { notes.success.mockReset(); notes.error.mockReset(); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'scraping.config', 'scraping.run', 'users.manage', 'rgpd.handle', 'rgpd.view', 'workspaces.manage', 'contacts.view_pii'] });
const EXPLICATION = /cette fenêtre reste ouverte/;
const fenetre = () => within(screen.getByRole('dialog'));
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const saisir = async (champ: string | RegExp, texte: string) => { await userEvent.type(fenetre().getByLabelText(champ), texte); };

/** Une écriture dont le test choisit l'instant et le contenu de la réponse. */
function retenue(methode: 'post' | 'patch', chemin: string) {
  let repondre: (r: Response) => void = () => { throw new Error(`${chemin} : aucune demande reçue`); };
  const recues: unknown[] = [];
  const handler = http[methode](apiUrl(chemin), async ({ request }) => {
    const reponse = new Promise<Response>((ok) => { repondre = ok; });
    recues.push(await request.clone().text());
    return reponse;
  });
  const rendre = async (statut: number, corps: object = {}) => {
    await waitFor(() => { expect(recues).not.toHaveLength(0); });
    await act(async () => { repondre(statut === 0 ? HttpResponse.error() : HttpResponse.json(corps, { status: statut })); await Promise.resolve(); });
  };
  return { handler, recues, rendre };
}

/** Croix, Échap et « Annuler » : la fenêtre reste, et dit pourquoi. */
async function fermetureRetenue(annuler = 'Annuler') {
  await userEvent.keyboard('{Escape}');
  expect(await screen.findByText(EXPLICATION)).toHaveAttribute('role', 'status');
  await userEvent.click(fenetre().getByRole('button', { name: 'Fermer' }));
  const bouton = fenetre().queryByRole('button', { name: annuler });
  if (bouton !== null) await userEvent.click(bouton);
  expect(screen.getByRole('dialog')).toBeInTheDocument();
}

const RIEN = () => undefined;
const vide = (chemin: string) => getJson(chemin, { data: [] });
type Cas = [nom: string, ecran: ReactNode, path: string, methode: 'post' | 'patch', chemin: string, autres: HttpHandler[], remplir: () => Promise<void>];

const FENETRES: Cas[] = [
  ['demande RGPD', <RgpdRequestsPage key="1" />, '/rgpd/requests', 'post', '/rgpd/requests', [vide('/rgpd/requests')], async () => {
    await cliquer('Nouvelle demande'); await userEvent.selectOptions(fenetre().getByLabelText('Type'), 'access'); await saisir('Adresse e-mail de la personne', 'zz@example.test'); await cliquer('Créer');
  }],
  ['invitation', <UsersPage key="2" />, '/users', 'post', '/users', [getJson('/users', { data: [{ id: 'x', name: 'ZZ', email: 'x@example.test', roles: [] }] })], async () => {
    await cliquer('Inviter un utilisateur'); await saisir('Adresse e-mail', 'zz@example.test'); await saisir('Nom', 'ZZ'); await cliquer('Créer le compte');
  }],
  ['destinataire', <DestinatairesPage key="3" />, '/envoi/destinataires', 'post', '/envoi/carnet', [vide('/envoi/carnet')], async () => {
    await cliquer('Ajouter un destinataire'); await saisir('Adresse e-mail', 'zz@example.test'); await cliquer('Ajouter');
  }],
  ['tâche', <MesTachesPage key="4" />, '/mes-taches', 'post', '/crm/taches', taches, async () => {
    await cliquer('Ajouter une tâche'); await saisir('Intitulé', 'ZZ'); await cliquer('Enregistrer');
  }],
  ['étiquette', <TagsManagerPage key="5" />, '/tags', 'post', '/tags', [vide('/tags')], async () => {
    await cliquer('Nouvelle étiquette'); await saisir(/^Nom/, 'ZZ'); await cliquer('Créer');
  }],
  ['contact', <AjoutRapideContact key="6" open onClose={RIEN} />, '/x', 'post', '/crm/contacts', [vide('/crm/contacts/doublons'), getJson('/crm/entreprises/choix', { data: [{ id: 9, denomination: 'ZZ ATELIER', siren: null, siret: null, code_postal: null, ville: null }], indice: null })], async () => {
    await saisir(/^Nom/, 'ZZ'); await saisir(/^E-mail/, 'zz@example.test');
    await userEvent.type(fenetre().getByLabelText(/^Organisation/), 'ZZ atelier'); // le serveur refuse un contact sans entreprise (t13)
    await userEvent.click(await fenetre().findByRole('option', { name: /ZZ ATELIER/ }));
    await userEvent.selectOptions(fenetre().getByLabelText(/^Provenance/), 'salon'); await cliquer('Ajouter ce contact');
  }],
  ['site de collecte', <AjouterSiteModal key="7" open onClose={RIEN} />, '/x', 'post', '/collecte/sites', [], async () => {
    await saisir('Nom de domaine', 'zz.test'); await cliquer('Ajouter le site');
  }],
  ['domaine', <DialogueAjouterDomaine key="8" ouvert fermer={RIEN} />, '/x', 'post', '/envoi/domaines', [], async () => {
    await saisir('Nom du domaine', 'zz.example'); await cliquer('Ajouter le domaine');
  }],
  ['feu vert', <SaisieDecision key="9" decision="retire" figee="e" onFermer={RIEN} onPerime={RIEN} />, '/x', 'post', '/envoi/feu-vert/decision', [], async () => {
    await saisir('Motif', 'Un motif assez long'); await cliquer('Confirmer le retrait');
  }],
  ['test de message', <TestMessage key="10" ouvert onFermer={RIEN} objet="ZZ" objetB={null} corps="ZZ" onEnvoye={RIEN} />, '/x', 'post', '/envoi/messages/test', messages, async () => { await cliquer('Envoyer le test'); }],
  ['note', <NoteFiche key="11" personKey="p" />, '/x', 'post', '/crm/persons/p/notes', [], async () => {
    await cliquer('Ajouter une note'); await saisir('Note', 'ZZ'); await cliquer('Enregistrer');
  }],
  ['mise à l’écart', <CanauxFiche key="12" personKey="p" peutEcarter canauxFiche={[{ canal: 'email', valeur: null, etat: 'ouvert', motifs: [], ecartable: 'email' }]} />, '/x', 'post', '/crm/persons/p/canaux/email/ecarter', [http.get(apiUrl('/crm/persons/p/canaux'), () => HttpResponse.json({}, { status: 500 }))], async () => {
    await cliquer('Mettre l’e-mail à l’écart'); await cliquer('Confirmer la mise à l’écart');
  }],
  ['déconnexion', <ConfirmerDeconnexion key="13" titre="ZZ ?" description="ZZ" succes="ZZ" geste={() => import('@/lib/api').then(({ api }) => api.post('/zz'))} onClose={RIEN} />, '/x', 'post', '/zz', [], async () => { await cliquer('Déconnecter'); }],
  ['affaire perdue', <AffairesPage key="14" />, '/affaires', 'patch', '/crm/affaires/:id', affaires, async () => {
    await userEvent.selectOptions((await screen.findAllByLabelText(/^Déplacer /))[0]!, 'perdu');
    await userEvent.click(screen.getAllByRole('button', { name: /^Déplacer / })[0]!);
    await userEvent.selectOptions(fenetre().getByLabelText('Raison de la perte'), fenetre().getAllByRole('option')[1]!); await cliquer('Confirmer la perte');
  }],
];

describe('fermeture pendant l’envoi : retenue et expliquée, l’échec se voit, la saisie reste', () => {
  it.each(FENETRES)('%s', async (_nom, ecran, path, methode, chemin, autres, remplir) => {
    const envoi = retenue(methode, chemin);
    await renderScreen(ecran, { path, handlers: [envoi.handler, OWNER, ...autres], landingRoutes: ['/', '/zz', '/mes-taches', '/affaires', '/envoi/desinscriptions', '/envoi/campagnes', '/companies/$companyId', '/collecte/sites/$siteId'].filter((r) => r !== path) });
    await remplir();
    await fermetureRetenue();
    await envoi.rendre(500);
    // « Un test » se ferme sur sa réponse, et l'annonce dans la page : `onFermer` est ici sans effet.
    await waitFor(() => { expect(screen.queryByText(EXPLICATION)).toBeNull(); });
    expect(screen.getByRole('dialog')).toBeInTheDocument();
  });

  it('import de contacts lancé : fermeture et retour attendent la réponse', async () => {
    const envoi = retenue('post', '/crm/contacts/import');
    await renderScreen(<ImportContacts open onClose={RIEN} />, { path: '/x', handlers: [envoi.handler, OWNER, http.post(apiUrl('/crm/contacts/import/controle'), () => HttpResponse.json({ a_creer: 1, refusees: [], doublons: [], sans_provenance: [] }))] });
    await userEvent.upload(fenetre().getByLabelText(/^Fichier à importer/), new File(['nom;email\nZZ;zz@example.test'], 'zz.csv', { type: 'text/csv' }));
    await cliquer('Contrôler le fichier');
    await cliquer('Lancer l’import');
    await fermetureRetenue();
    expect(screen.getByRole('button', { name: 'Retour' })).toBeDisabled();
    await envoi.rendre(500);
    expect(await screen.findByText('L’import n’a pas pu démarrer.')).toHaveAttribute('role', 'alert');
  });

  it('fiche d’une personne : noter un appel', async () => {
    const envoi = retenue('post', '/crm/persons/:cle/appels');
    const personne = demoDb.contacts.tous().find((c) => c.first_name === 'Paul' && c.last_name === 'Morin')!;
    await renderScreen(<PersonTimelinePage />, { path: '/console/personnes/$personKey', url: `/console/personnes/${cleDePersonne(personne.id)}`, consoleFeatures: 'open', handlers: [envoi.handler, ...contacts] });
    await cliquer('Noter un appel');
    await saisir('Compte rendu', 'ZZ');
    await cliquer('Enregistrer');
    await fermetureRetenue();
    await envoi.rendre(500);
    expect(await fenetre().findByRole('alert')).toHaveTextContent('L’appel n’a pas pu être noté.');
    expect(fenetre().getByLabelText('Compte rendu')).toHaveValue('ZZ');
  });

  it('réponse traitée : annuler un classement', async () => {
    const envoi = retenue('post', '/envoi/reponses/:id/annuler');
    demoDb.reponses.modifier(demoDb.reponses.tous()[0]!.id, { traitee: true, classement: 'refus' });
    await renderScreen(<ReponsesTraiteesPage />, { path: '/envoi/reponses/traitees', handlers: [envoi.handler, ...reponses] });
    await userEvent.click((await screen.findAllByRole('button', { name: /^Annuler le classement de/ }))[0]!);
    await cliquer('Annuler le classement');
    await fermetureRetenue('Garder le classement');
    await envoi.rendre(500);
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(screen.getByRole('alert')).toHaveTextContent('Rien n’a été modifié');
  });

  it('STOP d’une réponse reçue', async () => {
    const annuler = vi.fn();
    await renderScreen(<ModaleStop reponse={{ prenom: 'ZZ', nom: 'ZZ', organisation: null, de: 'zz@example.test' } as unknown as Reponse} ouverte enCours onAnnuler={annuler} onConfirmer={RIEN} />, { path: '/x' });
    await fermetureRetenue();
    expect(annuler).not.toHaveBeenCalled();
  });
});

describe('demande RGPD et invitation : la réponse de A ne touche pas à B', () => {
  it.each([
    ['RGPD', FENETRES[0]!, 'Nouvelle demande', 'Adresse e-mail de la personne', {}],
    ['invitation', FENETRES[1]!, 'Inviter un utilisateur', 'Adresse e-mail', { data: {}, invitation_envoyee: false }],
  ] as const)('%s : champs figés pendant l’envoi, fermée à la réussite, B garde sa saisie', async (_nom, [, ecran, path, , chemin, autres, remplir], ouvrir, champ, corps) => {
    const envoi = retenue('post', chemin);
    await renderScreen(ecran, { path, handlers: [envoi.handler, OWNER, ...autres] });
    await remplir();
    await waitFor(() => { expect(fenetre().getByLabelText(champ)).toBeDisabled(); });
    await envoi.rendre(201, corps);
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    await cliquer(ouvrir);
    expect(fenetre().getByLabelText(champ)).toHaveValue('');
    await saisir(champ, 'b@example.test');
    expect(fenetre().getByLabelText(champ)).toHaveValue('b@example.test');
  });

  it.each([['RGPD', FENETRES[0]!], ['invitation', FENETRES[1]!]] as const)('%s : réponse perdue, on n’affirme pas l’échec', async (_nom, [, ecran, path, , chemin, autres, remplir]) => {
    const envoi = retenue('post', chemin);
    await renderScreen(ecran, { path, handlers: [envoi.handler, OWNER, ...autres] });
    await remplir();
    await envoi.rendre(0);
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(/nous ne savons pas si c’est enregistré/)); });
  });
});

it('fermer un compte : la réponse de A ne ferme pas la fenêtre de B', async () => {
  let repondre = () => {};
  await renderScreen(<UsersPage />, { path: '/users', handlers: [OWNER, getJson('/users', { data: ['a', 'b'].map((id) => ({ id, name: `ZZ ${id}`, email: `${id}@example.test`, roles: [] })) }),
    http.delete(apiUrl('/users/a'), async () => { await new Promise<void>((ok) => { repondre = ok; }); return HttpResponse.json({ closed: 'a' }); })] });
  await userEvent.click(await screen.findByRole('button', { name: 'Fermer le compte de ZZ a' }));
  await cliquer('Fermer le compte');
  await userEvent.click(fenetre().getByRole('button', { name: 'Annuler' }));
  await userEvent.click(screen.getByRole('button', { name: 'Fermer le compte de ZZ b' }));
  await act(async () => { repondre(); await Promise.resolve(); });
  await waitFor(() => { expect(notes.success).toHaveBeenCalledWith('Compte fermé'); });
  expect(screen.getByRole('dialog')).toHaveAccessibleDescription(/b@example\.test/);
});

it('effacements : une relecture échouée après une réussite se dit, et se relance', async () => {
  let etat: 'avant' | 'panne' | 'apres' = 'avant';
  await renderScreen(<EffacementsDemandesPage />, { path: '/rgpd/effacements', handlers: [OWNER,
    http.get(apiUrl('/rgpd/requests'), () => (etat === 'panne' ? HttpResponse.json({}, { status: 500 }) : HttpResponse.json({ data: etat === 'apres' ? [] : [{ id: 1, type: 'erasure', status: 'pending', requested_at: '2026-12-01T10:00:00Z' }], current_page: 1, last_page: 1 }))),
    http.post(apiUrl('/rgpd/requests/1/process'), () => { etat = 'panne'; return HttpResponse.json({}); })] });
  await cliquer(/Marquer comme traité/);
  await userEvent.click(fenetre().getByRole('button', { name: /Marquer/ }));
  expect(await screen.findByRole('alert')).toHaveTextContent('La liste n’a pas pu être relue');
  expect(notes.success).toHaveBeenCalled();
  etat = 'apres';
  await cliquer('Relire les demandes');
  expect(await screen.findByText('Aucune demande d’effacement ouverte')).toBeInTheDocument();
  expect(screen.queryByRole('alert')).toBeNull();
});

it.each([['destinataire', FENETRES[2]!], ['tâche', FENETRES[3]!]] as const)('%s : page quittée pendant l’envoi, l’échec se dit sans donnée personnelle', async (_nom, [, ecran, path, , chemin, autres, remplir]) => {
  const envoi = retenue('post', chemin);
  const { router } = await renderScreen(ecran, { path, handlers: [envoi.handler, OWNER, ...autres], landingRoutes: ['/', '/affaires', '/envoi/desinscriptions', '/envoi/campagnes'] });
  await remplir();
  await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
  await act(async () => { await router.navigate({ to: '/affaires' }); });
  expect(screen.queryByRole('dialog')).toBeNull();
  await envoi.rendre(422, { message: 'zz@example.test est refusée' });
  await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
  expect(String(notes.error.mock.calls[0]![0])).toMatch(/n’a pas été/);
  expect(String(notes.error.mock.calls[0]![0])).not.toMatch(/ZZ|zz|@/);
});

describe('éditeur de message : chaque annonce reste avec son message', () => {
  const adresse = (id: string) => `/envoi/campagnes/messages/${id}`;
  const ouvrir = async (id: string, autres: typeof messages = []) => {
    const vue = await renderScreen(<MessageEditeurPage />, { path: '/envoi/campagnes/messages/$messageId', url: adresse(id), handlers: [...autres, OWNER, ...messages], landingRoutes: ['/envoi/campagnes/messages'] });
    await screen.findByRole('textbox', { name: 'Texte' });
    const aller = async (vers: string) => { await act(async () => { await vue.router.navigate({ to: adresse(vers) }); }); await screen.findByRole('textbox', { name: 'Texte' }); };
    return { ...vue, aller };
  };
  const enregistrer = async (objet: string) => {
    fireEvent.change(await screen.findByLabelText(/^Objet( · version A)?$/), { target: { value: objet } });
    await cliquer('Enregistrer la version');
  };

  it('l’annonce disparaît sur un autre message, ne revient pas, et reste après un nouvel enregistrement', async () => {
    const { aller } = await ouvrir('msg-3');
    await enregistrer('Objet un');
    expect(await screen.findByText(/^Version 2 enregistrée/)).toHaveAttribute('role', 'status');
    await enregistrer('Objet deux');
    expect(await screen.findByText(/^Version 3 enregistrée/)).toBeVisible();
    await aller('msg-1');
    expect(screen.queryByText(/enregistrée \(la version/)).toBeNull();
    await aller('msg-3');
    expect(screen.queryByText(/enregistrée \(la version/)).toBeNull();
  });

  it('après « Nouveau message », l’adresse change et l’annonce reste', async () => {
    const { router } = await ouvrir('nouveau');
    await enregistrer('Objet neuf');
    expect(await screen.findByText(/^Version 1 enregistrée/)).toBeVisible();
    await waitFor(() => { expect(router.state.location.pathname).not.toMatch(/nouveau$/); });
    await screen.findByRole('button', { name: 'Archiver' });
    expect(screen.getByText(/^Version 1 enregistrée/)).toBeVisible();
  });

  it('création dont la réponse arrive sur un autre message : on n’en retire personne', async () => {
    const envoi = retenue('post', '/envoi/messages');
    const { router, aller } = await ouvrir('nouveau', [envoi.handler]);
    await enregistrer('Objet neuf');
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    await aller('msg-1');
    await envoi.rendre(201, { id: 'msg-zz', nom: 'ZZ', version_courante: 1, versions: [] });
    await waitFor(() => { expect(notes.success).toHaveBeenCalledWith(expect.stringMatching(/Version 1 enregistrée/)); });
    expect(router.state.location.pathname).toBe(adresse('msg-1'));
  });

  it('le refus d’un message ne s’affiche pas sur le suivant', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true); // texte refusé, donc pas enregistré : l'éditeur demande avant de le perdre (n10)
    const { aller } = await ouvrir('msg-3', [http.put(apiUrl('/envoi/messages/msg-3'), () => HttpResponse.json({ message: 'Refus ZZ' }, { status: 422 }))]);
    await enregistrer('Objet un');
    expect(await screen.findByText('Refus ZZ')).toHaveAttribute('role', 'alert');
    await aller('msg-1');
    expect(screen.queryByText('Refus ZZ')).toBeNull();
  });
});

it('adresse IP : rien ne part avant que le domaine soit connu, et la fenêtre dit pourquoi', async () => {
  let servir = () => {};
  const envoi = retenue('post', '/envoi/serveurs/s1/adresses-ip');
  await renderScreen(<DialogueAjouterIp ouvert fermer={RIEN} />, { path: '/x', handlers: [envoi.handler, getJson('/envoi/serveurs', { data: [{ id: 's1', nom: 'ZZ', adresses_ip: [] }] }),
    http.get(apiUrl('/envoi/domaines'), async () => { await new Promise<void>((ok) => { servir = ok; }); return HttpResponse.json({ data: [{ id: 'd1', nom: 'zz.example' }] }); })] });
  await fenetre().findByRole('option', { name: 'ZZ' });
  expect(fenetre().getByRole('button', { name: 'Ajouter' })).toBeDisabled();
  expect(fenetre().getByRole('button', { name: 'Ajouter et appliquer' })).toBeDisabled();
  expect(fenetre().getByRole('status')).toHaveTextContent('Chargement des serveurs et des domaines');
  act(() => { servir(); });
  await waitFor(() => { expect(fenetre().getByRole('button', { name: 'Ajouter' })).toBeEnabled(); });
  await saisir('Adresse IP', '192.0.2.9');
  await cliquer('Ajouter');
  await fermetureRetenue();
  expect(JSON.parse(String(envoi.recues[0]))).toMatchObject({ domaine_id: 'd1' });
  await envoi.rendre(422);
});

it('import de contacts : le contrôle d’une fenêtre abandonnée ne répond pas dans la suivante', async () => {
  const envoi = retenue('post', '/crm/contacts/import/controle');
  let basculer: (v: boolean) => void = RIEN;
  function Hote() { const [ouvert, setOuvert] = useState(true); basculer = setOuvert; return <ImportContacts open={ouvert} onClose={RIEN} />; }
  await renderScreen(<Hote />, { path: '/x', handlers: [envoi.handler, OWNER] });
  await userEvent.upload(fenetre().getByLabelText(/^Fichier à importer/), new File(['nom;email\nZZ;zz@example.test'], 'zz.csv', { type: 'text/csv' }));
  await cliquer('Contrôler le fichier');
  await waitFor(() => { expect(fenetre().getByLabelText(/^Fichier à importer/)).toBeDisabled(); });
  act(() => { basculer(false); });
  act(() => { basculer(true); });
  await envoi.rendre(200, { a_creer: 1, refusees: [], doublons: [], sans_provenance: [] });
  await act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });
  expect(screen.getByRole('dialog')).toHaveAccessibleDescription(/Étape 1 sur 3/);
});

it('⌘K : le raccourci répond dès que le bouton est à l’écran', async () => {
  vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: RIEN, removeEventListener: RIEN }));
  // Pressé dans le rendu même qui pose le bouton, avant tout effet différé.
  function Ecran() { useLayoutEffect(() => { fireEvent.keyDown(document, { key: 'k', ctrlKey: true }); }, []); return <GlobalSearch />; }
  await renderScreen(<Ecran />, { path: '/x', handlers: [OWNER] });
  expect(await screen.findByPlaceholderText(/Chercher une page/)).toBeInTheDocument();
  vi.unstubAllGlobals();
});
