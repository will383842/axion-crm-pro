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

  it('« Lancer un test » est grisé, avec sa raison, écran vide compris : le serveur le refuse toujours', async () => {
    const vide = http.get('*/envoi/sante', () => HttpResponse.json({ feu: 'gris', verifie_le: null, boites: [], domaines: [], serveurs: [], pauses: [], volume_jour: { envoyes: 0, possibles: 0 }, test_du_matin: { le: null, temoins_ok: 0, temoins_total: 0, etat: 'gris' }, temoins_par_fournisseur: [], envoyes_14_jours: [], alertes: 0 }));
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [vide, ...handlers] });
    await screen.findByText('Aucun envoi pour l’instant');
    const bouton = screen.getByRole('button', { name: 'Lancer un test' });
    expect(bouton).toBeDisabled();
    expect(bouton).toHaveAccessibleDescription('Fermé pour l’instant : aucun message d’essai ne part.');
  });

  const santeGrise = http.get('*/envoi/sante', () => HttpResponse.json({ feu: 'gris', verifie_le: null, boites: [], domaines: [{ id: 'dom-z', nom: 'z.example', etat: 'gris', dmarc: null, listes_noires: 0, boites: 0, chauffe: null }], serveurs: [], pauses: [], volume_jour: { envoyes: 0, possibles: 0 }, test_du_matin: { le: null, temoins_ok: 0, temoins_total: 0, etat: 'gris' }, temoins_par_fournisseur: [], envoyes_14_jours: [], rythme_messageries: [], alertes: 0 }));
  const etat = (envoi_reel: boolean) => http.get('*/envoi/etat', () => HttpResponse.json({ etat: 'actif', feu: 'gris', depuis: '2026-01-01T00:00:00Z', par: null, motif: null, envoi_reel }));

  it('envoi réel éteint : l’écran dit « éteints », pas « inconnu »', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [santeGrise, etat(false), ...handlers] });
    expect(await screen.findByText('Envois éteints')).toBeVisible();
    const bandeau = screen.getByText('Envois éteints').closest('[role="status"]');
    expect(bandeau).toHaveTextContent('Éteints');
    expect(bandeau).not.toHaveTextContent(/inconnu/i);
    expect(screen.queryByText('État des envois inconnu')).toBeNull();
  });

  it('envoi réel actif et feu gris : l’écran ne dit pas « éteints »', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [santeGrise, etat(true), ...handlers] });
    expect(await screen.findByText('État des envois inconnu')).toBeVisible();
    expect(screen.queryByText('Envois éteints')).toBeNull();
  });


  it('comptage en panne : l’écran le dit et ne montre pas zéro', async () => {
    const panne = http.get('*/envoi/sante', () => HttpResponse.json({ feu: 'gris', verifie_le: null, boites: [], domaines: [], serveurs: [], pauses: [], volume_jour: { envoyes: 0, possibles: 0 }, test_du_matin: { le: null, temoins_ok: 0, temoins_total: 0, etat: 'gris' }, temoins_par_fournisseur: [], envoyes_14_jours: [], rythme_messageries: [], alertes: 0, apporteurs_non_proteges: null, apporteurs_comptage_en_panne: true }));
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [panne, ...handlers] });
    expect(await screen.findByRole('alert')).toHaveTextContent('Apporteurs non protégés : comptage en panne.');
    expect(screen.queryByText(/Apporteurs non protégés : 0/)).not.toBeInTheDocument();
  });
});
