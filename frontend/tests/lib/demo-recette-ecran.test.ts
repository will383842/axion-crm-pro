/**
 * Recette par l'écran (26/12) : la démo refuse les valeurs invalides comme le vrai serveur, propose
 * `p=none` pour un domaine neuf et ne déclare rien « en règle » sur une campagne sans boîte.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { getResponse } from 'msw';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers';

async function appeler<T>(methode: string, chemin: string, corps?: unknown): Promise<{ statut: number; json: T }> {
  const init: RequestInit = { method: methode };
  if (corps !== undefined) {
    init.body = JSON.stringify(corps);
    init.headers = { 'content-type': 'application/json' };
  }
  const reponse = await getResponse(handlers, new Request(`http://localhost/api/v1${chemin}`, init));
  expect(reponse, `${methode} ${chemin}`).toBeDefined();
  return { statut: reponse!.status, json: (await reponse!.json()) as T };
}

beforeEach(() => demoDb.reinitialiser());

describe('L1 — oppositions : la démo refuse une valeur invalide', () => {
  it('« Vérifier » répond 422 à autre chose qu’une adresse e-mail', async () => {
    for (const adresse of ['abc', 'abc@', '@societe.example', 'societe.example']) {
      expect((await appeler('POST', '/envoi/puis-je-ecrire', { adresse })).statut, adresse).toBe(422);
    }
    expect((await appeler('POST', '/envoi/puis-je-ecrire', { adresse: 'jean@societe.example' })).statut).toBe(200);
  });

  it('n’inscrit au registre ni adresse, ni domaine, ni SIREN mal formés', async () => {
    const avant = demoDb.opposition.compter();
    for (const [portee, valeur] of [['adresse', 'abc'], ['domaine', 'abc'], ['domaine', 'a@b.example'], ['organisation', 'abc']]) {
      expect((await appeler('POST', '/envoi/opposition', { portee, valeur, motif: 'Demande reçue' })).statut, `${portee} ${valeur}`).toBe(422);
    }
    expect(demoDb.opposition.compter()).toBe(avant);
  });

  it('accepte les valeurs bien formées', async () => {
    for (const [portee, valeur] of [['adresse', 'jean@societe.example'], ['domaine', 'societe.example'], ['organisation', '123 456 789']]) {
      expect((await appeler('POST', '/envoi/opposition', { portee, valeur, motif: 'Demande reçue' })).statut, `${portee} ${valeur}`).toBe(201);
    }
  });
});

describe('L2 — domaine ajouté', () => {
  it('propose un enregistrement DMARC en p=none, jamais p=null', async () => {
    const ajout = await appeler<{ domaine: { id: string } }>('POST', '/envoi/domaines', { nom: 'recette-neuf.example', flux: 'prospection' });
    expect(ajout.statut).toBe(201);
    const fiche = await appeler('GET', `/envoi/domaines/${ajout.json.domaine.id}`);
    expect(JSON.stringify(fiche.json)).toContain('v=DMARC1; p=none;');
    expect(JSON.stringify(fiche.json)).not.toContain('p=null');
  });
});

describe('L4 — campagne sans boîte choisie', () => {
  it('ne marque pas « En règle » des domaines et un plafond jamais vérifiés', async () => {
    const brouillon = await appeler<{ id: string }>('POST', '/envoi/brouillons', { nom: '' });
    const { json } = await appeler<{ controles: { code: string; etat: string; libelle: string; detail: string | null }[] }>(
      'GET', `/envoi/brouillons/${brouillon.json.id}/controles`,
    );
    for (const code of ['domaines_sains', 'plafond_respecte']) {
      expect(json.controles.find((x) => x.code === code), code).toBeUndefined();
    }
    expect(json.controles.find((x) => x.code === 'boites_pretes')?.etat).toBe('attention');
    expect(JSON.stringify(json.controles)).not.toMatch(/0 sur 0|, 0 possibles/);
  });
});
