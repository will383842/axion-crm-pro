/**
 * Suites de la relecture de la recette du 27/12 : la question de saisie en cours se pose avant le geste (déconnexion, « Annuler »,
 * autre onglet), jamais après, jamais deux fois, et jamais quand la saisie vient d'être enregistrée. Données FICTIVES (dépôt public).
 */
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { AnyRouter } from '@tanstack/react-router';

import { UserMenu } from '@/components/layout/UserMenu';
import { ABANDONNER, useAvantDePerdre } from '@/components/ui/useAvantDePerdre';
import { demoDb } from '@/demo/base';
import { handlers as demo } from '@/demo/handlers';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { SegmentContactsCarte } from '@/features/audiences/SegmentContactsCarte';
import { PassagesPage } from '@/features/collecte/PassagesPage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { CollecteAssistantPage } from '@/features/collectes/CollecteAssistantPage';
import { TransmissionPage } from '@/features/contacts-a-valider/DetailPage';
import { LotModale } from '@/features/contacts-a-valider/LotModale';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { BASE, LOT, detail } from '../helpers/contacts-a-valider';
import { renderScreen } from '../helpers/renderScreen';
import { repondreDansLaFenetre } from '../helpers/questions';
import { apiUrl, getJson, http, HttpResponse, type HttpHandler } from '../msw/handlers';

const OWNER = getJson('/auth/me', { user: { id: 'u', name: 'ZZ' }, roles: ['owner'], permissions: ['companies.view', 'companies.create', 'companies.update', 'companies.delete', 'scraping.config', 'scraping.run', 'scraping.assist', 'workspaces.manage', 'rgpd.view', 'rgpd.handle'] });
const SITE = { id: 's1', domaine: 'zz.test', nom: null, statut: 'actif', delai_ms: 1000, plafond_passage: 100, respect_robots: true, plage_horaire: '09:00-19:00', reel_ouvert: false, analyse_refus: null, essai_refus: null, version: '1' };
const RECETTE = { id: 'r1', version: 1, moteur: 'http', origine: 'manuelle', definition: {} };
const SEGMENT = { id: 5, name: 'ZZ Segment', description: null, criteria: { all: [] }, is_active: true, auto_refresh: false, member_count: 0, refreshed_at: null, version: '1', destinataires: null };
const LISTE = { id: 7, nom: 'ZZ Liste', description: null, organisations: 0, personnes: 0, updated_at: null, version: '1' };

let question = vi.spyOn(window, 'confirm');
beforeEach(() => { demoDb.reinitialiser(); question = vi.spyOn(window, 'confirm').mockReturnValue(false); });
afterEach(() => { question.mockRestore(); });

const monter = (ecran: Parameters<typeof renderScreen>[0], path: string, url: string, handlers: HttpHandler[] = []) =>
  renderScreen(ecran, { path, url, handlers: [...handlers, OWNER, ...demo], consoleFeatures: 'open', landingRoutes: ['/ailleurs', '/login', '/listes', '/audiences', '/audiences/$audienceId', '/contacts-a-valider', '/prospects-apporteurs/$prospectId'].filter((r) => r !== path) });
const partir = (router: AnyRouter) => router.navigate({ to: '/ailleurs' } as never);
const clic = async (nom: string | RegExp) => userEvent.click(await screen.findByRole('button', { name: nom }));
const onglet = async (nom: string) => userEvent.click(await screen.findByRole('tab', { name: nom }));
/** Une réponse que le test libère quand il veut. */
function retenue() {
  let liberer = () => {};
  const attente = new Promise<void>((ok) => { liberer = ok; });
  return { attente, liberer: () => { act(() => { liberer(); }); } };
}

function Saisie({ nom }: { nom: string }) {
  const [v, setV] = useState('');
  useAvantDePerdre(v !== '');
  return <input aria-label={nom} value={v} onChange={(e) => setV(e.target.value)} />;
}

