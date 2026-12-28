/** Recette, suites 3 : boutons selon les droits, opposition en cours d'envoi, fichiers UTF-16, liens « retour ». Données FICTIVES (dépôt public). */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { GlobalSearch } from '@/components/ui';
import { ApporteurFichePage } from '@/features/apporteurs/ApporteurFichePage';
import { ApporteursSegmentCarte } from '@/features/audiences/apporteurs/ApporteursSegmentCarte';
import { CollectesListePage } from '@/features/collectes/CollectesListePage';
import { EnvoisRecusCard } from '@/features/companies/components/EnvoisRecusCard';
import { lireTexte } from '@/features/contacts/import/lireFichier';
import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { retenirListe } from '@/hooks/useEtatListe';
import { renderScreen } from '../helpers/renderScreen';
import { repondreDansLaFenetre } from '../helpers/questions';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

vi.mock('@/features/socle/produits/useProduits', async (importOriginal) => ({ ...(await importOriginal<object>()), useProduitsVisibles: () => ({ crm: true, envoi: true }) }));

beforeEach(() => { window.sessionStorage.clear(); });
afterEach(() => { notes.success.mockReset(); notes.error.mockReset(); });

const moi = (role: string, ...permissions: string[]) => getJson('/auth/me', { roles: [role], permissions: ['companies.view', ...permissions] });
const OWNER = moi('owner', 'companies.update', 'data.export', 'scraping.run', 'users.manage', 'workspaces.manage');
const ADMIN = moi('admin', 'companies.update', 'data.export', 'scraping.run', 'users.manage');
const ILLISIBLES = http.get(apiUrl('/auth/me'), () => new HttpResponse(null, { status: 500 }));
const EN_CHARGEMENT = http.get(apiUrl('/auth/me'), () => new Promise<never>(() => undefined));
const REGISTRE = getJson('/envoi/opposition', { data: [], meta: { page: 1, par_page: 50, total: 0, pages: 0 }, resume: { total: 0, ce_mois: 0, ce_mois_par_lien: 0, domaines_entiers: 0, organisations: 0 } });

/** Droits connus et insuffisants : masqué. Tous les autres cas : visible, le serveur tranche. */
const COMPTES = [['propriétaire', OWNER, true], ['administrateur', ADMIN, false], ['droits illisibles', ILLISIBLES, true], ['droits en chargement', EN_CHARGEMENT, true]] as const;

describe.each(COMPTES)('gestes réservés, %s', (_nom, compte, visible) => {
  const attendre = async (lire: () => HTMLElement | null) => { await waitFor(() => { if (visible) expect(lire()).toBeInTheDocument(); else expect(lire()).toBeNull(); }); };

  it('désinscriptions : ajouter au registre, exporter le registre', async () => {
    await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [compte, REGISTRE] });
    expect(await screen.findByRole('link', { name: 'Adresses écartées' })).toBeInTheDocument();
    await attendre(() => screen.queryByRole('button', { name: 'Ajouter au registre' }));
    await attendre(() => screen.queryByRole('button', { name: /Exporter le registre/ }));
  });

  it('fiche entreprise et segment d’apporteurs : liens vers une nouvelle campagne', async () => {
    await renderScreen(<><EnvoisRecusCard companyId={1} envois={[]} /><ApporteursSegmentCarte /></>, { path: '/companies', handlers: [compte], landingRoutes: ['/envoi/campagnes/nouvelle', '/envoi/sante/chercher'] });
    await attendre(() => screen.queryByRole('link', { name: 'Ajouter à une campagne' }));
    await attendre(() => screen.queryByRole('link', { name: 'la nouvelle campagne' }));
    expect(screen.getByRole('link', { name: 'Chercher un envoi' })).toBeInTheDocument();
    expect(screen.getByText(/Ce segment n’est pas enregistré/)).toBeInTheDocument();
  });

  it('Ctrl K : créer une campagne, en lancer une vers une étiquette', async () => {
    await renderScreen(<GlobalSearch />, { path: '/companies', handlers: [compte, getJson('/search', { companies: [], contacts: [], tags: [] })] });
    await userEvent.click(await screen.findByRole('button', { name: 'Recherche globale' }));
    await userEvent.type(await screen.findByPlaceholderText(/Chercher une page/), 'campagne');
    expect(await screen.findByText('Voir les campagnes en cours')).toBeInTheDocument();
    await attendre(() => screen.queryByText('Créer une campagne'));
    await attendre(() => screen.queryByText('Lancer une campagne vers une étiquette'));
  });

  it('aucune campagne : l’écran ne renvoie pas à un bouton absent', async () => {
    await renderScreen(<CampagnesPage />, { path: '/envoi/campagnes', handlers: [compte, getJson('/envoi/campagnes', { data: [], meta: { page: 1, par_page: 200, total: 0, pages: 1 }, par_statut: {}, maintenant: '2026-12-24T09:00:00Z' })] });
    expect(await screen.findByText('Aucune campagne pour l’instant')).toBeInTheDocument();
    await attendre(() => screen.queryByText(/Créez la première/));
  });
});

