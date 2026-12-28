/** Recette, suites 6 : un STOP, un écart, un arrêt ou un retrait ne se perd pas, et rien n'est affirmé à tort. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import axios from 'axios';
import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { demoDb } from '@/demo/base';
import { cleDePersonne } from '@/demo/donnees/crm/contacts';
import { handlers as taches } from '@/demo/handlers/crm/accueil.handlers';
import { handlers as affaires } from '@/demo/handlers/crm/affaires.handlers';
import { handlers as contacts } from '@/demo/handlers/crm/contacts.handlers';
import { handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as messages } from '@/demo/handlers/envoi/creation.handlers';
import { handlers as infra } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as pilotage } from '@/demo/handlers/envoi/pilotage.handlers';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { AjouterSiteModal } from '@/features/collecte/sites/AjouterSiteModal';
import { RecetteEditeur } from '@/features/collecte/sites/RecetteEditeur';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { CanauxFiche } from '@/features/crm-console/fiche/CanauxFiche';
import { NoteFiche } from '@/features/crm-console/fiche/NoteFiche';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { DestinatairesPage } from '@/features/envoi/conformite/DestinatairesPage';
import { AccesReleveBoite } from '@/features/envoi/infrastructure/composants/AccesReleveBoite';
import { AjoutBoite } from '@/features/envoi/infrastructure/composants/AjoutBoite';
import { MessageEditeurPage } from '@/features/envoi/messages/MessageEditeurPage';
import { MessagesTypesPage } from '@/features/envoi/messages/MessagesTypesPage';
import { FeuVertPage } from '@/features/envoi/pilotage/FeuVertPage';
import { DecisionFeuVert, SaisieDecision } from '@/features/envoi/pilotage/composants/DecisionFeuVert';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { ouiEtCompter } from '../helpers/questions';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

// F1 : quitter une saisie pose la question ; ici on répond « OK, abandonner », comme le fait la personne.
ouiEtCompter({
  'étiquette : création et suppression, la liste est relue': 1,
});

beforeEach(() => { demoDb.reinitialiser(); });
afterEach(() => { act(() => { onlineManager.setOnline(true); }); notes.success.mockReset(); notes.error.mockReset(); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.delete', 'scraping.config', 'scraping.run', 'users.manage', 'rgpd.handle', 'rgpd.view', 'workspaces.manage', 'contacts.view_pii'] });
const EXPLICATION = /cette fenêtre reste ouverte/;
const HORS_LIGNE = /rien n’est encore parti/;
const INCONNU = /nous ne savons pas si/;
const RIEN = () => undefined;
const fenetre = () => within(screen.getByRole('dialog'));
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const cliquerDedans = async (nom: string | RegExp) => { await userEvent.click(fenetre().getByRole('button', { name: nom })); };
const saisir = async (champ: string | RegExp, texte: string) => { await userEvent.type(fenetre().getByLabelText(champ), texte); };
const dits = () => JSON.stringify([...notes.success.mock.calls, ...notes.error.mock.calls]);
const panne = () => HttpResponse.json({}, { status: 500 });

type Methode = 'get' | 'post' | 'patch' | 'put';
/** Une demande dont le test choisit l'instant et le contenu de la réponse ; statut 0 : réponse perdue. */
function retenue(methode: Methode, chemin: string) {
  const attente: ((r: Response) => void)[] = [];
  const recues: string[] = [];
  const cles: (string | null)[] = [];
  const handler = http[methode](apiUrl(chemin), async ({ request }) => {
    const reponse = new Promise<Response>((ok) => { attente.push(ok); });
    cles.push(request.headers.get('Idempotency-Key'));
    recues.push(await request.clone().text());
    return reponse;
  });
  const rendre = async (statut: number, corps: object = {}) => {
    await waitFor(() => { expect(attente).not.toHaveLength(0); });
    await act(async () => { attente.shift()!(statut === 0 ? HttpResponse.error() : HttpResponse.json(corps, { status: statut })); await Promise.resolve(); });
  };
  return { handler, recues, cles, rendre };
}

/** Croix, Échap et le bouton de renoncement : la fenêtre reste, et dit pourquoi. */
async function fermetureRetenue(renoncer: string) {
  await userEvent.keyboard('{Escape}');
  expect(await screen.findByText(EXPLICATION)).toHaveAttribute('role', 'status');
  for (const bouton of fenetre().getAllByRole('button', { name: 'Fermer' })) await userEvent.click(bouton);
  if (renoncer !== 'Fermer') await cliquerDedans(renoncer);
  expect(screen.getByRole('dialog')).toBeInTheDocument();
}

const DESTINATIONS = ['/', '/mes-taches', '/affaires', '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees', '/envoi/campagnes', '/envoi/campagnes/messages', '/envoi/campagnes/calendrier', '/envoi/desinscriptions', '/envoi/reglages', '/collecte/sites/$siteId', '/companies/$companyId'];
const monter = (ecran: ReactNode, path: string, handlers: HttpHandler[], url = path) =>
  renderScreen(ecran, { path, url, handlers: [...handlers, OWNER], consoleFeatures: 'open', landingRoutes: DESTINATIONS.filter((d) => d !== path) });

