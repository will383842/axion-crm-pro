/** Fenêtre de confirmation avant un geste sur une collecte (fiche et liste). */
import type { ReactNode } from 'react';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import type { Campaign } from './types';

const TEXTES = {
  annuler: { titre: 'Annuler définitivement cette collecte ?', description: 'Une collecte annulée ne peut pas être reprise.', refus: 'Garder la collecte', accord: 'Annuler la collecte' },
  supprimer: { titre: 'Supprimer cette collecte ?', description: 'Le brouillon disparaît de la liste. Aucun bouton ne permet de le retrouver.', refus: 'Garder la collecte', accord: 'Supprimer la collecte' },
  lancer: { titre: 'Lancer cette collecte ?', description: 'Elle interroge des services extérieurs et se poursuit en arrière-plan.', refus: 'Ne pas lancer', accord: 'Lancer la collecte' },
  reprendre: { titre: 'Reprendre cette collecte ?', description: 'Elle repart là où elle s’était arrêtée et interroge des services extérieurs.', refus: 'Laisser en pause', accord: 'Reprendre la collecte' },
} as const;

/** Ce qui sera vraiment collecté : des départements, ceux d'une région compris, chacun compté une fois. `collecte` vient de la fiche. */
export function AmpleurCollecte({ collecte }: { collecte: Pick<Campaign, 'zones' | 'max_companies'> }) {
  const codes = new Set(collecte.zones.flatMap((z) => (z.type === 'department' ? [z.code] : z.departements ?? [])));
  return (
    <p className="text-sm text-slate-600 dark:text-slate-300">
      {codes.size} département{codes.size > 1 ? 's' : ''}, au plus {collecte.max_companies.toLocaleString('fr-FR')} entreprises au total.
      {collecte.zones.some((z) => z.type === 'city') ? ' Les villes choisies ne seront pas collectées.' : ''}
    </p>
  );
}

export function ConfirmerGeste({ geste, ouverte, enCours, horsLigne, bloque = false, onConfirmer, onFermer, children }: {
  geste: keyof typeof TEXTES;
  ouverte: boolean;
  enCours: boolean;
  horsLigne: boolean;
  /** Ce que le geste fera n'est pas encore connu : on ne le confirme pas à l'aveugle. */
  bloque?: boolean;
  onConfirmer: () => void;
  onFermer: () => void;
  children?: ReactNode;
}) {
  const retenue = useFermetureRetenue(enCours, onFermer, horsLigne);
  const t = TEXTES[geste];
  return (
    <Modal
      open={ouverte}
      onClose={retenue.fermer}
      title={t.titre}
      description={t.description}
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>{t.refus}</Button>
          <Button variant={geste === 'lancer' || geste === 'reprendre' ? 'primary' : 'destructive'} loading={enCours} disabled={bloque} onClick={onConfirmer}>{t.accord}</Button>
        </>
      }
    >
      {children}
      {retenue.avis}
    </Modal>
  );
}
