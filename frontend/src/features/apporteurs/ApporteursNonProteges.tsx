/** Apporteurs sans empreinte d'adresse (règle du serveur). Un nombre, jamais une personne ; rien quand le serveur ne le dit pas. */
export function ApporteursNonProteges({ nombre, enPanne = false }: { nombre: number | null | undefined; enPanne?: boolean | undefined }) {
  if (enPanne) {
    return (
      <p role="alert" className="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
        <strong>Apporteurs non protégés : comptage en panne.</strong>{' '}Le nombre n’a pas pu être lu. Rechargez la page.
      </p>
    );
  }
  if (nombre === null || nombre === undefined) return null;
  if (nombre === 0) return <p className="mb-3 text-xs text-slate-600 dark:text-slate-400">Apporteurs non protégés : 0</p>;
  return (
    <p role="alert" className="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
      <strong>Apporteurs non protégés : {nombre}.</strong>{' '}La prospection est suspendue tant que le site n’a pas transmis leur empreinte.
    </p>
  );
}
