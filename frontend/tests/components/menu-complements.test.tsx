/**
 * Menu : écrans d'Envoi rattachés à « E-mails », « Créer » complété, droits des écrans alignés sur le serveur.
 */
import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { ReactNode } from 'react';

import { DRAPEAUX_FERMES, construireMenu } from '@/components/layout/navigationRegistre';
import { construireRubriques, creationsVisibles, rubriqueActive } from '@/components/layout/navigationDeuxNiveaux';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to, search, ...reste }: { children?: ReactNode; to: string; search?: Record<string, number> }) => (
    <a href={search === undefined ? to : `${to}?${new URLSearchParams(Object.entries(search).map(([c, v]) => [c, String(v)])).toString()}`} {...reste}>
      {children}
    </a>
  ),
}));

const { MenuDeuxNiveaux } = await import('@/components/layout/MenuDeuxNiveaux');

const OUVERT = { ...DRAPEAUX_FERMES, console_v2: true, envoi: true };

const SEMEUR = readFileSync(resolve(__dirname, '../../../backend/database/seeders/PermissionsAndRolesSeeder.php'), 'utf8');
const droits = (role: 'owner' | 'admin' | 'operator') =>
  new Set(
    role === 'owner'
      ? [...SEMEUR.matchAll(/\['name' => '([a-z_.]+)'/g)].map((m) => m[1] as string)
      : [...(SEMEUR.match(new RegExp(`'${role}' => \\[([^\\]]*)\\]`))?.[1] ?? '').matchAll(/'([a-z_.]+)'/g)].map((m) => m[1] as string),
  );

describe('les écrans d’Envoi hors menu ouvrent « E-mails »', () => {
  const rubriques = construireRubriques(OUVERT, droits('owner'));
  it.each(['/envoi/boites', '/envoi/boites/4', '/envoi/domaines', '/envoi/serveurs', '/envoi/chauffe', '/envoi/alertes'])('%s', (chemin) => {
    expect(rubriqueActive(rubriques, chemin)).toBe('emails');
  });
  it('les réglages d’envoi restent dans « Réglages »', () => {
    expect(rubriqueActive(rubriques, '/envoi/reglages')).toBe('reglages');
  });
});

describe('« Créer » propose aussi contact, tâche et affaire', () => {
  async function ouvrir(role: 'owner' | 'admin' | 'operator', drapeaux = OUVERT, permissions = droits(role), gestesContacts = true) {
    const rubriques = construireRubriques(drapeaux, permissions);
    render(<MenuDeuxNiveaux rubriques={rubriques} creations={creationsVisibles(rubriques, permissions, gestesContacts)} chemin="/" pastilles={{}} />);
    await userEvent.click(screen.getByRole('button', { name: 'Créer' }));
    return within(screen.getByRole('menu', { name: 'Créer' })).getAllByRole('menuitem').map((a) => `${a.textContent} ${a.getAttribute('href')}`);
  }
  const TOUT = ['Nouveau contact /console/contacts?ajouter=1', 'Nouvelle tâche /taches?creer=1', 'Nouvelle affaire /affaires?creer=1', 'Nouvelle collecte /collectes/new', 'Nouveau segment /audiences/new'];

  it.each(['owner', 'admin', 'operator'] as const)('%s', async (role) => {
    expect(await ouvrir(role)).toEqual(TOUT);
  });

  it('ajout de contact non annoncé (hors démo) : « Nouveau contact » n’est pas proposé, le reste oui', async () => {
    expect(await ouvrir('owner', OUVERT, droits('owner'), false)).toEqual(TOUT.slice(1));
  });

  it('hors démo, l’ajout de contact est fermé par défaut', () => {
    const permissions = droits('owner');
    expect(creationsVisibles(construireRubriques(OUVERT, permissions), permissions).map((c) => c.label)).not.toContain('Nouveau contact');
  });

  it('sans le droit de créer ni de modifier : ni contact, ni tâche, ni affaire', async () => {
    expect(await ouvrir('owner', OUVERT, new Set(['companies.view']))).toEqual(TOUT.slice(3));
  });

  it('console fermée : les écrans n’existent pas, rien n’est proposé vers eux', async () => {
    expect(await ouvrir('owner', { ...OUVERT, console_v2: false })).toEqual(TOUT.slice(3));
  });
});

describe('pages en lecture : le menu demande le droit que le serveur demande pour les lire (companies.view)', () => {
  const PAGES = ['/llm/router', '/llm/proxy-providers', '/llm/rotations', '/rgpd/ai-act'];
  const vues = (p: ReadonlySet<string>) => construireMenu(OUVERT, undefined, undefined, p).flatMap((s) => s.items.map((i) => i.to));
  it.each(['owner', 'admin', 'operator'] as const)('%s', (role) => {
    for (const to of PAGES) expect(vues(droits(role))).toContain(to);
  });
  it('sans ce droit : aucune', () => {
    for (const to of PAGES) expect(vues(new Set(['contacts.view_pii', 'workspaces.manage']))).not.toContain(to);
  });
  it('l’état des serveurs reste réservé au propriétaire', () => {
    expect(vues(droits('admin'))).not.toContain('/admin/observability');
  });
});