const CANAL = (etat: 'ouvert' | 'oppose') => ({ canal: 'email' as const, valeur: null, etat, motifs: [], ecartable: 'email' as const });
const paul = () => demoDb.contacts.tous().find((c) => c.first_name === 'Paul' && c.last_name === 'Morin')!;
const FICHE = '/console/personnes/$personKey';
const urlFiche = () => `/console/personnes/${cleDePersonne(paul().id)}`;
const EDITEUR = '/envoi/campagnes/messages/$messageId';
const campagneEnCours = () => demoDb.campagnes.tous().find((c) => c.statut === 'en_cours')!;
const suivi = (handlers: HttpHandler[]) => monter(<CampagneSuiviPage />, '/envoi/campagnes/$campagneId', [...handlers, ...campagnes], `/envoi/campagnes/${String(campagneEnCours().id)}`);

describe('1. l’échec d’un ajout se dit tout de suite, sans attendre la relecture de la liste', () => {
  it.each([
    ['destinataire', <DestinatairesPage key="1" />, '/envoi/destinataires', 'post', '/envoi/carnet', '/envoi/carnet', { data: [], meta: { total: 0 } }, [], async () => {
      await cliquer('Ajouter un destinataire'); await saisir('Adresse e-mail', 'zz@example.test'); await cliquerDedans('Ajouter');
    }],
    ['tâche', <MesTachesPage key="2" />, '/mes-taches', 'post', '/crm/taches', '/crm/taches', { data: [], aujourdhui: '2026-12-24', rappel_matin: false }, taches, async () => {
      await cliquer('Ajouter une tâche'); await saisir('Intitulé', 'ZZ tâche'); await cliquer('Enregistrer');
    }],
    ['affaire perdue', <AffairesPage key="3" />, '/affaires', 'patch', '/crm/affaires/:id', '/crm/affaires', null, affaires, async () => {
      await userEvent.selectOptions((await screen.findAllByLabelText(/^Déplacer /))[0]!, 'perdu');
      await userEvent.click(screen.getAllByRole('button', { name: /^Déplacer / })[0]!);
      await userEvent.selectOptions(fenetre().getByLabelText('Raison de la perte'), fenetre().getAllByRole('option')[1]!); await cliquer('Confirmer la perte');
    }],
  ] as [string, ReactNode, string, Methode, string, string, object | null, HttpHandler[], () => Promise<void>][])('%s', async (_nom, ecran, path, methode, chemin, liste, premiere, autres, remplir) => {
    let lectures = 0;
    // Première lecture servie ; la relecture ne répond jamais.
    const lecture = http.get(apiUrl(liste), () => { lectures += 1; return lectures > 1 ? new Promise<Response>(RIEN) : premiere === null ? undefined : HttpResponse.json(premiere); });
    await monter(ecran, path, [lecture, http[methode](apiUrl(chemin), panne), ...autres]);
    await remplir();
    await waitFor(() => { expect(lectures).toBe(2); });
    expect(await fenetre().findByRole('alert')).toBeVisible();
  });
});

it('2. fiche d’une personne : recommencer efface l’ancienne erreur, et la fermeture retenue s’explique', async () => {
  const envoi = retenue('post', '/crm/persons/:cle/appels');
  await monter(<PersonTimelinePage />, FICHE, [envoi.handler, ...contacts], urlFiche());
  await cliquer('Noter un appel');
  await saisir('Compte rendu', 'ZZ');
  await cliquerDedans('Enregistrer');
  await envoi.rendre(500);
  expect(await fenetre().findByRole('alert')).toBeVisible();
  await cliquerDedans('Enregistrer');
  await waitFor(() => { expect(fenetre().queryByRole('alert')).toBeNull(); });
  await fermetureRetenue('Annuler');
  await envoi.rendre(500);
  expect(await fenetre().findByRole('alert')).toBeVisible();
});

it('3. le jeton de sécurité est demandé avec un délai de 30 s', async () => {
  vi.resetModules();
  const { ensureCsrf } = await import('@/lib/api');
  const lire = vi.spyOn(axios, 'get').mockResolvedValue({});
  await ensureCsrf();
  expect(lire).toHaveBeenCalledWith(expect.stringContaining('/sanctum/csrf-cookie'), expect.objectContaining({ timeout: 30_000 }));
  lire.mockRestore();
});

