/**
 * La lecture, dans le navigateur, du fichier des relations : notes en tête, trois séparateurs, deux encodages,
 * guillemets, dates en anglais ou en français. Seuls le prénom, le nom, le lien et la date sont gardés.
 */
import { describe, expect, it } from 'vitest';
import { lireFichierRelations, lireRelations } from '@/features/relations-linkedin/lireRelations';

const NOTES = 'Notes:\n"Certaines adresses manquent, voir l’aide, c’est normal."\n\n';
const lues = (texte: string) => {
  const r = lireRelations(texte);
  if ('erreur' in r) throw new Error(r.erreur);
  return r.lignes;
};

describe('lireRelations', () => {
  it('saute les notes et garde le numéro de ligne du fichier', () => {
    const l = lues(`${NOTES}First Name,Last Name,URL,Connected On\nAda,Exemple,https://profil.example.test/in/ada,30 Dec 2025\n`);
    expect(l).toEqual([{ ligne: 5, prenom: 'Ada', nom: 'Exemple', url: 'https://profil.example.test/in/ada', date: '30 Dec 2025' }]);
  });

  it.each([[','], [';'], ['\t']])('lit le séparateur %j', (s) => {
    const l = lues(`${NOTES}${['First Name', 'Last Name', 'URL', 'Connected On'].join(s)}\n${['Ada', 'Exemple', 'u', '1 Jan 2025'].join(s)}\n`);
    expect(l[0]).toMatchObject({ prenom: 'Ada', nom: 'Exemple', url: 'u', date: '1 Jan 2025' });
  });

  it('lit les titres en français, les guillemets et une date en français', () => {
    const l = lues('Prénom;Nom;URL;Adresse e-mail;Entreprise;Poste;Connecté le\n"Jean ""JJ""";"Exemple, PhD";u;secret@example.test;Société;Chef;3 févr. 2024\n');
    expect(l).toEqual([{ ligne: 2, prenom: 'Jean "JJ"', nom: 'Exemple, PhD', url: 'u', date: '3 févr. 2024' }]);
  });

  it('refuse un fichier sans les titres attendus, ou vide', () => {
    expect(lireRelations('a,b\n1,2\n')).toHaveProperty('erreur');
    expect(lireRelations('First Name,Last Name,URL,Connected On\n')).toHaveProperty('erreur');
  });

  it('refuse plus de 30 000 personnes', () => {
    expect(lireRelations(`First Name,Last Name,URL\n${'a,b,u\n'.repeat(30_001)}`)).toHaveProperty('erreur');
  });
});

describe('fichiers particuliers', () => {
  const TITRES = 'First Name,Last Name,URL,Connected On\n';

  it('un guillemet au milieu d’un nom ne fait perdre aucune personne', () => {
    const l = lues(`${TITRES}Jean "JJ,Exemple,u1,1 Jan 2025\nAda,Exemple,u2,2 Jan 2025\nBob,Exemple,u3,3 Jan 2025\n`);
    expect(l.map((x) => [x.ligne, x.prenom, x.url])).toEqual([[2, 'Jean "JJ', 'u1'], [3, 'Ada', 'u2'], [4, 'Bob', 'u3']]);
  });

  it.each([
    ['jamais refermé', '"Ada,Exemple,u1,1 Jan 2025\nBob,Exemple,u2,2 Jan 2025\n'],
    ['refermé plus bas', '"Ada,Exemple,u1,1 Jan 2025\nBob,"Exemple",u2,2 Jan 2025\n'],
  ])('un guillemet %s est dit, avec sa ligne : rien n’est avalé en silence', (_cas, corps) => {
    expect(lireRelations(TITRES + corps)).toEqual({ erreur: expect.stringMatching(/guillemet.*ligne 2/) as string });
  });

  it('formules et balises restent du texte, à l’identique', () => {
    const l = lues(`${TITRES}=1+1,<img src=x onerror=alert(1)>,javascript:alert(1),@SUM(A1)\n`);
    expect(l).toEqual([{ ligne: 2, prenom: '=1+1', nom: '<img src=x onerror=alert(1)>', url: 'javascript:alert(1)', date: '@SUM(A1)' }]);
  });

  it('30 000 personnes sont lues, avec le bon numéro de ligne', () => {
    const l = lues(NOTES + TITRES + Array.from({ length: 30_000 }, (_, i) => `Ada,Exemple ${i},https://profil.example.test/in/p-${i},30 Dec 2025`).join('\n'));
    expect(l).toHaveLength(30_000);
    expect(l.at(-1)).toMatchObject({ ligne: 30_004, nom: 'Exemple 29999' });
  });
});

describe('lireFichierRelations', () => {
  const fichier = (octets: number[] | string, nom = 'Connections.csv') => new File([typeof octets === 'string' ? octets : new Uint8Array(octets)], nom);
  const texte = 'First Name,Last Name,URL\nHélène,Exemple,u\n';

  it('lit l’UTF-8 et le Windows-1252', async () => {
    const latin = [...texte].map((c) => c.charCodeAt(0));
    for (const f of [fichier(texte), fichier(latin)]) {
      const r = await lireFichierRelations(f);
      expect('lignes' in r && r.lignes[0]?.prenom).toBe('Hélène');
    }
  });

  it('lit l’UTF-16 avec sa marque', async () => {
    const octets = [0xff, 0xfe, ...[...texte].flatMap((c) => [c.charCodeAt(0) & 0xff, c.charCodeAt(0) >> 8])];
    const r = await lireFichierRelations(fichier(octets));
    expect('lignes' in r && r.lignes[0]?.prenom).toBe('Hélène');
  });

  it('refuse un fichier vide, une archive renommée et un fichier démesuré, sans rien lire de ce dernier', async () => {
    expect(await lireFichierRelations(fichier(''))).toHaveProperty('erreur');
    expect(await lireFichierRelations(fichier([0x50, 0x4b, 3, 4, 0, 0xff, 0x9d]))).toHaveProperty('erreur');
    const enorme = fichier(texte);
    Object.defineProperty(enorme, 'size', { value: 21 * 1024 * 1024 });
    expect(await lireFichierRelations(enorme)).toEqual({ erreur: expect.stringContaining('trop gros') as string });
  });

  it('dit quoi faire d’une archive ou d’un classeur', async () => {
    for (const nom of ['archive.zip', 'relations.xlsx']) {
      expect(await lireFichierRelations(fichier('x', nom))).toHaveProperty('erreur');
    }
  });
});
