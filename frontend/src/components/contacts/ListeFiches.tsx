import { StatusPill, cn } from '@/components/ui';
import { CanauxLigne } from './CanauxLigne';
import type { Canal, Canaux, Ligne } from './types';

export interface PropsFiches<T> {
  lignes: T[]; ligne: (l: T) => Ligne; choisie: string | null; choisir: (cle: string) => void;
  /** Absent tant que « Sélectionner » n'est pas demandé. */
  coche?: ((l: T) => { cochee: boolean; interdite: boolean; basculer: () => void }) | undefined;
}

export function Coche({ nom, etat }: { nom: string; etat: { cochee: boolean; interdite: boolean; basculer: () => void } }) {
  return (
    <label className="relative z-10 flex h-11 w-11 shrink-0 items-center justify-center">
      <input type="checkbox" className="h-5 w-5" aria-label={`Sélectionner ${nom}`} checked={etat.cochee} disabled={etat.interdite} onChange={etat.basculer} />
    </label>
  );
}

export function ListeFiches<T>({ lignes, ligne, canaux, ordreCanaux, choisie, choisir, coche }: PropsFiches<T> & { canaux?: ((l: T) => Canaux) | undefined; ordreCanaux?: Canal[] | undefined }) {
  return (
    <ul className="grid gap-2.5">
      {lignes.map((l) => {
        const f = ligne(l);
        const active = f.cle === choisie;
        return (
          <li key={f.cle} className={cn('relative flex flex-wrap items-center gap-3 rounded-2xl border-l-4 p-3 shadow-sm', active ? 'border-[var(--ton)] bg-[var(--ton-pale)]' : 'border-transparent bg-white')}>
            {coche ? <Coche nom={f.nom} etat={coche(l)} /> : null}
            <div aria-hidden className={cn('flex h-16 w-16 shrink-0 flex-col items-center justify-center rounded-xl text-[var(--ton-icone)]', active ? 'bg-white' : 'bg-[var(--ton-pale)]')}>
              {f.carre.icone ? <f.carre.icone className="h-6 w-6" /> : <span className="text-lg font-extrabold">{f.carre.grand}</span>}
              <span className="text-sm font-bold">{f.carre.mot}</span>
            </div>
            <div className="min-w-0 flex-1 basis-40">
              {/* Le nom couvre toute la ligne : un seul arrêt au clavier pour la choisir. */}
              <button type="button" data-ligne={f.cle} aria-current={active ? 'true' : undefined} className="text-left text-base font-extrabold after:absolute after:inset-0 after:rounded-2xl" onClick={() => { choisir(f.cle); }}>{f.nom}</button>
              <div className="flex flex-wrap items-center gap-2 text-sm text-slate-900">
                {f.ligne2}
                {f.pastille ? <StatusPill tone={f.pastille.ton}>{f.pastille.mot}</StatusPill> : null}
              </div>
              {f.ligne3 ? <div className="text-sm text-slate-600">{f.ligne3}</div> : null}
            </div>
            {canaux ? <div className="relative z-10 max-sm:w-full"><CanauxLigne canaux={canaux(l)} nom={f.nom} ordre={ordreCanaux} demander={() => { choisir(f.cle); }} /></div> : null}
          </li>
        );
      })}
    </ul>
  );
}