describe('4. hors ligne : rien n’est encore parti, et l’envoi part au retour de la connexion', () => {
  const REGISTRE = getJson('/envoi/opposition', { data: [], meta: { page: 1, par_page: 50, total: 0, pages: 1 } });
  it.each([
    ['mise à l’écart', <CanauxFiche key="1" personKey="p" peutEcarter canauxFiche={[CANAL('ouvert')]} />, '/x', '/crm/persons/p/canaux/email/ecarter', [http.get(apiUrl('/crm/persons/p/canaux'), panne)], async () => { await cliquer('Mettre l’e-mail à l’écart'); return 'Confirmer la mise à l’écart'; }],
    ['STOP', <ReponsesPage key="2" />, '/envoi/reponses', '/envoi/reponses/:id/classer', reponses, async () => { await cliquer('STOP'); return 'Confirmer le STOP'; }],
    ['STOP d’une réponse traitée', <ReponsesTraiteesPage key="3" />, '/envoi/reponses/traitees', '/envoi/reponses/:id/classer', reponses, async () => {
      await userEvent.click((await screen.findAllByRole('button', { name: /^Corriger le classement/ }))[0]!); await cliquerDedans('STOP'); return 'Confirmer le STOP';
    }],
    ['arrêt d’une campagne', <CampagnesPage key="4" />, '/envoi/campagnes', '/envoi/campagnes/:id/arreter', campagnes, async () => { await userEvent.click((await screen.findAllByRole('button', { name: /^Arrêter : / }))[0]!); return 'Arrêter la campagne'; }],
    ['retrait du feu vert', <FeuVertPage key="5" />, '/envoi/sante/feu-vert', '/envoi/feu-vert/decision', pilotage, async () => { await cliquer('Retirer le feu vert'); await saisir('Motif', 'Un motif assez long'); return 'Confirmer le retrait'; }],
    ['opposition au registre', <DesinscriptionsPage key="6" />, '/envoi/desinscriptions', '/envoi/opposition', [REGISTRE, getJson('/envoi/puis-je-ecrire', {})], async () => { await cliquer('Ajouter au registre'); await saisir('Adresse ou domaine à inscrire', 'zz@example.test'); return 'Inscrire'; }],
    ['opposition d’un prospect', <ProspectFichePage key="7" />, '/prospects-apporteurs/$prospectId', '/prospects-apporteurs/p1/opposition', [getJson('/prospects-apporteurs/p1', { data: { id: 'p1', url: 'u', nom: 'ZZ', telephone: null, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } })], async () => { await userEvent.click(await screen.findByLabelText('Poser l’opposition sms')); return 'Confirmer l’opposition'; }],
  ] as [string, ReactNode, string, string, HttpHandler[], () => Promise<string>][])('%s', async (_nom, ecran, path, chemin, autres, preparer) => {
    demoDb.reponses.modifier(demoDb.reponses.tous()[0]!.id, { traitee: true, classement: 'refus' });
    const envoi = retenue('post', chemin);
    await monter(ecran, path, [envoi.handler, ...autres], path.replace('$prospectId', 'p1'));
    const confirmer = await preparer();
    act(() => { onlineManager.setOnline(false); });
    await cliquerDedans(confirmer);
    expect(await fenetre().findByText(HORS_LIGNE)).toHaveAttribute('role', 'status');
    await userEvent.keyboard('{Escape}');
    expect(fenetre().getByText(HORS_LIGNE)).toBeVisible();
    expect(envoi.recues).toHaveLength(0);
    act(() => { onlineManager.setOnline(true); });
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    await waitFor(() => { expect(screen.queryByText(HORS_LIGNE)).toBeNull(); });
    await envoi.rendre(500);
  });
});

describe('5. feu vert : réponse perdue', () => {
  const retirer = async (handlers: HttpHandler[]) => {
    await monter(<FeuVertPage />, '/envoi/sante/feu-vert', [...handlers, ...pilotage]);
    await cliquer('Retirer le feu vert');
    await saisir('Motif', 'Un motif assez long');
    await cliquer('Confirmer le retrait');
  };
  const decider = (motif: string) => { demoDb.zone<{ id: string; decision: string; motif: string; le: string }>('pilotage', 'decisions').ajouter({ id: 'dec-zz', decision: 'retire', motif, le: '2026-12-24T05:00:00.000Z' }); };

  it('retrait enregistré malgré tout : l’état relu le montre et la fenêtre se ferme', async () => {
    await retirer([http.post(apiUrl('/envoi/feu-vert/decision'), () => { decider('Un motif assez long'); return HttpResponse.error(); })]);
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(within(screen.getByRole('region', { name: 'Décision finale' })).getByText('Un motif assez long')).toBeVisible();
  });

  it('retrait pas retrouvé : ni « échec » ni « fait », le motif reste et le retrait se redemande', async () => {
    const envoi = retenue('post', '/envoi/feu-vert/decision');
    await retirer([envoi.handler]);
    await envoi.rendre(0);
    const alerte = await fenetre().findByRole('alert');
    expect(alerte).toHaveTextContent(INCONNU);
    expect(alerte).not.toHaveTextContent(/n’a pas été enregistré|Rien n’a été/);
    expect(fenetre().getByLabelText('Motif')).toHaveValue('Un motif assez long');
    await cliquerDedans('Confirmer le retrait');
    await waitFor(() => { expect(envoi.recues).toHaveLength(2); });
    await envoi.rendre(500);
  });

  it('accord : une empreinte déjà utilisée ne se renvoie pas, « rien n’a été enregistré » serait faux', async () => {
    const envoi = retenue('post', '/envoi/feu-vert/decision');
    await monter(<SaisieDecision decision="accorde" figee="e" onFermer={RIEN} onPerime={RIEN} />, '/x', [envoi.handler]);
    await saisir('Motif', 'Un motif assez long');
    await cliquerDedans('Confirmer l’accord');
    await envoi.rendre(504);
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    expect(fenetre().getByRole('button', { name: 'Confirmer l’accord' })).toBeDisabled();
  });

  it('accord perdu puis redemandé sur un état ancien : le 412 ne dit pas que rien n’est enregistré', async () => {
    const envoi = retenue('post', '/envoi/feu-vert/decision');
    const liste = { points: [], faits: 0, total: 0, bloquants_restants: 0, empreinte_liste: 'ancienne', decision: null } as unknown as Parameters<typeof DecisionFeuVert>[0]['liste'];
    await monter(<DecisionFeuVert liste={liste} />, '/x', [envoi.handler]);
    const accorder = async () => { await cliquer('Accorder le feu vert'); await saisir('Motif', 'Un motif assez long'); await cliquerDedans('Confirmer l’accord'); };
    await accorder();
    await envoi.rendre(504);
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    await cliquerDedans('Annuler');
    await accorder();
    await envoi.rendre(412, { error: 'empreinte_perimee' });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent(/une demande précédente a pu l’être/);
    expect(alerte).not.toHaveTextContent(/Rien n’a été enregistré/);
  });
});