describe('inscrire une opposition', () => {
  const ouvrir = async (inscrire: () => Promise<Response>, apercu: object = { fiches: 1, partage: false, entreprise: false, autres_numeros: 0, autres_partages: 0 }) => {
    await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [OWNER, REGISTRE, http.post(apiUrl('/envoi/opposition/apercu-numero'), () => HttpResponse.json(apercu)), http.post(apiUrl('/envoi/opposition'), inscrire)] });
    await userEvent.click(await screen.findByRole('button', { name: 'Ajouter au registre' }));
    return within(await screen.findByRole('dialog'));
  };

  it('partie : champs et « Annuler » bloqués, Échap sans effet ; un échec se dit et garde la saisie', async () => {
    let repondre = (_r: Response) => {};
    const fenetre = await ouvrir(() => new Promise<Response>((r) => { repondre = r; }));
    await userEvent.type(fenetre.getByLabelText(/Adresse ou domaine/), 'refus@fictive.example.test');
    await userEvent.click(fenetre.getByRole('button', { name: 'Inscrire' }));
    await waitFor(() => expect(fenetre.getByLabelText(/Adresse ou domaine/)).toBeDisabled());
    for (const nom of ['Portée', 'Motif']) expect(fenetre.getByLabelText(nom)).toBeDisabled();
    expect(fenetre.getByRole('button', { name: 'Annuler' })).toBeDisabled();
    await userEvent.keyboard('{Escape}');
    expect(screen.getByRole('dialog')).toBeInTheDocument();
    act(() => { repondre(HttpResponse.json({ message: 'Server Error' }, { status: 500 })); });
    expect(await fenetre.findByRole('alert')).toHaveTextContent('L’inscription a échoué');
    expect(fenetre.getByLabelText(/Adresse ou domaine/)).toHaveValue('refus@fictive.example.test');
    expect(fenetre.getByLabelText(/Adresse ou domaine/)).toBeEnabled();
    expect(fenetre.getByRole('button', { name: 'Inscrire' })).toBeEnabled();
  });

  it('« Annuler » avant l’envoi vide la saisie : rien ne reste à la réouverture', async () => {
    const fenetre = await ouvrir(() => Promise.resolve(HttpResponse.json({})));
    await userEvent.type(fenetre.getByLabelText(/Adresse ou domaine/), 'refus@fictive.example.test');
    await userEvent.type(fenetre.getByLabelText('Motif'), 'Appel');
    await userEvent.click(fenetre.getByRole('button', { name: 'Annuler' }));
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter au registre' }));
    expect(await screen.findByLabelText(/Adresse ou domaine à inscrire/)).toHaveValue('');
    expect(screen.getByLabelText('Motif')).toHaveValue('');
  });

  it.each([
    [{ autres_numeros: 1, autres_partages: 1 }, '1 autre numéro de cette personne sera aussi fermé aux appels et aux SMS. Il est partagé avec d’autres personnes ou une entreprise (un standard, par exemple).'],
    [{ autres_numeros: 3, autres_partages: 1 }, '3 autres numéros de cette personne seront aussi fermés aux appels et aux SMS, dont 1 partagé avec d’autres personnes ou une entreprise (un standard, par exemple).'],
    [{ autres_numeros: 2, autres_partages: 0 }, '2 autres numéros de cette personne seront aussi fermés aux appels et aux SMS.'],
  ])('numéros fermés en plus %j : annoncés avant d’enregistrer', async (autres, phrase) => {
    const inscrire = vi.fn(() => Promise.resolve(HttpResponse.json({})));
    const fenetre = await ouvrir(inscrire, { fiches: 1, partage: false, entreprise: false, ...autres });
    await userEvent.selectOptions(fenetre.getByLabelText('Portée'), 'telephone');
    await userEvent.type(fenetre.getByLabelText('Numéro à inscrire'), '01 99 00 00 70');
    await userEvent.click(fenetre.getByRole('button', { name: 'Inscrire' }));
    expect((await fenetre.findByRole('alert')).textContent).toBe(phrase);
    expect(inscrire).not.toHaveBeenCalled();
  });
});

describe('import de contacts : encodage du fichier', () => {
  const TEXTE = 'Prénom\tNom\nZoé\tLefèvre';
  const utf16 = (grandBoutiste: boolean) => {
    const vue = new DataView(new ArrayBuffer(2 * TEXTE.length + 2));
    [...`\uFEFF${TEXTE}`].forEach((c, i) => { vue.setUint16(2 * i, c.charCodeAt(0), !grandBoutiste); });
    return new Uint8Array(vue.buffer);
  };
  it.each([['FF FE', false], ['FE FF', true]])('UTF-16, marque %s (« Texte Unicode » d’Excel) : accents et colonnes justes', async (_marque, grandBoutiste) => {
    expect(await lireTexte(new File([utf16(grandBoutiste)], 'excel.txt'))).toBe(TEXTE);
  });

  it('marque UTF-8 : un octet abîmé ne fait pas relire tout le fichier en Windows-1252', async () => {
    const octets = new TextEncoder().encode(`\uFEFF${TEXTE}`);
    expect(await lireTexte(new File([octets, new Uint8Array([0xff])], 'abime.csv'))).toBe(`${TEXTE}\uFFFD`);
  });
});

