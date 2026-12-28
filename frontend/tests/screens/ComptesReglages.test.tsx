/** Recette 4/4 du 28/12/2026 : comptes, journal, RGPD, réglages. Un essai par défaut, son numéro en tête. Données inventées. */
import { readFileSync } from 'node:fs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { libelleDeChemin, listeDeLaFiche } from '@/components/layout/AutoBreadcrumbs';
import { LIBELLES_COMPTEUR, avecTotalATraiter, normaliserCompteurs } from '@/features/a-traiter/compteurs';
import { EntreeLienMagique, EntreeMotDePasse } from '@/features/auth/EntreeConnexion';
import { TwoFactorPage } from '@/features/auth/TwoFactorPage';
import { ContactsAValiderPage } from '@/features/contacts-a-valider/ListePage';
import { JournalPage } from '@/features/crm-console/journal/JournalPage';
import { EVENEMENTS } from '@/features/dashboard/activite';
import { LlmRouterPage } from '@/features/llm/LlmRouterPage';
import { ProxyProvidersPage } from '@/features/llm/ProxyProvidersPage';
import { elementConcerne } from '@/features/observability/libelles';
import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
import { PropositionsProspectsPage } from '@/features/prospects-apporteurs/PropositionsProspectsPage';
import { AiActRegisterPage } from '@/features/rgpd/AiActRegisterPage';
import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { codesDuMot, libelleChemin, libelleEvenement } from '@/features/rgpd/libellesJournal';
import { EXPLICATION_EFFACEMENT } from '@/features/rgpd/mots';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { ComptePage } from '@/features/settings/ComptePage';
import { SettingsPage } from '@/features/settings/SettingsPage';
import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const succes = vi.hoisted(() => vi.fn());
vi.mock('sonner', () => ({ toast: { success: succes, error: vi.fn(), warning: vi.fn() } }));
afterEach(() => { vi.restoreAllMocks(); succes.mockReset(); window.sessionStorage.clear(); });

const OWNER = getJson('/auth/me', { user: { id: 'moi', name: 'Moi', email: 'moi@exemple.test' }, roles: ['owner'] });
const OPERATEUR = getJson('/auth/me', { user: { id: 'moi', name: 'Moi', email: 'moi@exemple.test' }, roles: ['operator'] });
const texte = () => document.body.textContent ?? '';
const refus = (chemin: string) => http.get(apiUrl(chemin), () => HttpResponse.json({ message: 'non' }, { status: 403 }));

describe('Utilisateurs', () => {
  const COMPTES = [{ id: 'moi', name: 'Moi', email: 'moi@exemple.test', roles: ['owner'] }, { id: 'b', name: 'Bea Fictive', email: 'bea@exemple.test', roles: ['operator'] }];

  it('1 — réinviter une adresse fermée : l’écran dit que le compte est rouvert, et la fenêtre « Fermer » l’annonce', async () => {
    await renderScreen(<UsersPage />, { path: '/users', handlers: [OWNER, getJson('/users', { data: COMPTES }), http.post(apiUrl('/users'), () => HttpResponse.json({ data: COMPTES[1], invitation_envoyee: true, rouvert: true }, { status: 201 }))] });
    await userEvent.click(await screen.findByRole('button', { name: 'Fermer le compte de Bea Fictive' }));
    expect(screen.getByRole('dialog')).toHaveTextContent(/Réinviter la même adresse plus tard n’est pas\s+toujours possible.*rôle choisi ce\s+jour-là.*nouveau mot de passe/);
    await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
    await userEvent.click(screen.getByRole('button', { name: 'Inviter un utilisateur' }));
    await userEvent.type(screen.getByRole('textbox', { name: 'Adresse e-mail' }), 'bea@exemple.test');
    await userEvent.type(screen.getByRole('textbox', { name: 'Nom' }), 'Bea');
    await userEvent.click(screen.getByRole('button', { name: 'Créer le compte' }));
    await waitFor(() => { expect(succes).toHaveBeenCalledWith('Compte rouvert — l’invitation vient de partir par e-mail'); });
  });

  it('35 — au téléphone : une carte par personne, avec son rôle et ses gestes', async () => {
    vi.spyOn(window, 'matchMedia').mockImplementation((media) => ({ matches: media.includes('max-width'), media, addEventListener: vi.fn(), removeEventListener: vi.fn() }) as unknown as MediaQueryList);
    await renderScreen(<UsersPage />, { path: '/users', handlers: [OWNER, getJson('/users', { data: COMPTES })] });
    const carte = within((await screen.findByText('bea@exemple.test')).closest('li')!);
    expect(carte.getByLabelText('Rôle de Bea Fictive')).toHaveValue('operator');
    expect(carte.getByRole('button', { name: 'Fermer le compte de Bea Fictive' })).toBeVisible();
    expect(document.querySelector('[data-tableau-defilable]')).toBeNull();
  });
});

