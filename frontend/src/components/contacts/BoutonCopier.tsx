import { useState } from 'react';
import { Button } from '@/components/ui';

/**
 * L'écriture part dans le geste même : Safari la refuse après une attente. La valeur demandée au clic voyage donc dans un
 * `ClipboardItem` porteur de la promesse. Refusée, le texte reste à l'écran, à copier à la main.
 */
export function BoutonCopier({ nom, valeur }: { nom: string; valeur: () => Promise<string> }) {
  const [dit, setDit] = useState<{ copie: boolean; texte: string } | null>(null);
  const copier = () => {
    const promesse = valeur();
    const ecrire = typeof ClipboardItem === 'function' && typeof navigator.clipboard?.write === 'function'
      ? navigator.clipboard.write([new ClipboardItem({ 'text/plain': promesse.then((t) => new Blob([t], { type: 'text/plain' })) })])
      : promesse.then((t) => navigator.clipboard.writeText(t));
    void ecrire.then(
      () => promesse.then((texte) => { setDit({ copie: true, texte }); }),
      () => promesse.then((texte) => { setDit({ copie: false, texte }); }, () => { setDit({ copie: false, texte: '' }); }),
    );
  };
  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <Button variant="ghost" size="sm" className="max-md:h-11" aria-label={`Copier ${nom}`} onClick={copier}>Copier</Button>
      <span role="status" className="text-sm text-slate-700">
        {dit === null ? null : dit.copie ? 'Copié' : dit.texte === '' ? 'Lecture impossible. Réessayez.' : <>À copier à la main : <span className="select-all break-all font-semibold">{dit.texte}</span></>}
      </span>
    </span>
  );
}
