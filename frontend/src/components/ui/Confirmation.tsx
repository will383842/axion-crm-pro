import { useRef, type ReactNode } from 'react';
import { Button } from './Button';
import { Modal } from './Modal';
import { useFermetureRetenue } from './useFermetureRetenue';

/**
 * Confirmer un geste dans la fenêtre du CRM (jamais celle du navigateur). `enCours` : la fenêtre attend la réponse du serveur. L'appelant la
 * ferme à la réponse, bonne ou mauvaise : un second clic, avant que le bouton soit grisé, ne refait donc rien.
 */
export function Confirmation({ titre, description, children, libelle, refus = 'Annuler', bloque = false, destructif = true, enCours = false, horsLigne = false, onConfirmer, onFermer }: {
  titre: string;
  /** La phrase sous le titre, lue avec lui. */
  description?: ReactNode;
  children?: ReactNode;
  /** Le verbe du bouton : « Supprimer », « Fusionner »… */
  libelle: string;
  /** Le bouton qui renonce. */
  refus?: string;
  /** Ce que le geste fera n'est pas encore connu : on ne le confirme pas à l'aveugle. */
  bloque?: boolean;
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
      description={description}
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>{refus}</Button>
          <Button variant={destructif ? 'destructive' : 'primary'} loading={enCours} disabled={bloque} onClick={() => { if (parti.current) return; parti.current = true; onConfirmer(); }}>{libelle}</Button>
        </>
      }
    >
      {children ? <div className="space-y-2 text-sm text-slate-700 dark:text-slate-200">{children}</div> : null}
      {retenue.avis}
    </Modal>
  );
}
