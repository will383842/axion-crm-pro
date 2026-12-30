/**
 * Recette V3/V4, identité et départ (D1, D4, D6, D7) : le bloc d'information s'écrit à l'écran, une campagne retenue dit pourquoi,
 * « à lancer » est dit, et une seule durée est annoncée (vrai plafond, relances comprises).
 */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { IdentitePage } from '@/features/envoi/reglages/IdentitePage';
import { TableauCampagnes } from '@/features/envoi/campagnes/composants/TableauCampagnes';
import { EtapeDepart } from '@/features/envoi/creation/EtapeDepart';
import { SAISIE_INITIALE } from '@/features/envoi/creation/saisie';
import { planPrevu } from '@/features/envoi/creation/outils';
import { refusIdentite } from '@/features/envoi/reglages/identite';
import type { Campagne } from '@/features/envoi/campagnes/api';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

const IDENTITE = { raison_sociale: 'ZZ Expediteur', forme: 'SAS', adresse_postale: '1 rue de l’Exemple', signature: '', lien_desinscription: true as const, lien_rendez_vous: null, bloc_information: '' };

describe('D1 — page « Identité de l’expéditeur »', () => {
  async function monter() {
    const recus: string[] = [];
    await renderScreen(<IdentitePage />, {
      path: '/envoi/reglages/identite',
      url: '/envoi/reglages/identite',
      handlers: [
        http.get(apiUrl('/envoi/reglages/identite'), () => HttpResponse.json(IDENTITE)),
        http.put(apiUrl('/envoi/reglages/identite'), async ({ request }) => {
          const corps = (await request.json()) as typeof IDENTITE;
          recus.push(corps.bloc_information);
          return HttpResponse.json(corps);
        }),
      ],
    });
    return { recus, champ: await screen.findByLabelText(/Texte placé sous chaque message/) };
  }

  it('le champ est vide, rien n’est rempli sans geste, et le manque est dit', async () => {
    const { champ } = await monter();
    expect(champ).toHaveValue('');
    expect(screen.getByRole('alert')).toHaveTextContent('le bloc d’information');
  });

  it('le texte proposé, repris tel quel, ne s’enregistre pas ; complété, il s’enregistre', async () => {
    const user = userEvent.setup();
    const { recus, champ } = await monter();
    await user.click(screen.getByRole('button', { name: 'Reprendre ce texte dans le champ' }));
    expect((champ as HTMLTextAreaElement).value).toContain('ZZ Expediteur');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(/passage « \[à compléter/)).toBeInTheDocument();
    expect(recus).toHaveLength(0);

    await user.clear(champ);
    await user.type(champ, 'Source publique, article 14.');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText('Identité enregistrée.')).toBeInTheDocument();
    expect(recus).toEqual(['Source publique, article 14.']);
  });
});

describe('suites de #1328 — « [à compléter » sous toutes ses formes', () => {
  it.each(['[à compléter', '[À COMPLÉTER', '[a completer', '[a\u0300 comple\u0301ter', '[ à\u00a0compléter'])('%s est refusé', (passage) => {
    expect(refusIdentite({ ...IDENTITE, bloc_information: `Source : ${passage} : la source].` })).toContain('[à compléter');
  });
});

describe('D4 et D6 — liste des campagnes', () => {
  const campagne = (statut: Campagne['statut'], blocage: Campagne['blocage']) =>
    ({ id: 'c-1', nom: 'Camp un', statut, blocage, envoyes: 0, touches: 0, total: 1, reponses: 0, reponses_interessees: 0, prochain_envoi_le: null, envoi_ferme: false, version: 1, etapes: 1, boites: [], cible: { type: 'tous', reference: 'tous', libelle: 'Tous', total: 1 } }) as unknown as Campagne;
  const monter = (c: Campagne) =>
    renderScreen(<TableauCampagnes campagnes={[c]} maintenant="2027-01-12T09:00:00.000Z" />, { path: '/envoi/campagnes', url: '/envoi/campagnes', landingRoutes: ['/envoi/campagnes/$campagneId'] });

  it('retenue : la raison et la date sont écrites dans la liste', async () => {
    const message = 'Le domaine rbl.example.test est trop récent pour écrire : il sera prêt le 30/01/2027.';
    await monter(campagne('en_cours', { code: 'domaine_trop_recent', message }));
    const ligne = screen.getByTestId('blocage-ligne');
    expect(within(ligne).getByText('Retenue')).toBeInTheDocument();
    expect(ligne).toHaveTextContent('30/01/2027');
  });

  it('programmée : la liste dit « À lancer »', async () => {
    await monter(campagne('programmee', null));
    expect(screen.getByText('À lancer')).toBeInTheDocument();
  });
});

