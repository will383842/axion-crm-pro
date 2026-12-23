/** Démo de la carte « File de contact » (V4-15, Réglages > Mon entreprise). File éteinte au départ ; rien n'est appelé ni envoyé. */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { ReglagesFile } from '@/features/settings/FileContactReglages';
import { demoDb } from '../../base';
import { api, delai, erreur, repondreEtatForce } from '../../outils';

type Ligne = ReglagesFile & { id: string };

/** Les valeurs de départ du serveur (`ReglagesFileContact::DEFAUTS`), qui sont aussi ses bornes. */
const DEPART: ReglagesFile = {
  actif: false,
  jours: [1, 2, 3, 4, 5],
  plages: [{ debut: '10:00', fin: '13:00' }, { debut: '14:00', fin: '20:00' }],
  feries_supplementaires: [],
  plafond_jour: 20,
  plafond_personne_30j: 4,
};

function zone() {
  demoDb.etendre('file-contact', () => ({ reglages: [{ id: 'file', ...DEPART }] }));
  return demoDb.zone<Ligne>('file-contact', 'reglages');
}

function rendre(l: ReglagesFile | undefined) {
  const { actif, jours, plages, feries_supplementaires, plafond_jour, plafond_personne_30j } = l ?? DEPART;
  return HttpResponse.json({ actif, jours, plages, feries_supplementaires, plafond_jour, plafond_personne_30j } satisfies ReglagesFile);
}

export const handlers: HttpHandler[] = [
  http.get(api('/reglages/file-contact'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, {});
    return force ?? rendre(zone().trouver('file'));
  }),
  http.put(api('/reglages/file-contact'), async ({ request }) => {
    await delai();
    const voulus = (await request.json()) as ReglagesFile;
    if (voulus.plafond_jour > DEPART.plafond_jour || voulus.plafond_personne_30j > DEPART.plafond_personne_30j) {
      return erreur(422, 'validation', 'Les limites de départ peuvent être resserrées, pas élargies.');
    }
    return rendre(zone().modifier('file', { ...DEPART, ...voulus }));
  }),
];
