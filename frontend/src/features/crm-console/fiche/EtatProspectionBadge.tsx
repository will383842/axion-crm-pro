/** Lot 3 F9 — état de prospection : calculé par le serveur à chaque lecture, seulement traduit ici. */
import { StatusPill, type StatusTone } from '@/components/ui';
import type { EtatProspection } from '@/features/contacts/ajout-rapide/types';

const ETATS: Record<EtatProspection, { libelle: string; ton: StatusTone }> = {
  efface: { libelle: 'Effacée', ton: 'neutral' },
  ecarte: { libelle: 'À l’écart', ton: 'danger' },
  cliente: { libelle: 'Cliente', ton: 'success' },
  demande: { libelle: 'Première demande', ton: 'success' },
  repondu: { libelle: 'A répondu', ton: 'info' },
  contacte: { libelle: 'Contactée', ton: 'info' },
  en_file: { libelle: 'En file', ton: 'pending' },
  a_contacter: { libelle: 'À contacter', ton: 'neutral' },
};

export function EtatProspectionBadge({ etat }: { etat: EtatProspection }) {
  return (
    <span role="group" aria-label="État de prospection">
      <StatusPill tone={ETATS[etat].ton}>{ETATS[etat].libelle}</StatusPill>
    </span>
  );
}
