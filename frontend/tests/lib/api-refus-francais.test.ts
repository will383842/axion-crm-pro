/** Recette CRM : le refus de droits du serveur arrive en anglais ; les écrans affichent son message tel quel. */
import { describe, expect, it } from 'vitest';
import { http, HttpResponse } from 'msw';
import { api } from '@/lib/api';
import { server } from '../msw/server';
import { apiUrl } from '../msw/handlers';

describe('lib/api — refus de droits', () => {
  it.each(['User does not have the right permissions.', 'This action is unauthorized.'])('« %s » est dit en français', async (message) => {
    server.use(http.get(apiUrl('/essai'), () => HttpResponse.json({ message }, { status: 403 })));
    await expect(api.get('/essai')).rejects.toMatchObject({ response: { data: { message: 'Vous n’avez pas le droit de faire cela.' } } });
  });

  it('un message français du serveur est gardé', async () => {
    server.use(http.get(apiUrl('/essai'), () => HttpResponse.json({ message: 'Réservé au propriétaire' }, { status: 403 })));
    await expect(api.get('/essai')).rejects.toMatchObject({ response: { data: { message: 'Réservé au propriétaire' } } });
  });
});
