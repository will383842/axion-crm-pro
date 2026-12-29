import { contientCoordonnees } from '@/lib/coordonnees';

/** Avertissement NON bloquant sous une note qui contient une adresse ou un numéro. */
export function AvisCoordonnees({ texte }: { texte: string | null }) {
  if (!contientCoordonnees(texte ?? '')) return null;
  return (
    <span role="status" className="text-sm font-normal text-amber-800">
      La note semble contenir une adresse e-mail ou un numéro : mettez-les plutôt sur la fiche contact.
    </span>
  );
}
