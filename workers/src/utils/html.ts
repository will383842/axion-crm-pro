import { parse } from 'parse5';
import type { DefaultTreeAdapterMap } from 'parse5';

/**
 * Lecture HTML minimale, directement sur `parse5` (un seul paquet à surveiller).
 *
 * Remplace `cheerio` : sa dernière version (1.2.0) exige `domutils` 3, visé par
 * des avis HIGH sans correctif dans cette branche, et forcer `domutils` 4 la
 * casse à l'exécution (`adapter.isTag is not a function`).
 * Parcours ITÉRATIFS : une page très imbriquée ne fait pas déborder la pile.
 */
type Noeud = DefaultTreeAdapterMap['node'];
type Element = DefaultTreeAdapterMap['element'];

function enfants(noeud: Noeud): Noeud[] {
  // Le contenu d'un <template> vit dans `content`, pas dans `childNodes`.
  if ('content' in noeud) return [noeud.content];
  return 'childNodes' in noeud ? noeud.childNodes : [];
}

/** Nœuds descendants (racine comprise), dans l'ordre du document. */
function* parcourir(racine: Noeud): Generator<Noeud> {
  const pile: Noeud[] = [racine];
  let noeud: Noeud | undefined;
  while ((noeud = pile.pop()) !== undefined) {
    yield noeud;
    const suite = enfants(noeud);
    for (let i = suite.length - 1; i >= 0; i--) pile.push(suite[i]!);
  }
}

function* elements(html: string): Generator<Element> {
  for (const noeud of parcourir(parse(html))) {
    if ('tagName' in noeud) yield noeud;
  }
}

/**
 * Le texte de chaque élément (descendants compris) dont la longueur tient dans
 * [min, max], dans l'ordre du document. La lecture d'un élément s'arrête dès
 * que `max` est dépassé.
 */
export function textesDesElements(html: string, min: number, max: number): string[] {
  const textes: string[] = [];
  for (const element of elements(html)) {
    let texte = '';
    for (const noeud of parcourir(element)) {
      if (noeud.nodeName === '#text' && 'value' in noeud) texte += noeud.value;
      if (texte.length > max) break;
    }
    if (texte.length >= min && texte.length <= max) textes.push(texte);
  }
  return textes;
}

/** Le `href` du premier lien `<a>` qui contient `motif`, sinon `null`. */
export function premierLienContenant(html: string, motif: string): string | null {
  for (const element of elements(html)) {
    if (element.tagName !== 'a') continue;
    const href = element.attrs.find((a) => a.name === 'href')?.value;
    if (href !== undefined && href.includes(motif)) return href;
  }
  return null;
}
