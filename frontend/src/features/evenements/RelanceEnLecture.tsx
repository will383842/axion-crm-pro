/** En lecture seule, remplace le formulaire de démarche : la date de relance et la note restent lisibles. */
export function RelanceEnLecture({ relance, note, notePresente }: { relance: string | null; note: string | null; notePresente?: boolean | undefined }) {
  return (
    <dl className="space-y-2 text-sm">
      <div>
        <dt className="text-xs font-medium text-slate-600">Prochaine relance</dt>
        <dd>{relance ? new Date(`${relance.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-FR') : '—'}</dd>
      </div>
      {notePresente && !note ? <NoteMasquee presente /> : null}
      {note ? (
        <div>
          <dt className="text-xs font-medium text-slate-600">Note</dt>
          <dd className="whitespace-pre-line">{note}</dd>
        </div>
      ) : null}
    </dl>
  );
}

/** La note est rendue vide à ce compte : le dire, pour qu'un vide ne passe pas pour une absence de note. */
export function NoteMasquee({ presente }: { presente: boolean | undefined }) {
  return (
    <p className="text-sm text-slate-600">
      {presente ? 'Une note existe, mais votre compte ne peut pas la voir : elle reste inchangée.' : 'Votre compte ne peut ni lire ni écrire la note.'}
    </p>
  );
}
