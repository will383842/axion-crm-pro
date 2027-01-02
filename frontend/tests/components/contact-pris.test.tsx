/** « J'ai pris contact aujourd'hui » : noter, annuler, refus, panne, double clic, compte sans droit. Données inventées. */
import { QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { delay, http, HttpResponse } from 'msw';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { BoutonContactPris, type PropsContactPris } from '@/components/contacts/BoutonContactPris';
import type { ContactPris } from '@/components/contacts/types';
import { apiUrl, getJson } from '../msw/handlers';
import { server } from '../msw/server';
import { createTestQueryClient, renderScreen } from '../helpers/renderScreen';

const pris = (plus: Partial<ContactPris> = {}): ContactPris => ({ id: 7, le: '2027-01-02T09:05:00Z', par: 'Camille Exemple', par_moi: true, ...plus });
const NOTER = 'J’ai pris contact aujourd’hui';
const bouton = () => screen.queryByRole('button', { name: NOTER });
const annuler = () => screen.queryByRole('button', { name: 'Annuler' });

let recues: unknown[];
const noter = (corps: object, status = 201, attente = 0) => http.post(apiUrl('/crm/contacts-pris'), async ({ request }) => {
  recues.push(await request.json());
  await delay(attente);
  return HttpResponse.json(corps, { status });
});
const annulation = (corps: object, status = 200) => http.post(apiUrl('/crm/contacts-pris/:id/annuler'), ({ params }) => {
  recues.push(params['id']);
  return HttpResponse.json(corps, { status });
});

const monter = (handlers: Parameters<typeof renderScreen>[1], props: Partial<PropsContactPris> = {}) =>
  renderScreen(<BoutonContactPris sujet="entreprise" id={12} initial={null} {...props} />, handlers);

beforeEach(() => {
  recues = [];
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2027-01-02T12:00:00Z'));
  document.cookie = 'XSRF-TOKEN=essai';
});
afterEach(() => { vi.useRealTimers(); });
const csrf = http.get('https://api.localhost/sanctum/csrf-cookie', () => new HttpResponse(null, { status: 204 }));

describe('BoutonContactPris', () => {
  it('noter : l’auteur et l’heure de Paris, annoncés et au focus ; la liste est prévenue', async () => {
    const change = vi.fn();
    await monter({ handlers: [csrf, noter({ data: pris(), deja_note: false })] }, { onChange: change, contactId: 34 });
    await userEvent.click(bouton()!);
    const dit = await screen.findByText('Contact noté aujourd’hui à 10:05 par vous.');
    expect(screen.getByRole('status')).toContainElement(dit);
    expect(screen.getByRole('status')).toHaveFocus();
    expect(bouton()).toBeNull();
    expect(recues).toEqual([{ sujet: 'entreprise', id: 12, contact_id: 34 }]);
    expect(change).toHaveBeenCalledWith(pris());
  });

  it('tout au clavier : noter, puis annuler', async () => {
    const change = vi.fn();
    await monter({ handlers: [csrf, noter({ data: pris(), deja_note: false }), annulation({ data: null })] }, { onChange: change });
    await userEvent.tab();
    expect(bouton()).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    await screen.findByText(/Contact noté/);
    await userEvent.tab();
    expect(annuler()).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    expect(await screen.findByText('Note annulée.')).toBeVisible();
    expect(screen.getByRole('status')).toHaveFocus();
    expect(bouton()).toBeVisible();
    expect(recues.at(-1)).toBe('7');
    expect(change).toHaveBeenLastCalledWith(null);
  });

  it('déjà noté par un collègue : on le dit, sans créer de doublon, et l’annulation reste possible', async () => {
    await monter({ handlers: [csrf, noter({ data: pris({ par: 'Dominique Essai', par_moi: false }), deja_note: true }, 200)] });
    await userEvent.click(bouton()!);
    expect(await screen.findByText('Déjà noté aujourd’hui à 10:05 par Dominique Essai.')).toBeVisible();
    expect(bouton()).toBeNull();
    expect(annuler()).toBeVisible();
  });

  it('la liste qui reçoit la note ne fait pas disparaître ce qui vient d’être dit', async () => {
    function AvecListe() {
      const [lu, setLu] = useState<ContactPris | null>(null);
      return <BoutonContactPris sujet="entreprise" id={12} initial={lu} onChange={setLu} />;
    }
    await renderScreen(<AvecListe />, { handlers: [csrf, noter({ data: pris({ par_moi: false }), deja_note: true }, 200), annulation({ data: null })] });
    await userEvent.click(bouton()!);
    expect(await screen.findByText('Déjà noté aujourd’hui à 10:05 par Camille Exemple.')).toBeVisible();
    await userEvent.click(annuler()!);
    expect(await screen.findByText('Note annulée.')).toBeVisible();
  });

  it('un contact d’un autre jour est rappelé, et l’on peut noter à nouveau', async () => {
    await monter(undefined, { initial: pris({ le: '2026-12-12T23:30:00Z', par: null, par_moi: false }) });
    expect(screen.getByText('Dernier contact noté le 13/12/2026 par un collègue.')).toBeVisible();
    expect(bouton()).toBeVisible();
    expect(annuler()).toBeNull();
  });

  it('annuler rend le contact précédent encore valable', async () => {
    await monter({ handlers: [csrf, annulation({ data: pris({ id: 3, le: '2026-12-20T09:00:00Z' }) })] }, { initial: pris() });
    await userEvent.click(annuler()!);
    expect(await screen.findByText('Note annulée. Dernier contact noté le 20/12/2026 par vous.')).toBeVisible();
    expect(bouton()).toBeVisible();
  });

  it.each([
    [422, 'opposition', 'Cette fiche a refusé d’être contactée.', 'Cette fiche a refusé d’être contactée. Rien n’a été noté.'],
    [503, 'opposition_illisible', 'Impossible de vérifier les refus pour le moment. Réessayez.', 'Impossible de vérifier les refus pour le moment. Réessayez.'],
    [503, 'mise_a_jour_en_cours', 'Mise à jour en cours. Réessayez dans un moment.', 'Mise à jour en cours. Réessayez dans un moment.'],
    [404, 'introuvable', 'Fiche introuvable.', 'Fiche introuvable.'],
    [403, '', 'This action is unauthorized.', 'Votre compte ne peut pas noter ni annuler un contact.'],
    [500, '', 'Server Error', 'La note n’a pas été enregistrée. Réessayez : un contact n’est jamais compté deux fois.'],
  ])('refus %i %s : dit en mots simples', async (status, error, message, attendu) => {
    await monter({ handlers: [csrf, noter({ error, message }, status)] });
    await userEvent.click(bouton()!);
    expect(await screen.findByRole('alert')).toHaveTextContent(attendu);
    expect(bouton()).toBeVisible();
    expect(screen.queryByText(/Contact noté/)).toBeNull();
  });

  it('panne à l’annulation : la note reste affichée et on le dit', async () => {
    await monter({ handlers: [csrf, annulation({}, 500)] }, { initial: pris() });
    await userEvent.click(annuler()!);
    expect(await screen.findByRole('alert')).toHaveTextContent('L’annulation n’a pas pu être faite. Réessayez.');
    expect(screen.getByText(/Contact noté aujourd’hui/)).toBeVisible();
  });

  it('double clic : une seule demande', async () => {
    await monter({ handlers: [csrf, noter({ data: pris(), deja_note: false }, 201, 60)] });
    await userEvent.dblClick(bouton()!);
    await screen.findByText(/Contact noté/);
    expect(recues).toHaveLength(1);
  });

  it('le second clic d’un double clic n’annule pas la note à peine posée', async () => {
    await monter({ handlers: [csrf, annulation({ data: null })] }, { initial: pris() });
    fireEvent.click(annuler()!, { detail: 2 });
    await userEvent.click(annuler()!);
    await screen.findByText('Note annulée.');
    expect(recues).toHaveLength(1);
  });

  it.each([
    ['noter', {}, '/crm/contacts-pris', bouton],
    ['annuler', { initial: pris() }, '/crm/contacts-pris/:id/annuler', annuler],
  ])('réponse perdue (%s) : on ne sait pas si c’est fait', async (_geste, props, chemin, cible) => {
    await monter({ handlers: [csrf, http.post(apiUrl(chemin), () => HttpResponse.error())] }, props);
    await userEvent.click(cible()!);
    expect(await screen.findByRole('alert')).toHaveTextContent(
      'La réponse du serveur s’est perdue : nous ne savons pas si c’est fait. Réessayez : un contact n’est jamais compté deux fois.',
    );
  });

  it.each([
    ['réussie', 201, { data: pris(), deja_note: false }],
    ['refusée', 500, { message: 'Server Error' }],
  ])('autre fiche pendant une demande %s : rien de la précédente', async (_issue, status, corps) => {
    let repondre = () => {};
    const attente = new Promise<void>((r) => { repondre = r; });
    server.use(csrf, http.post(apiUrl('/crm/contacts-pris'), async () => {
      await attente;
      return HttpResponse.json(corps, { status });
    }));
    const client = createTestQueryClient();
    const fiche = (id: number) => (
      <QueryClientProvider client={client}><BoutonContactPris sujet="entreprise" id={id} initial={null} /></QueryClientProvider>
    );
    const { rerender } = render(fiche(12));
    await userEvent.click(bouton()!);
    rerender(fiche(13));
    await act(async () => { repondre(); await new Promise((r) => setTimeout(r, 100)); });
    expect(screen.getByRole('status')).toBeEmptyDOMElement();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(bouton()).toBeVisible();
  });

  it('compte sans droit : la mention reste, aucun bouton', async () => {
    await monter({ handlers: [getJson('/auth/me', { permissions: ['companies.view'] })] }, { initial: pris({ par_moi: false }) });
    await waitFor(() => { expect(annuler()).toBeNull(); });
    expect(bouton()).toBeNull();
    expect(screen.getByText('Contact noté aujourd’hui à 10:05 par Camille Exemple.')).toBeVisible();
  });

  it('compte sans droit, rien de noté : pas de bouton pour noter', async () => {
    await monter({ handlers: [getJson('/auth/me', { permissions: ['companies.view'] })] });
    await waitFor(() => { expect(bouton()).toBeNull(); });
  });
});
