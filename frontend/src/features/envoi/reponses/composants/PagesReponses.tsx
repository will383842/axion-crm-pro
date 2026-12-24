import { Button } from '@/components/ui';
import type { useListeReponses } from './requetes';

/** La suite d'une liste de réponses, avec le vrai total. Rien tant que tout tient sur une page. */
export function PagesReponses({ page, pages, total, allerPage }: ReturnType<typeof useListeReponses>['pagination']) {
  if (pages <= 1) return null;
  return (
    <nav aria-label="Pages des réponses" className="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600">
      <span>Page {page} sur {pages} · {total.toLocaleString('fr-FR')} réponses</span>
      <span className="flex gap-2">
        <Button variant="secondary" className="max-md:h-11" disabled={page <= 1} onClick={() => allerPage(page - 1)}>Précédent</Button>
        <Button variant="secondary" className="max-md:h-11" disabled={page >= pages} onClick={() => allerPage(page + 1)}>Suivant</Button>
      </span>
    </nav>
  );
}