describe('1. « Se déconnecter » avec une saisie en cours', () => {
  const ouvrir = async () => {
    const appels = { n: 0 };
    const vue = await monter(<><UserMenu /><Saisie nom="Un" /><Saisie nom="Deux" /></>, '/', '/', [http.post(apiUrl('/auth/logout'), () => { appels.n += 1; return new HttpResponse(null, { status: 204 }); })]);
    await userEvent.type(await screen.findByLabelText('Un'), 'ZZ');
    await userEvent.type(screen.getByLabelText('Deux'), 'ZZ');
    await clic(/Menu utilisateur/);
    return { ...vue, appels };
  };

  it('refus : toujours connecté, la saisie reste', async () => {
    const { router, appels } = await ouvrir();
    await userEvent.click(screen.getByRole('menuitem', { name: 'Déconnexion' }));
    await new Promise((ok) => setTimeout(ok, 50));
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
    expect(appels.n).toBe(0);
    expect(router.state.location.pathname).toBe('/');
    expect(screen.getByLabelText('Un')).toHaveValue('ZZ');
  });

  it('accord : une seule question, puis /login', async () => {
    question.mockReturnValue(true);
    const { router, appels } = await ouvrir();
    await userEvent.click(screen.getByRole('menuitem', { name: 'Déconnexion' }));
    await waitFor(() => { expect(router.state.location.pathname).toBe('/login'); });
    expect(appels.n).toBe(1);
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
  });

  it('accord puis déconnexion en panne : on reste, et la saisie est de nouveau protégée', async () => {
    question.mockReturnValue(true);
    const { router } = await monter(<><UserMenu /><Saisie nom="Un" /></>, '/', '/', [http.post(apiUrl('/auth/logout'), () => HttpResponse.json({}, { status: 500 }))]);
    await userEvent.type(await screen.findByLabelText('Un'), 'ZZ');
    await clic(/Menu utilisateur/);
    await userEvent.click(screen.getByRole('menuitem', { name: 'Déconnexion' }));
    await new Promise((ok) => setTimeout(ok, 50));
    question.mockReturnValue(false);
    question.mockClear();
    await act(async () => { void partir(router); await new Promise((ok) => setTimeout(ok, 50)); });
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
    expect(router.state.location.pathname).toBe('/');
  });
});

describe('2. import de contacts, étape 1', () => {
  it('« Annuler » pose la question, comme la croix', async () => {
    const fermee = vi.fn();
    await monter(<ImportContacts open onClose={fermee} />, '/', '/');
    await userEvent.upload(await screen.findByLabelText(/Fichier à importer/), new File(['Nom;E-mail\nZZ;zz@example.test'], 'zz.csv', { type: 'text/csv' }));
    await screen.findByText(/1 ligne lue/);
    await clic('Annuler');
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
    expect(fermee).not.toHaveBeenCalled();
    question.mockReturnValue(true);
    await clic('Annuler');
    expect(fermee).toHaveBeenCalledOnce();
  });
});

describe('3. un autre onglet de la même page', () => {
  it.each([
    ['réglages d’un site', <SiteDetailPage key="s" />, '/collecte/sites/$siteId', '/collecte/sites/s1', 'Réglages', 'Essai', async () => userEvent.type(await screen.findByLabelText('Nom affiché'), 'ZZ')],
    ['destinataires d’un segment', <AudienceDetailPage key="a" />, '/audiences/$audienceId', '/audiences/5', 'Destinataires', 'Critères', async () => userEvent.click(await screen.findByRole('checkbox', { name: /adresses de cabinet/ }))],
  ])('%s modifiés : la question est posée', async (_nom, ecran, path, url, depart, autre, saisir) => {
    await monter(ecran, path, url, [getJson('/collecte/sites/s1', { data: SITE }), getJson('/collecte/sites/s1/recette', { data: null }), getJson('/collecte/sites/s1/passages', { data: [] }), getJson('/audiences/5', { data: SEGMENT }), getJson('/audiences/5/members', { data: [] }), getJson('/audiences/5/destinataires', { data: null })]);
    await onglet(depart);
    expect(question).not.toHaveBeenCalled();
    await saisir();
    await onglet(autre);
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
    expect(screen.getByRole('tab', { name: depart })).toHaveAttribute('aria-selected', 'true');
    question.mockReturnValue(true);
    await new Promise((ok) => setTimeout(ok, 0));
    await onglet(autre);
    expect(screen.getByRole('tab', { name: autre })).toHaveAttribute('aria-selected', 'true');
  });
});