describe('5 et 7. STOP d’une réponse reçue', () => {
  const premiere = () => demoDb.reponses.tous().find((r) => !r.traitee && r.classement !== 'a_rattacher')!;
  const ouvrir = async (handlers: HttpHandler[]) => {
    await monter(<ReponsesPage />, '/envoi/reponses', [...handlers, ...reponses]);
    await cliquer('STOP');
    await cliquerDedans('Confirmer le STOP');
  };

  it('refusé : l’échec se voit dans la fenêtre, une seule fois', async () => {
    await ouvrir([http.post(apiUrl('/envoi/reponses/:id/classer'), panne)]);
    expect(await fenetre().findByRole('alert')).toHaveTextContent('Le STOP n’a pas été enregistré');
    expect(screen.getAllByRole('alert')).toHaveLength(1);
    await cliquerDedans('Annuler');
    expect(screen.getByRole('alert')).toHaveTextContent('Le STOP n’a pas été enregistré');
  });

  it('l’échec d’un autre classement ne s’affiche pas dans la fenêtre du STOP', async () => {
    await monter(<ReponsesPage />, '/envoi/reponses', [http.post(apiUrl('/envoi/reponses/:id/classer'), panne), ...reponses]);
    await cliquer('Absent');
    expect(await screen.findByRole('alert')).toHaveTextContent('Le classement n’a pas pu être enregistré');
    await cliquer('STOP');
    expect(fenetre().queryByRole('alert')).toBeNull();
  });

  it('réponse perdue, STOP enregistré : confirmé par relecture, et la fenêtre ne s’ouvre pas sur la personne suivante', async () => {
    const { id } = premiere();
    await ouvrir([http.post(apiUrl('/envoi/reponses/:id/classer'), ({ params }) => { demoDb.reponses.modifier(String(params['id']), { traitee: true, classement: 'stop' }); return HttpResponse.error(); })]);
    await waitFor(() => { expect(notes.success).toHaveBeenCalledWith(expect.stringMatching(/^C’est confirmé/)); });
    expect(demoDb.reponses.tous().filter((r) => r.classement === 'stop' && r.traitee).length).toBeGreaterThan(0);
    await screen.findByRole('article');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(dits()).not.toMatch(new RegExp(`${premiere().nom ?? '@'}|@|${String(id)}`));
  });

  it.each([['relecture faite, pas de STOP', true], ['relecture perdue aussi', false]])('réponse perdue, %s : la fenêtre reste et n’affirme rien', async (_nom, relecture) => {
    let perdue = false;
    const coupure = ['/envoi/reponses', '/envoi/reponses/:id'].map((c) => http.get(apiUrl(c), () => (perdue && !relecture ? HttpResponse.error() : undefined)));
    await ouvrir([http.post(apiUrl('/envoi/reponses/:id/classer'), () => { perdue = true; return HttpResponse.error(); }), ...coupure]);
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    expect(fenetre().getByRole('alert')).not.toHaveTextContent(/n’a pas été enregistré/);
    if (!relecture) expect((await screen.findAllByText(/n’a pas pu être relu/)).length).toBeGreaterThan(0);
    expect(fenetre().getByRole('button', { name: 'Confirmer le STOP' })).toBeEnabled();
    expect(notes.success).not.toHaveBeenCalled();
  });

  it('réponse traitée : une réponse perdue ne dit pas « rien n’a été modifié »', async () => {
    demoDb.reponses.modifier(premiere().id, { traitee: true, classement: 'refus' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', [http.post(apiUrl('/envoi/reponses/:id/classer'), () => HttpResponse.error()), ...reponses]);
    await userEvent.click((await screen.findAllByRole('button', { name: /^Corriger le classement/ }))[0]!);
    await cliquerDedans('STOP');
    await cliquerDedans('Confirmer le STOP');
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent(INCONNU);
    expect(alerte).not.toHaveTextContent(/Rien n’a été modifié/);
  });
});

describe('5. mise à l’écart : réponse perdue', () => {
  const ecarter = async (apres: 'ouvert' | 'oppose') => {
    let etat: 'ouvert' | 'oppose' = 'ouvert';
    await monter(<CanauxFiche personKey="p" peutEcarter canauxFiche={[CANAL('ouvert')]} />, '/x', [
      http.get(apiUrl('/crm/persons/p/canaux'), () => HttpResponse.json({ canaux: [CANAL(etat)], generique: null })),
      http.post(apiUrl('/crm/persons/p/canaux/email/ecarter'), () => { etat = apres; return HttpResponse.error(); })]);
    await cliquer('Mettre l’e-mail à l’écart');
    await cliquer('Confirmer la mise à l’écart');
  };
  it('enregistrée malgré tout : la fiche relue le confirme', async () => {
    await ecarter('oppose');
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(notes.success).toHaveBeenCalledTimes(1);
    expect(screen.getByText('Opposé')).toBeVisible();
  });
  it('pas retrouvée : la fenêtre reste et n’affirme rien', async () => {
    await ecarter('ouvert');
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    expect(fenetre().getByRole('alert')).not.toHaveTextContent(/n’a pas pu se faire/);
    expect(notes.success).not.toHaveBeenCalled();
  });
});

describe('5. autres fenêtres : réponse perdue, ni « échec » ni « fait », la saisie reste', () => {
  it.each([
    ['note', <NoteFiche key="1" personKey="p" />, '/x', 'post', '/crm/persons/p/notes', [], async () => { await cliquer('Ajouter une note'); await saisir('Note', 'ZZ'); await cliquer('Enregistrer'); }, ['Note', 'ZZ']],
    ['contact', <AjoutRapideContact key="2" open onClose={RIEN} />, '/x', 'post', '/crm/contacts', [getJson('/crm/contacts/doublons', { data: [] }), getJson('/crm/entreprises/choix', { data: [{ id: 9, denomination: 'ZZ ATELIER', siren: null, siret: null, code_postal: null, ville: null }], indice: null })], async () => {
      await saisir(/^Nom/, 'ZZ'); await saisir(/^E-mail/, 'zz@example.test');
      await userEvent.type(fenetre().getByLabelText(/^Organisation/), 'ZZ atelier'); // le serveur refuse un contact sans entreprise (t13)
      await userEvent.click(await fenetre().findByRole('option', { name: /ZZ ATELIER/ }));
      await userEvent.selectOptions(fenetre().getByLabelText(/^Provenance/), 'salon'); await cliquer('Ajouter ce contact');
    }, [/^Nom/, 'ZZ']],
    ['import', <ImportContacts key="3" open onClose={RIEN} />, '/x', 'post', '/crm/contacts/import', [http.post(apiUrl('/crm/contacts/import/controle'), () => HttpResponse.json({ a_creer: 1, refusees: [], doublons: [], sans_provenance: [] }))], async () => {
      await userEvent.upload(fenetre().getByLabelText(/^Fichier à importer/), new File(['nom;email\nZZ;zz@example.test'], 'zz.csv', { type: 'text/csv' }));
      await cliquer('Contrôler le fichier'); await cliquer('Lancer l’import');
    }, null],
    ['fiche d’une personne', <PersonTimelinePage key="4" />, FICHE, 'post', '/crm/persons/:cle/appels', contacts, async () => { await cliquer('Noter un appel'); await saisir('Compte rendu', 'ZZ'); await cliquerDedans('Enregistrer'); }, ['Compte rendu', 'ZZ']],
    ['affaire perdue', <AffairesPage key="5" />, '/affaires', 'patch', '/crm/affaires/:id', affaires, async () => {
      await userEvent.selectOptions((await screen.findAllByLabelText(/^Déplacer /))[0]!, 'perdu');
      await userEvent.click(screen.getAllByRole('button', { name: /^Déplacer / })[0]!);
      await userEvent.selectOptions(fenetre().getByLabelText('Raison de la perte'), fenetre().getAllByRole('option')[1]!); await cliquer('Confirmer la perte');
    }, null],
  ] as [string, ReactNode, string, Methode, string, HttpHandler[], () => Promise<void>, [string | RegExp, string] | null][])('%s', async (_nom, ecran, path, methode, chemin, autres, remplir, saisie) => {
    const envoi = retenue(methode, chemin);
    await monter(ecran, path, [envoi.handler, ...autres], path === FICHE ? urlFiche() : path);
    await remplir();
    await envoi.rendre(0);
    const alerte = await fenetre().findByRole('alert');
    expect(alerte).toHaveTextContent(INCONNU);
    expect(alerte).not.toHaveTextContent(/n’a pas pu/);
    if (saisie !== null) expect(fenetre().getByLabelText(saisie[0])).toHaveValue(saisie[1]);
  });

  it('étiquette : création et suppression, la liste est relue', async () => {
    let lectures = 0;
    const tag = { id: 1, slug: 'zz', name: 'ZZ', color: 'slate', category: 'custom', kind: 'manual', description: null, companies_count: 0 };
    await monter(<TagsManagerPage />, '/tags', [http.get(apiUrl('/tags'), () => { lectures += 1; return HttpResponse.json({ data: [tag] }); }),
      http.post(apiUrl('/tags'), () => HttpResponse.error()), http.delete(apiUrl('/tags/1'), () => HttpResponse.error())]);
    await cliquer('Nouvelle étiquette'); await saisir(/^Nom/, 'YY'); await cliquerDedans('Créer');
    await waitFor(() => { expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(INCONNU)); });
    await waitFor(() => { expect(lectures).toBe(2); });
    expect(fenetre().getByLabelText(/^Nom/)).toHaveValue('YY');
    await cliquerDedans('Annuler');
    await cliquer('Supprimer l’étiquette ZZ');
    await cliquerDedans('Supprimer');
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(2); });
    expect(dits()).not.toMatch(/impossible|YY|ZZ/i);
    await waitFor(() => { expect(lectures).toBe(3); });
  });
});

