/**
 * UN CHIFFRE INCONNU NE S'AFFICHE JAMAIS « 0 ».
 *
 * Vu à l'écran : pendant le chargement, « Entreprises » affichait « 0 entreprises actives », « Passages » « 0 % de
 * succès, aucun échec », « Étiquettes » 0 partout. Un zéro est une AFFIRMATION : tant que le serveur n'a rien dit (ou qu'il
 * a échoué), l'écran ne peut pas l'écrire.
 *
 * Cette garde balaie TOUS les écrans du vrai arbre de routes, dans trois états :
 *   - en attente : aucune réponse du serveur ;
 *   - panne : chaque lecture répond 500.
 *   - dégradé : une réponse 200 marquée `degraded`, pour les écrans à compteurs qui la reçoivent.
 * Dans tous les cas, aucun « 0 » ne doit se lire dans la page.
 */
import { screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { adressesDesEcrans, DEGRADE, EN_ATTENTE, EN_PANNE, ouvrirEcran } from '../helpers/ecrans';

// La carte (maplibre, WebGL) ne vit pas sous jsdom : son démontage (`map.remove()`) fait échouer l'écran selon la charge.
vi.mock('@/features/coverage/FranceCoverageMap', () => ({ FranceCoverageMap: () => <div>carte</div> }));

/** Un « 0 » isolé : « 0 », « 0 % », « 0 fiche », « (0) ». Jamais « 10 », « 0,5 », « 2020 » ni une heure « 0:30 ». */
const ZERO = /(^|[\s(+≈·/])0(?=$|[\s)%/·.€])(?![.,]\d)/;
/** Les zéros qui n'annoncent aucun chiffre lu : champs de saisie, règles écrites en dur. */
const PERMIS: Record<string, RegExp> = {
  // Curseur de réglage du score minimum (« 0 » est la valeur CHOISIE, et le début de l'échelle).
  '/audiences/new': /^(Score qualité minimum : )?0$/,
};

/** Les écrans à compteurs dont le serveur sait répondre « 200, mais je n'ai pas pu lire » (`degraded`). */
const A_REPONSE_DEGRADEE = ['/audiences', '/collecte/passages', '/collectes', '/companies', '/coverage', '/journalists', '/media', '/rgpd/ai-act', '/tags'];

function zerosAffiches(adresse: string): string[] {
  const page = document.querySelector('#main');
  if (page === null) return ['page absente'];
  const trouves: string[] = [];
  const parcours = document.createTreeWalker(page, NodeFilter.SHOW_ELEMENT);
  for (let n = parcours.nextNode(); n !== null; n = parcours.nextNode()) {
    const el = n as Element;
    if (['SCRIPT', 'STYLE', 'OPTION'].includes(el.tagName)) continue;
    const texte = [...el.childNodes].filter((c) => c.nodeType === Node.TEXT_NODE).map((c) => c.textContent ?? '').join('').trim();
    if (ZERO.test(texte) && PERMIS[adresse]?.test(texte) !== true) trouves.push(`« ${texte} » dans « ${(el.parentElement?.textContent ?? '').slice(0, 80)} »`);
  }
  return trouves;
}

describe('aucun faux zéro', () => {
  it('le balayage voit bien les écrans (témoin)', () => {
    expect(adressesDesEcrans().length).toBeGreaterThan(60);
    expect(adressesDesEcrans()).toEqual(expect.arrayContaining(['/companies', '/collecte/passages', '/tags']));
  });

  it('le détecteur reconnaît un zéro affiché, et lui seul (témoin)', () => {
    for (const oui of ['0', '0 %', '0%', '0 entreprise', '(0)', '≈ 0', '0 € / 5']) expect(ZERO.test(oui)).toBe(true);
    for (const non of ['10', '0,5', '2020', '0:30', '100 %', '—']) expect(ZERO.test(non)).toBe(false);
  });

  it.each(adressesDesEcrans())('en attente du serveur : %s', async (adresse) => {
    await ouvrirEcran(adresse, EN_ATTENTE);
    expect(screen.queryByText(/page introuvable/i)).toBeNull();
    expect(zerosAffiches(adresse)).toEqual([]);
  });

  it.each(adressesDesEcrans())('serveur en panne : %s', async (adresse) => {
    await ouvrirEcran(adresse, EN_PANNE);
    expect(zerosAffiches(adresse)).toEqual([]);
  });

  it.each(A_REPONSE_DEGRADEE)('réponse dégradée : %s', async (adresse) => {
    await ouvrirEcran(adresse, DEGRADE);
    expect(zerosAffiches(adresse)).toEqual([]);
  });
});
