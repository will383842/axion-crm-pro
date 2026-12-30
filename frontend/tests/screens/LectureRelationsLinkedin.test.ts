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

  it('dit quoi faire d’une archive ou d’un classeur', async () => {
    for (const nom of ['archive.zip', 'relations.xlsx']) {
      expect(await lireFichierRelations(fichier('x', nom))).toHaveProperty('erreur');
    }
  });
});
