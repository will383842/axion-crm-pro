/** L'en-tête, les deux onglets et les états communs de « Contacts à valider ». */
import type { ReactNode } from 'react';
import { Link } from '@tanstack/react-router';
import { PowerOff } from 'lucide-react';
import { PageHeader, QueryErrorState, ReponseVideState, Skeleton, StatusPill, cn } from '@/components/ui';
import type { StatusTone } from '@/components/ui/StatusPill';
import { moduleEteint } from './api';

/** `eteint` : module fermé, les deux onglets diraient la même chose. */
export function Cadre({ actif, sousTitre, eteint = false, children }: { actif: 'liste' | 'journal'; sousTitre: string; eteint?: boolean; children: ReactNode }) {
  const onglet = (id: 'liste' | 'journal', to: '/contacts-a-valider' | '/contacts-a-valider/journal', texte: string) => (
    <Link
      to={to}
      {...(id === actif ? { 'aria-current': 'page' as const } : {})}
      activeOptions={{ exact: true }}
      className={cn('inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-medium', id === actif ? 'border-produit text-slate-900 dark:text-white' : 'border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-300')}
    >
      {texte}
    </Link>
  );
  return (
    <div>
      <PageHeader title={actif === 'liste' ? 'Contacts à valider' : 'Journal des contacts validés'} subtitle={sousTitre} className="mb-3" />
      {eteint ? null : <nav aria-label="Contacts transmis" className="mb-4 flex gap-1 border-b border-slate-200 dark:border-slate-800">
        {onglet('liste', '/contacts-a-valider', 'À valider')}
        {onglet('journal', '/contacts-a-valider/journal', 'Journal')}
      </nav>}
      {children}
    </div>
  );
}

export function Chargement({ quoi }: { quoi: string }) {
  return (
    <div role="status" aria-busy="true" aria-label={`Chargement ${quoi}`} className="flex flex-col gap-2">
      {[0, 1, 2, 3].map((n) => <Skeleton key={n} className="h-16 w-full rounded-lg" />)}
    </div>
  );
}

/** Une lecture qui n'a rien rendu. Module éteint, droit absent, panne : trois phrases différentes, et jamais « rien à valider ». */
export function LectureManquee({ error, contexte, onRetry }: { error: unknown; contexte: string; onRetry: () => void }) {
  if (error === null) return <ReponseVideState contexte={contexte} onRetry={onRetry} />;
  if (!moduleEteint(error)) return <QueryErrorState error={error} contexte={contexte} onRetry={onRetry} />;
  return (
    <div role="alert" className="flex flex-col items-center rounded-xl border-2 border-dashed border-slate-300 bg-white px-6 py-12 text-center">
      <PowerOff className="mb-3 h-9 w-9 text-slate-500" aria-hidden />
      <h2 className="text-lg font-semibold text-slate-900">Module éteint</h2>
      <p className="mt-1 max-w-xl text-sm text-slate-700">
        La réception des contacts transmis par les apporteurs est fermée. Rien n’arrive, rien ne se valide et rien ne s’annule. Cela ne dit pas s’il reste des contacts en attente.
      </p>
    </div>
  );
}

export const Pastille = ({ de: [texte, ton] }: { de: readonly [string, StatusTone] }) => <StatusPill tone={ton}>{texte}</StatusPill>;

const TONS = {
  ambre: 'bg-amber-50 text-amber-900 ring-amber-300 dark:bg-amber-950 dark:text-amber-100 dark:ring-amber-800',
  bleu: 'bg-sky-50 text-sky-900 ring-sky-200 dark:bg-sky-950 dark:text-sky-100 dark:ring-sky-800',
  rouge: 'bg-rose-50 text-rose-900 ring-rose-300 dark:bg-rose-950 dark:text-rose-100 dark:ring-rose-800',
};
export function Avis({ ton, role = 'note', nom, id, children }: { ton: keyof typeof TONS; role?: 'note' | 'alert' | 'status'; nom?: string; id?: string; children: ReactNode }) {
  return <div role={role} id={id} aria-label={nom} className={cn('rounded-lg px-4 py-3 text-sm ring-1', TONS[ton])}>{children}</div>;
}