describe('5 et 8. éditeur de message', () => {
  const ouvrir = async (handlers: HttpHandler[]) => {
    await monter(<MessageEditeurPage />, EDITEUR, [...handlers, ...messages], '/envoi/campagnes/messages/msg-3');
    fireEvent.change(await screen.findByLabelText(/^Objet( · version A)?$/), { target: { value: 'Objet un' } });
    await cliquer('Enregistrer la version');
  };

  it('champs figés pendant l’envoi, rendus avec la saisie après un refus', async () => {
    const envoi = retenue('put', '/envoi/messages/msg-3');
    await ouvrir([envoi.handler]);
    await waitFor(() => { expect(screen.getByRole('textbox', { name: 'Texte' })).toBeDisabled(); });
    await envoi.rendre(500);
    await waitFor(() => { expect(screen.getByRole('textbox', { name: 'Texte' })).toBeEnabled(); });
    expect(screen.getByLabelText(/^Objet( · version A)?$/)).toHaveValue('Objet un');
  });

  it('réponse perdue : figé jusqu’à la relecture ; si elle échoue aussi, le texte reste', async () => {
    let perdue = false;
    let relire: () => void = RIEN;
    const lecture = http.get(apiUrl('/envoi/messages/msg-3'), async () => {
      if (!perdue) return undefined;
      await new Promise<void>((ok) => { relire = ok; });
      return HttpResponse.error();
    });
    await ouvrir([lecture, http.put(apiUrl('/envoi/messages/msg-3'), () => { perdue = true; return HttpResponse.error(); })]);
    const alerte = await screen.findByText(INCONNU);
    expect(alerte).toHaveAttribute('role', 'alert');
    expect(screen.getByRole('textbox', { name: 'Texte' })).toBeDisabled();
    await waitFor(() => { expect(relire).not.toBe(RIEN); });
    act(() => { relire(); });
    await waitFor(() => { expect(screen.getByRole('textbox', { name: 'Texte' })).toBeEnabled(); });
    expect(screen.getByLabelText(/^Objet( · version A)?$/)).toHaveValue('Objet un');
    expect(screen.getByText(/n’a pas pu être relu/)).toBeVisible();
  });
});

