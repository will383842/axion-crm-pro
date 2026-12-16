/**
 * V1-11 (lot 2) — « une panne ne s'affiche jamais comme vide », sur trois écrans
 * du ciblage manuel et de l'ajout de contact :
 * - ListesDeLaFiche : « n'est dans aucune liste » ne doit pas mentir sous 500.
 * - AjouterAUneListe : un sélecteur vide ne doit pas cacher l'échec de lecture.
 * - AjoutRapideContact : « aucun doublon » ne doit pas être affirmé quand la
 *   recherche de doublons a échoué.
 * Sous-chaînes SANS ACCENT (voir `etats-erreur.test.tsx`). Nouveaux essais
 * React Query coupés par le rendu de test : un 500 s'affiche tout de suite.
 */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ListesDeLaFiche } from '@/features/listes/ListesDeLaFiche';
import { AjouterAUneListe } from '@/features/listes/AjouterAUneListe';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';

import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const TEXTE_PANNE = 'serveur est en panne';
const texteEcran = (): string => document.body.textContent ?? '';
const en500 = (api: string) => http.get(apiUrl(api), () => new HttpResponse(null, { status: 500 }));

describe('ListesDeLaFiche', () => {
  const rendre = () => <ListesDeLaFiche companyId={1} contacts={[]} />;

  it('TEMOIN — 200 liste vide : « aucune liste », pas de panne', async () => {
    await renderScreen(rendre(), { path: '/companies/1', handlers: [getJson('/listes-manuelles', { data: [] })] });
    await waitFor(() => expect(texteEcran()).toContain('dans aucune liste'));
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
  });

  it('500 — nomme la panne, propose Réessayer, ne dit pas « aucune liste »', async () => {
    await renderScreen(rendre(), { path: '/companies/1', handlers: [en500('/listes-manuelles')] });
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_PANNE));
    expect(texteEcran()).toContain('code HTTP 500');
    expect(texteEcran()).not.toContain('dans aucune liste');
    // La carte embarque aussi « Ajouter à une liste », qui signale sa propre lecture.
    expect(screen.getAllByRole('button', { name: 'Réessayer' }).length).toBeGreaterThanOrEqual(1);
  });
});

describe('AjouterAUneListe', () => {
  const rendre = () => <AjouterAUneListe companyIds={[1]} />;

  it('TEMOIN — 200 : aucune alerte', async () => {
    await renderScreen(rendre(), { path: '/entreprises', handlers: [getJson('/listes-manuelles', { data: [] })] });
    await waitFor(() => expect(screen.getByLabelText('Liste manuelle')).toBeTruthy());
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('500 — nomme la panne avec Réessayer', async () => {
    await renderScreen(rendre(), { path: '/entreprises', handlers: [en500('/listes-manuelles')] });
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_PANNE));
    expect(texteEcran()).toContain('code HTTP 500');
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeTruthy();
  });
});

describe('AjoutRapideContact — recherche de doublons', () => {
  const rendre = () => <AjoutRapideContact open onClose={() => {}} />;
  const saisirEmail = async () => {
    await userEvent.type(await screen.findByLabelText(/E-mail/), 'jeanne@exemple.test');
  };

  it('TEMOIN — 200 sans doublon : ni panne ni alerte', async () => {
    await renderScreen(rendre(), { path: '/contacts', handlers: [getJson('/crm/contacts/doublons', { data: [] })] });
    await saisirEmail();
    await new Promise((r) => setTimeout(r, 600));
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
    expect(texteEcran()).not.toContain('existe peut-être déjà');
  });

  it('500 — dit que la vérification a échoué, avec Réessayer', async () => {
    await renderScreen(rendre(), { path: '/contacts', handlers: [en500('/crm/contacts/doublons')] });
    await saisirEmail();
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_PANNE), { timeout: 3000 });
    expect(texteEcran()).toContain('code HTTP 500');
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeTruthy();
  });
});
