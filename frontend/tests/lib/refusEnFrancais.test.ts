/** Recette « refus 403 » : la phrase anglaise du serveur ne doit jamais atteindre l'écran. */
import { describe, expect, it } from 'vitest';
import { http, HttpResponse } from 'msw';
import { api, messageApiLisible } from '@/lib/api';
import { server } from '../msw/server';
import { apiUrl } from '../msw/handlers';

const EN_FRANCAIS = 'Vous n’avez pas les droits pour cette action.';

describe('403 en français', () => {
  it.each(['User does not have the right permissions.', 'This action is unauthorized.'])('traduit « %s »', async (phrase) => {
    server.use(http.get(apiUrl('/interdit'), () => HttpResponse.json({ message: phrase }, { status: 403 })));
    const erreur = await api.get('/interdit').catch((e: unknown) => e);
    expect(messageApiLisible(erreur)).toBe(EN_FRANCAIS);
  });

  it('laisse intacte une phrase déjà écrite par le serveur', async () => {
    server.use(http.get(apiUrl('/interdit'), () => HttpResponse.json({ message: 'Réservé au propriétaire.' }, { status: 403 })));
    const erreur = await api.get('/interdit').catch((e: unknown) => e);
    expect(messageApiLisible(erreur)).toBe('Réservé au propriétaire.');
  });

  it('ne traduit que les refus 403', async () => {
    const phrase = 'This action is unauthorized.';
    server.use(http.get(apiUrl('/interdit'), () => HttpResponse.json({ message: phrase }, { status: 500 })));
    const erreur = await api.get('/interdit').catch((e: unknown) => e);
    expect(messageApiLisible(erreur)).toBe(phrase);
  });
});