describe('6. gestes de campagne : fermer pendant l’envoi ne cache plus un échec', () => {
  const enPause = () => { const { id } = campagneEnCours(); demoDb.campagnes.modifier(id, { statut: 'en_pause' }); return id; };
  it.each([
    ['Arrêter', 'arreter', 'Arrêter la campagne', false],
    ['Mettre en pause', 'pause', 'Mettre en pause', false],
    ['Terminer', 'terminer', 'Terminer la campagne', false],
    ['Reprendre', 'reprise', 'Reprendre la campagne', true],
    ['Changer la date', 'date', 'Reprogrammer', 'programmee'],
    ['Dupliquer', 'dupliquer', 'Créer la copie (brouillon)', false],
  ])('%s', async (ouvrir, chemin, confirmer, etat) => {
    const envoi = retenue('post', `/envoi/campagnes/:id/${chemin}`);
    // Le serveur ne change la date que d'une campagne programmée.
    const id = etat === 'programmee' ? demoDb.campagnes.tous().find((c) => c.statut === 'programmee')!.id : etat ? enPause() : campagneEnCours().id;
    await monter(<CampagneSuiviPage />, '/envoi/campagnes/$campagneId', [envoi.handler, ...campagnes], `/envoi/campagnes/${String(id)}`);
    await cliquer(ouvrir);
    await cliquerDedans(confirmer);
    await fermetureRetenue('Annuler');
    await envoi.rendre(500);
    expect(await fenetre().findByRole('alert')).toBeVisible();
    expect(screen.queryByText(EXPLICATION)).toBeNull();
  });

  it('arrêt : réponse perdue mais campagne arrêtée, la relecture le confirme sans la nommer', async () => {
    const { nom } = campagneEnCours();
    await suivi([http.post(apiUrl('/envoi/campagnes/:id/arreter'), ({ params }) => { demoDb.campagnes.modifier(String(params['id']), { statut: 'arretee' }); return HttpResponse.error(); })]);
    await cliquer('Arrêter');
    await cliquerDedans('Arrêter la campagne');
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(notes.success).toHaveBeenCalledWith(expect.stringMatching(/^C’est confirmé/));
    expect(dits()).not.toContain(nom);
  });

  it.each([['coupure', 0], ['relais 502', 502]])('arrêt, %s : ni « échec » ni « fait », la page relue en échec garde la fenêtre, et recommencer rejoue la même demande', async (_nom, statut) => {
    const envoi = retenue('post', '/envoi/campagnes/:id/arreter');
    let perdue = false;
    await suivi([envoi.handler, http.get(apiUrl('/envoi/campagnes/:id'), () => (perdue ? HttpResponse.error() : undefined))]);
    await cliquer('Arrêter');
    await cliquerDedans('Arrêter la campagne');
    await waitFor(() => { expect(envoi.recues).toHaveLength(1); });
    perdue = true;
    await envoi.rendre(statut);
    expect(await screen.findByText(/n’a pas pu être relu/)).toBeVisible();
    expect(fenetre().getByRole('alert')).toHaveTextContent(INCONNU);
    expect(fenetre().getByRole('alert')).not.toHaveTextContent(/Rien n’a changé|n’a pas abouti/);
    await cliquerDedans('Arrêter la campagne');
    await waitFor(() => { expect(envoi.cles).toHaveLength(2); });
    expect(envoi.cles[1]).toBe(envoi.cles[0]);
    await envoi.rendre(500);
  });
});

