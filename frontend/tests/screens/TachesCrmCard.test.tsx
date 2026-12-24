/**
 * Cartes « Tâches du CRM » et « Étiquettes » de la fiche entreprise (lot A4).
 * Les tâches et étiquettes restent dans le CRM : on vérifie les appels exacts.
 */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { TachesCrmCard } from '@/features/companies/components/TachesCrmCard';
import { EtiquettesCard } from '@/features/companies/components/EtiquettesCard';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse, getJson, getStatus, recordPost } from '../msw/handlers';

const PATH = '/companies/$companyId';

describe('TachesCrmCard', () => {
  const TACHES = {
    data: [
      { id: 7, title: 'Rappeler la direction', content: null, due_at: '2026-11-15T00:00:00Z', done_at: null, done: false },
      { id: 8, title: 'Envoyer le devis', content: null, due_at: null, done_at: '2026-10-01T00:00:00Z', done: true },
    ],
  };

  it('liste les tâches et marque une tâche comme faite', async () => {
    const terminer = recordPost('/companies/42/taches/7/terminer', { done: true });
    await renderScreen(<TachesCrmCard companyId={42} />, {
      path: PATH,
      url: '/companies/42',
      handlers: [getJson('/companies/42/taches', TACHES), terminer.handler],
    });

    expect(await screen.findByText('Rappeler la direction')).toBeVisible();
    expect(screen.getByText(/À faire avant le/)).toBeVisible();
    expect(screen.getByText('Faite')).toBeVisible();
    // La tâche déjà faite n'offre pas de second « Marquer comme faite ».
    expect(screen.getAllByRole('button', { name: /Marquer comme faite/ })).toHaveLength(1);

    await userEvent.click(screen.getByRole('button', { name: /Marquer comme faite/ }));
    await waitFor(() => expect(terminer.bodies).toHaveLength(1));
  });

  it('erreur 500 : message d’erreur et « Réessayer », jamais « Aucune tâche »', async () => {
    await renderScreen(<TachesCrmCard companyId={42} />, {
      path: PATH,
      url: '/companies/42',
      handlers: [getStatus('/companies/42/taches', 500)],
    });

    expect(await screen.findByRole('alert')).toHaveTextContent('Impossible de charger les tâches.');
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(screen.queryByText('Aucune tâche pour cette entreprise.')).not.toBeInTheDocument();
  });

  it('« Ajouter une tâche CRM » envoie l’intitulé et l’échéance', async () => {
    const ajout = recordPost('/companies/42/taches', { activity_id: 9 }, 201);
    await renderScreen(<TachesCrmCard companyId={42} />, {
      path: PATH,
      url: '/companies/42',
      handlers: [getJson('/companies/42/taches', { data: [] }), ajout.handler],
    });

    expect(await screen.findByText('Aucune tâche pour cette entreprise.')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter une tâche CRM' }));
    await userEvent.type(screen.getByLabelText('Intitulé de la tâche'), 'Relancer');
    await userEvent.type(screen.getByLabelText('Avant le'), '2026-11-20');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));

    await waitFor(() => expect(ajout.bodies).toHaveLength(1));
    expect(ajout.bodies[0]).toEqual({ title: 'Relancer', due_at: '2026-11-20' });
  });
});

describe('EtiquettesCard', () => {
  const REFERENTIEL = {
    data: [
      { id: 1, slug: 'vip', name: 'VIP', color: null, category: 'custom', kind: 'manual', is_locked: false },
      { id: 2, slug: 'salon', name: 'Salon', color: null, category: 'custom', kind: 'manual', is_locked: false },
      { id: 3, slug: 'src:insee', name: 'Source INSEE', color: null, category: 'source', kind: 'system', is_locked: true },
      { id: 4, slug: 'src:console', name: 'Source console', color: null, category: 'source', kind: 'system', is_locked: false },
    ],
  };

  /** Comme le serveur : `posables` retire les verrouillées et les étiquettes de provenance. */
  const referentielFiltre = http.get(apiUrl('/tags'), ({ request }) =>
    HttpResponse.json({ data: new URL(request.url).searchParams.get('posables') === '1' ? REFERENTIEL.data.filter((t) => !t.is_locked && !t.slug.startsWith('src:')) : REFERENTIEL.data }));

  it('ajoute une étiquette du référentiel via l’action de masse à un élément', async () => {
    const bulk = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await renderScreen(<EtiquettesCard companyId={42} etiquettes={[{ id: 1, slug: 'vip', name: 'VIP' }]} />, {
      path: PATH,
      url: '/companies/42',
      handlers: [referentielFiltre, bulk.handler],
    });

    expect(screen.getByText('Étiquettes (propres au CRM, non synchronisées)')).toBeVisible();
    // Le serveur écarte les verrouillées et les « src: » (`posables`, gardé par `EcransLentsTest`) ; la carte le DEMANDE.
    await userEvent.type(screen.getByRole('combobox', { name: 'Étiquette à ajouter' }), 'a');
    await screen.findByRole('option', { name: 'Salon' });
    // Déjà posée : non proposée.
    expect(screen.queryByRole('option', { name: 'VIP' })).not.toBeInTheDocument();
    expect(screen.queryByRole('option', { name: 'Source INSEE' })).not.toBeInTheDocument();
    // Une étiquette « src: » n'est jamais proposée, même non verrouillée.
    expect(screen.queryByRole('option', { name: 'Source console' })).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('option', { name: 'Salon' }));
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => expect(bulk.bodies).toHaveLength(1));
    expect(bulk.bodies[0]).toEqual({ ids: [42], tag: 'salon', action: 'add' });
  });

  it('retire le lien avec l’entreprise (action remove), pas l’étiquette', async () => {
    const bulk = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await renderScreen(<EtiquettesCard companyId={42} etiquettes={[{ id: 1, slug: 'vip', name: 'VIP' }]} />, {
      path: PATH,
      url: '/companies/42',
      handlers: [getJson('/tags', REFERENTIEL), bulk.handler],
    });

    await userEvent.click(screen.getByRole('button', { name: "Retirer l'étiquette VIP" }));
    await waitFor(() => expect(bulk.bodies).toHaveLength(1));
    expect(bulk.bodies[0]).toEqual({ ids: [42], tag: 'vip', action: 'remove' });
  });
});

describe('EtiquettesCard — liste indisponible', () => {
  it('dit que la recherche n’a pas abouti quand /tags répond 500, jamais « aucune étiquette »', async () => {
    await renderScreen(<EtiquettesCard companyId={42} etiquettes={[]} />, {
      path: PATH,
      url: '/companies/42',
      handlers: [getStatus('/tags', 500)],
    });

    await userEvent.type(screen.getByRole('combobox', { name: 'Étiquette à ajouter' }), 'zone');
    expect(await screen.findByText(/La recherche n’a pas abouti/)).toBeVisible();
    expect(screen.queryByText('Aucune étiquette de ce nom.')).toBeNull();
  });
});
