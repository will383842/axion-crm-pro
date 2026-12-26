/**
 * Champs de fusion et blocs réutilisables, à insérer dans le texte. Les champs et leur écriture viennent du serveur (`champs` du contexte) :
 * aucune copie ici, sinon l'écran insérerait un champ que l'envoi ne connaît pas.
 */
import { Bloc } from '../../creation/composants';
import { Button } from '@/components/ui';
import { useContexte, type BlocReutilisable } from '../../creation/api';

export function BlocsReutilisables({ blocs, onInserer }: { blocs: readonly BlocReutilisable[]; onInserer: (texte: string) => void }) {
  const contexte = useContexte();
  const champs = contexte.data?.champs;
  return (
    <Bloc titre="Champs et blocs à insérer" etiquette="Blocs réutilisables">
      <p className="mb-2 text-xs text-slate-600">Un champ est remplacé par la valeur de chaque personne. Si elle manque, le texte écrit après la barre « | » prend sa place : vous pouvez le changer.</p>
      {champs !== undefined ? (
        <div className="mb-4 flex flex-wrap gap-2">
          {champs.map((c) => (
            <Button key={c.nom} variant="secondary" size="sm" className="max-md:h-11" aria-label={`Insérer le champ ${c.libelle}`} onClick={() => { onInserer(c.insertion); }}>
              {c.libelle}
            </Button>
          ))}
        </div>
      ) : contexte.isPending ? (
        <p role="status" className="mb-4 text-sm text-slate-600">Lecture des champs…</p>
      ) : (
        <div role="alert" className="mb-4 flex flex-wrap items-center gap-2 text-sm text-rose-800">
          <p>Les champs n’ont pas pu être lus.</p>
          <Button variant="secondary" size="sm" loading={contexte.isFetching} onClick={() => { void contexte.refetch(); }}>Réessayer</Button>
        </div>
      )}
      <ul className="divide-y divide-slate-100">
        {blocs.map((b) => (
          <li key={b.id} className="flex items-center justify-between gap-3 py-2">
            <span className="min-w-0 text-sm text-slate-900">
              <strong className="block break-words font-semibold">{b.nom}</strong>
              <span className="text-xs text-slate-600">Utilisé {b.utilise} fois</span>
            </span>
            <Button variant="ghost" size="sm" aria-label={`Insérer le bloc ${b.nom}`} onClick={() => { onInserer(b.texte); }}>Insérer</Button>
          </li>
        ))}
      </ul>
    </Bloc>
  );
}
