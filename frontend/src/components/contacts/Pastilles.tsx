import { X } from 'lucide-react';
import { caseActive, filtresChoisis, sansFiltres } from './filtres';
import type { Case, Filtre, Filtres, Presence } from './types';

interface Props {
  filtres: Filtre[]; presences?: Presence[]; cases: Case[]; clesCase: string[]; etat: Filtres; neutre: Filtres; filtrer: (v: Filtres) => void;
  /** Les clés que « Enlever tous les filtres » ne touche pas : le tri, qui n'est pas un filtre. */
  garder?: readonly string[];
}

export function Pastilles({ filtres, presences = [], cases, clesCase, etat, neutre, filtrer, garder = [] }: Props) {
  const active = caseActive(cases, clesCase, etat, neutre);
  const gardees = [...(active ? clesCase : []), ...garder];
  const choisies = filtresChoisis(filtres, presences, gardees, etat, neutre);
  if (choisies.length === 0) return null;
  return (
    <div className="mb-3 flex flex-wrap items-center gap-2">
      {choisies.map((p) => (
        <button key={p.cle} type="button" aria-label={`Enlever le filtre ${p.libelle}`} onClick={() => { filtrer({ [p.cle]: filtres.find((f) => f.cle === p.cle)?.neutre ?? neutre[p.cle] ?? '' }); }}
          className="inline-flex min-h-8 items-center gap-1.5 rounded-full bg-slate-100 px-3 text-sm text-slate-900 hover:bg-slate-200 max-md:min-h-11">
          {p.libelle}<X className="h-3.5 w-3.5" aria-hidden />
        </button>
      ))}
      <button type="button" className="min-h-8 px-2 text-sm font-semibold text-produit underline max-md:min-h-11" onClick={() => { filtrer(sansFiltres(neutre, gardees)); }}>
        Enlever tous les filtres
      </button>
    </div>
  );
}
