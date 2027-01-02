import { Coche, type PropsFiches } from './ListeFiches';
import type { Colonne } from './types';

export function TableauFiches<T>({ lignes, ligne, colonnes, choisie, choisir, coche }: PropsFiches<T> & { colonnes: Colonne<T>[] }) {
  return (
    <div className="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
      <table className="tableau-en-fiches min-w-full text-sm">
        <thead>
          <tr className="text-left text-slate-600">
            {['Nom', ...colonnes.map((c) => c.titre)].map((titre) => <th key={titre} scope="col" className="px-3 py-2 font-semibold">{titre}</th>)}
          </tr>
        </thead>
        <tbody>
          {lignes.map((l) => {
            const f = ligne(l);
            return (
              <tr key={f.cle} className={f.cle === choisie ? 'border-t border-slate-200 bg-[var(--ton-pale)]' : 'border-t border-slate-200'}>
                <td data-label="Nom" className="px-3 py-2">
                  <span className="flex items-center gap-1">
                    {coche ? <Coche nom={f.nom} etat={coche(l)} /> : null}
                    <button type="button" data-ligne={f.cle} className="text-left font-bold hover:underline max-md:min-h-11" onClick={() => { choisir(f.cle); }}>{f.nom}</button>
                  </span>
                </td>
                {colonnes.map((c) => <td key={c.titre} data-label={c.titre} className="px-3 py-2">{c.rendre(l)}</td>)}
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}
