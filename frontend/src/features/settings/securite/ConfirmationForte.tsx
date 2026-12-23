import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { brancherConfirmation, type DemandeConfirmation } from '@/lib/confirmation-forte';
import { DemandeCode } from './DemandeCode';

/** ENV-L4B — fenêtre unique de confirmation forte, montée à la racine. En portail : elle passe au-dessus d'un dialogue déjà ouvert. */
export function ConfirmationForte() {
  const [demande, setDemande] = useState<(DemandeConfirmation & { repondre: (code: string | null) => void }) | null>(null);

  useEffect(
    () =>
      brancherConfirmation(
        (d) =>
          new Promise((resolve) => {
            setDemande((precedente) => {
              precedente?.repondre(null); // une seule demande à la fois : la plus ancienne est abandonnée
              return { ...d, repondre: resolve };
            });
          }),
      ),
    [],
  );

  if (demande === null) return null;
  const repondre = (code: string | null) => {
    setDemande(null);
    demande.repondre(code);
  };

  return createPortal(
    <DemandeCode
      titre="Confirmer ce geste"
      description={demande.message}
      libelleAction="Confirmer"
      methode={demande.methode}
      onClose={() => repondre(null)}
      onConfirmer={(code) => {
        repondre(code);
        return Promise.resolve();
      }}
    />,
    document.body,
  );
}
