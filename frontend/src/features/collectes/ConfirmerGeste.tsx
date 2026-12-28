/** Fenêtre de confirmation avant un geste sur une collecte (fiche et liste). */
import type { ReactNode } from 'react';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';

const TEXTES = {
  annuler: { titre: 'Annuler définitivement cette collecte ?', description: 'Une collecte annulée ne peut pas être reprise.', refus: 'Garder la collecte', accord: 'Annuler la collecte' },
  supprimer: { titre: 'Supprimer cette collecte ?', description: 'Le brouillon disparaît de la liste. Aucun bouton ne permet de le retrouver.', refus: 'Garder la collecte', accord: 'Supprimer la collecte' },
  lancer: { titre: 'Lancer cette collecte ?', description: 'Elle interroge des services extérieurs et se poursuit en arrière-plan.', refus: 'Ne pas lancer', accord: 'Lancer la collecte' },
} as const;

export function ConfirmerGeste({ geste, ouverte, enCours, horsLigne, onConfirmer, onFermer, children }: {
  geste: keyof typeof TEXTES;
  ouverte: boolean;
  enCours: boolean;
  horsLigne: boolean;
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
          <Button variant={geste === 'lancer' ? 'primary' : 'destructive'} loading={enCours} onClick={onConfirmer}>{t.accord}</Button>
        </>
      }
    >
      {children}
      {retenue.avis}
    </Modal>
  );
}
