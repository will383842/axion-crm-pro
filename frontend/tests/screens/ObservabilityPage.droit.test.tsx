/** « État des serveurs » : réservé au propriétaire, comme le menu et la route (`workspaces.manage`). */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

describe('état des serveurs — droit', () => {
  it('sans le droit : la page le dit, sans chiffres ni réglages', async () => {
    await renderScreen(<ObservabilityPage />, {
      path: '/admin/observability',
      handlers: [
        getJson('/auth/me', { roles: ['admin'], permissions: ['companies.view', 'users.manage'] }),
        http.get(apiUrl('/observability/summary'), () => new HttpResponse(null, { status: 403 })),
      ],
    });

    expect(await screen.findByText('Cette page est réservée au propriétaire.')).toBeInTheDocument();
    expect(screen.queryByText(/Réglages techniques/)).not.toBeInTheDocument();
  });
});
