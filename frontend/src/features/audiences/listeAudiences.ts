/**
 * LA LISTE DES AUDIENCES — une seule requête, partagée par l'écran Audiences
 * et par le bloc « Mes audiences » de l'accueil (03/10/2026).
 *
 * Même clé de cache, même fonction : l'accueil réutilise la réponse déjà
 * chargée par l'écran (et inversement), sans second appel ni seconde forme.
 */
import { estConflitDeVersion } from '@/lib/version';
import { api, messageApiLisible } from '@/lib/api';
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

/**
 * De quoi un segment est fait, avec les mêmes mots partout (accueil, liste, fiche). `member_count` compte des lignes, pas des
 * entreprises : il ne sert que si le serveur n'a pas pu détailler.
 */
export function libelleMembres(s: Pick<EmailAudience, 'member_count' | 'composition'>): string {
  const n = (v: number, mot: string) => `${v.toLocaleString('fr-FR')} ${mot}${v > 1 ? 's' : ''}`;
  return s.composition
    ? `${n(s.composition.entreprises, 'entreprise')}, ${n(s.composition.contacts, 'contact')}`
    : n(s.member_count, 'membre');
}

export type SuiviMiseAJour = Pick<EmailAudience, 'is_active' | 'auto_refresh' | 'refreshed_at' | 'created_at' | 'calcul_en_cours_depuis' | 'derniere_mise_a_jour_connue'>;

/** La date du segment, sinon celle du journal ; null : pas connue (cela ne prouve pas « jamais »). */
export const derniereConnue = (s: SuiviMiseAJour): string | null => s.refreshed_at ?? s.derniere_mise_a_jour_connue ?? null;

/** Un grand segment se calcule après la réponse du serveur : le clic lance, il ne termine pas. */
export const messageApresClic = (s: SuiviMiseAJour | undefined): string => (s?.calcul_en_cours_depuis ? 'Mise à jour lancée' : 'Segment mis à jour');

/** Au-delà, la mise à jour de 4 h ET le rattrapage de 7 h 30 ont été manqués. */
const HEURES_SANS_MISE_A_JOUR = 30;

/** Sans date : on compte depuis la création, un segment créé aujourd'hui n'a manqué aucune nuit. */
export function nuitManquee(s: SuiviMiseAJour, maintenant = Date.now()): boolean {
  if (!s.is_active || !s.auto_refresh) return false;
  return maintenant - new Date(s.refreshed_at ?? s.created_at).getTime() > HEURES_SANS_MISE_A_JOUR * 3_600_000;
}

/** « Mettre à jour » ou réglage de nuit refusé : le segment a changé depuis sa lecture, ou autre motif du serveur. */
export function messageEchecSegment(e: unknown, defaut: string): string {
  return estConflitDeVersion(e) ? 'Ce segment a été modifié entre-temps. Vérifiez-le, puis recommencez.' : messageApiLisible(e) ?? defaut;
}
