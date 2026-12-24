import { cn } from './cn';

/**
 * UN CHIFFRE, OU SON ABSENCE. Un chiffre inconnu ne s'écrit jamais « 0 » : un zéro est une affirmation.
 *
 *  - connu : le nombre, à la française ;
 *  - pas encore reçu (`enAttente`) : un squelette ;
 *  - inconnu pour de bon (panne, serveur sans réponse) : « — ».
 *
 * Des `span` partout : le composant se pose dans une phrase comme dans une vignette.
 */
export function Chiffre({
  valeur,
  enAttente = false,
  suffixe = '',
  className,
}: {
  valeur: number | null | undefined;
  /** Vrai tant qu'une réponse est attendue ; faux après un échec. */
  enAttente?: boolean;
  suffixe?: string;
  className?: string;
}) {
  if (typeof valeur === 'number') return <>{valeur.toLocaleString('fr-FR')}{suffixe}</>;
  if (enAttente) {
    return (
      <span data-chiffre="en-attente">
        <span aria-hidden="true" className={cn('inline-block h-[0.8em] w-12 max-w-full animate-pulse rounded bg-slate-200 align-baseline dark:bg-slate-700', className)} />
        <span className="sr-only">chiffre en cours de chargement</span>
      </span>
    );
  }
  return (
    <span data-chiffre="inconnu">
      <span aria-hidden="true">—</span>
      <span className="sr-only">chiffre indisponible</span>
    </span>
  );
}
