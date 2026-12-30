/** Lieu, métier et effectif : traduction des champs de l'écran en critères, et retour. */
import { describe, expect, it } from 'vitest';
import { PUCES_VIDES, criteresDesPuces, erreurDeSaisie, pucesDepuis, type Puces } from '@/features/audiences/puces';
import { criteresLisibles } from '@/features/audiences/criteres-lisibles';
import { phraseDuRayon } from '@/features/audiences/lieux';
import { METIER_PRESETS, correspondAuMetier } from '@/features/audiences/metiers';
import { FONCTIONS_PROPOSEES } from '@/features/audiences/destinataires';

const puces = (p: Partial<Puces>): Puces => ({ ...PUCES_VIDES, ...p });

describe('critères de lieu et de métier', () => {
  it('ville et rayon, ville seule', () => {
    expect(criteresDesPuces(puces({ commune: '38185', km: 20 })).all).toEqual([{ field: 'autour_de', op: 'eq', value: { commune: '38185', km: 20 } }]);
    expect(criteresDesPuces(puces({ commune: '38185' })).all).toEqual([{ field: 'commune', op: 'in', value: ['38185'] }]);
  });

  it('code d’activité, nom et tranche d’effectif', () => {
    const c = criteresDesPuces(puces({ naf: '10.71C, 43', nomContient: 'boulangerie', nomExclu: 'notaire, office notarial', effectifs: ['01', '02'] }));
    expect(c.all).toEqual([
      { field: 'naf_rev2', op: 'in', value: ['10.71C', '43'] },
      { field: 'nom_contient', op: 'contains_any', value: ['boulangerie'] },
      { field: 'effectif_range', op: 'in', value: ['01', '02'] },
    ]);
    expect(c.not).toEqual([{ field: 'nom_contient', op: 'contains_any', value: ['notaire', 'office notarial'] }]);
  });

  it('un segment enregistré se relit, même quand la base a changé l’ordre des clés', () => {
    const enregistre = {
      all: [{ field: 'autour_de', op: 'eq', value: { km: 20, commune: '38185' } }, { field: 'effectif_range', op: 'in', value: ['11'] }],
      not: [{ field: 'nom_contient', op: 'contains_any', value: ['notaire'] }],
    };
    const { puces: p, reste } = pucesDepuis(enregistre);
    expect([p.commune, p.km, p.effectifs, p.nomExclu]).toEqual(['38185', 20, ['11'], 'notaire']);
    expect(reste).toEqual({});
  });

  it('le segment presse garde le lieu', () => {
    const c = criteresDesPuces(puces({ audiencePresse: true, commune: '38185', km: 10 }));
    expect(c.all?.map((x) => x.field)).toContain('autour_de');
  });

  it('phrases lisibles', () => {
    expect(phraseDuRayon('Grenoble', 47, 20)).toBe('Grenoble et 47 communes à moins de 20 km');
    expect(phraseDuRayon('Grenoble', 1, 2)).toBe('Grenoble et 1 commune à moins de 2 km');
    const lignes = criteresLisibles(
      { all: [{ field: 'autour_de', op: 'eq', value: { commune: '38185', km: 20 } }, { field: 'naf_rev2', op: 'in', value: ['43'] }, { field: 'effectif_range', op: 'in', value: ['01'] }] },
      {}, undefined, { '38185:20': 'Grenoble et 47 communes à moins de 20 km' },
    );
    expect(lignes.map((l) => `${l.libelle} : ${l.valeur}`)).toEqual([
      'Ville : Grenoble et 47 communes à moins de 20 km',
      'Code d’activité : commence par 43',
      'Nombre de salariés : 1 ou 2 salariés',
    ]);
  });

  it('un métier se trouve par un mot usuel, sans accents', () => {
    expect(correspondAuMetier('restaurants', 'Restaurants', 'resto')).toBe(true);
    expect(correspondAuMetier('medecins', 'Médecins généralistes et spécialistes', 'medecin')).toBe(true);
    expect(correspondAuMetier('plombiers-chauffagistes', 'Plombiers', 'coiff')).toBe(false);
  });

  it.each([
    ['boulanger', 'boulangeries-patisseries'], ['boulangers', 'boulangeries-patisseries'], ['boulangère', 'boulangeries-patisseries'], ['Plombier', 'plombiers-chauffagistes'],
    ['avocat', 'professions-juridiques'], ['avocats', 'professions-juridiques'], ['resto', 'restaurants'], ['restos', 'restaurants'], ['coiffeur', 'coiffeurs'],
    ['coiffeuse', 'coiffeurs'], ['garage', 'garages-carrosseries'], ['garagistes', 'garages-carrosseries'],
  ])('« %s » trouve ce métier, et lui seul', (saisie, attendu) => {
    expect(METIER_PRESETS.filter((m) => correspondAuMetier(m.code, m.label, saisie)).map((m) => m.code)).toEqual([attendu]);
  });

  it('une saisie trop courte est dite simplement, jamais retirée en silence', () => {
    const erreur = (p: Partial<Puces>) => erreurDeSaisie(criteresDesPuces(puces(p)));
    expect(erreur({ nomContient: 'bo' })).toBe('Nom de l’entreprise : écrivez au moins 3 lettres par mot.');
    expect(erreur({ nomExclu: 'notaire, of' })).toContain('3 lettres');
    expect(erreur({ nomContient: 'de la' })).toContain('3 lettres'); // les articles ne comptent pas, comme sur le serveur
    expect(erreur({ nomContient: 'de la x' })).toContain('3 lettres');
    for (const naf of ['4', '43.9999', 'boulanger', '43C']) expect(erreur({ naf })).toContain('2 chiffres');
    for (const naf of ['43', '10.7', '10.71c', '1071C, 43.2']) expect(erreur({ naf })).toBeNull();
    expect(erreur({ nomContient: 'été', commune: '38185', km: 20 })).toBeNull();
    expect(criteresDesPuces(puces({ nomContient: 'bo' })).all).toHaveLength(1);
  });

  it('les fonctions proposées comprennent Commercial, Achats et Ressources humaines', () => {
    expect(FONCTIONS_PROPOSEES).toEqual(expect.arrayContaining(['Commercial', 'Achats', 'Ressources humaines']));
  });
});
