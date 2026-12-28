/** Défauts vus à l'écran pendant la recette V1-V2 du 26/12 (n1 à n12, m9, D2, D5). Données et domaines INVENTÉS. */
import { describe, expect, it } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ArbitragePage } from '@/features/crm-console/ArbitragePage';
import { MagicLinkPage } from '@/features/auth/MagicLinkPage';
import { PasswordResetPage } from '@/features/auth/PasswordResetPage';
import { PassagesPage } from '@/features/collecte/PassagesPage';
import { etatDuPassage } from '@/features/collecte/motifs';
import { bilanAnalyse } from '@/features/collecte/sites/analyse';
import { libelleChemin } from '@/features/collecte/sites/motsRecette';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { SitesListePage } from '@/features/collecte/sites/SitesListePage';
import { LIBELLE_ISSUE, formaterMicro } from '@/features/collecte/sites/types';
import { DossierRemis, lienRemis } from '@/features/rgpd/DossierRemis';
import { EnvoisPressePage } from '@/features/media/EnvoisPressePage';
import { EvenementsPage } from '@/features/evenements/EvenementsPage';
import { FederationsPage } from '@/features/federations/FederationsPage';
import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const ID = '11111111-1111-4111-8111-111111111111';
const REC = '22222222-2222-4222-8222-222222222222';
const TOUT = ['companies.view', 'companies.update', 'scraping.config', 'scraping.run', 'scraping.assist', 'users.manage'];
const moi = (permissions = TOUT, roles = ['owner']) => getJson('/auth/me', { user: { id: 'moi' }, permissions, roles });
const reglages = (o = {}) => ({
  id: ID, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'actif', clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000,
  delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00', jours: [1, 2, 3, 4, 5], reel_ouvert: true, essai_refus: null, analyse_refus: null, claude_refus: null, activation_refus: null, ...o,
});
const passage = (o = {}) => ({ id: 'p1', systeme: 'sites', recette_version: 1, mode: 'reel', moteur: 'http', declencheur: 'ecran', debut_le: new Date().toISOString(), fin_le: null, issue: 'en_cours', compteurs: null, motif_arret: null, ...o });
/** Deux clics avant que le bouton ait le temps de se griser. */
const deuxClics = (b: HTMLElement) => act(() => { b.click(); b.click(); });
const attendre = (ms = 60) => act(() => new Promise((r) => setTimeout(r, ms)));

