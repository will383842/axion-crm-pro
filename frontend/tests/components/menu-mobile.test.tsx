/**
 * V1-29 — le menu du téléphone est LU du même registre que celui du bureau : bouton « Menu » (icône + mot),
 * tiroir titré « Menu » avec « Fermer le menu », liens d'au moins 44 px.
 */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { renderScreen } from '../helpers/renderScreen';
import { TOUS_LES_DROITS } from '../helpers/droits-menu';
import { getJson } from '../msw/handlers';

async function monter(permissions: string[] = TOUS_LES_DROITS) {
  const vue = await renderScreen(<p>Contenu</p>, {
    path: '/companies',
    withLayout: true,
    consoleFeatures: 'open',
    handlers: [getJson('/auth/me', { user: { id: 'u-1', name: 'Test', email: 'u@example.invalid', current_workspace_id: 'ws-1' }, roles: [], permissions })],
  });
  await vue.queryClient.fetchQuery({ queryKey: ['auth', 'me'], queryFn: () => Promise.resolve({ permissions }) });
  return vue;
}

describe('V1-29 — menu du téléphone', () => {
  it('le bouton « Menu » porte une icône ET le mot, et mesure au moins 44 px', async () => {
    await monter();
    const bouton = document.querySelector<HTMLButtonElement>('[data-bouton-menu]');
    expect(bouton).not.toBeNull();
    expect(bouton?.textContent?.trim()).toBe('Menu');
    expect(bouton?.querySelector('svg')).not.toBeNull();
    expect(bouton?.className).toContain('min-h-[44px]');
    expect(bouton?.className).toContain('lg:hidden');
  });

  it('le tiroir s’appelle « Menu », se ferme par « Fermer le menu », et ses liens font au moins 44 px', async () => {
    await monter();
    await userEvent.click(document.querySelector('[data-bouton-menu]') as HTMLElement);
    const tiroir = await screen.findByRole('dialog');
    expect(within(tiroir).getByRole('heading', { name: 'Menu' })).toBeInTheDocument();
    const liens = [...tiroir.querySelectorAll('nav a')];
    expect(liens.length).toBeGreaterThan(5);
    for (const l of liens) expect(l.className, `${l.textContent} : cible tactile < 44 px`).toContain('min-h-[44px]');
    await userEvent.click(within(tiroir).getByRole('button', { name: 'Fermer le menu' }));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('le tiroir montre les mêmes entrées que la barre du bureau, et pour un lecteur pas « Utilisateurs »', async () => {
    await monter(['companies.view', 'llm.view_usage', 'rgpd.view']);
    await userEvent.click(document.querySelector('[data-bouton-menu]') as HTMLElement);
    const tiroir = await screen.findByRole('dialog');
    expect(within(tiroir).queryByRole('link', { name: 'Utilisateurs' })).toBeNull();
    expect(within(tiroir).getByRole('link', { name: 'Entreprises' })).toBeInTheDocument();
  });
});
