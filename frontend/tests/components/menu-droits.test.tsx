// Filet modifié : pourquoi — V1-30 : les entrées doublons / rattachements / propositions deviennent l'unique entrée « À traiter »
// (/a-traiter) ; les onglets se filtrent par droit dans l'écran. Aucune assertion « ne voit pas » n'est retirée.
// Filet modifié : pourquoi — « Demandes RGPD » suit désormais le droit que le serveur demande (`rgpd.view`, que le
// lecteur a) au lieu de `contacts.view_pii` : les deux assertions « le lecteur ne voit pas /rgpd/requests » sont
// inversées, et un essai par droit seul est ajouté.
/**
 * V1-29 — le menu se filtre par PERMISSION, pas par rôle. Un test par rôle.
 *
 * La carte rôle → permissions n'est PAS recopiée ici : elle est LUE dans le semeur du serveur
 * (`PermissionsAndRolesSeeder.php`, source unique de `/auth/me`). Si le semeur change, ces tests suivent.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';

import { DRAPEAUX_FERMES, ENTREES_REGISTRE, construireMenu } from '@/components/layout/navigationRegistre';
import { pagesDeRecherche } from '@/components/layout/recherchePages';
import { sectionsEnvoi } from '@/components/layout/navigationEnvoi';

// Le menu n’affiche que la rubrique de la page : on se place sur une page de la rubrique à contrôler.
let chemin = '/';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to }: { children?: ReactNode; to: string }) => <a href={to}>{children}</a>,
  useRouterState: ({ select }: { select: (s: { location: { pathname: string } }) => unknown }) =>
    select({ location: { pathname: chemin } }),
}));
vi.mock('@/lib/api', () => ({ api: { get: () => Promise.resolve({ data: {} }) } }));

const { MenuLateral } = await import('@/components/layout/MenuDeuxNiveaux');
const { CONSOLE_FEATURES_KEY } = await import('@/features/crm-console/useConsoleFeatures');

// ── Le semeur du serveur, lu tel quel ─────────────────────────────────────────
const SEMEUR = readFileSync(resolve(__dirname, '../../../backend/database/seeders/PermissionsAndRolesSeeder.php'), 'utf8');
const TOUTES = [...SEMEUR.matchAll(/\['name' => '([a-z_.]+)'/g)].map((m) => m[1] as string);

function droitsDuRole(role: 'owner' | 'admin' | 'operator' | 'viewer'): Set<string> {
  if (role === 'owner') return new Set(TOUTES);
  const bloc = SEMEUR.match(new RegExp(`'${role}' => \\[([^\\]]*)\\]`))?.[1] ?? '';
  return new Set([...bloc.matchAll(/'([a-z_.]+)'/g)].map((m) => m[1] as string));
}

const ROLES = ['owner', 'admin', 'operator', 'viewer'] as const;
type Role = (typeof ROLES)[number];

const OUVERT = { ...DRAPEAUX_FERMES, console_v2: true, vivier: true, linkedin: true };
const menuDu = (role: Role) => construireMenu({ ...OUVERT, owner: role === 'owner' }, undefined, undefined, droitsDuRole(role));
const adresses = (role: Role) => menuDu(role).flatMap((s) => s.items.map((i) => i.to));

describe('V1-29 — le témoin de lecture du semeur', () => {
  it('lit bien les permissions et les quatre rôles', () => {
    expect(TOUTES.length).toBeGreaterThan(15);
    expect(droitsDuRole('viewer').has('companies.view')).toBe(true);
    expect(droitsDuRole('admin').has('rgpd.handle')).toBe(false);
    expect(droitsDuRole('owner').has('workspaces.manage')).toBe(true);
  });

  it('chaque permission du registre existe dans le semeur (pas de faute de frappe qui cacherait une entrée à tous)', () => {
    const inconnues = ENTREES_REGISTRE.flatMap((e) => (e.permission !== undefined && !TOUTES.includes(e.permission) ? [`${e.to} → ${e.permission}`] : []));
    expect(inconnues).toEqual([]);
  });
});

// Filet modifié : pourquoi — les écrans « Moteurs d’IA », « Serveurs relais », « Rotation des accès » et « Registre de l’IA »
// demandent au menu le droit que le serveur demande pour les LIRE (`companies.view`) : tout compte qui les lit les trouve.
// Les écritures restent refusées par le serveur ; « État des serveurs du CRM » reste réservé au propriétaire.
const PAGES_LUES_PAR_TOUS = ['/llm/router', '/llm/proxy-providers', '/llm/rotations', '/rgpd/ai-act'];

describe('V1-29 — le menu par rôle', () => {
  it('propriétaire : tout, y compris Administration technique et Propositions à valider', () => {
    const a = adresses('owner');
    for (const to of ['/users', '/audit-logs', '/a-traiter', '/admin/observability', '/llm/router', '/rgpd/requests', '/prospection-linkedin']) expect(a).toContain(to);
    expect(menuDu('owner').some((s) => s.id === 'technique')).toBe(true);
  });

  it('administrateur : Utilisateurs, Journal des actions et pages lues ; ni état des serveurs ni Propositions', () => {
    const a = adresses('admin');
    expect(a).toContain('/users');
    expect(a).toContain('/audit-logs');
    expect(a).toContain('/rgpd/requests');
    expect(a).not.toContain('/console/propositions');
    expect(a).not.toContain('/admin/observability');
    for (const to of PAGES_LUES_PAR_TOUS) expect(a).toContain(to);
  });

  it('opérateur : travaille (entreprises, doublons, rattachements), ne voit ni Utilisateurs, ni Journal, ni état des serveurs', () => {
    const a = adresses('operator');
    for (const to of ['/companies', '/a-traiter', '/collectes']) expect(a).toContain(to);
    for (const to of ['/users', '/audit-logs', '/admin/observability', '/console/propositions', '/prospection-linkedin']) expect(a).not.toContain(to);
    for (const to of PAGES_LUES_PAR_TOUS) expect(a).toContain(to);
  });

  it('lecteur : les Demandes RGPD (le serveur les lui lit), mais ni Utilisateurs, ni Journal, ni état des serveurs, ni rattachements à traiter', () => {
    const a = adresses('viewer');
    expect(a).toContain('/rgpd/requests');
    for (const to of ['/users', '/audit-logs', '/rgpd/effacements', '/console/arbitrage', '/console/propositions', '/admin/observability']) expect(a).not.toContain(to);
    for (const to of ['/', '/companies', '/a-traiter', '/medias', '/settings']) expect(a).toContain(to);
  });

  it('« Demandes RGPD » : le droit du serveur (`rgpd.view`), pas `contacts.view_pii`, dans les deux menus', () => {
    const crm = (droit: string) => construireMenu(OUVERT, undefined, undefined, new Set([droit])).flatMap((s) => s.items.map((i) => i.to));
    const envoi = (droit: string) => sectionsEnvoi({ console_v2: true, produits: { crm: 'absent', envoi: 'actif' } } as never, new Set([droit])).flatMap((s) => s.items.map((i) => i.to));
    for (const menu of [crm, envoi]) {
      expect(menu('rgpd.view')).toContain('/rgpd/requests');
      expect(menu('contacts.view_pii')).not.toContain('/rgpd/requests');
    }
  });

  it.each(ROLES)('%s : aucune entrée visible ne demande un droit que le rôle n’a pas', (role) => {
    const droits = droitsDuRole(role);
    for (const s of menuDu(role)) {
      for (const i of s.items) {
        const entree = ENTREES_REGISTRE.find((e) => e.to === i.to && e.label === i.label);
        expect(entree?.permission === undefined || droits.has(entree.permission), `${role} voit « ${i.label} » sans ${entree?.permission}`).toBe(true);
      }
    }
  });

  it('sans aucun droit connu (réponse pas encore arrivée) : seules les entrées sans droit exigé', () => {
    const a = construireMenu({ ...OUVERT, owner: true }, undefined, undefined, new Set()).flatMap((s) => s.items.map((i) => i.to));
    expect(a).toEqual(ENTREES_REGISTRE.filter((e) => e.permission === undefined && (e.drapeaux ?? []).every((k) => OUVERT[k] || k === 'owner') && e.sauf === undefined).map((e) => e.to));
    expect(a).not.toContain('/users');
  });

  it('le menu ne dépend que des permissions : un compte avec les droits d’un opérateur voit le menu d’un opérateur, quel que soit son nom de rôle', () => {
    const a = construireMenu(OUVERT, undefined, undefined, droitsDuRole('operator')).flatMap((s) => s.items.map((i) => i.to));
    expect(a).toEqual(adresses('operator'));
  });
});

describe('V1-29 — le menu rendu, par rôle', () => {
  function monter(role: Role, page: string) {
    chemin = page;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } });
    client.setQueryData(['auth', 'me'], { roles: [role], permissions: [...droitsDuRole(role)] });
    client.setQueryData(CONSOLE_FEATURES_KEY, { console_v2: true, universes: { vivier: true } });
    return render(
      <QueryClientProvider client={client}>
        <MenuLateral />
      </QueryClientProvider>,
    );
  }
  const liens = () => [...document.querySelectorAll('nav a')].map((a) => a.getAttribute('href'));

  it('lecteur : le lien Demandes RGPD, mais ni Utilisateurs ni Journal', () => {
    monter('viewer', '/settings');
    expect(liens()).not.toContain('/users');
    expect(liens()).toContain('/rgpd/requests');
    expect(screen.queryByRole('link', { name: 'Utilisateurs' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Journal des actions' })).toBeNull();
  });

  it('lecteur : Entreprises dans « Ma base »', () => {
    monter('viewer', '/companies');
    expect(screen.getByRole('link', { name: 'Entreprises' })).toBeInTheDocument();
  });

  it('administrateur : Utilisateurs et Journal des actions présents', () => {
    monter('admin', '/settings');
    expect(screen.getByRole('link', { name: 'Utilisateurs' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Journal des actions' })).toBeInTheDocument();
    expect(liens()).not.toContain('/admin/observability');
  });
});

describe('V1-29 — la recherche Ctrl+K montre les mêmes pages que le menu', () => {
  it.each(ROLES)('%s : mêmes adresses dans la recherche et dans le menu', (role) => {
    const pages = pagesDeRecherche({ ...OUVERT, owner: role === 'owner' }, droitsDuRole(role)).map((p) => p.to);
    // Filet modifié : pourquoi — trois pages sans place dans l'ancienne barre se trouvent aussi par Ctrl+K (demandé le 28/12/2026),
    // avec le droit de leur écran ; tout le reste est identique, dans le même ordre.
    // Filet modifié : pourquoi — « Mes relations LinkedIn » (30/12/2026), hors des six entrées de « Ma base », même règle.
    const DROIT_DE = { '/console/relations-linkedin': 'workspaces.manage', '/reglages/secteurs': 'workspaces.manage', '/console/journal': 'audit.view', '/console/droits': 'users.manage' };
    const enPlus = Object.entries(DROIT_DE).filter(([, droit]) => droitsDuRole(role).has(droit)).map(([to]) => to);
    expect(pages.filter((to) => !(to in DROIT_DE))).toEqual(adresses(role));
    expect(pages.filter((to) => to in DROIT_DE)).toEqual(enPlus);
  });
});
