/**
 * Correctifs de la recette du 28/12/2026 : accueil, tâches, affaires, segments, origines, étiquettes, secteurs.
 * Un bloc par défaut, son numéro dans le titre. Données fictives.
 */
import { describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';
import { Toaster } from 'sonner';

import { ATraiterPage } from '@/features/a-traiter/ATraiterPage';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { AudiencesListPage } from '@/features/audiences/AudiencesListPage';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { AFaire } from '@/features/dashboard/components/AFaire';
import { MaJournee } from '@/features/dashboard/components/MaJournee';
import { DashboardPage } from '@/features/dashboard/DashboardPage';
import { DoublonsPage } from '@/features/doublons/DoublonsPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { OriginesPage } from '@/features/origines/OriginesPage';
import { SecteursPage } from '@/features/reglages/SecteursPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { renderScreen } from '../helpers/renderScreen';
import { APERCU, PAR_MOT, TENDANCE } from './origines/fixtures';
import { apiUrl, CONSOLE_FEATURES_OPEN, FEATURES_LES_DEUX_PRODUITS, getJson, http, HttpResponse, ME_FIXTURE } from '../msw/handlers';

const tache = (id: string, titre: string, echeance: string, plus: object = {}) => ({ id, titre, contexte: 'Société Exemple', origine: 'manuelle', genre: 'tache', echeance, heure: null, faite: false, faite_le: null, ...plus });
const TACHES = {
  aujourdhui: '2027-01-12',
  rappel_matin: false,
  rappel_disponible: false,
  // Le serveur compte au-delà des lignes envoyées : 7, dont 6 en retard.
  compteurs: { a_faire: 9, aujourdhui: 1, en_retard: 8 },
  data: [
    ...Array.from({ length: 6 }, (_, i) => tache(`r${i}`, `Retard ${i}`, `2027-01-0${i + 1}`)),
    tache('j1', 'Appeler ce matin', '2027-01-12', { heure: '09:30' }),
    tache('d1', 'Demain', '2027-01-13'),
  ],
};
const affaire = (id: string, entreprise: string, plus: object = {}) => ({ id, entreprise, entreprise_id: Number(id), montant: 500, etape: 'devis', chance: 40, signature_prevue: null, raison_perte: null, version: `v${id}`, ...plus });
const AFFAIRES = {
  aujourdhui: '2027-01-12',
  data: [
    affaire('1', 'Exemple dépassée', { signature_prevue: '2027-01-05' }),
    affaire('2', 'Exemple à venir', { signature_prevue: '2027-02-05' }),
    affaire('3', 'Exemple gagnée', { etape: 'gagne', signature_prevue: '2027-01-05' }),
  ],
};
const AUDIENCE = {
  id: 5, workspace_id: 'w', name: 'Segment exemple', description: null, criteria: {}, is_active: true, auto_refresh: true,
  member_count: 35, composition: { entreprises: 27, contacts: 33 }, refreshed_at: '2027-01-12T03:00:00Z', created_at: '2027-01-01T00:00:00Z',
};
const moi = (...permissions: string[]) => getJson('/auth/me', { ...ME_FIXTURE, permissions, roles: ['owner'] });
const adresse = (vue: { router: { state: { location: { pathname: string; search: unknown } } } }) => vue.router.state.location;

describe('16, 17, 20 — tâches de l’accueil', () => {
  it('16 : l’accueil et « Mes tâches » disent la même phrase, celle du serveur, retards compris', async () => {
    const phrase = '9 tâches à faire aujourd’hui, dont 8 en retard';
    const accueil = await renderScreen(<MaJournee envoiActif={false} />, { handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES)] });
    expect(await screen.findByTestId('compteur-taches')).toHaveTextContent(phrase);
    accueil.unmount();
    await renderScreen(<MesTachesPage />, { path: '/taches', handlers: [getJson('/crm/taches', TACHES)] });
    expect(await screen.findByText(phrase)).toBeVisible();
  });

  it('17 et 20 : les retards en tête, signalés, chaque ligne mène à la tâche, et la suite est annoncée', async () => {
    await renderScreen(<MaJournee envoiActif={false} />, { handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES)], landingRoutes: ['/taches', '/affaires'] });
    const lignes = within(await screen.findByRole('list', { name: 'Ma journée' })).getAllByRole('listitem');
    expect(lignes).toHaveLength(6); // 5 retards au plus, puis le jour
    expect(lignes[0]).toHaveTextContent(/En retard.*Retard 0/);
    expect(lignes[5]).toHaveTextContent('09:30 · Appeler ce matin');
    expect(lignes[5]).not.toHaveTextContent('En retard');
    expect(within(lignes[0]!).getByRole('link')).toHaveAttribute('href', '/taches#tache-r0');
    expect(screen.getByRole('link', { name: 'Voir 3 autres tâches en retard' })).toHaveAttribute('href', '/taches');
  });
});