describe('Journal des actions', () => {
  const ligne = (id: number, plus: object = {}) => ({ id, event_type: 'POST', path: 'api/v1/tags', status_code: 200, ip: null, created_at: '2026-12-28T10:00:00Z', current_hash: 'a'.repeat(64), actor: null, ...plus });
  const journal = (lignes = [ligne(1)], meta: object = { total: 176, last_page: 4 }) => {
    const vues: URLSearchParams[] = [];
    return { vues, handler: http.get(apiUrl('/audit-logs'), ({ request }) => { vues.push(new URL(request.url).searchParams); return HttpResponse.json({ data: lignes, meta }); }) };
  };

  it('2 — pages, recherche et gravité sont demandées au serveur ; le mot français part avec ses codes', async () => {
    const { vues, handler } = journal();
    const { router } = await renderScreen(<AuditLogsPage />, { path: '/audit-logs', handlers: [OWNER, handler] });
    expect(await screen.findByText('176')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
    await waitFor(() => { expect(vues.at(-1)?.get('page')).toBe('2'); });

    await userEvent.type(screen.getByLabelText('Rechercher dans le journal d\'audit'), 'etiquettes');
    await waitFor(() => { expect(vues.at(-1)?.get('q')).toBe('etiquettes'); });
    expect(vues.at(-1)?.getAll('rubriques[]')).toEqual(['tags']);
    expect(vues.at(-1)?.get('page')).toBe('1');

    await userEvent.selectOptions(screen.getByLabelText('Gravité'), 'error');
    await waitFor(() => { expect(vues.at(-1)?.get('gravite')).toBe('error'); });
    // 20 — la gravité tient dans l'adresse ; le mot cherché, jamais.
    await waitFor(() => { expect(router.state.location.href).toBe('/audit-logs?gravite=error'); });
  });

  it('17 — plus de choix « Attention » : aucune ligne n’a ce niveau', async () => {
    await renderScreen(<AuditLogsPage />, { path: '/audit-logs', handlers: [OWNER, journal().handler] });
    expect(within(await screen.findByLabelText('Gravité')).getAllByRole('option').map((o) => o.textContent)).toEqual(['Toutes', 'Info', 'Erreur', 'Critique']);
  });

  it('18 — des phrases, pas des codes ; une connexion s’appelle une connexion', async () => {
    const lignes = [
      ligne(1, { event_type: 'PROSPECT_APPORTEUR_OPPOSE', path: 'prospects-apporteurs/11111111-1111-4111-8111-111111111111' }),
      ligne(2, { event_type: 'GDPR_ERASURE', path: '/internal/gdpr/erase' }),
      ligne(3, { path: 'api/v1/auth/login' }),
      ligne(4, { event_type: 'CODE_TOUT_NEUF', path: 'artisan crm:essai' }),
    ];
    await renderScreen(<AuditLogsPage />, { path: '/audit-logs', handlers: [OWNER, journal(lignes).handler] });
    await screen.findByText('Opposition posée sur un prospect');
    const cellules = screen.getAllByRole('row').slice(1).map((r) => within(r).getAllByRole('cell').slice(1, 3).map((c) => c.textContent));
    expect(cellules).toEqual([
      ['Opposition posée sur un prospect', 'Prospects'], ['Effacement de données personnelles', 'Demandes RGPD'],
      ['Connexion', 'Connexion'], ['Autre action (CODE_TOUT_NEUF)', 'Traitement automatique'],
    ]);
  });

  it('18 — essai croisé : chaque libellé affiché donne au serveur le code qui retrouve sa ligne', () => {
    // Le même fichier est joué par `JournalActionsRechercheTest` : ce que l'écran envoie, le serveur le retrouve.
    const chemins = JSON.parse(readFileSync('../backend/tests/Fixtures/journal-chemins.json', 'utf8')) as { chemin: string; code: string | null; libelle: string }[];
    for (const { chemin, code, libelle } of chemins) {
      expect(libelleChemin(chemin), chemin).toBe(libelle);
      const codes = codesDuMot(libelle);
      if (code === null) expect(codes.hors_rubriques, chemin).toContain('tags');
      else expect(codes.rubriques, chemin).toContain(code);
    }
    for (const code of [...Object.keys(EVENEMENTS), 'PROSPECT_APPORTEUR_CORRIGE', 'fiche.texte_lu', 'audit.repere', 'POST', 'DELETE', 'CODE_TOUT_NEUF']) {
      const libelle = libelleEvenement(code);
      expect(libelle.length, code).toBeLessThanOrEqual(100); // au-delà, le champ de recherche le couperait
      expect(codesDuMot(libelle).evenements, code).toContain(code);
    }
    expect(codesDuMot(libelleEvenement('JOIGNABILITE_LOT')).etapes).toBe(1);
    expect(codesDuMot(libelleEvenement('POST', 'api/v1/auth/logout')).chemins).toEqual(['api/v1/auth/logout']);
  });

  it('24 — lecture refusée : aucun bouton, lien ni filtre au-dessus du refus', async () => {
    await renderScreen(<AuditLogsPage />, { path: '/audit-logs', consoleFeatures: 'open', landingRoutes: ['/console/journal'], handlers: [OPERATEUR, refus('/audit-logs')] });
    await screen.findByRole('alert');
    expect(screen.queryByRole('button', { name: /Vérifier que rien/ })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Journal du CRM' })).toBeNull();
    expect(screen.queryByLabelText('Gravité')).toBeNull();
  });

  it('29 — chacun des deux journaux dit à quoi il sert et mène à l’autre', async () => {
    const { unmount } = await renderScreen(<AuditLogsPage />, { path: '/audit-logs', consoleFeatures: 'open', landingRoutes: ['/console/journal'], handlers: [OWNER, journal().handler] });
    expect(await screen.findByRole('link', { name: 'Journal du CRM' })).toHaveAttribute('href', '/console/journal');
    expect(texte()).toContain('ouvrez le « Journal du CRM »');
    unmount();
    await renderScreen(<JournalPage />, { path: '/console/journal', consoleFeatures: 'open', landingRoutes: ['/audit-logs'], handlers: [OWNER, getJson('/crm/journal', { data: [], suivant: null })] });
    expect(await screen.findByRole('link', { name: 'Journal des actions' })).toHaveAttribute('href', '/audit-logs');
  });
});

describe('Demandes RGPD et registre de l’IA', () => {
  const demande = (type: string) => getJson('/rgpd/requests', { data: [{ id: 7, type, status: 'pending', subject_email: 'zz@exemple.test', requested_at: '2026-12-01T10:00:00Z' }], last_page: 1, total: 1 });
  const ouvrir = async (type: string, plus: Parameters<typeof renderScreen>[1] = {}) => {
    const vue = await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', handlers: [OWNER, demande(type)], ...plus });
    const bouton = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => { expect(bouton).toBeEnabled(); });
    await userEvent.click(bouton);
    return vue;
  };

  it('6 — rectification : la note est dite obligatoire et le bouton attend', async () => {
    await ouvrir('rectification');
    const note = screen.getByLabelText(/obligatoire/);
    const envoyer = screen.getByRole('button', { name: 'Marquer comme traitée' });
    expect(envoyer).toBeDisabled();
    await userEvent.type(note, '   ');
    expect(envoyer).toBeDisabled();
    await userEvent.type(note, 'Numéro corrigé');
    expect(envoyer).toBeEnabled();
  });

  it('6 — les autres types gardent une note facultative', async () => {
    await ouvrir('opposition');
    expect(screen.getByLabelText('Note interne (facultative)')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Marquer comme traitée' })).toBeEnabled();
  });

  it('28, 32 — « Effacement » et « demande » partout, avec la même explication que l’écran Effacements', async () => {
    await ouvrir('erasure');
    expect(screen.getByRole('dialog')).toHaveTextContent('Effacement · zz@exemple.test');
    expect(screen.getByRole('dialog')).toHaveTextContent(EXPLICATION_EFFACEMENT);
    expect(texte()).not.toMatch(/Suppression|[Rr]equête/);
  });

  it('20 — le type choisi est dans l’adresse, et un rechargement le retrouve', async () => {
    const vues: string[] = [];
    const handlers = [OWNER, http.get(apiUrl('/rgpd/requests'), ({ request }) => { vues.push(new URL(request.url).search); return HttpResponse.json({ data: [], last_page: 1, total: 0 }); })];
    const { router, unmount } = await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', handlers });
    await userEvent.click(await screen.findByText(/^Accès/));
    await waitFor(() => { expect(router.state.location.href).toBe('/rgpd/requests?type=access'); });
    unmount();
    await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', url: '/rgpd/requests?type=access', handlers });
    await waitFor(() => { expect(vues.at(-1)).toContain('type=access'); });
  });

  it('19, 30 — le registre de l’IA ne montre que ce que le serveur connaît, en français', async () => {
    await renderScreen(<AiActRegisterPage />, { path: '/rgpd/ai-act', handlers: [getJson('/ai-act/register', { data: [
      { id: 1, system_name: 'Classement des commerciaux collectés (V3-11)', purpose: 'Proposer un secteur', risk_class: 'limited', provider: 'Anthropic + Mistral (fallback)', model: 'm', impact_assessment: { human_oversight: 'systematic' }, dpia_url: 'https://exemple.test/etude' },
    ] })] });
    await userEvent.click(await screen.findByText('Classement des commerciaux collectés'));
    expect(screen.getAllByRole('columnheader').map((c) => c.textContent)).toEqual(['Cas d\'usage', 'Risque', 'Fournisseur · Modèle']);
    expect(texte()).not.toMatch(/En production|Dernière revue|Responsable|V3-11|fallback|prohibés|registres/);
    expect(screen.getByText('Toujours : une personne contrôle')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'https://exemple.test/etude' })).toHaveAttribute('href', 'https://exemple.test/etude');
  });
});

