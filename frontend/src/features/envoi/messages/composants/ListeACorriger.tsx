/** Champs mal écrits d'un message : ce qui l'empêche de partir, dans les mots du serveur. */
export function ListeACorriger({ motifs = [], titre }: { motifs?: readonly string[] | undefined; titre: string }) {
  if (motifs.length === 0) return null;
  return (
    <div role="status" className="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
      <p className="font-semibold">{titre}</p>
      <ul className="mt-1 list-disc space-y-1 break-words pl-5">
        {motifs.map((m) => <li key={m}>{m}</li>)}
      </ul>
    </div>
  );
}