describe('14 — rappel du matin', () => {
  it('indisponible d’après le serveur : aucune case, l’écran le dit', async () => {
    await renderScreen(<MesTachesPage />, { path: '/taches', handlers: [getJson('/crm/taches', TACHES)] });
    expect(await screen.findByText(/rappel du matin par courriel n’est pas encore disponible/)).toBeVisible();
    expect(screen.queryByRole('switch')).toBeNull();
  });
});

describe('18, 20, 26 — le reste de l’accueil', () => {
  const compteurs = { doublons: 1, a_rattacher: 2, relances: 0, propositions: 28, demandes_rgpd: 2 };
  it('18 : Propositions et Effacements ont leur carte, pour le propriétaire seulement', async () => {
    const vue = await renderScreen(<AFaire consoleOuverte />, { handlers: [getJson('/crm/a-traiter/compteurs', compteurs), moi('companies.view')], landingRoutes: ['/a-traiter'] });
    expect(await screen.findByRole('link', { name: '28 propositions à valider — ouvrir' })).toHaveAttribute('href', '/a-traiter?onglet=propositions');
    expect(screen.getByRole('link', { name: '2 demandes d’effacement à traiter — ouvrir' })).toHaveAttribute('href', '/a-traiter?onglet=effacements');
    vue.unmount();
    await renderScreen(<AFaire consoleOuverte />, { handlers: [getJson('/crm/a-traiter/compteurs', { ...compteurs, propositions: null, demandes_rgpd: null }), getJson('/auth/me', { ...ME_FIXTURE, roles: ['operator'] })] });
    await screen.findByRole('link', { name: '1 doublon à vérifier — ouvrir' });
    expect(screen.queryByTestId('a-faire-propositions')).toBeNull();
    expect(screen.queryByTestId('a-faire-effacements')).toBeNull();
  });

  it('20 et 26 : les cartes chiffrées qui ont une liste s’ouvrent, et « joignables » se compte en entreprises', async () => {
    await renderScreen(<DashboardPage />, {
      path: '/',
      landingRoutes: ['/companies', '/audiences/$audienceId', '/audiences'],
      handlers: [
        moi('companies.view'), getJson('/config/features', CONSOLE_FEATURES_OPEN),
        getJson('/dashboard/stats', { companies_total: 200, size_distribution: { tpe: 150 }, companies_enriched: 10, prospects_joignables: 35, prospects_joignables_idf: null, quality_avg: 10, quality_a_recalculer_pct: 0 }),
        getJson('/audiences', { data: [{ ...AUDIENCE, name: 'Prospects contactables' }] }),
        getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES),
      ],
    });
    expect(await screen.findByRole('link', { name: /^200 entreprises/ })).toHaveAttribute('href', '/companies');
    const joignables = await screen.findByRole('link', { name: /^27 prospects joignables/ });
    expect(joignables).toHaveAttribute('href', '/audiences/5');
    expect(screen.getByTestId('tuile-joignables')).toHaveTextContent('entreprises, avec 33 contacts');
    expect(screen.getByRole('link', { name: /TPE.*150/ })).toHaveAttribute('href', '/companies?size=tpe');
  });
});