describe('4. après une suppression réussie, aucune question de saisie', () => {
  it('liste renommée puis mise à la corbeille', async () => {
    question.mockReturnValue(true);
    const { router } = await monter(<ListeManuelleDetailPage />, '/listes/$listeId', '/listes/7', [getJson('/listes-manuelles/7', { data: LISTE }), getJson('/listes-manuelles/7/membres', { data: [], meta: { total: 0 } }), http.delete(apiUrl('/listes-manuelles/7'), () => HttpResponse.json({}))]);
    await clic('Renommer');
    await userEvent.type(screen.getByLabelText('Description'), 'ZZ');
    await clic('Corbeille');
    await repondreDansLaFenetre('Mettre à la corbeille');
    await waitFor(() => { expect(router.state.location.pathname).toBe('/listes'); });
    expect(question).not.toHaveBeenCalled();
  });

  it('destinataires modifiés puis segment supprimé', async () => {
    question.mockReturnValue(true);
    const { router } = await monter(<AudienceDetailPage />, '/audiences/$audienceId', '/audiences/5', [getJson('/audiences/5', { data: SEGMENT }), getJson('/audiences/5/members', { data: [] }), getJson('/audiences/5/destinataires', { data: null }), http.delete(apiUrl('/audiences/5'), () => HttpResponse.json({}))]);
    await onglet('Destinataires');
    await userEvent.click(await screen.findByRole('checkbox', { name: /adresses de cabinet/ }));
    await clic('Supprimer');
    await repondreDansLaFenetre('Supprimer');
    await waitFor(() => { expect(router.state.location.pathname).toBe('/audiences'); });
    expect(question).not.toHaveBeenCalled();
  });
});

describe('5. traitement RGPD en cours d’envoi', () => {
  it('la fenêtre est retenue jusqu’à la réponse, et le dit', async () => {
    const envoi = retenue();
    const demande = { id: 1, type: 'opposition', status: 'pending', subject_email: 'zz@example.test', requested_at: '2026-12-01T10:00:00Z' };
    await monter(<RgpdRequestsPage />, '/rgpd/requests', '/rgpd/requests', [getJson('/rgpd/requests', { data: [demande] }), http.post(apiUrl('/rgpd/requests/1/process'), async () => { await envoi.attente; return HttpResponse.json({ request: { ...demande, status: 'done' }, result: {} }); })]);
    const traiter = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => { expect(traiter).toBeEnabled(); });
    await userEvent.click(traiter);
    await userEvent.type(within(screen.getByRole('dialog')).getByRole('textbox'), 'Refus motivé');
    await clic('Marquer comme traitée');
    await clic('Annuler');
    await clic('Fermer');
    await userEvent.keyboard('{Escape}');
    expect(within(screen.getByRole('dialog')).getByRole('status')).toHaveTextContent('Réponse du serveur attendue');
    expect(question).not.toHaveBeenCalled();
    envoi.liberer();
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(question).not.toHaveBeenCalled();
  });
});

describe('6. liste des passages', () => {
  it('« dans l’onglet Essai », sur le dernier essai seulement', async () => {
    const essai = (id: string, debut: string) => ({ id, mode: 'essai', issue: 'pause', motif_arret: 'lecture_en_cours', debut_le: debut, recette_version: 1, compteurs: {} });
    await monter(<PassagesPage siteId="s1" reelOuvert={false} />, '/', '/', [getJson('/collecte/sites/s1/passages', { data: [essai('neuf', '2026-12-27T10:00:00Z'), essai('vieux', '2026-12-26T10:00:00Z')] })]);
    expect(await screen.findByText(/« Lancer un essai » dans l’onglet Essai\./)).toBeInTheDocument();
    expect(within(screen.getByTestId('passage-neuf')).getByText(/Rien n’a été lu/)).toBeInTheDocument();
    expect(within(screen.getByTestId('passage-vieux')).queryByText(/Rien n’a été lu/)).toBeNull();
  });
});

