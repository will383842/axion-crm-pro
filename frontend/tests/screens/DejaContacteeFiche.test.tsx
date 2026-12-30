/** Fiche entreprise : la carte « Envois reçus » avec et sans envoi, et quand la lecture échoue. Données FICTIVES. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { EnvoisRecusCard } from '@/features/companies/components/EnvoisRecusCard';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const moi = getJson('/auth/me', { roles: ['owner'], permissions: ['companies.view'] });
const monter = (envois: Parameters<typeof EnvoisRecusCard>[0]['envois']) =>
  renderScreen(<EnvoisRecusCard companyId={1} envois={envois} />, { path: '/companies', handlers: [moi], landingRoutes: ['/envoi/campagnes/nouvelle', '/envoi/sante/chercher'] });

describe('fiche entreprise : envois reçus', () => {
  it('avec envois : campagne, message, état, date avec l’année, personne et réponse', async () => {
    await monter([{ campagne: 'Campagne ZZ', message: 'Relance 1', statut: 'Parti', le: '2026-11-05T10:00:00+00:00', reponse: 'reçue', personne: 'Alex ZZDurand' }]);
    expect(screen.getByText('Campagne ZZ · Relance 1')).toBeInTheDocument();
    expect(screen.getByText('Parti · 5 nov. 2026 · Alex ZZDurand')).toBeInTheDocument();
    expect(screen.getByText('Réponse : reçue')).toBeInTheDocument();
  });

  it('sans envoi : « Aucun envoi »', async () => {
    await monter([]);
    expect(screen.getByText('Aucun envoi pour cette entreprise.')).toBeInTheDocument();
  });

  it('lecture en panne : c’est dit, jamais « Aucun envoi »', async () => {
    await monter(null);
    expect(screen.getByRole('alert')).toHaveTextContent('Les envois n’ont pas pu être lus');
    expect(screen.queryByText(/Aucun envoi/)).toBeNull();
  });
});
