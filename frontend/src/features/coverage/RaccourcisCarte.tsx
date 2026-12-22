/**
 * LOT 4 — raccourcis de la Carte de France (maquette validée, PR #960) : « Outre-mer » (la carte ne les
 * dessine pas à part) et « Prochaine zone conseillée ». Un clic SÉLECTIONNE seulement : rien n'est lancé.
 */
import type { Cell } from './statsCouverture';
import { prochaineZone } from './statsCouverture';

export const OUTRE_MER: ReadonlyArray<{ code: string; nom: string }> = [
  { code: '971', nom: 'Guadeloupe' },
  { code: '972', nom: 'Martinique' },
  { code: '973', nom: 'Guyane' },
  { code: '974', nom: 'La Réunion' },
  { code: '976', nom: 'Mayotte' },
];

export function RaccourcisCarte({ cells, selected, onSelect }: { cells: readonly Cell[]; selected: string | null; onSelect: (code: string) => void }) {
  const suivante = prochaineZone(cells.filter((c) => !OUTRE_MER.some((o) => o.code === c.code)));
  return (
    <div className="flex flex-col gap-3 rounded-2xl bg-white/80 p-4 ring-1 ring-slate-200/60 shadow-[var(--shadow-card)]">
      <div role="group" aria-label="Outre-mer" className="flex flex-wrap gap-1.5">
        <span className="w-full text-xs font-medium uppercase tracking-wider text-slate-500">Outre-mer</span>
        {OUTRE_MER.map((o) => (
          <button
            key={o.code}
            type="button"
            aria-pressed={selected === o.code}
            onClick={() => onSelect(o.code)}
            className="rounded-lg px-2.5 py-1.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 aria-pressed:bg-brand-600 aria-pressed:text-white"
          >
            {o.nom}
          </button>
        ))}
      </div>
      {suivante !== null ? (
        <button type="button" onClick={() => onSelect(suivante.code)} className="text-left text-sm font-medium text-brand-700 underline underline-offset-2">
          Prochaine zone conseillée : département {suivante.code}
        </button>
      ) : null}
    </div>
  );
}