describe('7. ce qui est tapé pendant l’envoi n’est pas enregistré', () => {
  it('segment de contacts', async () => {
    const envoi = retenue();
    let recu = false;
    const { router } = await monter(<SegmentContactsCarte />, '/', '/', [
      http.post(apiUrl('/prospects-segments/apercu'), () => HttpResponse.json({ data: { canal: 'email', compte: 3, exclus: 0, correspondants: 3, partiel: false, prepare: false, appels_plus_tard: false } })),
      http.post(apiUrl('/prospects-segments'), async () => { await envoi.attente; recu = true; return HttpResponse.json({ data: { id: 'x' } }); }),
    ]);
    await userEvent.type(await screen.findByLabelText('Nom du segment'), 'ZZ');
    await clic('Aperçu');
    await waitFor(() => { expect(screen.getByRole('button', { name: 'Créer le segment de contacts' })).toBeEnabled(); });
    await clic('Créer le segment de contacts');
    await userEvent.type(screen.getByLabelText('Nom du segment'), ' bis');
    envoi.liberer();
    await waitFor(() => { expect(recu).toBe(true); });
    await new Promise((ok) => setTimeout(ok, 50));
    void partir(router);
    await waitFor(() => { expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER); });
  });

  it('adresses de la réparation avec Claude', async () => {
    const envoi = retenue();
    const { router } = await monter(<SiteDetailPage />, '/collecte/sites/$siteId', '/collecte/sites/s1', [
      getJson('/collecte/sites/s1', { data: SITE }), getJson('/collecte/sites/s1/recette', { data: RECETTE }), getJson('/collecte/sites/s1/passages', { data: [] }),
      getJson('/collecte/recettes/r1/reparation', { data: { disponible: true, motif: null, depense_micro: 0, plafond_micro: 100, proposition: null } }),
      http.post(apiUrl('/collecte/recettes/r1/reparer-avec-claude'), async () => { await envoi.attente; return HttpResponse.json({ data: { version: 2 } }); }),
    ]);
    const reference = await screen.findByLabelText('Fiche de référence');
    await waitFor(() => { expect(reference).toBeEnabled(); });
    for (const nom of ['Fiche de référence', 'Fiche actuelle 1', 'Fiche actuelle 2']) await userEvent.type(screen.getByLabelText(nom), 'https://zz.test/a');
    await clic('Réparer avec Claude');
    await userEvent.type(screen.getByLabelText('Fiche actuelle 2'), 'b');
    envoi.liberer();
    await screen.findByText(/Version 2 proposée/);
    void partir(router);
    await waitFor(() => { expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER); });
  });
});

describe('8. changer d’onglet pendant l’analyse', () => {
  it.each([
    ['bilan', () => HttpResponse.json({ data: { liens: { pages: 2, tel: 1, mailto: 0 } } }), /Analyse terminée : 2 pages lues/],
    ['erreur', () => HttpResponse.json({}, { status: 500 }), /L’analyse n’a pas pu se faire|erreur/i],
  ])('%s gardé au retour, bouton grisé tant que ça tourne', async (_nom, reponse, attendu) => {
    const envoi = retenue();
    let appels = 0;
    await monter(<SiteDetailPage />, '/collecte/sites/$siteId', '/collecte/sites/s1', [
      getJson('/collecte/sites/s1', { data: SITE }), getJson('/collecte/sites/s1/recette', { data: null }), getJson('/collecte/sites/s1/passages', { data: [] }),
      http.post(apiUrl('/collecte/sites/s1/analyse'), async () => { appels += 1; await envoi.attente; return reponse(); }),
    ]);
    const bouton = () => screen.getByRole('button', { name: /Analyser le site/ });
    await screen.findByRole('button', { name: /Analyser le site/ });
    await waitFor(() => { expect(bouton()).toBeEnabled(); });
    await userEvent.click(bouton());
    await onglet('Essai');
    await onglet('Recette');
    expect(bouton()).toBeDisabled();
    envoi.liberer();
    await onglet('Essai');
    await onglet('Recette');
    expect(await screen.findByText(attendu)).toBeInTheDocument();
    expect(appels).toBe(1);
    expect(question).not.toHaveBeenCalled();
  });
});

