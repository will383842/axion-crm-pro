/**
 * F1 — une saisie non enregistrée pose la question avant d'être perdue : page quittée, retour du navigateur, fenêtre ou onglet du
 * navigateur fermé ; pour une fenêtre : Échap, clic à côté, croix. Rien à demander quand rien n'a changé, ni après un enregistrement.
 * Données FICTIVES (dépôt public).
 */
import { useState, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Outlet, RouterProvider, createBrowserHistory, createRootRoute, createRoute, createRouter, type AnyRouter } from '@tanstack/react-router';

import { ABANDONNER, useAvantDePerdre } from '@/components/ui/useAvantDePerdre';
import { demoDb } from '@/demo/base';
import { handlers as demo } from '@/demo/handlers';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { AjouterSiteModal } from '@/features/collecte/sites/AjouterSiteModal';
import { CreerAffaire } from '@/features/crm/affaires/CreerAffaire';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { TachesCrmCard } from '@/features/companies/components/TachesCrmCard';
import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { ListesManuellesPage } from '@/features/listes/ListesManuellesPage';
import { ConsignerEchange } from '@/features/media/JournalPresse';
import { SecteursPage } from '@/features/reglages/SecteursPage';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, type HttpHandler } from '../msw/handlers';

const OWNER = getJson('/auth/me', { user: { id: 'u' }, roles: ['owner'], permissions: ['companies.view', 'companies.create', 'companies.update', 'companies.delete', 'scraping.config', 'scraping.run', 'users.manage', 'workspaces.manage', 'rgpd.view', 'rgpd.handle'] });

const EVENEMENT = { id: 7, nom: 'ZZ Salon fictif', type: 'salon', date_debut: '2026-11-20', date_fin: null, recurrence: null, heure: null, ville: null, departement_code: null, region: null, appel_intervenants: 'inconnu', verifie: false, participation: 'repere', intervention: 'aucune', prochaine_relance_at: null, lieu: null, public_vise: null, taille: null, prix: null, lien_evenement: null, lien_inscription: null, appel_intervenants_limite: null, source_url: null, notes: null, demarche_note: null, organisateurs: [], historique: [] };
const FEDERATION = { id: 7, denomination: 'ZZ Fédération fictive', famille: null, niveau: null, secteurs: [], tailles_adherents: [], pertinence: null, certitude: null, contactabilite: null, partenariat: 'aucun', partenariat_relance_at: null, partenariat_note: null, canaux: { emails: [], telephones: [], sites: [], linkedin: [] }, ascendants: [], antennes: [], contacts: [], evenements: [], historique: [], email_generic_verification: null };
const SITE = { id: 's1', domaine: 'zz.test', nom: null, statut: 'actif', delai_ms: 1000, plafond_passage: 100, respect_robots: true, plage_horaire: '09:00-19:00', reel_ouvert: false, version: '1' };
const LISTE = { id: 7, nom: 'ZZ Liste', description: null, organisations: 0, personnes: 0, updated_at: null, version: '1' };
const SEGMENT = { id: 5, name: 'ZZ Segment', description: null, criteria: { all: [] }, is_active: true, auto_refresh: false, member_count: 0, refreshed_at: null, version: '1', destinataires: null };

interface Ecran {
  nom: string;
  ecran: ReactNode;
  path?: string;
  url?: string;
  handlers?: HttpHandler[];
  /** Une fenêtre : Échap, le voile et la croix la ferment. */
  fenetre?: boolean;
  saisir: () => Promise<void>;
}

const clic = async (nom: string | RegExp) => userEvent.click(await screen.findByRole('button', { name: nom }));
const taper = async (champ: string | RegExp, texte = 'ZZ saisie') => userEvent.type(await screen.findByLabelText(champ), texte);

