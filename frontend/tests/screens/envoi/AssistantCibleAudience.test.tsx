/**
 * B8-E — l'assistant « Nouvelle campagne » : cible pré-remplie par `?audience=`, et joignables VRAIS
 * (jamais un total présenté comme joignable, jamais « 0 » pour un nombre inconnu). Faux serveur local.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { fireEvent, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

const CHEMIN = '/envoi/campagnes/nouvelle';

interface CibleServeur {
  type: 'etiquette' | 'audience' | 'liste' | 'carnet';
  reference: string;
  libelle: string;
  total: number | null;
  joignables: number | null;
  provisoire?: boolean;
}

const AUDIENCE_12: CibleServeur = { type: 'audience', reference: '12', libelle: 'Audience test douze', total: 90, joignables: 80 };
const AUTRE: CibleServeur = { type: 'audience', reference: '3', libelle: 'Autre audience', total: 40, joignables: 35 };

/** Faux serveur : rend les cibles voulues (en notant le paramètre `audience`) et compte les estimations. */
function serveur(cibles: readonly CibleServeur[], estimation: Record<string, unknown> = { total: 90, exclus: 10, restant: 80, exclusions: { opposition: 4, clients: 3, adresses_partagees: 3 } }) {
  const trace = { audiences: [] as Array<string | null>, estimations: 0 };
  const surcharges = [
    http.get('*/envoi/creation/cibles', ({ request }) => {
      trace.audiences.push(new URL(request.url).searchParams.get('audience'));
      return HttpResponse.json({ data: cibles });
    }),
    http.post('*/envoi/brouillons/*/cible/estimation', () => {
      trace.estimations += 1;
      return HttpResponse.json(estimation);
    }),
  ];
  return { trace, surcharges };
}

