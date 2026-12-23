import { describe, it, expect, beforeEach } from 'vitest';
import { screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import userEvent from '@testing-library/user-event';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { handlers } from '@/demo/handlers/envoi/pilotage.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

describe('SantePage — Santé des envois', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('affiche le feu global, les cartes et les feux par domaine', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers });
    expect(await screen.findByRole('heading', { level: 1, name: 'Santé des envois' })).toBeVisible();
    expect(await screen.findByText('prospection-a.example')).toBeVisible();
    expect(screen.getByText('Boîtes prêtes')).toBeVisible();
    expect(screen.getAllByText(/Test du matin/i).length).toBeGreaterThan(0);
  });

  it('le domaine ambre mène à la fiche /envoi/domaines/<id>', async () => {
    const user = userEvent.setup();
    const view = await renderScreen(<SantePage />, {
      path: '/envoi/sante',
      handlers,
      landingRoutes: ['/envoi/domaines/$domaineId'],
    });
    const lien = await screen.findByRole('link', { name: /prospection-b\.example/ });
    expect(lien).toHaveAccessibleName(/Attention/);
    await user.click(lien);
    expect(view.router.state.location.pathname).toBe('/envoi/domaines/dom-b');
  });

  it('« Lancer un test » : envois fermés (palier 0), le refus 409 s’explique et rien n’est annoncé comme lancé', async () => {
    const user = userEvent.setup();
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers });
    await screen.findByText('prospection-a.example');
    await user.click(screen.getByRole('button', { name: 'Lancer un test' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/Envois fermés \(palier 0\)/);
    expect(screen.queryByText(/Test lancé à/i)).toBeNull();
  });

  it('« Lancer un test » depuis l’écran vide : le refus s’affiche, le bouton n’est jamais muet', async () => {
    const user = userEvent.setup();
    const vide = [
      http.get('*/envoi/sante', () => HttpResponse.json({ feu: 'gris', verifie_le: null, boites: [], domaines: [], serveurs: [], pauses: [], volume_jour: { envoyes: 0, possibles: 0 }, test_du_matin: { le: null, temoins_ok: 0, temoins_total: 0, etat: 'gris' }, temoins_par_fournisseur: [], envoyes_14_jours: [], alertes: 0 })),
      http.post('*/envoi/sante/test', () => HttpResponse.json({ message: 'interne' }, { status: 500 })),
    ];
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [...vide, ...handlers] });
    await screen.findByText('Aucun envoi pour l’instant');
    await user.click(screen.getByRole('button', { name: 'Lancer un test' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Le serveur a rencontré un problème.');
  });
});