describe('9. une seule question, et aucune après un enregistrement', () => {
  it('deux blocs saisis sur la fiche d’un site : une seule question', async () => {
    const { router } = await monter(<SiteDetailPage />, '/collecte/sites/$siteId', '/collecte/sites/s1', [
      getJson('/collecte/sites/s1', { data: SITE }), getJson('/collecte/sites/s1/recette', { data: RECETTE }), getJson('/collecte/sites/s1/passages', { data: [] }),
      getJson('/collecte/recettes/r1/reparation', { data: { disponible: true, motif: null, depense_micro: 0, plafond_micro: 100, proposition: null } }),
    ]);
    const reference = await screen.findByLabelText('Fiche de référence');
    await waitFor(() => { expect(reference).toBeEnabled(); });
    await userEvent.type(reference, 'https://zz.test/a');
    await userEvent.type(screen.getByLabelText('Importer une recette (texte collé)'), 'ZZ');
    await act(async () => { void partir(router); await new Promise((ok) => setTimeout(ok, 50)); });
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
  });

  const transmission = async () => {
    const vue = await monter(<TransmissionPage />, '/contacts-a-valider/$transmissionId', '/contacts-a-valider/7', [
      getJson(`${BASE}/7`, { data: detail(7) }),
      http.post(apiUrl(`${BASE}/7/valider`), () => HttpResponse.json({ id: 7, statut: 'validee', lot_id: LOT })),
      http.post(apiUrl(`${BASE}/7/refuser`), () => HttpResponse.json({ id: 7, statut: 'refusee' })),
    ]);
    await clic('Corriger');
    await userEvent.type(screen.getByRole('textbox', { name: 'E-mail' }), 'z');
    await clic('Garder ces corrections');
    return vue;
  };

  it('validation avec corrections', async () => {
    const { router } = await transmission();
    const creer = await screen.findByRole('button', { name: 'Créer la fiche' });
    await waitFor(() => { expect(creer).toBeEnabled(); });
    await userEvent.click(creer);
    await waitFor(() => { expect(router.state.location.pathname).toBe('/contacts-a-valider'); });
    expect(question).not.toHaveBeenCalled();
  });

  it('refus avec corrections', async () => {
    const { router } = await transmission();
    await clic('Refuser');
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Refuser' }));
    await waitFor(() => { expect(router.state.location.pathname).toBe('/contacts-a-valider'); });
    expect(question).not.toHaveBeenCalled();
  });

  it('création d’un segment', async () => {
    const { router } = await monter(<AudienceBuilderPage />, '/audiences/nouveau', '/audiences/nouveau', [
      http.post(apiUrl('/audiences'), () => HttpResponse.json({ data: SEGMENT })),
    ]);
    await userEvent.type(await screen.findByPlaceholderText(/^Ex : PME/), 'ZZ');
    await userEvent.click((await screen.findAllByRole('button', { name: /^PME/ }))[0]!);
    const creer = screen.getByRole('button', { name: 'Créer le segment' });
    await waitFor(() => { expect(creer).toBeEnabled(); });
    await userEvent.click(creer);
    await waitFor(() => { expect(router.state.location.pathname).toBe('/audiences/5'); });
    expect(question).not.toHaveBeenCalled();
  });

  it('rattachement d’un prospect', async () => {
    const { router } = await monter(<ProspectFichePage />, '/prospects-apporteurs/$prospectId', '/prospects-apporteurs/p1', [
      getJson('/prospects-apporteurs/p1', { data: { id: 'p1', url: 'u', nom: 'ZZ', telephone: null, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } }),
      http.get(apiUrl('/prospects-apporteurs'), () => HttpResponse.json({ data: [{ id: 'p1', site_id: 's', url: 'u', nom: 'ZZ', telephone: null, code_postal: null, departement: null, region: null }, { id: 'p2', site_id: 's', url: 'u', nom: 'ZZ p2', telephone: null, code_postal: null, departement: null, region: null }], sites: [], page: 1, limite: 9, total: 2 })),
      http.post(apiUrl('/prospects-apporteurs/p1/rattacher'), () => HttpResponse.json({})),
    ]);
    await userEvent.type(await screen.findByLabelText('Nom de l’autre fiche'), 'ZZ p2');
    await userEvent.click(await screen.findByRole('button', { name: /^ZZ p2/ }));
    await clic('Rattacher');
    await waitFor(() => { expect(router.state.location.pathname).toBe('/prospects-apporteurs/p2'); });
    expect(question).not.toHaveBeenCalled();
  });
});