describe('Moteurs d’IA et serveurs relais', () => {
  const USAGES = getJson('/llm/use-cases', { data: [{ id: 1, slug: 'auto_tag', description: 'Auto-tagging selon rules DSL', primary_provider: 'mistral', model: 'm', fallback_chain: ['mistral', 'anthropic'], prompt_version: 1, cost_cap_eur: 5, enabled: true }] });

  it('8, 20 — fournisseurs : ni pastille « Actif » ni fausse clé ; l’onglet se recharge', async () => {
    await renderScreen(<LlmRouterPage />, { path: '/llm/router', url: '/llm/router?onglet=providers', handlers: [OWNER, USAGES] });
    const mistral = (await screen.findByText('Mistral')).closest('[class*="rounded"]')!;
    await waitFor(() => { expect(mistral).toHaveTextContent(/fournisseur1$/); });
    expect(texte()).not.toMatch(/•|Actif/);
  });

  it('30 — les usages portent un nom, pas un code', async () => {
    await renderScreen(<LlmRouterPage />, { path: '/llm/router', handlers: [OWNER, USAGES] });
    expect(await screen.findByText('Poser des étiquettes')).toBeInTheDocument();
    expect(screen.getByText('Mistral → Anthropic')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('tab', { name: 'Versions des consignes' }));
    expect(texte()).not.toMatch(/Prompt|auto_tag|DSL/);
  });

  it('9 — le texte envoyé et reçu est celui de 30 jours, et le dit', async () => {
    await renderScreen(<LlmRouterPage />, { path: '/llm/router', url: '/llm/router?onglet=usage', handlers: [OWNER, getJson('/llm/usage/summary', { summary: { total_eur: 1, tokens_in: 72000, tokens_out: 1, by_provider: {}, by_use_case: {} } })] });
    expect(await screen.findByText('Texte envoyé (30 jours)')).toBeInTheDocument();
    expect(screen.getByText('Texte reçu (30 jours)')).toBeInTheDocument();
    expect(texte()).not.toContain('24 h');
  });

  it('4, 30 — relais : plus de bouton « Tester », et des mots français', async () => {
    await renderScreen(<ProxyProvidersPage />, { path: '/llm/proxy-providers', handlers: [OWNER, getJson('/proxy-providers', { data: [{ id: 1, slug: 'relais-un', type: 'residential', zone: 'eu', enabled: true, weight: 1, endpoints_count: 2, last_health_status: 'healthy' }] })] });
    const l = within((await screen.findByText('relais-un')).closest('[role="row"]') as HTMLElement);
    expect(l.getAllByRole('cell').map((c) => c.textContent)).toEqual(['relais-un', 'Actif', 'Résidentiel', 'Europe', '2', 'En marche', '1']);
    expect(screen.queryByRole('button', { name: 'Tester' })).toBeNull();
  });
});