async function ouvrir(url: string, surcharges: ReturnType<typeof serveur>['surcharges']) {
  await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url, handlers: [...surcharges, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
  await screen.findByRole('heading', { level: 1, name: 'Nouvelle campagne' });
}

/** Suites de #1036 : ouvrir le lien n'écrit rien ; le premier vrai changement crée le brouillon, et l'estimation suit. */
async function premierChangement() {
  fireEvent.change(await screen.findByLabelText('Nom de la campagne'), { target: { value: 'Campagne renommée' } });
  return screen.findByTestId('joignables-estimes', {}, { timeout: 3000 });
}

describe('B8-E — assistant : audience dans l’adresse et joignables vrais', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
  });

  it('?audience=12 : la cible est cochée, le serveur reçoit l’audience, une seule estimation', async () => {
    const { trace, surcharges } = serveur([AUTRE, AUDIENCE_12]);
    await ouvrir(`${CHEMIN}?audience=12`, surcharges);
    expect(await screen.findByRole('radio', { name: /Audience test douze/ })).toBeChecked();
    expect(screen.getByRole('radio', { name: /Autre audience/ })).not.toBeChecked();
    expect(screen.getByLabelText('Nom de la campagne')).toHaveValue('Campagne Audience test douze');
    expect(trace.estimations).toBe(0);
    await premierChangement();
    await waitFor(() => { expect(trace.estimations).toBe(1); });
    // Laisse passer d'éventuelles requêtes en double avant de conclure.
    await new Promise((r) => setTimeout(r, 150));
    expect(trace.estimations).toBe(1);
    expect(trace.audiences).toContain('12');
  });

  it('nombre non compté : la cible reste proposée et se choisit, sans « 0 » ni « null »', async () => {
    const { surcharges } = serveur([AUTRE, { type: 'etiquette', reference: 'zz-repandue', libelle: 'Étiquette répandue', total: null, joignables: null }]);
    await ouvrir(CHEMIN, surcharges);
    const choix = await screen.findByRole('radio', { name: /Étiquette répandue/ });
    expect(choix.closest('label')).toHaveTextContent(/^Étiquette répandueCalcul en cours : le nombre va s’afficher\.$/);
    fireEvent.click(choix);
    expect(choix).toBeChecked();
  });

  it('?etiquette= : une étiquette qui sort des premières pendant la relecture ne fait pas perdre la saisie', async () => {
    const vide: CibleServeur = { type: 'etiquette', reference: 'zz-vide', libelle: 'Étiquette vide', total: null, joignables: null };
    let lectures = 0;
    const surcharge = http.get('*/envoi/creation/cibles', ({ request }) => {
      const p = new URL(request.url).searchParams;
      lectures += 1;
      // Comme le serveur : d'abord parmi les premières (pas encore comptée), puis rangée après les autres, sauf si demandée.
      const rendue = lectures === 1 || p.get('etiquette') === 'zz-vide';
      return HttpResponse.json({ data: rendue ? [{ ...vide, total: lectures === 1 ? null : 0 }, AUTRE] : [AUTRE] });
    });
    await ouvrir(`${CHEMIN}?etiquette=zz-vide`, [surcharge, ...serveur([]).surcharges.slice(1)]);
    fireEvent.change(await screen.findByLabelText('Nom de la campagne'), { target: { value: 'Mon nom à moi' } });
    await waitFor(() => { expect(lectures).toBeGreaterThan(1); }, { timeout: 6000 });
    await new Promise((r) => setTimeout(r, 200));
    expect(screen.getByLabelText('Nom de la campagne')).toHaveValue('Mon nom à moi');
    expect(screen.getByRole('radio', { name: /Étiquette vide/ })).toBeChecked();
  }, 15_000);

  it('audience inconnue : aucune cible cochée, aucun message d’erreur', async () => {
    const { trace, surcharges } = serveur([AUTRE]);
    await ouvrir(`${CHEMIN}?audience=999`, surcharges);
    expect(await screen.findByRole('radio', { name: /Autre audience/ })).not.toBeChecked();
    expect(screen.queryByRole('radio', { checked: true })).not.toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(trace.estimations).toBe(0);
  });

  it('une audience mal formée dans l’adresse n’est pas transmise au serveur', async () => {
    const { trace, surcharges } = serveur([AUTRE]);
    await ouvrir(`${CHEMIN}?audience=${encodeURIComponent('1 OR 1=1')}`, surcharges);
    await screen.findByRole('radio', { name: /Autre audience/ });
    expect(trace.audiences).toEqual([null]);
  });

  it('segment incomplet : le nombre est dit provisoire, et le refus du serveur s’affiche tel quel', async () => {
    const { surcharges } = serveur([{ ...AUDIENCE_12, provisoire: true }, AUTRE]);
    const message = 'Le segment choisi est en cours de calcul : son nombre de membres est provisoire.';
    const refus = http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({ error: 'segment_incomplet', message }, { status: 409 }));
    await ouvrir(`${CHEMIN}?audience=12`, [refus, ...surcharges]);
    expect(await screen.findAllByText(/^Nombre provisoire/)).toHaveLength(1);
    fireEvent.change(screen.getByLabelText('Nom de la campagne'), { target: { value: 'Campagne renommée' } });
    expect(await screen.findByText(message, {}, { timeout: 5000 })).toBeVisible();
  }, 10_000);

  it('joignables: null : la liste n’affiche jamais « 0 » ni le total comme joignable', async () => {
    const { surcharges } = serveur([{ ...AUDIENCE_12, total: 57, joignables: null }]);
    await ouvrir(`${CHEMIN}`, surcharges);
    const radio = await screen.findByRole('radio', { name: /Audience test douze/ });
    const carte = radio.closest('label');
    expect(carte).not.toBeNull();
    expect(carte).toHaveTextContent(/57\s+membres/);
    expect(carte).not.toHaveTextContent(/joignables/i);
    expect(carte?.textContent ?? '').not.toMatch(/(^|\D)0(\D|$)/);
  });

  it('estimation complète : « Joignables » est le reste après exclusions, sans « au moins »', async () => {
    const { surcharges } = serveur([AUDIENCE_12]);
    await ouvrir(`${CHEMIN}?audience=12`, surcharges);
    const zone = await premierChangement();
    expect(zone).toHaveTextContent(/Joignables/);
    expect(zone).toHaveTextContent(/80/);
    expect(zone).not.toHaveTextContent(/au moins/);
  });

  it('complet: false : « au moins N sur M examinés », jamais un chiffre ferme', async () => {
    const { surcharges } = serveur([AUDIENCE_12], {
      total: 5000, exclus: 800, restant: 4200, complet: false, exclusions_evaluees: true, exclusions: { opposition: 500, clients: 200, adresses_partagees: 100 },
    });
    await ouvrir(`${CHEMIN}?audience=12`, surcharges);
    const zone = await premierChangement();
    expect(zone).toHaveTextContent(/au moins\s+4\D?200\s+sur\s+5\D?000\s+examinés/);
    expect(screen.getByText(/Ce n’est pas le total : seules les 5\D?000 premières fiches ont été lues/)).toBeVisible();
  });

  it('exclusions non évaluées : le total n’est jamais présenté comme joignable', async () => {
    const { surcharges } = serveur([AUDIENCE_12], { total: 90, exclus: 0, restant: 90, exclusions_evaluees: false, exclusions: {} });
    await ouvrir(`${CHEMIN}?audience=12`, surcharges);
    const zone = await premierChangement();
    expect(zone).toHaveTextContent(/non évalués/i);
    expect(zone).not.toHaveTextContent(/90/);
  });
});
