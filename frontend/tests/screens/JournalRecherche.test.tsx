/** Journal des actions : la recherche part à partir de 2 lettres. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse } from '../msw/handlers';

describe('journal : recherche', () => {
  it('une lettre ne part pas, deux partent', async () => {
    const mots: (string | null)[] = [];
    await renderScreen(<AuditLogsPage />, {
      path: '/audit-logs',
      handlers: [http.get(apiUrl('/audit-logs'), ({ request }) => {
        mots.push(new URL(request.url).searchParams.get('q'));
        return HttpResponse.json({ data: [], meta: { total: 0, last_page: 1 } });
      })],
    });
    await waitFor(() => { expect(mots).toEqual([null]); });
    const champ = await screen.findByLabelText('Rechercher dans le journal d\'audit');
    await userEvent.type(champ, 'a');
    expect(await screen.findByText('Tapez au moins 2 lettres pour chercher.')).toBeVisible();
    await new Promise((r) => setTimeout(r, 600));
    expect(mots).toEqual([null]);
    await userEvent.type(champ, 'b');
    await waitFor(() => { expect(mots).toContain('ab'); });
    expect(mots).not.toContain('a');
  });
});