describe('Paramètres et Mon compte', () => {
  const ESPACE = getJson('/workspace', { id: 'w', name: 'ZZ', slug: 'w', cost_cap_eur: 5, settings: {} });
  const COMPTE = [getJson('/auth/connexions', { data: [] }), getJson('/compte/boite', { data: { disponible: false, boite: null } }), getJson('/auth/password/change', { email: 'moi@exemple.test', mot_de_passe_actuel_requis: true })];
  const moi = (user: object, plus: object = {}) => getJson('/auth/me', { user: { id: 'moi', ...user }, roles: ['owner'], ...plus });

  it('25 — sans le droit de gérer l’équipe : pas d’onglet « Utilisateurs », même par l’adresse', async () => {
    await renderScreen(<SettingsPage />, { path: '/settings', url: '/settings?onglet=utilisateurs', handlers: [OPERATEUR, ESPACE] });
    await waitFor(() => { expect(screen.queryByRole('tab', { name: 'Utilisateurs' })).toBeNull(); });
    expect(screen.getByRole('tab', { name: 'Mon entreprise' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.queryByRole('link', { name: /Gérer les utilisateurs/ })).toBeNull();
  });

  it('20, 29 — l’onglet tient dans l’adresse ; « Mon compte » est un lien, plus une copie', async () => {
    const { router } = await renderScreen(<SettingsPage />, { path: '/settings', landingRoutes: ['/compte'], handlers: [OWNER, ESPACE] });
    await userEvent.click(await screen.findByRole('tab', { name: 'Mon compte' }));
    await waitFor(() => { expect(router.state.location.href).toBe('/settings?onglet=compte'); });
    expect(screen.getByRole('link', { name: 'Ouvrir Mon compte' })).toHaveAttribute('href', '/compte');
    expect(screen.queryByLabelText('Nouveau mot de passe')).toBeNull();
  });

  it('23 — Mon compte mène à l’activation de la double authentification, ou dit qu’elle est active', async () => {
    const { unmount } = await renderScreen(<ComptePage />, { path: '/compte', landingRoutes: ['/2fa'], handlers: [...COMPTE, moi({ totp_enabled_at: null }, { two_factor_method: null })] });
    expect(await screen.findByRole('link', { name: 'Activer la double authentification' })).toHaveAttribute('href', '/2fa');
    unmount();
    await renderScreen(<ComptePage />, { path: '/compte', landingRoutes: ['/2fa'], handlers: [...COMPTE, moi({ totp_enabled_at: '2026-12-01T00:00:00Z' }, { two_factor_method: 'totp' })] });
    expect(await screen.findByText('Activée')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Activer la double authentification' })).toBeNull();
  });

  it.each([['le serveur l’exige', null, true], ['le CRM s’ouvre sans', '2026-12-01T00:00:00Z', false]])('23 — /2fa, %s : « obligatoire » n’est écrit que dans ce cas', async (_nom, premiere, exigee) => {
    await renderScreen(<TwoFactorPage />, { path: '/2fa', outsideLayout: true, landingRoutes: ['/compte'], handlers: [moi({ totp_enabled_at: null, first_login_completed_at: premiere })] });
    await screen.findByRole('button', { name: 'Commencer' });
    expect(texte().includes('obligatoire')).toBe(exigee);
    expect(screen.queryByRole('link', { name: 'Retour à Mon compte' }) === null).toBe(exigee);
  });

  it.each([['/magic-link', <EntreeLienMagique key="l" />], ['/password-reset', <EntreeMotDePasse key="m" />]])('38 — %s, déjà connecté : retour à l’accueil, comme /login', async (path, ecran) => {
    const { router } = await renderScreen(ecran, { path, outsideLayout: true, landingRoutes: ['/'], handlers: [OWNER] });
    await waitFor(() => { expect(router.state.location.pathname).toBe('/'); });
  });

  it('38 — un lien de mot de passe reçu s’ouvre, même connecté', async () => {
    const lues: string[] = [];
    await renderScreen(<EntreeMotDePasse />, { path: '/password-reset', url: `/password-reset?token=${'a'.repeat(64)}&email=zz%40exemple.test`, outsideLayout: true, landingRoutes: ['/'], handlers: [http.get(apiUrl('/auth/me'), () => { lues.push('me'); return HttpResponse.json({ user: { id: 'moi' } }); })] });
    expect(await screen.findByLabelText('Nouveau mot de passe')).toBeInTheDocument();
    expect(lues).toEqual([]);
  });

  it('21 — « Compacte » vise aussi les listes en grille', () => {
    expect(readFileSync('src/styles/index.css', 'utf8')).toMatch(/:root\[data-density='compact'\] \[data-tableau-defilable\] \.grid:is\(\.py-2, \.py-3\) \{\s*padding-top: 0\.25rem;/);
  });
});

describe('Contacts, prospects et état des serveurs', () => {
  it('26 — module éteint : ni filtres ni onglets', async () => {
    await renderScreen(<ContactsAValiderPage />, { path: '/contacts-a-valider', consoleFeatures: 'open', landingRoutes: ['/contacts-a-valider/journal'], handlers: [OWNER, http.get(apiUrl('/crm/reseau/a-valider'), () => HttpResponse.json({ erreur: 'canal_ferme', message: 'x' }, { status: 503 }))] });
    expect(await screen.findByRole('heading', { name: 'Module éteint' })).toBeInTheDocument();
    expect(screen.queryAllByRole('combobox')).toEqual([]);
    expect(screen.queryByRole('link', { name: 'Journal' })).toBeNull();
  });

  it('27 — le compteur des contacts à valider est lu, à part du total « À traiter »', () => {
    const lus = normaliserCompteurs({ doublons: 22, a_rattacher: 0, contacts_a_valider: 72 });
    expect(lus.contacts_a_valider).toBe(72);
    expect(avecTotalATraiter(lus)?.a_traiter).toBe(22);
    expect(LIBELLES_COMPTEUR.contacts_a_valider(1)).toBe('1 contact à valider');
    expect('contacts_a_valider' in normaliserCompteurs({ doublons: 1 })).toBe(false);
  });

  it('20 — informations à vérifier : l’onglet et la page viennent de l’adresse', async () => {
    const vues: string[] = [];
    await renderScreen(<PropositionsProspectsPage />, { path: '/prospects-apporteurs/a-verifier', url: '/prospects-apporteurs/a-verifier?vue=plus_tard&page=2', handlers: [OWNER, http.get(apiUrl('/prospects-apporteurs/propositions'), ({ request }) => { vues.push(new URL(request.url).search); return HttpResponse.json({ data: [], totaux: { a_decider: 0, plus_tard: 30 }, page: 2, pages: 2 }); })] });
    await waitFor(() => { expect(vues).toEqual(['?vue=plus_tard&page=2']); });
  });

  it('36 — un quota sans plafond se dit « Non réglé », un identifiant technique ne s’affiche pas', async () => {
    await renderScreen(<ObservabilityPage />, { path: '/admin/observability', handlers: [getJson('/observability/summary', { data: { waterfall_errors_24h: 0, hunter_quota_month: null, google_places_quota: { used: 0, soft_limit: 0, percent: 0, pending_companies: 0 }, archive_reasons: {}, audience_failures_7d: 0, recent_events: [] } })] });
    expect(await screen.findByText('Non réglé')).toBeInTheDocument();
    expect(texte()).not.toContain('0 / 0');
    expect(elementConcerne('workspace', '11111111-1111-4111-8111-111111111111')).toEqual({ texte: 'Réglages', lien: null });
    expect(elementConcerne('company', '55')?.texte).toBe('Entreprise n° 55');
  });

  it('37 — le fil et l’onglet nomment la fiche', () => {
    expect(libelleDeChemin('/prospects-apporteurs/11111111-1111-4111-8111-111111111111')).toBe('Prospect');
    expect(libelleDeChemin('/reseau/lien/11111111-1111-4111-8111-111111111111')).toBe('Apporteur');
    expect(listeDeLaFiche('/prospects-apporteurs/11111111-1111-4111-8111-111111111111')).toBe('Prospects apporteurs d’affaires');
    expect(libelleDeChemin('/companies/42')).toBe('Fiche');
  });
});
