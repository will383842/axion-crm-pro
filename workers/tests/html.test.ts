import { describe, expect, it } from 'vitest';
import { premierLienContenant, textesDesElements } from '../src/utils/html';

describe('utils/html — lecture HTML sur parse5', () => {
  it('rend le texte de chaque élément, dans l’ordre, descendants compris', () => {
    const html = '<html><head></head><body><div>Camille <b>Exemple</b></div><p>PDG</p></body></html>';
    expect(textesDesElements(html, 1, 200)).toEqual([
      'Camille ExemplePDG', 'Camille ExemplePDG', 'Camille Exemple', 'Exemple', 'PDG',
    ]);
  });

  it('respecte les bornes min et max (incluses) et ignore les commentaires', () => {
    const html = '<p>12345</p><p>123456</p><p>1234567</p><!-- 123456 -->';
    expect(textesDesElements(html, 6, 6)).toEqual(['123456']);
  });

  it('lit une page très imbriquée sans déborder la pile', () => {
    const n = 5_000;
    expect(textesDesElements('<div>'.repeat(n) + 'Texte profond', 6, 200).length).toBe(n + 2);
  });

  it('rend le premier lien <a> qui contient le motif, entités décodées', () => {
    const html = '<link href="https://linkedin.com/company/non"><a>sans href</a><a href="/x">x</a>'
      + '<a href="https://linkedin.com/company/exemple?a=1&amp;b=2">1</a><a href="https://linkedin.com/company/autre">2</a>';
    expect(premierLienContenant(html, 'linkedin.com/company/')).toBe('https://linkedin.com/company/exemple?a=1&b=2');
    expect(premierLienContenant(html, 'absent')).toBeNull();
    expect(premierLienContenant('', 'x')).toBeNull();
  });
});
