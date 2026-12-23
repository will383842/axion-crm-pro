/** « Exclure ceux qui ont déjà reçu » : même case et même explication à la création (assistant) et à la duplication. */
import { useId } from 'react';

export function CaseDejaRecus({ libelle, valeur, onChange }: { libelle: string; valeur: boolean; onChange: (v: boolean) => void }) {
  const aide = useId();
  return (
    <div>
      <label className="flex min-h-11 items-center gap-2 text-sm text-slate-900">
        <input
          type="checkbox"
          className="h-4 w-4 shrink-0 rounded border-slate-300 accent-[var(--color-produit)]"
          checked={valeur}
          aria-describedby={aide}
          onChange={(e) => { onChange(e.target.checked); }}
        />
        <span>{libelle}</span>
      </label>
      <p id={aide} className="pl-6 text-xs text-slate-600">
        Même si la case est décochée, une personne ne reçoit jamais deux fois exactement le même message.
      </p>
    </div>
  );
}
