/** Démo — « Sans contact depuis plus de 3 ans » : deux fiches fictives, aucun geste réel. */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { api, delai } from '../../outils';

const FICHES = [
  { contact_id: 1, nom: 'Camille Exemple', entreprise: 'Société Fictive', dernier_contact_le: '2022-03-04T10:00:00+00:00', nature: 'rendez_vous', a_une_adresse: true },
  { contact_id: 2, nom: 'Dominique Témoin', entreprise: 'Atelier Imaginaire', dernier_contact_le: '2022-09-12T10:00:00+00:00', nature: 'creation', a_une_adresse: false },
];

export const handlers: HttpHandler[] = [
  http.get(api('/rgpd/sans-contact'), async ({ request }) => {
    await delai();
    const data = new URL(request.url).searchParams.get('vue') === 'marquees' ? [] : FICHES;
    return HttpResponse.json({
      actif: true, peut_effacer: true, report_mois: 12, data,
      meta: { total: data.length, page: 1, dernier: 1, sans_date: 0, prepare_le: '2027-01-01T06:20:00+00:00' },
    });
  }),
  ...['garder', 'marquer', 'effacer'].map((geste) => http.post(api(`/rgpd/sans-contact/:id/${geste}`), async () => {
    await delai();
    return HttpResponse.json(geste === 'effacer' ? { demande_id: 1 } : {});
  })),
];
