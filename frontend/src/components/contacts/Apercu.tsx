import { useEffect, useRef, type ReactNode } from 'react';
import { Link } from '@tanstack/react-router';
import { X } from 'lucide-react';
import { IconButton, Modal, classesBouton } from '@/components/ui';
import type { Ligne } from './types';

/** Le cadre de l'aperçu : à droite de la liste sur grand écran, sinon dans une fenêtre. */
export function Apercu({ ligne, enFenetre, fermer, children }: { ligne: Ligne; enFenetre: boolean; fermer: () => void; children: ReactNode }) {
  const cadre = useRef<HTMLElement>(null);
  useEffect(() => { cadre.current?.focus({ preventScroll: true }); }, [ligne.cle]);
  const corps = (
    <>
      {children}
      <Link to={ligne.fiche.to as never} params={ligne.fiche.params as never} className={`${classesBouton('secondary', 'lg')} mt-4 w-full`}>Voir la fiche complète</Link>
    </>
  );
  if (enFenetre) {
    return <Modal open onClose={fermer} title={ligne.nom} size="lg"><div className="max-h-[70vh] overflow-y-auto">{corps}</div></Modal>;
  }
  return (
    <aside ref={cadre} tabIndex={-1} aria-label="Aperçu" onKeyDown={(e) => { if (e.key === 'Escape') fermer(); }}
      className="sticky top-4 w-[21rem] shrink-0 max-h-[calc(100vh-2rem)] overflow-y-auto rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
      <div className="mb-3 flex items-start justify-between gap-2">
        <h2 className="text-xl font-extrabold break-words">{ligne.nom}</h2>
        <IconButton label="Fermer l’aperçu" onClick={fermer} size="sm"><X className="h-4 w-4" aria-hidden /></IconButton>
      </div>
      {corps}
    </aside>
  );
}
