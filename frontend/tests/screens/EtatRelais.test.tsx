/** A14 — l'écran des serveurs relais montre l'état, sans bouton qui coupe ou allume. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { ProxyProvidersPage } from '@/features/llm/ProxyProvidersPage';
import { getJson } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const relais = (slug: string, enabled: boolean) => ({ id: slug.length, slug, type: 'datacenter', zone: 'eu', enabled, weight: 1, endpoints_count: 0 });

describe('A14 — état des serveurs relais', () => {
  it('dit « Actif » ou « Arrêté » par ligne, sans interrupteur', async () => {
    await renderScreen(<ProxyProvidersPage />, { handlers: [getJson('/proxy-providers', { data: [relais('zz-un', true), relais('zz-deux', false)] })] });
    expect(await screen.findByRole('row', { name: /zz-un/ })).toHaveTextContent('Actif');
    expect(screen.getByRole('row', { name: /zz-deux/ })).toHaveTextContent('Arrêté');
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
  });
});
