import { nuitManquee, type SuiviMiseAJour } from './listeAudiences';

/** Dit qu'un segment tenu à jour automatiquement a manqué la mise à jour de la nuit ; rien à l'écran sinon. */
export function AlerteMiseAJour({ segment }: { segment: SuiviMiseAJour }) {
  if (!nuitManquee(segment)) return null;
  return (
    <p role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <strong className="font-semibold">La mise à jour de cette nuit n’a pas eu lieu.</strong>{' '}
      {segment.refreshed_at === null
        ? 'Ce segment n’a jamais été mis à jour.'
        : `Dernière mise à jour : ${new Date(segment.refreshed_at).toLocaleString('fr-FR', { dateStyle: 'long', timeStyle: 'short' })}.`}
    </p>
  );
}
