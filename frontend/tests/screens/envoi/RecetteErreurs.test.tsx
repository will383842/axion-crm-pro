/** Recette « envoi » : les refus et les pannes du serveur se lisent, sans texte technique ni silence. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { messageDErreur } from '@/features/envoi/conformite/composants/commun';
import { ConnexionCrmPage } from '@/features/envoi/reglages/ConnexionCrmPage';
import { DestinatairesPage } from '@/features/envoi/conformite/DestinatairesPage';
import { DomainePage } from '@/features/envoi/infrastructure/DomainePage';
import { renderScreen } from '../../helpers/renderScreen';

describe('pannes et refus du serveur', () => {
  it('une panne imprévue ne montre jamais le texte technique ; un refus 4xx le montre', () => {
    expect(messageDErreur({ response: { status: 500, data: { message: 'Server Error' } } }, 'Réessayez.')).toBe('Réessayez.');
    expect(messageDErreur({ response: { status: 422, data: { message: 'Adresse invalide.' } } }, 'Réessayez.')).toBe('Adresse invalide.');
  });

  it('« Tester la connexion » en panne le dit', async () => {
    await renderScreen(<ConnexionCrmPage />, {
      path: '/envoi/reglages/connexion-crm',
      handlers: [
        http.get('*/envoi/reglages/connexion-crm', () => HttpResponse.json({ adaptateur: 'interne', etat: 'gris', derniere_synchro_le: null, contacts_vus: 0, ce_qui_passe: [], ce_qui_ne_passe_pas: [] })),
        http.post('*/envoi/reglages/connexion-crm/tester', () => HttpResponse.json({ message: 'Server Error' }, { status: 500 })),
      ],
    });
    await userEvent.click(screen.getByRole('button', { name: 'Tester la connexion' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Le test n’a pas pu se faire.');
  });

  it('carnet indisponible (409) : la raison du serveur, pas « filtre invalide »', async () => {
    const message = 'Le carnet de destinataires n’est pas disponible.';
    await renderScreen(<DestinatairesPage />, {
      path: '/envoi/campagnes/destinataires',
      handlers: [http.get('*/envoi/carnet', () => HttpResponse.json({ error: 'carnet_indisponible', message }, { status: 409 }))],
    });
    expect(await screen.findByText(message)).toBeVisible();
    expect(screen.queryByText(/filtre invalide/)).toBeNull();
  });

  it('un domaine introuvable n’offre pas « Relire le dernier contrôle DNS »', async () => {
    await renderScreen(<DomainePage />, {
      path: '/envoi/domaines/$domaineId',
      url: '/envoi/domaines/999999',
      handlers: [http.get('*/envoi/domaines/999999', () => HttpResponse.json({ message: 'Introuvable' }, { status: 404 }))],
    });
    await screen.findByText('Ressource introuvable');
    expect(screen.queryByRole('button', { name: 'Relire le dernier contrôle DNS' })).toBeNull();
  });
});
