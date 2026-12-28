/** Écran lisible par un administrateur, mais dont les gestes sont réservés au propriétaire : dit avant la saisie, pas après un refus. */
import { useMesPermissions } from '@/lib/permissions';

export function NoteProprietaire({ quoi = 'Ces réglages se lisent ici, mais seul le propriétaire de l’espace peut les changer.' }: { quoi?: string }) {
  if (!useMesPermissions().refuse('gererEspace')) return null;
  return <p role="note" className="mb-3 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700 ring-1 ring-slate-200">{quoi}</p>;
}
