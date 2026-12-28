import { useRef, type ReactNode } from 'react';
import { Button } from './Button';
import { Modal } from './Modal';
import { useFermetureRetenue } from './useFermetureRetenue';

/**
 * Confirmer un geste dans la fenêtre du CRM (jamais celle du navigateur). `enCours` : la fenêtre attend la réponse du serveur. L'appelant la
 * ferme à la réponse, bonne ou mauvaise : un second clic, avant que le bouton soit grisé, ne refait donc rien.
 */
export function Confirmation({ titre, children, libelle, destructif = true, enCours = false, horsLigne = false, onConfirmer, onFermer }: {
  titre: string;
  children: ReactNode;
  /** Le verbe du bouton : « Supprimer », « Fusionner »… */
  libelle: string;
  destructif?: boolean;
  enCours?: boolean;
  /** `isPaused` de l'envoi. */
  horsLigne?: boolean;
  onConfirmer: () => void;
  onFermer: () => void;
}) {
  const parti = useRef(false);
  const retenue = useFermetureRetenue(enCours, onFermer, horsLigne);
  return (
    <Modal
      open
      onClose={retenue.fermer}
      title={titre}
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button variant={destructif ? 'destructive' : 'primary'} loading={enCours} onClick={() => { if (parti.current) return; parti.current = true; onConfirmer(); }}>{libelle}</Button>
        </>
      }
    >
      <div className="space-y-2 text-sm text-slate-700 dark:text-slate-200">{children}</div>
      {retenue.avis}
    </Modal>
  );
}
