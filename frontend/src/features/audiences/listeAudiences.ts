/**
 * LA LISTE DES AUDIENCES — une seule requête, partagée par l'écran Audiences
 * et par le bloc « Mes audiences » de l'accueil (03/10/2026).
 *
 * Même clé de cache, même fonction : l'accueil réutilise la réponse déjà
 * chargée par l'écran (et inversement), sans second appel ni seconde forme.
 */
import { api } from '@/lib/api';
import type { EmailAudience } from './AudiencesListPage';

export interface AudiencesListResponse {
  data: EmailAudience[];
  /**
   * `true` quand le serveur n'a PAS PU lire les audiences (il rend alors une
   * liste vide) : ce n'est pas « aucune audience ».
   */
  degraded?: boolean;
}

export const AUDIENCES_KEY = ['audiences'] as const;

export async function chargerAudiences(): Promise<AudiencesListResponse> {
  return (await api.get<AudiencesListResponse>('/audiences')).data;
}

export type SuiviMiseAJour = Pick<EmailAudience, 'is_active' | 'auto_refresh' | 'refreshed_at' | 'created_at'>;

/** Au-delà, la mise à jour de 4 h ET le rattrapage de 8 h 30 ont été manqués. */
const HEURES_SANS_MISE_A_JOUR = 30;

/** Jamais mis à jour : on compte depuis la création, un segment créé aujourd'hui n'a manqué aucune nuit. */
export function nuitManquee(s: SuiviMiseAJour, maintenant = Date.now()): boolean {
  if (!s.is_active || !s.auto_refresh) return false;
  return maintenant - new Date(s.refreshed_at ?? s.created_at).getTime() > HEURES_SANS_MISE_A_JOUR * 3_600_000;
}
