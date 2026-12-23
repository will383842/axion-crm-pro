/** En lecture seule, remplace le formulaire de démarche : la date de relance et la note restent lisibles. */
export function RelanceEnLecture({ relance, note }: { relance: string | null; note: string | null }) {
  return (
    <dl className="space-y-2 text-sm">
      <div>
        <dt className="text-xs font-medium text-slate-600">Prochaine relance</dt>
        <dd>{relance ? new Date(`${relance.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-FR') : '—'}</dd>
      </div>
      {note ? (
        <div>
          <dt className="text-xs font-medium text-slate-600">Note</dt>
          <dd className="whitespace-pre-line">{note}</dd>
        </div>
      ) : null}
    </dl>
  );
}
