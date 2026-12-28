/**
 * LOT 4 — raccourcis de la Carte de France (maquette validée, PR #960) : « Outre-mer » (la carte ne les
 * dessine pas à part) et « Prochaine zone conseillée ». Un clic SÉLECTIONNE seulement : rien n'est lancé.
 *
 * La prochaine zone vient du serveur (`GET /coverage/next-zone`, `ZoneRotator::pickNextZone`, avec sa période
 * de refroidissement) : l'écran ne recalcule aucune règle. Un bouton dont la zone n'existe pas dans les
 * cellules départementales est DÉSACTIVÉ et dit pourquoi (jamais un clic sans effet).
 */
import { useId } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Cell } from './statsCouverture';

export const OUTRE_MER: ReadonlyArray<{ code: string; nom: string }> = [
  { code: '971', nom: 'Guadeloupe' },
  { code: '972', nom: 'Martinique' },
  { code: '973', nom: 'Guyane' },
  { code: '974', nom: 'La Réunion' },
  { code: '976', nom: 'Mayotte' },
];

type EtatCellules = 'pret' | 'chargement' | 'erreur';
interface ReponseZone {
  zone: { department: string } | null;
  degraded?: boolean;
}

const CLASSE_BOUTON =
  'rounded-lg px-2.5 py-1.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 aria-pressed:bg-brand-600 aria-pressed:text-white disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-transparent';

export function RaccourcisCarte({
  cells,
  etatCellules,
  selected,
  onSelect,
}: {
  cells: readonly Cell[];
  etatCellules: EtatCellules;
  selected: string | null;
  onSelect: (code: string) => void;
}) {
  const idAbsente = useId();
  const zone = useQuery({
    queryKey: ['coverage', 'next-zone'],
    queryFn: async ({ signal }) => (await api.get<ReponseZone>('/coverage/next-zone', { signal })).data,
    retry: false,
    staleTime: 60_000,
  });
  const presente = (code: string): boolean => etatCellules === 'pret' && cells.some((c) => c.code === code);
  const raison = etatCellules === 'chargement' ? 'Carte des départements en cours de chargement.' : etatCellules === 'erreur' ? 'Carte des départements indisponible.' : null;
  const code = zone.data?.zone?.department ?? null;

  return (
    <div className="flex flex-col gap-3 rounded-2xl bg-white/80 p-4 ring-1 ring-slate-200/60 shadow-[var(--shadow-card)]">
      <div role="group" aria-label="Outre-mer" className="flex flex-wrap gap-1.5">
        <span className="w-full text-xs font-medium uppercase tracking-wider text-slate-500">Outre-mer</span>
        {OUTRE_MER.map((o) => (
          <button
            key={o.code}
            type="button"
            aria-pressed={selected === o.code}
            disabled={!presente(o.code)}
            aria-describedby={!presente(o.code) ? idAbsente : undefined}
            onClick={() => onSelect(o.code)}
            className={CLASSE_BOUTON}
          >
            {o.nom}
          </button>
        ))}
      </div>
      <p id={idAbsente} className="text-sm md:text-xs text-slate-500">
        {raison ?? 'Un bouton grisé : zone absente des données de la carte.'}
      </p>
      {zone.isPending ? (
        <p className="text-sm text-slate-500">Prochaine zone conseillée : chargement…</p>
      ) : zone.isError || zone.data?.degraded === true ? (
        <p className="text-sm text-slate-500">Prochaine zone conseillée indisponible pour le moment.</p>
      ) : code === null ? (
        <p className="text-sm text-slate-500">Aucune zone conseillée pour le moment.</p>
      ) : (
        <button
          type="button"
          disabled={!presente(code)}
          aria-describedby={!presente(code) ? idAbsente : undefined}
          onClick={() => onSelect(code)}
          className="text-left text-sm font-medium text-brand-700 underline underline-offset-2 disabled:cursor-not-allowed disabled:no-underline disabled:opacity-50"
        >
          Prochaine zone conseillée : département {code}
        </button>
      )}
    </div>
  );
}
