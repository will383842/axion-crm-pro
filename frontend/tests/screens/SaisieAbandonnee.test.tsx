/** Une saisie faite sur une fiche, ou dans une fenêtre abandonnée, ne ressort jamais ailleurs. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import { QueryClient } from '@tanstack/react-query';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { demoDb } from '@/demo/base';
import { handlers as taches } from '@/demo/handlers/crm/accueil.handlers';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { PersonneDetailPage } from '@/features/crm-console/PersonneDetailPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { DestinatairesPage } from '@/features/envoi/conformite/DestinatairesPage';
import { JournalistDetailPage } from '@/features/media/JournalistDetailPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { UsersPage } from '@/features/users/UsersPage';
import { remonterParFiche } from '@/lib/remontage';
import { ouiEtCompter } from '../helpers/questions';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

// F1 : quitter une saisie pose la question ; ici on répond « OK, abandonner », comme le fait la personne.
ouiEtCompter({
  'prospect : la saisie ne suit pas': 1,
  'personne : la saisie ne suit pas': 1,
  'entreprise : la saisie ne suit pas': 1,
  'média : la saisie ne suit pas': 1,
  'journaliste : la saisie ne suit pas': 1,
  'site de collecte : la saisie ne suit pas': 1,
  'utilisateurs : vide': 1,
  'mes tâches : vide': 1,
});

beforeEach(() => { demoDb.reinitialiser(); });

const OWNER = getJson('/auth/me', { user: { id: 'u' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'scraping.config', 'users.manage', 'workspaces.manage'] });
/** Sert `/chemin/1` et `/chemin/2` avec le même contenu, à l'identifiant et au nom près. */
const fiches = (chemin: string, corps: (id: number) => object) => http.get(apiUrl(`${chemin}/:id`), ({ params }) => HttpResponse.json(corps(Number(params['id']))));
const vide = (chemin: string) => http.get(apiUrl(chemin), () => HttpResponse.json({ data: [] }));

const FICHES: Array<[string, string, ReactNode, ReturnType<typeof fiches>[], string, string?]> = [
  ['prospect', '/prospects-apporteurs/$prospectId', <ProspectFichePage key="p" />, [fiches('/prospects-apporteurs', (id) => ({ data: { id: String(id), url: 'u', nom: `ZZ ${id}`, telephone: null, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } }))], 'Identifiant de la fiche principale'],
  ['personne', '/console/lettre-et-guide/$personneId', <PersonneDetailPage key="l" />, [fiches('/crm/personnes', (id) => ({ personne: { id, person_key: 'a', email: `zz${id}@example.test`, first_name: null, last_name: null, email_nature: 'pro', premiere_source: 'guide-ia', rattachee: false, contact_id: null, company_id: null, entreprise: null, placement: null, statut_lettre: null, base_lettre: null, prospection_autorisee: true }, abonnement: null, entreprise: null, taches: [], timeline: [] }))], 'Titre de la tâche'],
  ['entreprise', '/companies/$companyId', <CompanyDetailPage key="e" />, [vide('/companies/:id/taches'), fiches('/companies', (id) => ({ id, siren: '1', denomination: `ZZ ${id}`, signals: {}, contacts: [], created_at: '2026-12-01T00:00:00Z' }))], 'Intitulé de la tâche', 'Ajouter une tâche CRM'],
  ['média', '/media/$mediaId', <MediaDetailPage key="m" />, [fiches('/media', (id) => ({ data: { id, name: `ZZ ${id}`, media_type: 'radio', journalists: [], children: [], parent: null, socials: null }, timeline: [] }))], 'En une ligne'],
  ['journaliste', '/journalists/$journalistId', <JournalistDetailPage key="j" />, [fiches('/journalists', (id) => ({ data: { id, first_name: 'ZZ', last_name: String(id), opt_out: false, media_id: null, media_raw: null, media: null, acces: null, lien_linkedin: '' }, timeline: [] }))], 'En une ligne'],
  ['site de collecte', '/collecte/sites/$siteId', <SiteDetailPage key="s" />, [vide('/collecte/sites/:id/passages'), http.get(apiUrl('/collecte/sites/:id/recette'), () => HttpResponse.json({ data: null })), fiches('/collecte/sites', (id) => ({ data: { id: String(id), domaine: `zz${id}.test`, nom: null, statut: 'actif', plage_horaire: '09:00-19:00', reel_ouvert: false } }))], 'Importer une recette (texte collé)'],
];

