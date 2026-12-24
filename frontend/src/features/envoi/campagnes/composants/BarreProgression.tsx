import { personnesTouchees } from './libelles';

/**
 * DM2-CAM — barre de progression d'envoi (couleur du produit, texte en clair à côté). Des PERSONNES sur des personnes : avec des relances,
 * le nombre de messages dépasse celui des personnes et ne s'y compare pas.
 */
export function BarreProgression({ touches, total, nom }: { touches: number; total: number; nom: string }) {
  const pct = total === 0 ? 0 : Math.min(100, Math.floor((touches / total) * 100));
  return (
    <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
      <div
        role="progressbar"
        aria-label={`Progression de ${nom}`}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={pct}
        className="h-2 min-w-16 flex-1 overflow-hidden rounded-full bg-slate-100"
      >
        <div className="h-full rounded-full bg-produit" style={{ width: `${pct}%` }} />
      </div>
      <span className="min-w-0 text-xs tabular-nums text-slate-600">
        {personnesTouchees(touches, total)}
      </span>
    </div>
  );
}
