import { FERMEES_INCLURE } from './fermees';

/** La même case sur chaque liste qui masque les entreprises fermées : une liste ne cache rien sans le dire. */
export function CaseFermees({ valeur, onChange }: { valeur: string; onChange: (valeur: string) => void }) {
  return (
    <label className="flex min-h-9 items-center gap-2 self-end text-xs text-slate-700 max-md:min-h-11 dark:text-slate-300">
      <input
        type="checkbox"
        checked={valeur === FERMEES_INCLURE}
        onChange={(e) => onChange(e.target.checked ? FERMEES_INCLURE : '')}
        className="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
      />
      Inclure les fermées
    </label>
  );
}