describe('10. suppression d’un segment : réponse arrivée après un départ', () => {
  it('on reste sur l’autre page, sa saisie reste protégée', async () => {
    question.mockReturnValue(true);
    const envoi = retenue();
    let repondu = false;
    const { router } = await renderScreen(<AudienceDetailPage />, {
      path: '/audiences/$audienceId', url: '/audiences/5', consoleFeatures: 'open',
      landingRoutes: ['/audiences', { path: '/ailleurs', element: <Saisie nom="Note" /> }],
      handlers: [getJson('/audiences/5', { data: SEGMENT }), getJson('/audiences/5/members', { data: [] }), http.delete(apiUrl('/audiences/5'), async () => { await envoi.attente; repondu = true; return HttpResponse.json({}); }), OWNER, ...demo],
    });
    await clic('Supprimer');
    await repondreDansLaFenetre('Supprimer');
    await act(async () => { void partir(router); await new Promise((ok) => setTimeout(ok, 0)); });
    await userEvent.type(await screen.findByLabelText('Note'), 'ZZ');
    question.mockReturnValue(false);
    question.mockClear();
    envoi.liberer();
    await waitFor(() => { expect(repondu).toBe(true); });
    await new Promise((ok) => setTimeout(ok, 50));
    expect(router.state.location.pathname).toBe('/ailleurs');
    expect(screen.getByLabelText('Note')).toHaveValue('ZZ');
    await act(async () => { void router.navigate({ to: '/audiences' } as never); await new Promise((ok) => setTimeout(ok, 50)); });
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
    expect(router.state.location.pathname).toBe('/ailleurs');
  });
});

const deconnexion = async () => {
  await clic(/Menu utilisateur/);
  await userEvent.click(screen.getByRole('menuitem', { name: 'Déconnexion' }));
};

describe('11. déconnexion en cours', () => {
  it('un second clic est ignoré', async () => {
    const envoi = retenue();
    let appels = 0;
    const { router } = await monter(<UserMenu />, '/', '/', [http.post(apiUrl('/auth/logout'), async () => { appels += 1; await envoi.attente; return new HttpResponse(null, { status: 204 }); })]);
    await deconnexion();
    await deconnexion();
    await new Promise((ok) => setTimeout(ok, 50));
    expect(appels).toBe(1);
    envoi.liberer();
    await waitFor(() => { expect(router.state.location.pathname).toBe('/login'); });
  });

  it('une erreur après la déconnexion ne laisse pas les gardes levées', async () => {
    const avant = process.listeners('unhandledRejection');
    const rejets: unknown[] = [];
    process.removeAllListeners('unhandledRejection');
    process.on('unhandledRejection', (e) => { rejets.push(e); });
    try {
      question.mockReturnValue(true);
      const { router, queryClient } = await monter(<><UserMenu /><Saisie nom="Un" /></>, '/', '/', [http.post(apiUrl('/auth/logout'), () => new HttpResponse(null, { status: 204 }))]);
      vi.spyOn(queryClient, 'clear').mockImplementation(() => { throw new Error('ZZ'); });
      await userEvent.type(await screen.findByLabelText('Un'), 'ZZ');
      await deconnexion();
      await waitFor(() => { expect(rejets).toHaveLength(1); });
      question.mockReturnValue(false);
      question.mockClear();
      await act(async () => { void partir(router); await new Promise((ok) => setTimeout(ok, 50)); });
      expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
    } finally {
      process.removeAllListeners('unhandledRejection');
      for (const l of avant) process.on('unhandledRejection', l);
    }
  });
});

