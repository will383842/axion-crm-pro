/** Démo d'Envoi — messages retenus par un filtre anti-spam (contrat `backend/openapi/envoi/reponses.yaml`). Données et domaines FICTIFS. */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { components } from '@/features/envoi/api/reponses';
import { demoDb } from '../../base';
import { ilYa } from '../../horloge';
import { api, delai, erreur, repondreEtatForce } from '../../outils';

type Decision = 'valide' | 'abandonne' | 'reponse';
type Ligne = components['schemas']['ValidationDemandee'] & { decision: Decision | null };

const fabrique = () => ({
  demandes: [
    { id: 1, entreprise: 'Menuiserie fictive', adresse: 'contact@menuiserie.example.test', boite: 'claire@envoi.example.test', recue_le: ilYa(1, 9, 5), filtre: 'Mailinblack', lien: 'https://filtre-a.example.test/validation/jeton-fictif', domaine: 'filtre-a.example.test', texte: 'Bonjour,\nPour que votre message soit remis à son destinataire, cliquez sur le bouton.', decision: null },
    { id: 2, entreprise: 'Imprimerie fictive', adresse: 'accueil@imprimerie.example.test', boite: 'claire@envoi.example.test', recue_le: ilYa(2, 15, 40), filtre: 'Altospam', lien: null, domaine: null, texte: 'Votre courriel est retenu en attente de confirmation. Recopiez le code reçu.', decision: null },
  ] as Ligne[],
});
function demandes() {
  demoDb.etendre('validations', fabrique);
  return demoDb.zone<Ligne>('validations', 'demandes');
}
const decider = (geste: string, decision: Decision) => http.post(api(`/envoi/validations/:id/${geste}`), async ({ params }) => {
  await delai();
  const d = demandes().tous().find((x) => String(x.id) === params['id']);
  if (!d) return erreur(404, 'introuvable', 'Cette demande n’existe pas.');
  if (d.decision !== null && d.decision !== decision) return erreur(409, 'deja_tranchee', 'Cette demande a déjà été traitée autrement.');
  demandes().modifier(d.id, { decision });
  return HttpResponse.json({ decision, relances_reprises: decision === 'valide' });
});

export const handlers: HttpHandler[] = [
  http.get(api('/envoi/validations'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    return force ?? HttpResponse.json({ data: demandes().filtrer((d) => d.decision === null).map(({ decision: _, ...d }) => d) });
  }),
  decider('valider', 'valide'),
  decider('abandonner', 'abandonne'),
  decider('reponse', 'reponse'),
];
