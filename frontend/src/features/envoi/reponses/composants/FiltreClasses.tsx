/** Filtre de l'écran des réponses par classe (absent, pas intéressé, STOP, intéressé…), avec le décompte de chaque classe. */
import { CLASSEMENTS, type Classement } from './libelles';

export type ParClassement = Partial<Record<Classement, number>>;

const ORDRE: readonly Classement[] = ['interesse', 'question', 'pas_maintenant', 'refus', 'absence', 'stop', 'a_rattacher'];

interface Props {
  parClassement: ParClassement | undefined;
  choisie: Classement | '';
  onChoisir: (classe: Classement | '') => void;
}

export function FiltreClasses({ parClassement, choisie, onChoisir }: Props) {
  const classes = ORDRE.filter((c) => (parClassement?.[c] ?? 0) > 0 || c === choisie);
  if (classes.length === 0) return null;
  const total = Object.values(parClassement ?? {}).reduce((a, n) => a + (n ?? 0), 0);
  return (
    <div role="group" aria-label="Filtrer par classe" className="mt-4 flex flex-wrap gap-2">
      <Bouton actif={choisie === ''} onClick={() => onChoisir('')} libelle={`Toutes (${String(total)})`} />
      {classes.map((c) => (
        <Bouton key={c} actif={choisie === c} onClick={() => onChoisir(c)} libelle={`${CLASSEMENTS[c].libelle} (${String(parClassement?.[c] ?? 0)})`} />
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
      className={`rounded-full border px-3 py-1 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit ${actif ? 'border-produit bg-produit/10 font-medium' : 'border-border'}`}
    >
      {libelle}
    </button>
  );
}
