import { Link } from '@tanstack/react-router';
import { cn } from '@/components/ui';
import { caseActive, poseDeLaCase } from './filtres';
import type { Case, Filtres } from './types';

interface Props { cases: Case[]; clesCase: string[]; etat: Filtres; neutre: Filtres; filtrer: (v: Filtres) => void }

export function Cases({ cases, clesCase, etat, neutre, filtrer }: Props) {
  const active = caseActive(cases, clesCase, etat, neutre);
  return (
    <div role="group" aria-label="Choisir un ensemble" className="mb-3 grid grid-cols-2 gap-2 md:grid-cols-3 md:gap-3 min-[68.8125rem]:grid-cols-5">
      {cases.map((c) => {
        const choisie = c === active;
        const Icone = c.icone;
        const classes = cn(
          'flex min-h-12 items-center gap-2 rounded-xl px-2.5 py-2 text-left shadow-sm ring-1 ring-slate-200 md:block md:rounded-2xl md:p-3.5',
          choisie ? 'bg-[var(--ton)] text-[var(--ton-sur)] ring-transparent' : 'bg-white text-slate-900 hover:bg-slate-50',
        );
        const contenu = (
          <>
            <span className="flex items-center gap-2 md:gap-3">
              <span aria-hidden className={cn('flex h-8 w-8 shrink-0 items-center justify-center rounded-lg md:h-10 md:w-10', choisie ? 'bg-white text-[var(--ton-icone)]' : 'bg-[var(--ton-pale)] text-[var(--ton-icone)]')}>
                <Icone className="h-5 w-5" />
              </span>
              <span className="hidden text-2xl font-extrabold md:inline">{c.nombre === null ? '…' : c.nombre.toLocaleString('fr-FR')}</span>
            </span>
            <span className="min-w-0 flex-1 text-sm font-semibold md:mt-2 md:block">{c.libelle}</span>
            <span className="text-lg font-extrabold md:hidden">{c.nombre === null ? '…' : c.nombre.toLocaleString('fr-FR')}</span>
            {c.calculeLe ? <span className="sr-only">, nombre calculé le {new Date(c.calculeLe).toLocaleDateString('fr-FR')}</span> : null}
          </>
        );
        return c.lien !== undefined ? (
          <Link key={c.id} to={c.lien as never} className={classes}>{contenu}</Link>
        ) : (
          <button key={c.id} type="button" aria-pressed={choisie} className={classes} onClick={() => { filtrer(poseDeLaCase(c, clesCase, neutre)); }}>{contenu}</button>
        );
      })}
    </div>
  );
}
