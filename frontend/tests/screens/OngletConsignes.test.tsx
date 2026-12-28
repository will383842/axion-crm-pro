/** A6 — l'onglet ne montre que des numéros de version : son nom et une note le disent. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { LlmRouterPage } from '@/features/llm/LlmRouterPage';
import { getJson } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const REGLAGE = { id: 1, slug: 'zz', primary_provider: 'mistral', model: 'zz', fallback_chain: [], prompt_version: 3, cost_cap_eur: 5, enabled: true };

describe('A6 — onglet des consignes', () => {
  it('s’appelle « Versions des consignes » et dit que le texte ne s’affiche pas ici', async () => {
    await renderScreen(<LlmRouterPage />, { handlers: [getJson('/llm/use-cases', { data: [REGLAGE] })] });
    await userEvent.click(await screen.findByRole('tab', { name: 'Versions des consignes' }));
    expect(await screen.findByText(/le texte des consignes ne s’affiche pas ici/i)).toBeVisible();
    expect(screen.getByText('Version 3')).toBeVisible();
  });
});
