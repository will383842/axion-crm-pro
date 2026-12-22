/** Lot 3 F8 — chronologie de la fiche et lecture de texte à la demande. Données fictives (*.example). */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { ChronologieFiche } from '@/features/crm-console/fiche/ChronologieFiche';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';

const CLE = 'a'.repeat(64);
const SECRET = 'texte-secret-fictif';
const moi = (permissions: string[]) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions }));
const entree = (id: string, genre: string, extra: Record<string, unknown> = {}) => ({
  id, genre, univers: 'business', le: '2026-11-02T10:00:00Z', titre: `Titre ${id}`, texte_disponible: true, ...extra,
});
const page1 = {
  data: [entree('7', 'appel'), entree('9', 'reponse', { reponse_id: 9 }), entree('4', 'note')],
  suivant: 'curseur-2',
};
const page2 = { data: [entree('3', 'envoi', { texte_disponible: false })], suivant: null };

function serveur(texte: () => Response | ReturnType<typeof HttpResponse.json>, vues: string[] = []) {
  return [
    http.get(apiUrl(`/crm/persons/${CLE}/chronologie`), ({ request }) =>
      HttpResponse.json(new URL(request.url).searchParams.get('avant') === 'curseur-2' ? page2 : page1)),
    http.get(apiUrl(`/crm/persons/${CLE}/textes/:genre/:id`), ({ params }) => {
      vues.push(`${String(params.genre)}/${String(params.id)}`);
      return texte();
    }),
  ];
}
const ok = () => HttpResponse.json({ objet: 'Objet fictif', texte: SECRET, le: '2026-11-02T10:00:00Z' });

async function monter(permissions: string[], texte = ok, vues: string[] = []) {
  await renderScreen(<ChronologieFiche personKey={CLE} contactId={42} />, {
    path: '/console/personnes/$personKey', url: `/console/personnes/${CLE}`,
    handlers: [moi(permissions), ...serveur(texte, vues)],
  });
  await screen.findByText('Titre 7');
}

describe('ChronologieFiche', () => {
  it('« Lire » est absent sans contacts.view_pii', async () => {
    await monter(['companies.view']);
    expect(screen.queryByRole('button', { name: /Lire/ })).toBeNull();
  });

  it('« Lire » d’une réponse est absent sans users.manage', async () => {
    await monter(['contacts.view_pii']);
    expect(screen.getAllByRole('button', { name: /Lire/ })).toHaveLength(2); // appel, note
  });

  it('aucun texte rendu avant le clic, puis le texte au clic', async () => {
    const vues: string[] = [];
    await monter(['contacts.view_pii', 'users.manage'], ok, vues);
    expect(screen.queryByText(SECRET)).toBeNull();
    expect(vues).toEqual([]);
    await userEvent.click(screen.getAllByRole("button", { name: /Lire/ })[0]!);
    expect(await screen.findByText(SECRET)).toBeTruthy();
    expect(vues).toEqual(['appel/7']);
  });

  it('« Lire » d’une réponse appelle textes/reponse/9 (reponse_id)', async () => {
    const vues: string[] = [];
    await monter(['contacts.view_pii', 'users.manage'], ok, vues);
    expect(vues).toEqual([]);
    await userEvent.click(screen.getAllByRole('button', { name: /Lire/ })[1]!); // appel, réponse, note
    expect(await screen.findByText(SECRET)).toBeTruthy();
    expect(vues).toEqual(['reponse/9']);
  });

  it('pagination « Voir plus »', async () => {
    await monter(['contacts.view_pii']);
    await userEvent.click(screen.getByRole('button', { name: 'Voir plus' }));
    expect(await screen.findByText('Titre 3')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Voir plus' })).toBeNull();
  });

  it('lien « Ouvrir dans les retours » avec le contact, caché sans users.manage', async () => {
    await monter(['contacts.view_pii', 'users.manage']);
    const lien = screen.getByRole('link', { name: /Ouvrir dans les retours/ });
    expect(lien.getAttribute('href')).toContain('/envoi/reponses');
    expect(lien.getAttribute('href')).toContain('contact_id=42');
  });

  it('lien « Ouvrir dans les retours » caché sans users.manage', async () => {
    await monter(['contacts.view_pii']);
    expect(screen.queryByRole('link', { name: /Ouvrir dans les retours/ })).toBeNull();
  });

  it('503 : message de réessai, aucun texte', async () => {
    await monter(['contacts.view_pii'], () => HttpResponse.json({ message: 'x' }, { status: 503 }) as never);
    await userEvent.click(screen.getAllByRole("button", { name: /Lire/ })[0]!);
    expect(await screen.findByText('Lecture impossible, réessayez.')).toBeTruthy();
    await waitFor(() => expect(screen.queryByText(SECRET)).toBeNull());
  });

  it('410 : texte non conservé', async () => {
    await monter(['contacts.view_pii'], () => HttpResponse.json({ raison: 'texte_non_conserve' }, { status: 410 }) as never);
    await userEvent.click(screen.getAllByRole("button", { name: /Lire/ })[0]!);
    expect(await screen.findByText('Texte non conservé.')).toBeTruthy();
  });
});