describe('D7 — une seule durée, au vrai plafond, relances comprises', () => {
  it('33 personnes, chauffe 10 puis 18 : les relances à 3 jours ouvrés repoussent la fin', () => {
    const sans = planPrevu(33, [0], [10, 10, 10, 10, 10, 18], '2027-01-11')!;
    expect(sans).toEqual({ parJour: 10, jours: 4, fin: '2027-01-14' });
    const avec = planPrevu(33, [0, 3], [10, 10, 10, 10, 10, 18], '2027-01-11')!;
    // lundi 10, mardi 10, mercredi 10, jeudi : 10 relances du lundi ; les 3 dernières personnes passent le vendredi avec les relances restantes.
    expect(avec.jours).toBeGreaterThan(sans.jours);
    expect(avec.fin > sans.fin).toBe(true);
    expect(planPrevu(33, [0], [0], '2027-01-11')).toBeNull();
    // Le lundi de Pâques ne compte pas, comme au serveur.
    expect(planPrevu(2, [0], [1], '2027-03-26')).toMatchObject({ jours: 2, fin: '2027-03-30' });
    // La place des relances est gardée dès le départ, comme à la préparation : mêmes durées que l'étalement du serveur.
    expect(planPrevu(100, [0, 3, 5], [5], '2026-11-16')).toMatchObject({ jours: 76, fin: '2027-03-03' });
    expect(planPrevu(300, [0, 3, 4, 7], [10], '2026-11-16')).toMatchObject({ jours: 142, fin: '2027-06-08' });
  });

  it('l’étape 3 annonce le plafond du serveur, pas le 80 du brouillon', async () => {
    await renderScreen(<EtapeDepart saisie={{ ...SAISIE_INITIALE, depart: 'immediat' }} modifier={() => {}} restant={33} suite={() => {}} retour={() => {}} />, {
      path: '/envoi/campagnes/nouvelle',
      url: '/envoi/campagnes/nouvelle',
      handlers: [
        http.get(apiUrl('/envoi/creation/boites'), () => HttpResponse.json({ data: [] })),
        http.get(apiUrl('/envoi/creation/contexte'), () =>
          HttpResponse.json({ maintenant: '2027-01-11T08:00:00.000Z', fuseau: 'Europe/Paris', capacites: { ab: false, boites: true, plafond: false }, rythme: { domaine: 'rbl.example.test', par_jour: 20, jours: Array<number>(20).fill(20) } }),
        ),
      ],
    });
    const tuile = (await screen.findByText('par jour au plus')).parentElement!;
    expect(await within(tuile).findByText('20')).toBeInTheDocument();
    expect(screen.getByText('2 jours')).toBeInTheDocument();
  });

  it('le plafond saisi est comparé au rythme du serveur, pas à la somme des boîtes', async () => {
    const saisie = { ...SAISIE_INITIALE, depart: 'immediat' as const, plafond: 30, boites: ['b1'], capacites: { ...SAISIE_INITIALE.capacites, boites: true, plafond: true } };
    await renderScreen(<EtapeDepart saisie={saisie} modifier={() => {}} restant={33} suite={() => {}} retour={() => {}} />, {
      path: '/envoi/campagnes/nouvelle',
      url: '/envoi/campagnes/nouvelle',
      handlers: [
        http.get(apiUrl('/envoi/creation/boites'), () => HttpResponse.json({ data: [{ id: 'b1', adresse: 'a@rbl.example.test', quota_jour: 80, statut: 'en_chauffe' }] })),
        http.get(apiUrl('/envoi/creation/contexte'), () =>
          HttpResponse.json({ maintenant: '2027-01-11T08:00:00.000Z', fuseau: 'Europe/Paris', capacites: { ab: false, boites: true, plafond: true }, rythme: { domaine: 'rbl.example.test', par_jour: 10, jours: Array<number>(20).fill(10) } }),
        ),
      ],
    });
    expect(await screen.findByRole('alert')).toHaveTextContent('10 par jour au plus');
  });
});