const ECRANS: Ecran[] = [
  // Les sept saisies de la recette.
  { nom: 'événement (note)', ecran: <EvenementDetailPage />, path: '/evenements/$eventId', url: '/evenements/7', handlers: [getJson('/evenements/7', EVENEMENT)], saisir: () => taper(/^Note/) },
  { nom: 'fédération (note)', ecran: <FederationDetailPage />, path: '/federations/$companyId', url: '/federations/7', handlers: [getJson('/federations/7', FEDERATION)], saisir: () => taper(/^Note/) },
  { nom: 'réglages d’un site', ecran: <SiteDetailPage />, path: '/collecte/sites/$siteId', url: '/collecte/sites/s1', handlers: [getJson('/collecte/sites/s1', { data: SITE }), getJson('/collecte/sites/s1/recette', { data: null }), getJson('/collecte/sites/s1/passages', { data: [] })], saisir: async () => { await userEvent.click(await screen.findByRole('tab', { name: 'Réglages' })); await taper('Nom affiché'); } },
  { nom: 'liste renommée', ecran: <ListeManuelleDetailPage />, path: '/listes/$listeId', url: '/listes/7', handlers: [getJson('/listes-manuelles/7', { data: LISTE }), getJson('/listes-manuelles/7/membres', { data: [], meta: { total: 0 } })], saisir: async () => { await clic('Renommer'); await taper('Description'); } },
  { nom: 'destinataires d’un segment', ecran: <AudienceDetailPage />, path: '/audiences/$audienceId', url: '/audiences/5', handlers: [getJson('/audiences/5', { data: SEGMENT }), getJson('/audiences/5/members', { data: [] }), getJson('/audiences/5/destinataires', { data: null })], saisir: async () => { await userEvent.click(await screen.findByRole('tab', { name: 'Destinataires' })); await userEvent.click(await screen.findByRole('checkbox', { name: /adresses de cabinet/ })); } },
  { nom: 'nouveau segment', ecran: <AudienceBuilderPage />, path: '/audiences/nouveau', saisir: async () => userEvent.type(await screen.findByPlaceholderText(/^Ex : PME/), 'ZZ') },
  { nom: 'ajout d’un contact', ecran: <AjoutRapideContact open onClose={() => { fermee(); }} />, fenetre: true, saisir: () => taper(/^Nom/) },
  // Les autres écrans de saisie.
  { nom: 'nouvelle affaire', ecran: <CreerAffaire companyId={1} entreprise="ZZ" />, fenetre: true, saisir: async () => { await clic('Créer une affaire'); await taper('Intitulé'); } },
  { nom: 'nouvelle tâche', ecran: <MesTachesPage />, fenetre: true, saisir: async () => { await clic('Ajouter une tâche'); await taper('Intitulé'); } },
  { nom: 'tâche d’une entreprise', ecran: <TachesCrmCard companyId={1} />, handlers: [getJson('/companies/1/taches', { data: [] })], saisir: async () => { await clic('Ajouter une tâche CRM'); await taper('Intitulé de la tâche'); } },
  { nom: 'nouvelle étiquette', ecran: <TagsManagerPage />, fenetre: true, saisir: async () => { await clic('Nouvelle étiquette'); await taper(/^Nom/); } },
  { nom: 'invitation d’un utilisateur', ecran: <UsersPage />, fenetre: true, saisir: async () => { await clic('Inviter un utilisateur'); await taper(/mail/i); } },
  { nom: 'demande RGPD', ecran: <RgpdRequestsPage />, fenetre: true, saisir: async () => { const b = await screen.findByRole('button', { name: 'Nouvelle requête' }); await waitFor(() => { expect(b).toBeEnabled(); }); await userEvent.click(b); await userEvent.type(await screen.findByPlaceholderText('personne.concernee@exemple.com'), 'zz'); } },
  { nom: 'nouvelle liste', ecran: <ListesManuellesPage />, saisir: () => taper('Nom de la liste') },
  { nom: 'échange de presse', ecran: <ConsignerEchange endpoint="/media/1/echanges" queryKey={['m']} />, saisir: () => taper('En une ligne') },
  { nom: 'nouveau secteur', ecran: <SecteursPage />, saisir: () => taper('Nouveau secteur') },
  { nom: 'ajout d’un site', ecran: <AjouterSiteModal open onClose={() => { fermee(); }} />, fenetre: true, saisir: () => taper('Nom de domaine') },
];

const fermee = vi.fn();
let question = vi.spyOn(window, 'confirm');
beforeEach(() => { demoDb.reinitialiser(); fermee.mockReset(); question = vi.spyOn(window, 'confirm').mockReturnValue(false); });
afterEach(() => { question.mockRestore(); });

function ouvrir(cas: Ecran) {
  return renderScreen(cas.ecran, {
    ...(cas.path === undefined ? {} : { path: cas.path }),
    ...(cas.url === undefined ? {} : { url: cas.url }),
    handlers: [...(cas.handlers ?? []), OWNER, ...demo],
    consoleFeatures: 'open',
    landingRoutes: ['/ailleurs'],
  });
}
const partir = (router: AnyRouter) => router.navigate({ to: '/ailleurs' } as never);

