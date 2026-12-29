/**
 * Menu : écrans d'Envoi rattachés à « E-mails », « Créer » complété, droits des écrans alignés sur le serveur.
 */
import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { ReactNode } from 'react';

import { DRAPEAUX_FERMES } from '@/components/layout/navigationRegistre';
import { construireRubriques, rubriqueActive } from '@/components/layout/navigationDeuxNiveaux';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to, ...reste }: { children?: ReactNode; to: string }) => (
    <a href={to} {...reste}>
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