describe('12. « Voir la réparation » refusé ne déplace pas le curseur plus tard', () => {
  it('on reste sur Réglages ; l’onglet Recette ouvert ensuite ne prend pas le focus', async () => {
    await monter(<SiteDetailPage />, '/collecte/sites/$siteId', '/collecte/sites/s1', [
      getJson('/collecte/sites/s1', { data: SITE }), getJson('/collecte/sites/s1/recette', { data: RECETTE }), getJson('/collecte/sites/s1/passages', { data: [] }),
      getJson('/collecte/recettes/r1/reparation', { data: { disponible: true, motif: null, depense_micro: 0, plafond_micro: 100, proposition: null, a_reparer: true } }),
    ]);
    await onglet('Réglages');
    await userEvent.type(await screen.findByLabelText('Nom affiché'), 'ZZ');
    await clic('Voir la réparation avec Claude');
    expect(screen.getByRole('tab', { name: 'Réglages' })).toHaveAttribute('aria-selected', 'true');
    question.mockReturnValue(true);
    await new Promise((ok) => setTimeout(ok, 0));
    await onglet('Recette');
    const reference = await screen.findByLabelText('Fiche de référence');
    await waitFor(() => { expect(reference).toBeEnabled(); });
    expect(reference).not.toHaveFocus();
  });
});

describe('13. écrans à garde propre : une seule question, avant la déconnexion', () => {
  let appels = 0;
  const sortie = http.post(apiUrl('/auth/logout'), () => { appels += 1; return new HttpResponse(null, { status: 204 }); });

  const assistant = async () => {
    const vue = await monter(<><UserMenu /><CollecteAssistantPage /></>, '/', '/', [sortie]);
    await userEvent.type(await screen.findByPlaceholderText(/Prospection PME Paris IT/i), 'ZZ');
    return vue;
  };
  const lot = async () => {
    const envoi = retenue();
    const vue = await monter(<><UserMenu /><LotModale lignes={[{ id: 7, nom: 'ZZ' }]} onFermer={() => {}} /></>, '/', '/', [
      sortie, getJson(`${BASE}/7`, { data: detail(7) }),
      http.post(apiUrl(`${BASE}/7/valider`), async () => { await envoi.attente; return HttpResponse.json({ id: 7, statut: 'validee', lot_id: LOT }); }),
    ]);
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Valider 1 ligne ?' })).getByRole('button', { name: 'Valider' }));
    await screen.findByRole('dialog', { name: 'Validation en cours' });
    return vue;
  };

  it.each([['nouvelle collecte', assistant, /collecte n’est pas enregistrée/], ['lot en cours', lot, /Un lot est en cours/]])('%s', async (_nom, ouvrir, texte) => {
    appels = 0;
    const { router } = await ouvrir();
    await deconnexion();
    await new Promise((ok) => setTimeout(ok, 50));
    expect(appels).toBe(0);
    expect(question).toHaveBeenCalledExactlyOnceWith(expect.stringMatching(texte));
    expect(router.state.location.pathname).toBe('/');
    question.mockReturnValue(true);
    question.mockClear();
    await deconnexion();
    await waitFor(() => { expect(router.state.location.pathname).toBe('/login'); });
    expect(question).toHaveBeenCalledExactlyOnceWith(expect.stringMatching(texte));
  });
});