describe('19, 33, 34 — affaires', () => {
  const monter = (plus: HttpHandler[] = [], url = '/affaires') =>
    renderScreen(<><Toaster /><AffairesPage /></>, { path: '/affaires', url, landingRoutes: ['/companies/$companyId'], handlers: [moi('companies.view', 'companies.update'), ...plus, getJson('/crm/affaires', AFFAIRES)] });

  it('19 : le lien de l’accueil n’ouvre que les affaires à relancer, et la carte le dit', async () => {
    const accueil = await renderScreen(<MaJournee envoiActif={false} />, { landingRoutes: ['/affaires', '/taches'], handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES)] });
    expect(await screen.findByRole('link', { name: '1 affaire à relancer' })).toHaveAttribute('href', '/affaires?filtre=a_relancer');
    accueil.unmount();

    await monter([], '/affaires?filtre=a_relancer');
    expect(await screen.findByText('Exemple dépassée')).toBeVisible();
    expect(screen.getByText('À relancer')).toBeVisible();
    expect(screen.queryByText('Exemple à venir')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Voir toutes les affaires' }));
    expect(await screen.findByText('Exemple à venir')).toBeVisible();
    expect(screen.getAllByText('À relancer')).toHaveLength(1);
  });

  it('33 : un déplacement se confirme par un message, et « Annuler » remet l’étape d’avant', async () => {
    const corps: unknown[] = [];
    await monter([http.patch(apiUrl('/crm/affaires/2'), async ({ request }) => { corps.push(await request.json()); return HttpResponse.json({}); })]);
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: /Déplacer Exemple à venir/ }), 'gagne');
    await userEvent.click(screen.getByRole('button', { name: 'Déplacer Exemple à venir' }));
    const message = (await screen.findByText('Exemple à venir : passée en « Gagné ».')).closest('li')!;
    fireEvent.click(within(message).getByRole('button', { name: 'Annuler' }));
    await waitFor(() => expect(corps).toEqual([{ etape: 'gagne' }, { etape: 'devis' }]));
    expect(await screen.findByText('Exemple à venir : revenue en « Devis ».')).toBeVisible();
  });

  it('34 : corriger le montant n’envoie que ce qui change, avec la version lue', async () => {
    let recu: unknown; let version: string | null = null;
    await monter([http.put(apiUrl('/crm/affaires/2'), async ({ request }) => { recu = await request.json(); version = request.headers.get('If-Match'); return HttpResponse.json({}); })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Modifier l’affaire Exemple à venir' }));
    const fenetre = await screen.findByRole('dialog', { name: 'Modifier l’affaire' });
    const montant = within(fenetre).getByLabelText('Montant estimé (€)');
    expect(montant).toHaveValue(500);
    expect(within(fenetre).getByLabelText('Signature prévue le')).toHaveValue('2027-02-05');
    expect(within(fenetre).getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    await userEvent.clear(montant);
    await userEvent.type(montant, '750');
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(recu).toEqual({ montant: 750 });
    expect(version).toBe('v2');
    expect(await screen.findByText('Affaire modifiée')).toBeVisible();
  });

  it('34 : modifiée ailleurs, la fenêtre reste ouverte et le dit', async () => {
    await monter([http.put(apiUrl('/crm/affaires/2'), () => HttpResponse.json({ error: 'version_conflict', message: 'x' }, { status: 409 }))]);
    await userEvent.click(await screen.findByRole('button', { name: 'Modifier l’affaire Exemple à venir' }));
    fireEvent.change(await screen.findByLabelText('Chance de réussite (%)'), { target: { value: '90' } });
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(/modifiée par quelqu’un d’autre/)).toBeVisible();
    expect(screen.getByLabelText('Chance de réussite (%)')).toHaveValue(90);
  });

  it('34 : créer une affaire d’ici, en choisissant l’entreprise dans la liste', async () => {
    let recu: unknown;
    await monter([
      getJson('/crm/entreprises/choix', { data: [{ id: 42, denomination: 'Garage Fictif', siren: null, siret: null, code_postal: '38000', ville: 'Grenoble' }], indice: null }),
      http.post(apiUrl('/crm/affaires'), async ({ request }) => { recu = await request.json(); return HttpResponse.json({}, { status: 201 }); }),
    ]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer une affaire' }));
    const fenetre = await screen.findByRole('dialog', { name: 'Créer une affaire' });
    const creer = within(fenetre).getByRole('button', { name: 'Créer l’affaire' });
    expect(creer).toBeDisabled();
    await userEvent.type(within(fenetre).getByRole('combobox', { name: 'Entreprise' }), 'Garage');
    await userEvent.click(await within(fenetre).findByRole('option', { name: /Garage Fictif/ }));
    await userEvent.click(creer);
    await waitFor(() => expect(recu).toEqual({ entreprise_id: 42, titre: null, montant: null, chance: null, signature_prevue: null }));
  });

  it('34 : en lecture seule, ni créer ni modifier', async () => {
    await renderScreen(<AffairesPage />, { path: '/affaires', landingRoutes: ['/companies/$companyId'], handlers: [moi('companies.view'), getJson('/crm/affaires', AFFAIRES)] });
    await screen.findByText('Exemple à venir');
    await waitFor(() => expect(screen.queryByRole('button', { name: /Modifier l’affaire/ })).toBeNull());
    expect(screen.queryByRole('button', { name: 'Créer une affaire' })).toBeNull();
  });
});

describe('21, 25 — À traiter', () => {
  const handlers = [getJson('/crm/a-traiter/compteurs', { doublons: 0, a_rattacher: 0, propositions: 0, demandes_rgpd: 0 }), moi('companies.view')];
  it('21 : plus d’onglet « Personnes » ; l’ancienne adresse mène à sa page', async () => {
    const vue = await renderScreen(<ATraiterPage />, { path: '/a-traiter', landingRoutes: ['/console/lettre-et-guide'], handlers });
    expect((await screen.findAllByRole('tab')).map((t) => t.textContent)).toEqual(['Doublons', 'Propositions', 'Effacements', 'Personnes à rattacher']);
    vue.unmount();
    const ancienne = await renderScreen(<ATraiterPage />, { path: '/a-traiter', url: '/a-traiter?onglet=personnes', landingRoutes: ['/console/lettre-et-guide'], handlers });
    await waitFor(() => expect(adresse(ancienne).pathname).toBe('/console/lettre-et-guide'));
  });

  it('25 : « Précédent » revient à l’onglet d’avant', async () => {
    const vue = await renderScreen(<ATraiterPage />, { path: '/a-traiter', url: '/a-traiter?onglet=doublons', handlers });
    await userEvent.click(await screen.findByRole('tab', { name: 'Effacements' }));
    await waitFor(() => expect(adresse(vue).search).toMatchObject({ onglet: 'effacements' }));
    act(() => { (vue.router as { history: { back: () => void } }).history.back(); });
    await waitFor(() => expect(screen.getByRole('tab', { name: 'Doublons' })).toHaveAttribute('aria-selected', 'true'));
  });
});

describe('12, 24 — origines', () => {
  it('12 : fonction éteinte, dite éteinte, jamais « Accès refusé »', async () => {
    await renderScreen(<OriginesPage />, { path: '/origines', handlers: [getJson('/config/features', { ...CONSOLE_FEATURES_OPEN, lectures: { origines: false } })] });
    expect(await screen.findByText('Cette fonction est éteinte')).toBeVisible();
    expect(screen.queryByText('Accès refusé')).toBeNull();
    expect(screen.queryByLabelText('Famille')).toBeNull();
  });

  it('24 : onglet et filtres sont dans l’adresse, et l’adresse les rend', async () => {
    const handlers = [getJson('/crm/origines/apercu', APERCU), getJson('/crm/origines/par-mot', PAR_MOT), getJson('/crm/origines/tendance', TENDANCE)];
    const vue = await renderScreen(<OriginesPage />, { path: '/origines', handlers });
    await userEvent.click(await screen.findByRole('tab', { name: 'Par mot' }));
    await userEvent.selectOptions(screen.getByLabelText('Opposé'), 'non');
    await waitFor(() => expect(adresse(vue).search).toMatchObject({ onglet: 'mot', oppose: 'non' }));
    vue.unmount();
    await renderScreen(<OriginesPage />, { path: '/origines', url: '/origines?onglet=mot&oppose=non&famille=nimporte', handlers });
    expect(await screen.findByRole('tab', { name: 'Par mot' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByLabelText('Opposé')).toHaveValue('non');
    expect(screen.getByLabelText('Famille')).toHaveValue('');
  });
});

describe('10, 24, 26, 27, 28, 35, 42 — segments', () => {
  const membres = [{ id: 1, added_at: '2027-01-01', company_id: 42, denomination: 'Garage Fictif', department_code: '38', size_category: null, sector_main: null, contact_id: null, first_name: null, last_name: null, email: null }];
  const fiche = (plus: HttpHandler[] = [], url = '/audiences/5') => renderScreen(<AudienceDetailPage />, {
    path: '/audiences/$audienceId', url, landingRoutes: ['/audiences', '/companies/$companyId', '/envoi/campagnes/nouvelle'],
    handlers: [...plus, getJson('/audiences/5', { data: AUDIENCE }), getJson('/audiences/5/members', { data: membres }), getJson('/audiences/5/destinataires', { data: { organisations: 27, organisations_avec_destinataire: 20, organisations_sans_destinataire: 7, destinataires: 33, exclues: {}, exclues_total: 0, lignes: [] } })],
  });

  it('10 : Envoi ouvert, l’onglet mène à une campagne sur ce segment', async () => {
    await fiche([getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), moi('companies.view', 'companies.update', 'workspaces.manage')], '/audiences/5?onglet=campaign');
    expect(await screen.findByRole('link', { name: 'Lancer une campagne' })).toHaveAttribute('href', '/envoi/campagnes/nouvelle?audience=5');
    expect(screen.queryByText(/Bientôt/)).toBeNull();
  });

  it('10 : sans Envoi, pas d’onglet qui promet', async () => {
    await fiche();
    await screen.findByRole('tab', { name: 'Critères' });
    expect(screen.queryByRole('tab', { name: 'Préparation campagne' })).toBeNull();
  });

  it('24 : l’onglet est dans l’adresse et revient avec elle', async () => {
    const vue = await fiche();
    await userEvent.click(await screen.findByRole('tab', { name: 'Critères' }));
    await waitFor(() => expect(adresse(vue).search).toMatchObject({ onglet: 'criteria' }));
    vue.unmount();
    await fiche([], '/audiences/5?onglet=criteria');
    expect(await screen.findByRole('tab', { name: 'Critères' })).toHaveAttribute('aria-selected', 'true');
  });

  it('26 et 27 : « 27 entreprises, 33 contacts », et chaque membre s’ouvre', async () => {
    await fiche();
    expect(await screen.findByText('27 entreprises, 33 contacts')).toBeVisible();
    expect(await screen.findByRole('link', { name: 'Garage Fictif' })).toHaveAttribute('href', '/companies/42');
  });

  it('26 et 42 : la liste dit la même chose, et « Mettre à jour » partout', async () => {
    await renderScreen(<AudiencesListPage />, { path: '/audiences', landingRoutes: ['/audiences/$audienceId', '/audiences/new'], handlers: [getJson('/audiences', { data: [AUDIENCE] })] });
    expect(await screen.findByText('27 entreprises, 33 contacts')).toBeVisible();
    expect(screen.queryByText('entreprises × segments')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Actions' }));
    expect(await screen.findAllByText('Mettre à jour')).toHaveLength(2);
    expect(screen.queryByText(/Actualiser|Rafraîchir/)).toBeNull();
  });

  it('35 : supprimer un segment passe par la fenêtre du CRM', async () => {
    const natif = vi.spyOn(window, 'confirm');
    let supprime = 0;
    await fiche([http.delete(apiUrl('/audiences/5'), () => { supprime += 1; return HttpResponse.json({ ok: true }); })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Supprimer' }));
    const fenetre = await screen.findByRole('dialog', { name: 'Supprimer ce segment ?' });
    expect(fenetre).toHaveTextContent('Segment exemple');
    expect(supprime).toBe(0);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Supprimer' }));
    await waitFor(() => expect(supprime).toBe(1));
    expect(natif).not.toHaveBeenCalled();
  });

  it('28 : le type d’abord, un seul formulaire à la fois', async () => {
    await renderScreen(<AudienceBuilderPage />, { path: '/audiences/new', landingRoutes: ['/audiences'], handlers: [getJson('/listes-manuelles', { data: [] })] });
    const types = await screen.findByRole('radiogroup', { name: 'Que voulez-vous regrouper ?' });
    expect(within(types).getByRole('radio', { name: /Des entreprises/ })).toBeChecked();
    expect(screen.getByRole('button', { name: 'Créer le segment' })).toBeVisible();
    expect(screen.queryByTestId('segment-contacts')).toBeNull();
    expect(screen.queryByTestId('segment-apporteurs')).toBeNull();
    await userEvent.click(within(types).getByRole('radio', { name: /Des commerciaux/ }));
    expect(screen.getByTestId('segment-contacts')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Créer le segment' })).toBeNull();
    await userEvent.click(within(types).getByRole('radio', { name: /Des apporteurs.*rien n’est enregistré/ }));
    expect(screen.getByTestId('segment-apporteurs')).toBeVisible();
    expect(screen.queryByTestId('segment-contacts')).toBeNull();
  });
});

describe('29, 43 — étiquettes', () => {
  const tag = (id: number, slug: string, category: string) => ({ id, slug, name: slug.toUpperCase(), color: 'slate', category, kind: 'manual', description: null, companies_count: 11 });
  it('29 : une étiquette ouvre ses fiches ; pas celles des candidats, qui n’y sont pas', async () => {
    await renderScreen(<TagsManagerPage />, { path: '/tags', landingRoutes: ['/companies'], handlers: [getJson('/tags', { data: [tag(1, 'vip', 'custom'), tag(2, 'vivier', 'candidate')], meta: { total: 2, last_page: 1 } })] });
    expect(await screen.findByRole('link', { name: /VIP/ })).toHaveAttribute('href', '/companies?tag=vip');
    expect(screen.queryByRole('link', { name: /VIVIER/ })).toBeNull();
  });

  it('43 : les couleurs ont un nom français', async () => {
    await renderScreen(<TagsManagerPage />, { path: '/tags', handlers: [moi('companies.view', 'companies.update'), getJson('/tags', { data: [], meta: { total: 0 } })] });
    await userEvent.click((await screen.findAllByRole('button', { name: 'Nouvelle étiquette' }))[0]!);
    expect((await screen.findAllByRole('radio')).map((r) => r.closest('label')?.textContent)).toEqual(['Gris', 'Bleu', 'Violet', 'Vert', 'Orange', 'Rouge', 'Indigo']);
  });
});

describe('32 — secteurs', () => {
  it('désactiver se confirme, et chaque geste dit qu’il est fait', async () => {
    const corps: unknown[] = [];
    await renderScreen(<><Toaster /><SecteursPage /></>, { path: '/reglages/secteurs', handlers: [
      getJson('/reglages/secteurs', [{ code: 'btp', libelle: 'BTP', actif: true, version: 'v' }]),
      http.put(apiUrl('/reglages/secteurs/btp'), async ({ request }) => { corps.push(await request.json()); return HttpResponse.json({}); }),
      http.post(apiUrl('/reglages/secteurs'), () => HttpResponse.json({}, { status: 201 })),
    ] });
    await userEvent.click(await screen.findByRole('button', { name: 'Désactiver' }));
    const fenetre = await screen.findByRole('dialog', { name: 'Désactiver « BTP » ?' });
    expect(corps).toEqual([]);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Désactiver' }));
    expect(await screen.findByText('Secteur « BTP » désactivé')).toBeVisible();
    expect(corps).toEqual([{ actif: false }]);
    await userEvent.type(screen.getByLabelText('Nouveau secteur'), 'Nautisme');
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    expect(await screen.findByText('Secteur « Nautisme » ajouté')).toBeVisible();
  });
});

describe('35, 43 — doublons et listes', () => {
  it('35 : la fenêtre de fusion distingue deux fiches au même nom', async () => {
    const f = (id: number, siren: string | null, source: string) => ({ id, denomination: 'Imprimerie Exemple', siren, identifiant: null, code_postal: '38000', ville: 'Grenoble', site: null, source, nb_contacts: 1, protegee: false });
    let fusions = 0;
    await renderScreen(<DoublonsPage />, { path: '/doublons', landingRoutes: ['/companies/$companyId'], handlers: [
      getJson('/doublons', { data: [{ id: 9, motif: 'nom_cp', motif_libelle: 'Même nom, même code postal', score: 0.8, fusion_auto: false, garde: f(1, '111111111', 'insee'), absorbee: f(2, null, 'salon') }], meta: { total: 1, page: 1, per_page: 50, par_motif: {}, adresses_partagees: {}, motifs: {} } }),
      http.post(apiUrl('/doublons/9/fusionner'), () => { fusions += 1; return HttpResponse.json({ fusion_id: 3 }); }),
    ] });
    await userEvent.click(await screen.findByRole('button', { name: 'Fusionner' }));
    const fenetre = await screen.findByRole('dialog', { name: 'Fusionner ces deux fiches ?' });
    expect(fenetre).toHaveTextContent('SIREN 111111111');
    expect(fenetre).toHaveTextContent(/Sans SIREN.*source salon/);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Annuler' }));
    expect(fusions).toBe(0);
  });

  it('35 et 43 : une liste se met à la corbeille par la fenêtre du CRM, et parle français', async () => {
    let jetee = 0;
    await renderScreen(<ListeManuelleDetailPage />, { path: '/listes/$listeId', url: '/listes/7', landingRoutes: ['/listes', '/companies'], handlers: [
      moi('companies.view', 'companies.update', 'companies.delete'),
      getJson('/listes-manuelles/7', { data: { id: 7, nom: 'Salon', description: null, organisations: 1, personnes: 2 } }),
      getJson('/listes-manuelles/7/membres', { data: [], meta: { total: 0 } }),
      http.delete(apiUrl('/listes-manuelles/7'), () => { jetee += 1; return HttpResponse.json({ ok: true }); }),
    ] });
    expect(await screen.findByText('1 entreprise · 2 personnes')).toBeVisible();
    expect(document.body.textContent).not.toMatch(/JSONL|company_id|contact_id|\(s\)/);
    await userEvent.click(screen.getByRole('button', { name: 'Corbeille' }));
    const fenetre = await screen.findByRole('dialog', { name: 'Mettre cette liste à la corbeille ?' });
    expect(jetee).toBe(0);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Mettre à la corbeille' }));
    await waitFor(() => expect(jetee).toBe(1));
  });
});
