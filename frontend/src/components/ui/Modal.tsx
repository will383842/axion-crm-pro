import type { ReactNode } from 'react';
import { useEffect, useId } from 'react';
import { cn } from './cn';
import { IconButton } from './IconButton';
import { usePiegeFocus } from './useFocusTrap';

export interface ModalProps {
  open: boolean;
  onClose: () => void;
  title?: ReactNode;
  description?: ReactNode;
  size?: 'sm' | 'md' | 'lg' | 'xl';
  children?: ReactNode;
  footer?: ReactNode;
  closeOnOverlay?: boolean;
}

const SIZES = {
  sm: 'max-w-sm',
  md: 'max-w-md',
  lg: 'max-w-2xl',
  xl: 'max-w-4xl',
};

export function Modal({ open, onClose, title, description, size = 'md', children, footer, closeOnOverlay = true }: ModalProps) {
  // D28-003 — la ref part sur l'élément qui porte `role="dialog"`, pas sur le
  // panneau : « dans le dialogue » doit désigner ce que l'ARIA désigne.
  const refDialogue = usePiegeFocus<HTMLDivElement>(open);
  const idTitre = useId();
  const idDescription = useId();

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    document.addEventListener('keydown', onKey);
    document.body.style.overflow = 'hidden';
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.style.overflow = '';
    };
  }, [open, onClose]);

  if (!open) return null;

  return (
    <div
      ref={refDialogue}
      className="fixed inset-0 z-50 flex items-center justify-center p-4 axion-fade-in"
      role="dialog"
      aria-modal="true"
      aria-labelledby={title ? idTitre : undefined}
      aria-describedby={description ? idDescription : undefined}
    >
      <div
        className="absolute inset-0 bg-slate-950/40 backdrop-blur-sm"
        onClick={() => closeOnOverlay && onClose()}
        aria-hidden
      />
      <div
        className={cn(
          'relative w-full rounded-2xl bg-white p-6 shadow-[var(--shadow-popover)] ring-1 ring-slate-200',
          'dark:bg-slate-900 dark:ring-slate-800',
          'axion-slide-up',
          SIZES[size],
        )}
      >
        <div className="mb-2 flex items-start justify-between gap-3">
          <div>
            {title ? <h2 id={idTitre} className="text-lg font-semibold tracking-tight text-slate-900 dark:text-white">{title}</h2> : null}
            {description ? <p id={idDescription} className="mt-0.5 text-sm text-slate-500 dark:text-slate-400">{description}</p> : null}
          </div>
          <IconButton label="Fermer" onClick={onClose} size="sm">
            <svg viewBox="0 0 20 20" className="h-4 w-4"><path d="M6 6l8 8M14 6l-8 8" stroke="currentColor" strokeWidth="2" strokeLinecap="round" /></svg>
          </IconButton>
        </div>
        <div className="mt-3">{children}</div>
        {footer ? <div className="mt-6 flex items-center justify-end gap-2 border-t border-slate-100 pt-4 dark:border-slate-800">{footer}</div> : null}
      </div>
    </div>
  );
}

/** Drawer latéral droit — utile pour détails contextuels (row click → drawer). */
export function Drawer({
  open,
  onClose,
  title,
  width = 'md',
  children,
  footer,
  libelleFermer = 'Fermer',
}: {
  open: boolean;
  onClose: () => void;
  title?: ReactNode;
  /** Nom du bouton de fermeture (« Fermer le menu » pour le tiroir du téléphone). */
  libelleFermer?: string;
  width?: 'sm' | 'md' | 'lg';
  children?: ReactNode;
  footer?: ReactNode;
}) {
  // D28-003 — même piège que `Modal` : l'agent 28 relevait 10 sorties sur 10 Tab.
  const refDialogue = usePiegeFocus<HTMLDivElement>(open);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('keydown', onKey);
    document.body.style.overflow = 'hidden';
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.style.overflow = '';
    };
  }, [open, onClose]);

  if (!open) return null;

  const w = width === 'sm' ? 'max-w-sm' : width === 'lg' ? 'max-w-2xl' : 'max-w-lg';

  return (
    <div
      ref={refDialogue}
      className="fixed inset-0 z-50 flex justify-end axion-fade-in"
      role="dialog"
      aria-modal="true"
    >
      <div className="absolute inset-0 bg-slate-950/40 backdrop-blur-sm" onClick={onClose} aria-hidden />
      <div
        data-tiroir-panneau
        className={cn(
          // D30-005 — le panneau valait `w-full` plafonné à `max-w-sm` (384 px) :
          // sur un téléphone de 375 px il couvrait l'écran ENTIER et le voile
          // porteur du `onClick={onClose}` (ligne au-dessus) n'était atteignable
          // NULLE PART. Fermer supposait de viser la croix, en haut à droite.
          // `w-[calc(100%-3rem)]` laisse 48 px de voile tapotable quelle que soit
          // la largeur, et ne change rien au-delà de 432 px : au-delà, le
          // `max-w-*` reste le plus petit des deux, donc les tiroirs de bureau
          // sont inchangés. Une bande à tapoter plutôt qu'une croix à viser.
          'relative h-full w-[calc(100%-3rem)] overflow-y-auto bg-white shadow-[var(--shadow-popover)] ring-1 ring-slate-200',
          'dark:bg-slate-900 dark:ring-slate-800',
          'axion-slide-in-right',
          w,
        )}
      >
        <div className="sticky top-0 z-10 flex items-center justify-between border-b border-slate-100 bg-white/95 px-6 py-4 backdrop-blur dark:border-slate-800 dark:bg-slate-900/95">
          {title ? <h2 className="text-base font-semibold tracking-tight text-slate-900 dark:text-white">{title}</h2> : <span />}
          <IconButton label={libelleFermer} onClick={onClose}>
            <svg viewBox="0 0 20 20" className="h-4 w-4"><path d="M6 6l8 8M14 6l-8 8" stroke="currentColor" strokeWidth="2" strokeLinecap="round" /></svg>
          </IconButton>
        </div>
        <div className="px-6 py-4">{children}</div>
        {footer ? (
          <div className="sticky bottom-0 flex items-center justify-end gap-2 border-t border-slate-100 bg-white/95 px-6 py-3 backdrop-blur dark:border-slate-800 dark:bg-slate-900/95">
            {footer}
          </div>
        ) : null}
      </div>
    </div>
  );
}
