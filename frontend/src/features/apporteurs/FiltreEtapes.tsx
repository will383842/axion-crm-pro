/** Filtre des apporteurs par étape, avec le nombre de chacune. Le nombre suit la recherche ; il manque si le serveur ne le donne pas. */
import { ETAPES, LIBELLE_ETAPE, type Etape } from './types';

export type ParEtape = Partial<Record<Etape, number>>;

interface Props {
  parEtape: ParEtape | undefined;
  choisie: Etape | '';
  onChoisir: (etape: Etape | '') => void;
}

export function FiltreEtapes({ parEtape, choisie, onChoisir }: Props) {
  const nombre = (n: number | undefined): string => (parEtape === undefined ? '' : ` (${String(n ?? 0)})`);
  // « Non précisée » n'existe que pour d'anciennes fiches : montrée seulement s'il y en a.
  const etapes: Etape[] = [...ETAPES, ...((parEtape?.non_precisee ?? 0) > 0 || choisie === 'non_precisee' ? (['non_precisee'] as const) : [])];
  const enCours = Object.entries(parEtape ?? {}).reduce((a, [e, n]) => (e === 'sans_suite' ? a : a + n), 0);
  return (
    <div role="group" aria-label="Filtrer par étape" className="flex flex-wrap gap-2">
      <Bouton actif={choisie === ''} onClick={() => onChoisir('')} libelle={`Tous, sauf sans suite${nombre(enCours)}`} />
      {etapes.map((e) => (
        <Bouton key={e} actif={choisie === e} onClick={() => onChoisir(e)} libelle={`${LIBELLE_ETAPE[e]}${nombre(parEtape?.[e])}`} />
      ))}
    </div>
  );
}

function Bouton({ actif, onClick, libelle }: { actif: boolean; onClick: () => void; libelle: string }) {
  return (
    <button
      type="button"
      aria-pressed={actif}
      onClick={onClick}
      className={`rounded-full border px-3 py-1 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit max-md:min-h-11 ${actif ? 'border-produit bg-produit/10 font-medium' : 'border-slate-300 dark:border-slate-600'}`}
    >
      {libelle}
    </button>
  );
}
