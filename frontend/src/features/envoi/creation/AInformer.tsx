/** Les personnes à informer d'abord : combien ne sont pas inscrites, combien attendront leur message (comptes du serveur). */
import type { Estimation } from './api';

const nombre = (n: number) => n.toLocaleString('fr-FR');

export function AInformer({ compte, auMoins }: { compte: NonNullable<Estimation['a_informer']>; auMoins: boolean }) {
  const { ecartees, attendront } = compte;
  const total = ecartees + attendront;
  if (total === 0) return null;
  return (
    <section aria-label="Personnes à informer d’abord" className="mt-3 space-y-1 rounded-xl p-3 text-sm text-slate-900 ring-1 ring-slate-200">
      <p>
        <strong>{auMoins ? 'Au moins ' : ''}{nombre(total)} {total > 1 ? 'personnes' : 'personne'} à informer d’abord (15 jours)</strong>
      </p>
      <p>Nous devons leur dire que nous gardons leurs coordonnées, puis attendre 15 jours avant de leur écrire.</p>
      {ecartees === 0 ? null : (
        <p>{nombre(ecartees)} {ecartees > 1 ? 'ne sont pas inscrites' : 'n’est pas inscrite'} à cette campagne : 15 jours après l’information, dupliquez la campagne pour {ecartees > 1 ? 'leur' : 'lui'} écrire.</p>
      )}
      {attendront === 0 ? null : (
        <p>{nombre(attendront)} {attendront > 1 ? 'sont inscrites : leur' : 'est inscrite : son'} message attendra la fin de ces 15 jours.</p>
      )}
    </section>
  );
}