describe('F1 — rien ne se perd sans question', () => {
  it.each(ECRANS)('$nom', async (cas) => {
    const { router } = await ouvrir(cas);
    const depart = router.state.location.pathname;
    await cas.saisir();

    // Quitter la page : la question est posée ; « Annuler » y laisse.
    void partir(router);
    await waitFor(() => { expect(question).toHaveBeenCalledWith(ABANDONNER); });
    expect(router.state.location.pathname).toBe(depart);

    if (cas.fenetre === true) {
      for (const fermer of [() => userEvent.keyboard('{Escape}'), () => userEvent.click(screen.getByRole('dialog').firstElementChild as HTMLElement), () => userEvent.click(within(screen.getByRole('dialog')).getAllByRole('button', { name: 'Fermer' })[0] as HTMLElement)]) {
        question.mockClear();
        await fermer();
        expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
        expect(screen.getByRole('dialog')).toBeInTheDocument();
      }
      expect(fermee).not.toHaveBeenCalled();
    }

    // « OK » : la saisie est abandonnée, on part.
    question.mockReturnValue(true);
    question.mockClear();
    await partir(router);
    await waitFor(() => { expect(router.state.location.pathname).toBe('/ailleurs'); });
    expect(question).toHaveBeenCalledExactlyOnceWith(ABANDONNER);
  });

  it.each(ECRANS.slice(0, 7))('$nom : rien de saisi, aucune question', async (cas) => {
    const { router, queryClient } = await ouvrir(cas);
    await waitFor(() => { expect(queryClient.isFetching()).toBe(0); });
    if (cas.fenetre === true) await userEvent.keyboard('{Escape}');
    await partir(router);
    expect(question).not.toHaveBeenCalled();
  });

  it('saisie annulée à la main : aucune question', async () => {
    const { router } = await ouvrir(ECRANS[0] as Ecran);
    await taper(/^Note/, 'a');
    await userEvent.clear(screen.getByLabelText(/^Note/));
    await partir(router);
    expect(question).not.toHaveBeenCalled();
  });

  const ENREGISTRES: Array<[string, number, 'patch' | 'put' | 'post', string, object, string]> = [
    ['événement', 0, 'patch', '/evenements/7/demarche', { ...EVENEMENT, demarche_note: 'ZZ saisie' }, 'Enregistrer'],
    ['réglages d’un site', 2, 'put', '/collecte/sites/s1/reglages', { data: { ...SITE, nom: 'ZZ saisie' } }, 'Enregistrer'],
    ['liste renommée', 3, 'put', '/listes-manuelles/7', { data: LISTE }, 'Enregistrer'],
  ];
  it.each(ENREGISTRES)('%s : enregistrée, plus de question', async (_nom, rang, methode, chemin, reponse, bouton) => {
    const cas = ECRANS[rang] as Ecran;
    let recu = false;
    const route = http[methode](apiUrl(chemin), () => { recu = true; return HttpResponse.json(reponse); });
    const { router, queryClient } = await ouvrir({ ...cas, handlers: [...(cas.handlers ?? []), route] });
    await cas.saisir();
    fireEvent.click(screen.getByRole('button', { name: bouton }));
    await waitFor(() => { expect(recu && queryClient.isMutating() === 0 && queryClient.isFetching() === 0).toBe(true); });
    await partir(router);
    expect(question).not.toHaveBeenCalled();
  });
});

/** L'historique en mémoire ne branche pas la fermeture de l'onglet : elle se joue sur l'historique du navigateur. */
describe('F1 — fermeture de l’onglet', () => {
  it('retenue tant que la saisie est là', async () => {
    function Saisie() { const [v, setV] = useState(''); useAvantDePerdre(v !== ''); return <input aria-label="Saisie" value={v} onChange={(e) => setV(e.target.value)} />; }
    const racine = createRootRoute({ component: Outlet });
    const routes = [createRoute({ getParentRoute: () => racine, path: '/', component: Saisie })];
    const router = createRouter({ routeTree: racine.addChildren(routes), history: createBrowserHistory() });
    await router.load();
    render(<RouterProvider router={router} />);
    const fermeture = () => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };
    expect(fermeture()).toBe(false);
    await userEvent.type(await screen.findByLabelText('Saisie'), 'a');
    expect(fermeture()).toBe(true);
    router.history.destroy();
  });
});
