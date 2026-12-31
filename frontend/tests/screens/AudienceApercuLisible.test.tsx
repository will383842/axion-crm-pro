/**
 * « Nouveau segment » : un aperçu jamais périmé, des nombres qui disent ce qu'ils comptent, et une barre qui ramène
 * au panneau sur petit écran. Données FICTIVES.
 */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { delay, http, HttpResponse } from 'msw';

import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, recordPost } from '../msw/handlers';

const PATH = '/audiences/new';
const LANDING = [{ path: '/audiences' }, { path: '/audiences/$audienceId' }];
/** Marge couvrant l'anti-rebond de 500 ms. */
const DEBOUNCE = { timeout: 3000 } as const;
const TROP_LARGE = 'Segment trop large pour l aperçu direct : plus de 50000 organisations. Affiner les critères.';

const paris = () => screen.getAllByRole('button').find((b) => b.textContent === '75Paris') as HTMLElement;

describe('Nouveau segment — aperçu lisible', () => {
  it('un critère qui change remplace aussitôt l’ancien nombre et l’ancienne alerte par « calcul en cours »', async () => {
    const user = userEvent.setup();
    let n = 0;
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [
        http.post(apiUrl('/audiences/preview'), async () => {
          n += 1;
          if (n > 1) await delay('infinite');
          return HttpResponse.json({ companies: 111, contacts: 3 });
        }),
        http.post(apiUrl('/audiences/apercu-destinataires'), async () => {
          if (n > 1) await delay('infinite');
          return HttpResponse.json({ message: TROP_LARGE }, { status: 422 });
        }),
      ],
    });
    expect(await screen.findByText('111', {}, DEBOUNCE)).toBeVisible();
    expect(await screen.findByText(TROP_LARGE, {}, DEBOUNCE)).toBeVisible();

    await user.click(paris());

    // Tout de suite, avant même l'envoi de la nouvelle demande.
    expect(screen.queryByText('111')).toBeNull();
    expect(screen.queryByText(TROP_LARGE)).toBeNull();
    expect(screen.getAllByText('Calcul en cours…').length).toBeGreaterThan(0);
  });

  it('deux réponses dans le désordre : celle des anciens critères, arrivée après, est ignorée', async () => {
    const user = userEvent.setup();
    let n = 0;
    let tardiveRendue = false;
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [
        http.post(apiUrl('/audiences/preview'), async () => {
          n += 1;
          if (n > 1) return HttpResponse.json({ companies: 222, contacts: 2 });
          await delay(1500);
          tardiveRendue = true;
          return HttpResponse.json({ companies: 111, contacts: 1 });
        }),
      ],
    });
    await waitFor(() => { expect(n).toBe(1); }, DEBOUNCE);
    await user.click(paris());
    expect(await screen.findByText('222', {}, DEBOUNCE)).toBeVisible();
    await waitFor(() => { expect(tardiveRendue).toBe(true); }, DEBOUNCE);
    await new Promise((fin) => setTimeout(fin, 100));
    expect(screen.getByText('222')).toBeVisible();
    expect(screen.queryByText('111')).toBeNull();
  });

  it('les destinataires disent « retenues », sans promettre un message', async () => {
    await renderScreen(<AudienceBuilderPage />, { path: PATH, landingRoutes: LANDING });
    expect(await screen.findByText('retenues, selon votre réglage', {}, DEBOUNCE)).toBeVisible();
    expect(screen.queryByText('recevraient un message')).toBeNull();
    expect(screen.getByText(/ils peuvent différer des nombres ci-dessus/)).toBeVisible();
  });

  it('chaque case dit ce qu’elle compte, entreprise par entreprise', async () => {
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [recordPost('/audiences/preview', {
        companies: 8, contacts: 0,
        personnes: 0, entreprises_avec_personne: 0, adresses_generales_seules: 0, sans_adresse_utilisable: 8,
      }).handler, getJson('/listes-manuelles', { data: [] })],
    });
    const detail = await screen.findByRole('list', { name: 'Détail des contacts' }, DEBOUNCE);
    expect(detail).toHaveTextContent('0 personne nommée avec une adresse, dans 0 entreprise');
    expect(detail).toHaveTextContent('0 entreprise avec une adresse générale seulement, aucune adresse de personne');
    expect(detail).toHaveTextContent('8 entreprises sans adresse à qui écrire (aucune, pas encore vérifiée, ou refusée)');
    expect(screen.getByText(/« Contactables » : une adresse a été trouvée/)).toBeVisible();
  });

  it('une barre fixe rappelle les deux nombres et ramène au panneau', async () => {
    const user = userEvent.setup();
    const defiler = vi.fn();
    Element.prototype.scrollIntoView = defiler;
    // Petit écran : le banc dit « grand » par défaut.
    const avant = window.matchMedia;
    window.matchMedia = (requete: string) => ({ matches: requete === '(max-width: 1024px)', media: requete, addEventListener: () => {}, removeEventListener: () => {} }) as unknown as MediaQueryList;
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [recordPost('/audiences/preview', { companies: 8, contacts: 1 }).handler],
    });
    const barre = await screen.findByRole('button', { name: /8 entreprises · 1 contact : revenir à l’aperçu/ }, DEBOUNCE);
    await user.click(barre);
    await waitFor(() => { expect(defiler).toHaveBeenCalled(); });
    expect(screen.getByRole('complementary', { name: 'Aperçu en direct' })).toHaveFocus();
    window.matchMedia = avant;
  });
});
