/** `/medias?media_type=podcast` mène à la page Podcasts, avec les filtres du lien ; les autres onglets ne bougent pas. */
import { redirect } from '@tanstack/react-router';
import { NEUTRE } from './ecran';

export function versPodcasts(recherche: Record<string, unknown>): void {
  if (recherche['media_type'] !== 'podcast' || (recherche['onglet'] ?? 'medias') !== 'medias') return;
  const gardes = Object.fromEntries(Object.entries(recherche).filter(([cle]) => cle in NEUTRE || cle === 'page'));
  // Sans aucun filtre, « tout » : la page ne poserait pas sa case de départ à la place de ce que le lien montrait.
  const search = Object.keys(gardes).some((cle) => cle !== 'page') ? gardes : { ...gardes, tout: 1 };
  // eslint-disable-next-line @typescript-eslint/only-throw-error
  throw redirect({ to: '/podcasts', search: search as never, replace: true });
}
