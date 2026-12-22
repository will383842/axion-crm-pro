/**
 * Lot 3 F11 — l'écran des retours filtré sur UN contact (`/envoi/reponses?contact_id=…`).
 *
 * La fiche d'un contact renvoie ici ; l'écran passe le paramètre à l'API, annonce le filtre et offre « Tout voir »
 * qui le retire. Rien d'autre ne change : sans paramètre, la requête est celle d'avant.
 * Données FICTIVES (jeu de démo) ; le serveur de la liste est remplacé par un faux qui note chaque requête.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers/envoi/reponses.handlers';
import { api } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

/** Un faux « liste des réponses » : une seule réponse quand `contact_id` est demandé, sinon toutes celles à traiter. */
function fauxListe(vues: Array<string | null>): HttpHandler {
  return http.get(api('/envoi/reponses'), ({ request }) => {
    const contact = new URL(request.url).searchParams.get('contact_id');
    vues.push(contact);
    const toutes = demoDb.reponses.tous().filter((r) => r.classement !== 'a_rattacher' && !r.traitee);
    const data = contact === null ? toutes : toutes.slice(0, 1);
    return HttpResponse.json({
      data,
      meta: { page: 1, par_page: 100, total: data.length, pages: 1 },
      par_file: { a_traiter: data.length, a_rattacher: 0, traitees: 0 },
      par_classement: {},
    });
  });
}

async function monter(url: string, vues: Array<string | null>) {
  return renderScreen(<ReponsesPage />, { path: '/envoi/reponses', url, handlers: [fauxListe(vues), ...handlers] });
}

describe('ReponsesPage — filtre sur un contact', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
  });

  it('passe contact_id à l’API, annonce le filtre, et « Tout voir » le retire', async () => {
    const vues: Array<string | null> = [];
    await monter('/envoi/reponses?contact_id=42', vues);
    const mention = await screen.findByText(/filtré sur un contact/i);
    expect(mention).toBeInTheDocument();
    expect(vues).toContain('42');
    expect(vues).not.toContain(null);

    await userEvent.setup().click(screen.getByRole('link', { name: /tout voir/i }));
    await waitFor(() => expect(screen.queryByText(/filtré sur un contact/i)).not.toBeInTheDocument());
    await waitFor(() => expect(vues.at(-1)).toBeNull());
  });

  it('sans paramètre : aucune mention, aucune requête filtrée', async () => {
    const vues: Array<string | null> = [];
    await monter('/envoi/reponses', vues);
    await screen.findByRole('list', { name: 'Réponses à traiter' });
    expect(screen.queryByText(/filtré sur un contact/i)).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /tout voir/i })).not.toBeInTheDocument();
    expect(vues.length).toBeGreaterThan(0);
    expect(vues.every((v) => v === null)).toBe(true);
  });

  it('un contact_id invalide dans l’adresse est ignoré (écran non filtré)', async () => {
    const vues: Array<string | null> = [];
    await monter('/envoi/reponses?contact_id=abc', vues);
    await screen.findByRole('list', { name: 'Réponses à traiter' });
    expect(screen.queryByText(/filtré sur un contact/i)).not.toBeInTheDocument();
    expect(vues.every((v) => v === null)).toBe(true);
  });
});