it('collectes : date prévue affichée ; un double clic sur « Reprendre » n’envoie qu’une demande', async () => {
  const base = { type: 'run', archived_at: null, can_pause: false, can_cancel: false, sources: [], zones: [], progress: null };
  let demandes = 0;
  await renderScreen(<CollectesListePage />, {
    path: '/collectes', landingRoutes: ['/collectes/$campaignId'],
    handlers: [OWNER, getJson('/collectes', { data: [{ ...base, id: 1, name: 'ZZ prévue', status: 'scheduled', scheduled_at: '2026-12-28T09:00:00Z', can_resume: false }, { ...base, id: 2, name: 'ZZ en pause', status: 'paused', can_resume: true }] }),
      getJson('/collectes/2', { ...base, id: 2, max_companies: 10 }), http.post(apiUrl('/collectes/2/resume'), async () => { demandes += 1; await new Promise((r) => setTimeout(r, 100)); return HttpResponse.json({}); })],
  });
  expect(await screen.findByText(/prévue le 28\/12\/2026/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Reprendre' }));
  await userEvent.dblClick(await screen.findByRole('button', { name: 'Reprendre la collecte' }));
  await waitFor(() => expect(notes.success).toHaveBeenCalled());
  expect(demandes).toBe(1);
  expect(notes.error).not.toHaveBeenCalled();
});

it('liste manuelle : vider une page du milieu montre la suite, sans revenir à la page 1', async () => {
  let total = 101;
  const { router } = await renderScreen(<ListeManuelleDetailPage />, {
    path: '/listes/$listeId', url: '/listes/7?page=2', landingRoutes: ['/companies', '/companies/$companyId'],
    handlers: [OWNER, getJson('/listes-manuelles/7', { data: { id: 7, nom: 'ZZ', description: null, organisations: 101, personnes: 0 } }),
      http.get(apiUrl('/listes-manuelles/7/membres'), ({ request }) => {
        const n = Number(new URL(request.url).searchParams.get('page')) + (total === 101 ? 0 : 1);
        return HttpResponse.json({ data: [{ id: n, type: 'organisation', origine: 'coche', ajoute_le: '2026-12-01', company_id: n, contact_id: null, organisation_id: n, denomination: `ZZ LOT ${n}`, email_generic: null, role: null }], meta: { total } });
      }),
      http.post(apiUrl('/listes-manuelles/7/membres/retirer'), () => { total = 51; return HttpResponse.json({ data: { retires: 50, absents: 0 } }); })],
  });
  await userEvent.click(await screen.findByLabelText('Cocher ZZ LOT 2'));
  await userEvent.click(screen.getByRole('button', { name: 'Retirer de la liste' }));
  await repondreDansLaFenetre('Retirer');
  expect(await screen.findByText('ZZ LOT 3')).toBeInTheDocument();
  expect(router.state.location.search).toEqual({ page: 2 });
});

describe('lien « retour » d’une fiche rechargée', () => {
  /** Recharger la page : la mémoire du module est perdue, l'onglet garde la sienne. */
  const recharger = async () => { vi.resetModules(); return import('@/hooks/useEtatListe'); };

  it('la page et les filtres de la liste sont retrouvés', async () => {
    retenirListe('/media', { page: 3, media_type: 'radio' });
    expect((await recharger()).rechercheDeLaListe('/media')).toEqual({ page: 3, media_type: 'radio' });
  });

  it('une mémoire abîmée ramène à la première page', async () => {
    retenirListe('/media', { page: 3 });
    for (const abime of ['[1]', 'null', '{', '"x"']) {
      for (const cle of Object.keys(window.sessionStorage)) window.sessionStorage.setItem(cle, abime);
      expect((await recharger()).rechercheDeLaListe('/media')).toEqual({});
    }
  });

  it('fiche apporteur : le lien porte la page', async () => {
    retenirListe('/apporteurs', { page: 2 });
    await renderScreen(<ApporteurFichePage />, { path: '/apporteurs/$apporteurId', url: '/apporteurs/a1', landingRoutes: ['/apporteurs'], handlers: [OWNER, getJson('/crm/reseau-apporteurs/a1', { data: { id: 'a1', reference_externe: 'zz', type: 'societe', statut: 'actif' } })] });
    expect(await screen.findByRole('link', { name: /Tous les apporteurs/ })).toHaveAttribute('href', '/apporteurs?page=2');
  });
});