describe('de la fiche 1 à la fiche 2', () => {
  it.each(FICHES)('%s : la saisie ne suit pas', async (_nom, path, ecran, handlers, champ, ouvrir) => {
    // La fiche 2 a déjà été ouverte : gardée en mémoire, elle s'affiche sans écran de chargement (qui viderait la saisie par hasard).
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const { router } = await renderScreen(ecran, { path, url: path.replace(/\$.*/, '2'), queryClient, consoleFeatures: 'open', handlers: [OWNER, ...handlers], landingRoutes: ['/companies', '/media', '/console/lettre-et-guide', '/journalists'] });
    const lire = async () => {
      if (ouvrir !== undefined) await userEvent.click(await screen.findByRole('button', { name: ouvrir }));
      return screen.findByLabelText(champ);
    };
    await lire();
    await waitFor(() => { expect(queryClient.isFetching()).toBe(0); });
    await router.navigate({ to: path.replace(/\$.*/, '1') });
    await waitFor(() => { expect(queryClient.isFetching()).toBe(0); });
    if (screen.queryByLabelText(champ) === null) await lire();
    await userEvent.type(screen.getByLabelText(champ), 'saisi sur 1');
    // Même fiche, autre filtre : rien n'est vidé.
    await router.navigate({ to: '.', search: { page: 2 } });
    expect(screen.getByLabelText(champ)).toHaveValue('saisi sur 1');
    await router.navigate({ to: path.replace(/\$.*/, '2') });
    await waitFor(() => { expect(screen.queryByDisplayValue('saisi sur 1')).toBeNull(); });
    expect(await lire()).toHaveValue('');
  });

  it('exception : l’éditeur de message garde l’annonce de l’enregistrement quand son adresse change', () => {
    expect(remonterParFiche({ routeId: '/layout/envoi/campagnes/messages/$messageId', params: { messageId: '1' } })).toBeUndefined();
    expect(remonterParFiche({ routeId: '/layout/envoi/campagnes/$campagneId', params: { campagneId: '1' } })).toEqual({ campagneId: '1' });
  });
});

describe('fenêtre abandonnée, puis rouverte', () => {
  it.each([
    ['utilisateurs', '/users', <UsersPage key="u" />, 'Inviter un utilisateur', /mail/i, [getJson('/users', { data: [{ id: 'x', name: 'ZZ', email: 'zz@example.test', roles: [] }] })]],
    ['destinataires', '/envoi/destinataires', <DestinatairesPage key="d" />, 'Ajouter un destinataire', 'Adresse e-mail', [vide('/envoi/carnet')]],
    ['mes tâches', '/mes-taches', <MesTachesPage key="t" />, 'Ajouter une tâche', 'Intitulé', taches],
  ] as const)('%s : vide', async (_nom, path, ecran, bouton, champ, handlers) => {
    await renderScreen(ecran, { path, handlers: [OWNER, ...handlers], landingRoutes: ['/', '/affaires', '/envoi/desinscriptions', '/envoi/campagnes'] });
    const ouvrir = async () => { await userEvent.click(await screen.findByRole('button', { name: bouton })); return within(screen.getByRole('dialog')); };
    await userEvent.type((await ouvrir()).getByLabelText(champ), 'zz@example.test');
    await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
    expect((await ouvrir()).getByLabelText(champ)).toHaveValue('');
  });
});
