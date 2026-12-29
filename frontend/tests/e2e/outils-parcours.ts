/** Outils des parcours d'écrans : compte simulé avec ses droits, réponses du serveur par route. Données fictives, aucune requête ne part. */
import type { Page, Request, Route } from '@playwright/test';
import { session } from './outils-ecran';

export const MOI = 'u1';

/** Une réponse pour UNE route (chemin exact après `/api/v1`, sans la requête). La dernière posée l'emporte. */
export async function repondre(page: Page, methode: string, chemin: string, reponse: (route: Route, requete: Request) => Promise<void> | void) {
  await page.route(
    (url) => url.pathname === `/api/v1${chemin}`,
    (route) => (route.request().method() === methode ? reponse(route, route.request()) : route.fallback()),
  );
}

/** Connecté avec ce rôle, console ouverte, CRM et Envoi actifs. */
export async function compte(page: Page, role: 'owner' | 'admin' = 'owner') {
  await session(page);
  await repondre(page, 'GET', '/auth/me', (route) =>
    route.fulfill({ json: { user: { id: MOI, email: 'zz@example.invalid', name: 'ZZ', current_workspace_id: 'w1', onboarding_tour_completed_at: '2026-01-01T00:00:00Z' }, roles: [role] } }),
  );
  await repondre(page, 'GET', '/config/features', (route) =>
    route.fulfill({ json: { console_v2: true, universes: { business: true, vivier: true, apporteurs: true }, produits: { crm: 'actif', envoi: 'actif' }, lectures: { a_valider: true } } }),
  );
}