describe('n1 — « Analyser » et « Créer avec Claude » suivent le serveur', () => {
  async function ajouter(site: object, permissions = TOUT) {
    const appels: string[] = [];
    await renderScreen(<SitesListePage />, {
      path: '/collecte/sites',
      handlers: [
        moi(permissions), getJson('/collecte/sites', { data: [], page: 1, limite: 25, total: 0 }),
        getJson(`/collecte/sites/${ID}`, { data: reglages(site) }),
        http.post(apiUrl('/collecte/sites'), () => HttpResponse.json({ data: reglages(site) }, { status: 201 })),
        http.post(apiUrl(`/collecte/sites/${ID}/analyse`), () => {
          appels.push('analyse');
          return HttpResponse.json({ data: { robots: { statut: 'lu', interdit_racine: false }, sitemaps: [], liens: { tel: 2, mailto: 1, pages: 4 }, arret: null, brouillon: {}, erreurs: [] } });
        }),
        http.post(apiUrl(`/collecte/sites/${ID}/recette-assistee`), () => { appels.push('claude'); return HttpResponse.json({ data: { version: 1 } }, { status: 201 }); }),
      ],
    });
    const u = userEvent.setup();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Ajouter un site' })).toBeEnabled());
    await u.click(screen.getByRole('button', { name: 'Ajouter un site' }));
    const d = within(await screen.findByRole('dialog'));
    await u.type(d.getByLabelText('Nom de domaine'), 'exemple.test');
    await u.click(d.getByRole('button', { name: 'Ajouter le site' }));
    const analyser = await d.findByRole('button', { name: 'Analyser le site' });
    return { u, d, appels, analyser, claude: d.getByRole('button', { name: 'Créer avec Claude' }) };
  }

  it('permis : l’analyse part une fois au double clic et dit ce qu’elle a trouvé ; Claude part avec une adresse', async () => {
    const { u, d, appels, analyser, claude } = await ajouter({});
    expect(analyser).toBeEnabled();
    deuxClics(analyser);
    expect(await d.findByText(/Analyse terminée : 4 pages lues, 2 liens de téléphone et 1 lien d’e-mail trouvés/)).toBeInTheDocument();
    expect(claude).toBeDisabled();
    expect(claude).toHaveAccessibleDescription(/adresse d’une page d’exemple/);
    await u.type(d.getByLabelText(/page d’exemple/), 'https://exemple.test/fiche/1');
    expect(claude).toBeEnabled();
    deuxClics(claude);
    expect(await d.findByText(/Claude a écrit la version 1/)).toBeInTheDocument();
    expect(appels).toEqual(['analyse', 'claude']);
  });

  it('refusé : la raison du serveur est écrite à côté, sans nom technique, et rien ne part', async () => {
    const { u, d, appels, analyser, claude } = await ajouter({ analyse_refus: 'site archivé', claude_refus: 'la création avec Claude est éteinte (COLLECTE_RECETTES_CLAUDE_ENABLED)' });
    await u.type(d.getByLabelText(/page d’exemple/), 'https://exemple.test/fiche/1');
    expect(analyser).toBeDisabled();
    expect(analyser).toHaveAccessibleDescription('Analyse impossible : site archivé.');
    expect(claude).toBeDisabled();
    expect(claude).toHaveAccessibleDescription('« Créer avec Claude » est fermé : la création avec Claude est éteinte.');
    expect(screen.getByRole('dialog').textContent).not.toMatch(/COLLECTE_|PR #/);
    expect(appels).toEqual([]);
  });

  it('serveur qui ne dit rien : fermé, jamais supposé ouvert', async () => {
    const { analyser, claude } = await ajouter({ analyse_refus: undefined, claude_refus: undefined });
    expect(analyser).toBeDisabled();
    expect(claude).toBeDisabled();
  });

  it('droits : Claude suit le droit de dépense, pas celui de réglage', async () => {
    const { u, d, analyser, claude } = await ajouter({}, ['companies.view', 'scraping.config']);
    await u.type(d.getByLabelText(/page d’exemple/), 'https://exemple.test/fiche/1');
    expect(analyser).toBeDisabled();
    expect(analyser).toHaveAccessibleDescription(/Votre rôle ne permet pas de lancer une lecture/);
    expect(claude).toHaveAccessibleDescription(/Votre rôle ne permet pas d’utiliser Claude/);
  });
});

describe('n1 — l’analyse ne dit pas « terminée » quand rien n’a été lu', () => {
  it.each([
    [{ robots: { statut: 'lu', interdit_racine: true }, liens: { tel: 0, mailto: 0, pages: 0 }, arret: null }, /Le fichier robots.txt de ce site interdit la lecture/],
    [{ robots: { statut: 'absent' }, liens: { tel: 0, mailto: 0, pages: 0 }, arret: 'plafond_jour' }, /Analyse arrêtée : le plafond de lectures du jour est atteint/],
    [{ robots: { statut: 'illisible' }, liens: { tel: 0, mailto: 0, pages: 0 }, arret: null }, /Le site n’a donné aucune page/],
  ])('%o', (rapport, attendu) => {
    expect(bilanAnalyse(rapport)).toMatch(attendu);
    expect(bilanAnalyse(rapport)).not.toMatch(/terminée/);
  });
});

describe('n2, n3, n4 — passages', () => {
  const monter = (lignes: () => unknown[], extra: Parameters<typeof renderScreen>[1] extends infer O ? NonNullable<O> extends { handlers?: infer H } ? NonNullable<H> : never : never = []) =>
    renderScreen(<PassagesPage siteId={ID} reelOuvert />, { path: '/collecte/sites/x', handlers: [moi(), http.get(apiUrl(`/collecte/sites/${ID}/passages`), () => HttpResponse.json({ data: lignes() })), ...extra] });

  it('un passage fini se montre fini sans recharger, puis la liste n’est plus relue', async () => {
    let lectures = 0;
    await monter(() => { lectures += 1; return [passage(lectures > 1 ? { issue: 'reussi' } : {})]; });
    expect(await screen.findByText('En cours')).toBeInTheDocument();
    expect(await screen.findByText('Réussi', undefined, { timeout: 6500 })).toBeInTheDocument();
    const apres = lectures;
    await attendre(4000);
    expect(lectures).toBe(apres);
  }, 15_000);

  it('double clic sur « Arrêter » : une seule demande', async () => {
    let demandes = 0;
    await monter(() => [passage(demandes > 0 ? { issue: 'arrete_manuel', motif_arret: 'arret_demande' } : {})], [
      http.post(apiUrl('/collecte/passages/p1/arret'), () => { demandes += 1; return HttpResponse.json({ data: { id: 'p1' } }); }),
    ]);
    deuxClics(await screen.findByRole('button', { name: /^Arrêter/ }));
    expect(await screen.findByText(/Passage arrêté\. La page en cours se termine, puis le site n’est plus lu\. Les fiches déjà lues sont gardées\./)).toBeInTheDocument();
    expect(demandes).toBe(1);
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('déjà fait ailleurs : montré comme fait ; un vrai refus reste une erreur', async () => {
    let deja = true;
    await monter(() => [passage()], [
      http.post(apiUrl('/collecte/passages/p1/arret'), () => HttpResponse.json({ message: 'Action refusée.', motif: 'ce passage est déjà terminé', deja }, { status: 409 })),
    ]);
    const u = userEvent.setup();
    await u.click(await screen.findByRole('button', { name: /^Arrêter/ }));
    expect(await screen.findByText(/Passage arrêté/)).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    deja = false;
    await waitFor(() => expect(screen.getByRole('button', { name: /^Arrêter/ })).toBeEnabled());
    await u.click(screen.getByRole('button', { name: /^Arrêter/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Action refusée : ce passage est déjà terminé.');
  });

  it('n5 — la cause d’un échec est dite simplement', () => {
    expect(etatDuPassage(LIBELLE_ISSUE, 'echec', 'site_en_panne')).toBe('Échec (le site ne répond pas ou renvoie une erreur)');
    expect(etatDuPassage(LIBELLE_ISSUE, 'echec', 'robots_interdit')).toBe('Échec (le fichier robots.txt du site interdit la lecture)');
    expect(etatDuPassage(LIBELLE_ISSUE, 'echec', 'aucune_fiche')).toBe('Échec (aucune fiche reconnue : le site a peut-être changé de présentation)');
  });
});

describe('n8 — double clic sans fausse erreur', () => {
  it('« Rattacher » et « Écarter » : une seule demande, même avant la relecture de la liste', async () => {
    const recus: string[] = [];
    const ligne = (id: number) => ({ activity_id: id, kind: 'form', title: `Demande ${id}`, occurred_at: null, external_ref: null, person_key: null, pending_match: { denomination: 'Exemple SAS', first_name: 'A', last_name: 'B', email: null, postcode: null, city: null } });
    await renderScreen(<ArbitragePage />, {
      path: '/console/arbitrage',
      consoleFeatures: 'open',
      handlers: [
        moi(),
        http.get(apiUrl('/crm/arbitrage'), () => HttpResponse.json({ data: [ligne(1), ligne(2)], meta: { total: 2 } })),
        getJson('/crm/entreprises/choix', { data: [{ id: 7, denomination: 'EXEMPLE SAS', siren: null, siret: null, code_postal: null, ville: null }], indice: null }),
        http.post(apiUrl('/crm/arbitrage/:id/:geste'), ({ params }) => { recus.push(`${String(params['id'])}:${String(params['geste'])}`); return HttpResponse.json({ contact_created: true, dismissed: true }); }),
      ],
    });
    const u = userEvent.setup();
    const champs = await screen.findAllByRole('combobox');
    await u.click(champs[0]!);
    await u.click(await screen.findByRole('option', { name: /EXEMPLE SAS/ }));
    const rattacher = screen.getAllByRole('button', { name: 'Rattacher' })[0]!;
    deuxClics(rattacher);
    await waitFor(() => expect(recus).toEqual(['1:attach']));
    await waitFor(() => expect(rattacher).toBeEnabled()); // la liste d'essai montre encore la ligne : un clic tardif ne repart pas
    await u.click(rattacher);
    await attendre();
    expect(recus).toEqual(['1:attach']);

    await u.type(screen.getAllByLabelText('Motif d’écartement')[1]!, 'introuvable');
    deuxClics(screen.getAllByRole('button', { name: 'Écarter' })[1]!);
    await waitFor(() => expect(recus).toEqual(['1:attach', '2:dismiss']));
  });

  it('invitation : un seul compte demandé', async () => {
    let demandes = 0;
    await renderScreen(<UsersPage />, {
      path: '/users',
      handlers: [moi(), getJson('/users', { data: [] }),
        http.post(apiUrl('/users'), () => { demandes += 1; return HttpResponse.json({ data: { id: 'u2' }, invitation_envoyee: true }, { status: 201 }); })],
    });
    const u = userEvent.setup();
    await u.click(await screen.findByRole('button', { name: 'Inviter un utilisateur' }));
    const d = within(await screen.findByRole('dialog'));
    await u.type(d.getByLabelText('Adresse e-mail'), 'personne@exemple.test');
    await u.type(d.getByLabelText('Nom'), 'Personne Exemple');
    deuxClics(d.getByRole('button', { name: 'Créer le compte' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(demandes).toBe(1);
  });
});

describe('n9 — « Réparer avec Claude »', () => {
  const etat = (o = {}) => ({ disponible: true, motif: null, a_reparer: false, depense_micro: 1_250_000, plafond_micro: 20_000_000, proposition: null, ...o });
  async function monter(reponse: () => Response, reparation: () => object = () => etat()) {
    let demandes = 0;
    await renderScreen(<SiteDetailPage />, {
      path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`,
      handlers: [
        moi(), getJson(`/collecte/sites/${ID}`, { data: reglages() }),
        getJson(`/collecte/sites/${ID}/recette`, { data: { id: REC, version: 1, etat: 'brouillon', moteur: 'http', origine: 'ecran', definition: {}, cree_le: '2027-01-01T10:00:00Z' } }),
        http.get(apiUrl(`/collecte/recettes/${REC}/reparation`), () => HttpResponse.json({ data: reparation() })),
        http.post(apiUrl(`/collecte/recettes/${REC}/reparer-avec-claude`), () => { demandes += 1; return reponse(); }),
      ],
    });
    for (const [i, nom] of ['Fiche de référence', 'Fiche actuelle 1', 'Fiche actuelle 2'].entries()) fireEvent.change(await screen.findByLabelText(nom), { target: { value: `https://exemple.test/${i}` } });
    const bouton = screen.getByRole('button', { name: 'Réparer avec Claude' });
    await waitFor(() => expect(bouton).toBeEnabled());
    return { bouton, demandes: () => demandes };
  }

  it('double clic : une seule demande ; la dépense est dite en dollars', async () => {
    const { bouton, demandes } = await monter(() => HttpResponse.json({ data: { version: 2, deja: false } }, { status: 201 }));
    expect(screen.getByText(/Dépense Claude ce mois-ci : 1,25\s\$ sur 20,00\s\$/)).toBeInTheDocument();
    deuxClics(bouton);
    expect(await screen.findByText(/Version 2 proposée/)).toBeInTheDocument();
    expect(demandes()).toBe(1);
  });

  it('réparation déjà lancée ailleurs : dit sans erreur, et sa proposition arrive sans recharger', async () => {
    let lectures = 0;
    const { bouton } = await monter(() => HttpResponse.json({ data: { version: null, deja: true } }, { status: 202 }), () => {
      lectures += 1;
      return etat(lectures > 2 ? { proposition: { version: 2, essai: 'reussi', definition: {}, champs: [] } } : {});
    });
    await userEvent.click(bouton);
    expect(await screen.findByText(/Une réparation est déjà en cours/)).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(await screen.findByText(/Proposition en version 2/, undefined, { timeout: 8000 })).toBeInTheDocument();
  }, 15_000);

  it('petites dépenses : jamais « 0,00 » quand il y a une dépense', () => {
    expect(formaterMicro(0)).toMatch(/^0,00\s\$$/);
    expect(formaterMicro(900)).toMatch(/^moins de 0,01\s\$$/);
  });
});

describe('n6 — dossier vide', () => {
  it('dit qu’aucune donnée n’a été trouvée ; un dossier rempli reste « prêt »', async () => {
    const rendu = { token: 'v1.jeton', expires_at: '2027-01-02T10:00:00Z', a_verifier: { fiches: 0, elements: 0 } };
    const vue = await renderScreen(<DossierRemis remis={lienRemis('personne@exemple.test', { ...rendu, vide: true })} onClose={() => {}} />, { path: '/rgpd/requests' });
    const d = within(await screen.findByRole('dialog', { name: 'Aucune donnée trouvée' }));
    expect(d.getByText(/ne connaît rien de cette adresse/)).toBeInTheDocument();
    expect(d.getByLabelText('Lien du dossier')).toBeInTheDocument();
    vue.unmount();
    await renderScreen(<DossierRemis remis={lienRemis('personne@exemple.test', { ...rendu, vide: false })} onClose={() => {}} />, { path: '/rgpd/requests' });
    expect(await screen.findByRole('dialog', { name: 'Le dossier est prêt' })).toBeInTheDocument();
  });
});

describe('n10 — « Lien envoyé » seulement si le serveur envoie', () => {
  const ecrans = [
    ['lien de connexion', <MagicLinkPage key="m" />, '/magic-link', '/auth/magic-link', 'Envoyer le lien'],
    ['mot de passe oublié', <PasswordResetPage key="p" />, '/password-reset', '/auth/password/forgot', /Envoyer|Recevoir/],
  ] as const;
  it.each(ecrans)('%s', async (_nom, element, path, route, bouton) => {
    for (const actifs of [false, true]) {
      const vue = await renderScreen(element, { path, outsideLayout: true, handlers: [http.post(apiUrl(route), () => HttpResponse.json({ sent: true, courriels_actifs: actifs }))] });
      const u = userEvent.setup();
      await u.type(await screen.findByRole('textbox'), 'personne@exemple.test');
      await u.click(screen.getByRole('button', { name: bouton }));
      if (actifs) expect(await screen.findByText(/Si un compte existe pour/)).toHaveTextContent('personne@exemple.test');
      else expect(await screen.findByText(/n’envoie aucun courriel pour l’instant/)).toBeInTheDocument();
      expect(document.body.textContent).not.toMatch(/Lien envoyé|a été envoyé|Email envoyé/);
      vue.unmount();
    }
  });
});

describe('n11 — jours de lecture', () => {
  it('se voient et se changent ; aucun jour : refusé à l’écran ; inchangés : pas envoyés', async () => {
    const recus: Array<Record<string, unknown>> = [];
    await renderScreen(<SiteDetailPage />, {
      path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`,
      handlers: [moi(), getJson(`/collecte/sites/${ID}/recette`, { data: null }), http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: reglages() })),
        http.put(apiUrl(`/collecte/sites/${ID}/reglages`), async ({ request }) => { recus.push((await request.json()) as Record<string, unknown>); return HttpResponse.json({ data: reglages() }); })],
    });
    const u = userEvent.setup();
    await u.click(await screen.findByRole('tab', { name: 'Réglages' }));
    const jours = within(await screen.findByRole('group', { name: 'Jours de lecture' }));
    await waitFor(() => expect(jours.getByLabelText('Samedi')).toBeEnabled());
    expect(jours.getByLabelText('Vendredi')).toBeChecked();
    expect(jours.getByLabelText('Samedi')).not.toBeChecked();
    const enregistrer = screen.getByRole('button', { name: 'Enregistrer' });
    await u.click(enregistrer);
    await waitFor(() => expect(recus).toHaveLength(1));
    expect(recus[0]).not.toHaveProperty('jours');
    await u.click(jours.getByLabelText('Samedi'));
    await u.click(jours.getByLabelText('Lundi'));
    await waitFor(() => expect(enregistrer).toBeEnabled());
    await u.click(enregistrer);
    await waitFor(() => expect(recus).toHaveLength(2));
    expect(recus[1]).toMatchObject({ jours: [2, 3, 4, 5, 6] });
    for (const j of ['Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi']) await u.click(jours.getByLabelText(j));
    expect(screen.getByText('Choisissez au moins un jour.')).toBeInTheDocument();
    expect(enregistrer).toBeDisabled();
  });
});

describe('n12, m9 — mots simples', () => {
  it('versions : la version utilisée est dite « Actuelle », jamais « brouillon », et son auteur a un nom', async () => {
    const version = (n: number, etat: string) => ({ version: n, etat, moteur: 'http', origine: 'ecran', auteur: 'Compte Exemple', cree_le: '2027-01-01T10:00:00Z', cout_claude_micro: null });
    await renderScreen(<SiteDetailPage />, {
      path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`,
      handlers: [moi(), getJson(`/collecte/sites/${ID}`, { data: reglages() }), getJson(`/collecte/recettes/${REC}/reparation`, { data: { disponible: false, motif: 'x', a_reparer: false, depense_micro: 0, plafond_micro: 0, proposition: null } }),
        getJson(`/collecte/sites/${ID}/recette`, { data: { id: REC, version: 2, etat: 'brouillon', moteur: 'http', origine: 'ecran', definition: {}, cree_le: '' } }),
        getJson(`/collecte/sites/${ID}/recettes`, { data: [version(3, 'brouillon'), version(2, 'brouillon'), version(1, 'validee')] })],
    });
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Versions' }));
    await waitFor(() => expect(screen.getAllByRole('row').slice(1).map((l) => within(l).getAllByRole('cell')[1]?.textContent)).toEqual(['Pas utilisée', 'Actuelle', 'Ancienne']));
    expect(screen.getByRole('table').textContent).not.toMatch(/brouillon|validee/);
  });

  it('erreurs de recette : le nom du champ de l’écran, jamais son chemin technique', () => {
    expect(libelleChemin('decouverte.depart')).toBe('Adresse de départ');
    expect(libelleChemin('fiche.champs.code_postal.0.css')).toBe('Champ « code postal »');
    expect(libelleChemin('decouverte.pagination.max_pages')).toBe('Pagination');
    expect(libelleChemin('quelque.chose')).toBe('Recette');
  });
});

describe('D2 — une panne se dit avec une alerte et « Réessayer »', () => {
  it.each([
    ['événements', <EvenementsPage key="e" />, '/evenements', /les événements/],
    ['fédérations', <FederationsPage key="f" />, '/federations', /les fédérations/],
    ['envois presse', <EnvoisPressePage key="p" />, '/presse/envois', /les envois/],
  ] as const)('%s', async (_nom, element, path, contexte) => {
    await renderScreen(element, { path, handlers: [moi(), http.get(apiUrl('/*'), () => HttpResponse.json({ message: 'x' }, { status: 500 }))] });
    const alerte = await screen.findByText(contexte, { selector: '[role="alert"] *' });
    expect(alerte).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Réessayer/ })).toBeInTheDocument();
  });
});