describe('6. autres fenêtres', () => {
  const ouvrirArchivage = async (handlers: HttpHandler[]) => {
    await monter(<MessagesTypesPage />, '/envoi/campagnes/messages', [...handlers, ...messages]);
    await userEvent.click((await screen.findAllByRole('button', { name: /^Archiver / }))[0]!);
    await cliquerDedans('Archiver le message');
  };
  it('archiver un message : fermeture retenue, échec visible', async () => {
    const envoi = retenue('post', '/envoi/messages/:id/archivage');
    await ouvrirArchivage([envoi.handler]);
    await fermetureRetenue('Annuler');
    await envoi.rendre(500);
    expect(await fenetre().findByRole('alert')).toBeVisible();
  });
  it('archiver un message : réponse perdue, confirmé par la liste relue', async () => {
    await ouvrirArchivage([http.post(apiUrl('/envoi/messages/:id/archivage'), ({ params }) => { demoDb.zone<{ id: string; archive: boolean }>('creation', 'etats').modifier(String(params['id']), { archive: true }); return HttpResponse.error(); })]);
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(notes.success).toHaveBeenCalledWith(expect.stringMatching(/^C’est confirmé/));
  });

  it('ajouter une boîte : code puis création retenus ; réponse perdue, on ne dit pas « rien n’a été créé »', async () => {
    const code = retenue('post', '/envoi/boites/ajout/code');
    const creation = retenue('post', '/envoi/boites');
    await monter(<AjoutBoite ouvert fermer={RIEN} />, '/x', [code.handler, creation.handler]);
    await saisir('Adresse de la boîte', 'zz@boites.example.test');
    await saisir('Serveur de courrier (hôte)', 'smtp.boites.example.test');
    await saisir('Identifiant de connexion', 'zz@boites.example.test');
    await cliquerDedans('Recevoir un code');
    await fermetureRetenue('Annuler');
    await code.rendre(202);
    await userEvent.type(await fenetre().findByLabelText('Code reçu par courriel'), '123456');
    await saisir('Mot de passe de la boîte', 'mot-de-passe-fictif');
    await cliquerDedans('Créer la boîte');
    await fermetureRetenue('Annuler');
    await creation.rendre(0);
    const alerte = await fenetre().findByRole('alert');
    expect(alerte).toHaveTextContent(INCONNU);
    expect(alerte).not.toHaveTextContent(/Rien n’a été créé/);
  });

  it('accès de relève : fermeture retenue ; réponse perdue, on n’affirme rien', async () => {
    const envoi = retenue('put', '/envoi/boites/b/acces-imap');
    await monter(<AccesReleveBoite boiteId="b" />, '/x', [envoi.handler, ...infra]);
    await cliquer('Saisir l’accès de relève');
    await saisir('Identifiant de relève', 'zz@boites.example.test');
    await saisir('Mot de passe de relève', 'mot-de-passe-fictif');
    await cliquerDedans('Enregistrer l’accès');
    await fermetureRetenue('Fermer');
    await envoi.rendre(0);
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    expect(fenetre().getByRole('alert')).not.toHaveTextContent(/n’a pas pu/);
  });

  const ouvrirNouvelleFiche = async (handlers: HttpHandler[]) => {
    await monter(<ReponsesARattacherPage />, '/envoi/reponses/a-rattacher', [...handlers, ...reponses]);
    await userEvent.click((await screen.findAllByRole('button', { name: 'Créer une nouvelle fiche dans le CRM' }))[0]!);
    await saisir('Prénom', 'ZZ'); // obligatoire (N13) : sans lui le bouton est grisé
    await userEvent.clear(fenetre().getByLabelText('Nom'));
    await saisir('Nom', 'ZZ');
    await cliquerDedans('Créer la fiche');
  };
  it('nouvelle fiche depuis une réponse : fermeture retenue, échec visible', async () => {
    const envoi = retenue('post', '/envoi/reponses/:id/creer-fiche');
    await ouvrirNouvelleFiche([envoi.handler]);
    await fermetureRetenue('Annuler');
    await envoi.rendre(500);
    expect(await fenetre().findByRole('alert')).toHaveTextContent('La fiche n’a pas pu être créée');
  });
  it('nouvelle fiche : réponse perdue et relecture perdue, la fenêtre et la saisie restent', async () => {
    let perdue = false;
    await ouvrirNouvelleFiche([http.post(apiUrl('/envoi/reponses/:id/creer-fiche'), () => { perdue = true; return HttpResponse.error(); }), http.get(apiUrl('/envoi/reponses'), () => (perdue ? HttpResponse.error() : undefined))]);
    expect(await fenetre().findByRole('alert')).toHaveTextContent(INCONNU);
    expect(await screen.findByText(/n’a pas pu être relu/)).toBeVisible();
    expect(fenetre().getByLabelText('Nom')).toHaveValue('ZZ');
  });
  it('nouvelle fiche : réponse perdue mais créée, la page le confirme sans nommer personne', async () => {
    await ouvrirNouvelleFiche([http.post(apiUrl('/envoi/reponses/:id/creer-fiche'), ({ params }) => { demoDb.reponses.modifier(String(params['id']), { classement: 'question' }); return HttpResponse.error(); })]);
    expect(await screen.findByText(/^C’est confirmé : cette réponse n’est plus à rattacher/)).toBeVisible();
    expect(screen.queryByRole('dialog')).toBeNull();
  });
});

