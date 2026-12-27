/** Fenêtre de confirmation avant d'annuler une collecte (fiche et liste). */
import { Button, Modal, useFermetureRetenue } from '@/components/ui';

export function ConfirmerAnnulation({ ouverte, enCours, horsLigne, onConfirmer, onFermer }: {
  ouverte: boolean;
  enCours: boolean;
  horsLigne: boolean;
  onConfirmer: () => void;
  onFermer: () => void;
}) {
  const retenue = useFermetureRetenue(enCours, onFermer, horsLigne);
  return (
    <Modal
      open={ouverte}
      onClose={retenue.fermer}
      title="Annuler définitivement cette collecte ?"
      description="Une collecte annulée ne peut pas être reprise."
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Garder la collecte</Button>
          <Button variant="destructive" loading={enCours} onClick={onConfirmer}>Annuler la collecte</Button>
        </>
      }
    >
      {retenue.avis}
    </Modal>
  );
}
