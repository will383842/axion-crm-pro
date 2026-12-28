// `MouseEvent` est ALIASÉ : sans cela il masquerait le `MouseEvent` du DOM, dont
// dépend le `document.addEventListener('mousedown', …)` de fermeture ci-dessous.
import type { MouseEvent as EvenementSouris, ReactElement, ReactNode } from 'react';
import { cloneElement, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { cn } from './cn';

/**
 * D28-004 — CE QUE `DropdownMenu` ATTEND DE SON DÉCLENCHEUR.
 *
 * Le composant enveloppait son `trigger` dans SON PROPRE `<button>`. Mesure du
 * 2026-08-22 : cinq des sept appelants lui passaient déjà un `<button>` —
 * `AudiencesListPage`, `CampaignsListPage`, `CompanyDetailPage`, `CompanyRow`
 * et `ScraperRunsPage` (ces trois derniers via `IconButton`). Un bouton dans un
 * bouton est du HTML invalide : le déclencheur extérieur perd son nom
 * accessible (celui de l'`aria-label` intérieur ne remonte pas) et axe relève
 * `nested-interactive`.
 *
 * Le composant CLONE désormais son déclencheur au lieu de l'envelopper : les
 * cinq sites se ferment d'un seul geste, et le nom accessible reste là où il a
 * toujours été, sur l'élément que l'appelant écrit.
 *
 * ⚠️ CONTRAT QUI EN DÉCOULE : le `trigger` doit être un élément FOCALISABLE au
 * clavier (`<button>`, `<a href>`). Le wrapper disparu ne fournit plus la
 * focalisation, donc un `<span>` produirait un menu inatteignable au clavier —
 * c'est pourquoi `UserMenu` et `WorkspaceSelector`, qui passaient un `<span>`,
 * ont été passés en `<button>`. Garde : `tests/components/declencheur-menu.test.tsx`.
 */
interface ProprietesDeclencheur {
  onClick?: (event: EvenementSouris<HTMLElement>) => void;
  'aria-haspopup'?: 'menu';
  'aria-expanded'?: boolean;
}

export interface MenuItem {
  id: string;
  label: string;
  icon?: ReactNode;
  onSelect?: () => void;
  destructive?: boolean;
  disabled?: boolean;
  divider?: boolean;
}

export function DropdownMenu({
  trigger,
  items,
  align = 'right',
  className,
  horsCadre = false,
}: {
  trigger: React.ReactElement;
  items: MenuItem[];
  align?: 'left' | 'right';
  className?: string;
  /**
   * Dessine le menu au niveau de la page, à côté du bouton. Pour un bouton pris dans un bloc à `transform` ou qui coupe ce qui
   * dépasse (ligne d'un tableau virtualisé) : le menu y passerait SOUS les lignes suivantes. Il se ferme dès qu'on défile.
   */
  horsCadre?: boolean;
}) {
  const [open, setOpen] = useState(false);
  const wrapRef = useRef<HTMLDivElement | null>(null);
  const menuRef = useRef<HTMLDivElement | null>(null);
  const contient = (n: Node | null) => wrapRef.current?.contains(n) === true || menuRef.current?.contains(n) === true;

  const rendreLeFocus = () => wrapRef.current?.querySelector<HTMLElement>('[aria-haspopup="menu"]')?.focus();

  // Hors cadre : posé sous le bouton, ou au-dessus s'il n'y a plus la place. Loin du bouton dans la page, le menu prend le focus.
  useLayoutEffect(() => {
    const menu = menuRef.current;
    if (!open || !horsCadre || menu === null || wrapRef.current === null) return undefined;
    const bouton = wrapRef.current.getBoundingClientRect();
    const dessous = bouton.bottom + 6;
    menu.style.top = `${dessous + menu.offsetHeight > window.innerHeight ? Math.max(0, bouton.top - 6 - menu.offsetHeight) : dessous}px`;
    if (align === 'right') menu.style.right = `${document.documentElement.clientWidth - bouton.right}px`;
    else menu.style.left = `${bouton.left}px`;
    menu.querySelector<HTMLElement>('[role="menuitem"]:not([disabled])')?.focus({ preventScroll: true });
    const fermer = () => setOpen(false);
    window.addEventListener('scroll', fermer, true);
    window.addEventListener('resize', fermer);
    return () => {
      window.removeEventListener('scroll', fermer, true);
      window.removeEventListener('resize', fermer);
    };
  }, [open, horsCadre, align]);

  useEffect(() => {
    if (!open) return;
    const onClick = (e: MouseEvent) => {
      if (!contient(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      const actif = document.activeElement;
      // Menu ouvert à la souris puis focus parti ailleurs dans la page : on ne le lui reprend pas.
      const dansLeMenu = actif === document.body || contient(actif);
      if (e.key === 'Escape') {
        if (dansLeMenu) rendreLeFocus();
        setOpen(false);
        return;
      }
      // Hors cadre, le menu est en fin de page : Tab repart du bouton, pas de là.
      if (e.key === 'Tab' && horsCadre && dansLeMenu) {
        rendreLeFocus();
        setOpen(false);
        return;
      }
      if (!dansLeMenu || !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) return;
      const entrees = Array.from(menuRef.current?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:not([disabled])') ?? []);
      if (entrees.length === 0) return;
      e.preventDefault();
      const rang = entrees.indexOf(actif as HTMLButtonElement);
      const suivant =
        e.key === 'Home' ? 0
        : e.key === 'End' ? entrees.length - 1
        : e.key === 'ArrowDown' ? (rang + 1) % entrees.length
        : (rang <= 0 ? entrees.length : rang) - 1;
      entrees[suivant]?.focus();
    };
    document.addEventListener('mousedown', onClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [open, horsCadre]);

  const declencheur = trigger as ReactElement<ProprietesDeclencheur>;
  const declencheurCable = cloneElement(declencheur, {
    // Le `onClick` de l'appelant est COMPOSÉ, jamais écrasé : `CompanyRow` y
    // pose un `stopPropagation()` sans lequel ouvrir le menu déclencherait
    // aussi la navigation de la ligne.
    onClick: (event: EvenementSouris<HTMLElement>) => {
      declencheur.props.onClick?.(event);
      setOpen((v) => !v);
    },
    'aria-haspopup': 'menu',
    'aria-expanded': open,
  });

  const menu = open ? (
        <div
          ref={menuRef}
          role="menu"
          className={cn(
            horsCadre ? 'fixed z-40' : 'absolute z-40 mt-1.5',
            'min-w-[180px] rounded-xl bg-white p-1 shadow-[var(--shadow-popover)] ring-1 ring-slate-200',
            'dark:bg-slate-900 dark:ring-slate-800 axion-slide-up',
            horsCadre ? '' : align === 'right' ? 'right-0' : 'left-0',
          )}
        >
          {items.map((it) =>
            it.divider ? (
              <div key={it.id} className="my-1 h-px bg-slate-100 dark:bg-slate-800" />
            ) : (
              <button
                key={it.id}
                role="menuitem"
                disabled={it.disabled}
                onClick={() => {
                  // Avant le geste : une fenêtre qu'il ouvre rendra ainsi le focus au bouton du menu.
                  rendreLeFocus();
                  it.onSelect?.();
                  setOpen(false);
                }}
                className={cn(
                  'flex w-full items-center gap-2 rounded-lg px-2.5 py-1.5 text-left text-sm transition',
                  it.destructive
                    ? 'text-rose-600 hover:bg-rose-50 dark:text-rose-400 dark:hover:bg-rose-950/40'
                    : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-slate-800 dark:hover:text-white',
                  it.disabled && 'opacity-50 pointer-events-none',
                )}
              >
                {it.icon ? <span className="text-slate-500">{it.icon}</span> : null}
                <span className="flex-1">{it.label}</span>
              </button>
            ),
          )}
        </div>
  ) : null;

  return (
    <div ref={wrapRef} className={cn('relative inline-block', className)}>
      {declencheurCable}
      {horsCadre && menu !== null ? createPortal(menu, document.body) : menu}
    </div>
  );
}