describe('8. champs figés pendant l’envoi : rien de tapé ne se perd', () => {
  it('note et motif du feu vert : lisibles, plus modifiables, puis rendus', async () => {
    const note = retenue('post', '/crm/persons/p/notes');
    await monter(<NoteFiche personKey="p" />, '/x', [note.handler]);
    await cliquer('Ajouter une note'); await saisir('Note', 'ZZ'); await cliquer('Enregistrer');
    await waitFor(() => { expect(fenetre().getByLabelText('Note')).toHaveAttribute('readonly'); });
    await saisir('Note', 'perdu');
    await note.rendre(500);
    await waitFor(() => { expect(fenetre().getByLabelText('Note')).not.toHaveAttribute('readonly'); });
    expect(fenetre().getByLabelText('Note')).toHaveValue('ZZ');
  });

  it('motif du feu vert', async () => {
    const envoi = retenue('post', '/envoi/feu-vert/decision');
    await monter(<SaisieDecision decision="retire" figee="e" onFermer={RIEN} onPerime={RIEN} />, '/x', [envoi.handler]);
    await saisir('Motif', 'Un motif assez long'); await cliquer('Confirmer le retrait');
    await waitFor(() => { expect(fenetre().getByLabelText('Motif')).toHaveAttribute('readonly'); });
    await envoi.rendre(500);
    await waitFor(() => { expect(fenetre().getByLabelText('Motif')).not.toHaveAttribute('readonly'); });
  });

  it('étiquette et site de collecte', async () => {
    const tag = retenue('post', '/tags');
    const site = retenue('post', '/collecte/sites');
    const vue = await monter(<TagsManagerPage />, '/tags', [tag.handler, getJson('/tags', { data: [] })]);
    await cliquer('Nouvelle étiquette'); await saisir(/^Nom/, 'ZZ'); await cliquerDedans('Créer');
    await waitFor(() => { expect(fenetre().getByLabelText(/^Nom/)).toBeDisabled(); });
    await tag.rendre(500);
    await waitFor(() => { expect(fenetre().getByLabelText(/^Nom/)).toBeEnabled(); });
    expect(fenetre().getByLabelText(/^Nom/)).toHaveValue('ZZ');
    vue.unmount();
    await monter(<AjouterSiteModal open onClose={RIEN} />, '/x', [site.handler]);
    await saisir('Nom de domaine', 'zz.test'); await cliquerDedans('Ajouter le site');
    await waitFor(() => { expect(fenetre().getByLabelText('Nom de domaine')).toBeDisabled(); });
    await site.rendre(500);
    await waitFor(() => { expect(fenetre().getByLabelText('Nom de domaine')).toBeEnabled(); });
    expect(fenetre().getByLabelText('Nom de domaine')).toHaveValue('zz.test');
  });

  it('recette d’un site : texte collé et formulaire figés, « Annuler » attend la réponse', async () => {
    const envoi = retenue('post', '/collecte/sites/s1/recettes');
    const autres = [getJson('/collecte/sites/s1', { data: { id: 's1', domaine: 'zz.test', nom: null, statut: 'brouillon' } }), http.get(apiUrl('/collecte/sites/s1/recette'), () => HttpResponse.json({ data: null }))];
    const vue = await monter(<SiteDetailPage />, '/collecte/sites/$siteId', [envoi.handler, ...autres], '/collecte/sites/s1');
    const colle = await screen.findByLabelText('Importer une recette (texte collé)');
    fireEvent.change(colle, { target: { value: '{"a":1}' } });
    await cliquer('Importer');
    await waitFor(() => { expect(colle).toHaveAttribute('readonly'); });
    await envoi.rendre(500);
    await waitFor(() => { expect(colle).not.toHaveAttribute('readonly'); });
    expect(colle).toHaveValue('{"a":1}');
    vue.unmount();
    const fini = vi.fn();
    await monter(<RecetteEditeur id="s1" domaine="zz.test" courante={null} peutRegler onFini={fini} />, '/x', [envoi.handler]);
    await cliquer('Enregistrer une nouvelle version');
    await waitFor(() => { expect(screen.getByLabelText('Adresse de départ')).toBeDisabled(); });
    await cliquer('Annuler');
    expect(fini).not.toHaveBeenCalled();
    expect(screen.getByRole('status')).toHaveTextContent('Réponse du serveur attendue');
    await envoi.rendre(500);
    await waitFor(() => { expect(screen.getByLabelText('Adresse de départ')).toBeEnabled(); });
  });
});
