/**
 * ÉCRAN `/audiences/new` — `src/features/audiences/AudienceBuilderPage.tsx`.
 *
 * Famille : FORMULAIRE COMPLEXE — react-hook-form, huit familles de critères,
 * aperçu en direct anti-rebond (500 ms), création puis redirection.
 *
 * Le cœur de l'écran n'est pas visuel : c'est la TRADUCTION des gestes en
 * `criteria` (`{ field, op, value }`). Une erreur de `field` ou d'`op` produit
 * un segment qui a l'air correct et ne cible pas les bonnes entreprises. On
 * assure donc le corps RÉELLEMENT posté, pas seulement l'écran.
 *
 * ⚠️ ANTI-REBOND DE 500 ms — piège coûteux, réglé ici une fois pour toutes.
 * Le réflexe (`vi.useFakeTimers()` + `userEvent.setup({ advanceTimers })`) FAIT
 * EXPIRER les quatre parcours : MSW résout ses requêtes sur des minuteurs
 * réels, que les faux minuteurs gèlent — la réponse n'arrive jamais. On laisse
 * donc le temps s'écouler pour de vrai et on attend avec `waitFor({ timeout })`.
 * Coût mesuré : ~1 s par parcours. À copier tel quel pour tout écran anti-rebond.
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { toast } from 'sonner';

import { delay, http, HttpResponse } from 'msw';
import { api } from '@/lib/api';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, postStatus, recordPost } from '../msw/handlers';

const PATH = '/audiences/new';
const LANDING = [{ path: '/audiences' }, { path: '/audiences/$audienceId' }];

/** Marge d'attente couvrant l'anti-rebond de 500 ms de l'aperçu. */
const DEBOUNCE = { timeout: 3000 } as const;

interface Critere {
  field: string;
  op: string;
  value: unknown;
}
interface Corps {
  name: string;
  description?: string;
  criteria: { all: Critere[] };
  is_active: boolean;
  auto_refresh: boolean;
}

/**
 * La puce d'un préréglage, désignée par son CONTENU et non par son nom
 * accessible.
 *
 * 🔴 DÉFAUT D'ACCESSIBILITÉ CONSTATÉ (non corrigé ici : `src/**` est hors du
 * périmètre de ce lot). `Field` (`AudienceBuilderPage.tsx:495`) enveloppe ses
 * enfants dans un `<label>`. Le PREMIER élément interactif d'un `<label>` en
 * devient le contrôle étiqueté : la première puce de chaque groupe hérite donc
 * du nom accessible du groupe ENTIER —
 *   « Départements Aucun département 92 Hauts-de-Seine 93 Seine-Saint-Denis … »
 * au lieu de « 75 Paris ». Mesuré via `computeAccessibleName` :
 *   puce 1 → le groupe entier · puces 2..n → leur propre libellé.
 * Un lecteur d'écran énonce toute la liste en arrivant sur la première puce.
 * Cela touche les CINQ groupes (Départements, Régions, Tailles, Secteurs,
 * Statuts) et vaut aussi pour les autres écrans qui réutilisent `Field`.
 *
 * Conséquence de test : `getByRole('button', { name: /75 Paris/ })` ne trouve
 * RIEN. On interroge donc le contenu textuel, qui vaut « 75Paris » (aucune
 * espace : les deux `<span>` sont collés dans le JSX).
 */
function puce(code: string, label: string): HTMLElement {
  const cible = screen
    .getAllByRole('button')
    .find((b) => b.textContent === `${code}${label}`);
  if (cible === undefined) throw new Error(`Puce « ${code} ${label} » introuvable.`);
  return cible;
}

describe('AudienceBuilderPage — rendu', () => {
  it('affiche les cinq blocs de critères, et la création est VERROUILLÉE à l’arrivée', async () => {
    await renderScreen(<AudienceBuilderPage />, { path: PATH, landingRoutes: LANDING });

    expect(screen.getByRole('heading', { name: 'Nouveau segment' })).toBeVisible();
    for (const titre of ['Informations', 'Géographie', 'Taille et secteur', 'Qualité et statut', 'Étiquettes personnalisées']) {
      expect(screen.getByRole('heading', { name: titre })).toBeVisible();
    }

    // Sans nom, on ne peut pas créer — et l'écran DIT pourquoi.
    expect(screen.getByRole('button', { name: 'Créer le segment' })).toBeDisabled();
    expect(
      screen.getByText('Donnez un nom et au moins un critère.'),
    ).toBeVisible();
  });

  it('démarre avec le seul critère « prêt outreach », et l’affiche dans le récapitulatif', async () => {
    // Défaut produit : `statuses = ['ready_for_outreach']`. Un builder qui
    // démarrerait à vide enverrait la première campagne à toute la base.
    await renderScreen(<AudienceBuilderPage />, { path: PATH, landingRoutes: LANDING });

    // + l'exclusion PAR DÉFAUT des relations établies (chantier B), visible.
    expect(screen.getByText('Critères (2)')).toBeVisible();
    // D5 : en mots, jamais par le nom technique du champ.
    expect(screen.getByText(/^Statut de prospection : /)).toBeVisible();
    expect(screen.getByText(/^Type de relation : /)).toBeVisible();
    expect(screen.queryByText(/prospection_status|relation_type/)).toBeNull();
  });
});

describe('AudienceBuilderPage — parcours', () => {
  it('cliquer un département et cocher « a un email » construit les CRITÈRES envoyés à l’aperçu', async () => {
    const user = userEvent.setup();
    const apercu = recordPost<{ criteria: { all: Critere[] } }>('/audiences/preview', {
      companies: 1234,
      contacts: 987,
    });

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler],
    });

    await user.click(puce('75', 'Paris'));
    await user.click(screen.getByRole('checkbox', { name: /A au moins un contact avec email/ }));

    // L'anti-rebond n'est PAS asserté « à l'instant t » : sur une machine
    // chargée (mesuré : 118 tests, `setup` 1 280 s), les deux clics ci-dessus
    // peuvent à eux seuls durer plus que le délai d'anti-rebond, et la requête
    // est alors déjà partie — faux positif, vert en isolation. Ce que le test
    // garantit : les critères envoyés sont les bons, et il n'y a pas UNE
    // requête par frappe (deux gestes → au plus deux envois, jamais plus).
    const attendus = [
      { field: 'department_code', op: 'in', value: ['75'] },
      { field: 'has_email', op: 'eq', value: true },
      { field: 'prospection_status', op: 'in', value: ['ready_for_outreach'] },
    ];
    // On attend que le DERNIER envoi porte les trois critères : c'est la
    // promesse de l'anti-rebond (l'aperçu finit toujours par refléter l'état
    // courant), quel que soit le nombre d'envois intermédiaires.
    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.all).toEqual(expect.arrayContaining(attendus));
    }, DEBOUNCE);
    // Deux gestes → au plus deux envois : jamais une requête par frappe.
    expect(apercu.bodies.length).toBeLessThanOrEqual(2);

    // Et le nombre revenu s'affiche, formaté en français (espace insécable).
    expect(await screen.findByText(/1.234/)).toBeVisible();
    expect(screen.getByText('987')).toBeVisible();
  });

  it('re-cliquer un département le RETIRE — la puce est une bascule, pas un ajout', async () => {
    const user = userEvent.setup();
    const apercu = recordPost<{ criteria: { all: Critere[] } }>('/audiences/preview', {
      companies: 0,
      contacts: 0,
    });

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler],
    });

    await user.click(puce('75', 'Paris'));
    await waitFor(() => expect(apercu.bodies.length).toBeGreaterThan(0), DEBOUNCE);
    expect(screen.getByText('Critères (3)')).toBeVisible();

    await user.click(puce('75', 'Paris'));

    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.all.some((c) => c.field === 'department_code')).toBe(false);
    }, DEBOUNCE);
    expect(screen.getByText('Critères (2)')).toBeVisible();
  });

  it('nommer puis créer POSTe l’audience et ATTERRIT sur sa fiche', async () => {
    const user = userEvent.setup();
    const apercu = recordPost('/audiences/preview', { companies: 10, contacts: 4 });
    const creation = recordPost<Corps>('/audiences', { data: { id: 77 } });

    const view = await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler, creation.handler],
    });

    const bouton = screen.getByRole('button', { name: 'Créer le segment' });
    expect(bouton).toBeDisabled();

    await user.type(screen.getByPlaceholderText(/PME Île-de-France IT/), 'PME IDF — prêtes outreach');
    await user.click(puce('69', 'Rhône'));

    // Le verrou se lève dès qu'il y a un nom ET un critère.
    await waitFor(() => expect(bouton).toBeEnabled(), DEBOUNCE);

    await user.click(bouton);

    await waitFor(() => expect(creation.bodies).toHaveLength(1), DEBOUNCE);
    const corps = creation.bodies[0];
    expect(corps?.name).toBe('PME IDF — prêtes outreach');
    expect(corps?.is_active).toBe(true);
    expect(corps?.auto_refresh).toBe(false);
    expect(corps?.criteria.all).toEqual(
      expect.arrayContaining([{ field: 'department_code', op: 'in', value: ['69'] }]),
    );

    // On atterrit sur la fiche de l'audience CRÉÉE — id 77, celui du serveur.
    await waitFor(() => {
      expect(view.router.state.location.pathname).toBe('/audiences/77');
    });
  });

  it('créé, mais calcul pas démarré : la phrase du serveur s’affiche à la place de « Segment créé »', async () => {
    const user = userEvent.setup();
    const [alerte, succes] = [vi.spyOn(toast, 'warning'), vi.spyOn(toast, 'success')];
    const creation = recordPost<Corps>('/audiences', { data: { id: 77 }, avertissement: 'Le calcul n’a pas pu démarrer.' });
    const view = await renderScreen(<AudienceBuilderPage />, {
      path: PATH, landingRoutes: LANDING, handlers: [recordPost('/audiences/preview', { companies: 1, contacts: 1 }).handler, creation.handler],
    });
    await user.type(screen.getByPlaceholderText(/PME Île-de-France IT/), 'ZZ segment');
    await user.click(screen.getByRole('button', { name: 'Créer le segment' }));

    await waitFor(() => expect(view.router.state.location.pathname).toBe('/audiences/77'), DEBOUNCE);
    expect(alerte).toHaveBeenCalledWith('Segment créé. Le calcul n’a pas pu démarrer.', expect.anything());
    expect(succes).not.toHaveBeenCalled();
  });

  it('les relations établies sont EXCLUES par défaut (bloc not), et se décochent (chantier B)', async () => {
    const user = userEvent.setup();
    const apercu = recordPost<{ criteria: { all: Critere[]; not?: Critere[] } }>('/audiences/preview', {
      companies: 3,
      contacts: 1,
    });

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler],
    });

    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.not).toEqual([
        { field: 'relation_type', op: 'in', value: ['client', 'partenaire', 'presse_media', 'fournisseur', 'investisseur'] },
      ]);
    }, DEBOUNCE);

    // Décocher « Clients » dans les EXCLUS : les clients redeviennent ciblables.
    const clientsExclus = screen.getAllByRole('button').filter((b) => b.textContent === 'Clients');
    await user.click(clientsExclus[1] as HTMLElement);

    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.not?.[0]?.value).toEqual(['partenaire', 'presse_media', 'fournisseur', 'investisseur']);
    }, DEBOUNCE);
  });

  it('choisir un MÉTIER vise son étiquette `metier-<code>` en contains_any (chantier 2)', async () => {
    const user = userEvent.setup();
    const apercu = recordPost<{ criteria: { all: Critere[] } }>('/audiences/preview', {
      companies: 42,
      contacts: 12,
    });

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler],
    });

    // Quatre-vingt-dix puces : le filtre ramène la liste à ce qu'on cherche,
    // sans jamais cacher une puce déjà choisie.
    await user.type(screen.getByRole('textbox', { name: 'Filtrer les métiers' }), 'coiff');
    const coiffeurs = screen.getAllByRole('button').find((b) => b.textContent === 'Coiffeurs');
    expect(coiffeurs).toBeDefined();
    expect(screen.getAllByRole('button').some((b) => b.textContent === 'Pharmacies')).toBe(false);
    await user.click(coiffeurs as HTMLElement);

    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.all).toEqual(
        expect.arrayContaining([{ field: 'tags', op: 'contains_any', value: ['metier-coiffeurs'] }]),
      );
    }, DEBOUNCE);
  });

  it('exclure un TYPE de média l’AJOUTE au bloc `not`, à côté du défaut « hors prospection » qui reste (harmonisation presse)', async () => {
    const user = userEvent.setup();
    const apercu = recordPost<{ criteria: { all: Critere[]; not?: Critere[] } }>('/audiences/preview', {
      companies: 5,
      contacts: 3,
    });

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler],
    });

    // La SECONDE puce « Production audiovisuelle » est celle des types EXCLUS.
    const production = screen.getAllByRole('button').filter((b) => b.textContent === 'Production audiovisuelle');
    expect(production).toHaveLength(2);
    await user.click(production[1] as HTMLElement);

    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.not).toEqual(expect.arrayContaining([
        { field: 'relation_type', op: 'in', value: ['client', 'partenaire', 'presse_media', 'fournisseur', 'investisseur'] },
        { field: 'tags', op: 'contains_any', value: ['media-type:production'] },
      ]));
      // L'exclusion ne se glisse JAMAIS dans `all` : ce serait VISER.
      expect(dernier?.criteria.all.some((c) => c.field === 'tags')).toBe(false);
    }, DEBOUNCE);
  });

  it('choisir un TYPE de média vise son étiquette `media-type:<code>` en contains_any', async () => {
    const user = userEvent.setup();
    const apercu = recordPost<{ criteria: { all: Critere[] } }>('/audiences/preview', {
      companies: 2,
      contacts: 1,
    });

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [apercu.handler],
    });

    // La première puce « Radio » est celle des types VISÉS (les exclus suivent).
    const radio = screen.getAllByRole('button').find((b) => b.textContent === 'Radio');
    expect(radio).toBeDefined();
    await user.click(radio as HTMLElement);

    await waitFor(() => {
      const dernier = apercu.bodies[apercu.bodies.length - 1];
      expect(dernier?.criteria.all).toEqual(
        expect.arrayContaining([{ field: 'tags', op: 'contains_any', value: ['media-type:radio'] }]),
      );
    }, DEBOUNCE);
  });

  it('aperçu en échec : l’écran affiche le message du serveur, jamais un compte faux', async () => {
    // Le pire défaut possible ici serait d'afficher le dernier compte connu
    // après une erreur : on lancerait une campagne sur un volume imaginaire.
    const user = userEvent.setup();

    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [postStatus('/audiences/preview', 422, { message: 'Critère `region_code` inconnu.' })],
    });

    await user.click(puce('75', 'Paris'));

    expect(await screen.findByText('Critère `region_code` inconnu.', undefined, DEBOUNCE)).toBeVisible();
    expect(screen.queryByText('Entreprises')).not.toBeInTheDocument();
  });

  it('« Annuler » revient à la liste des audiences', async () => {
    const user = userEvent.setup();
    const view = await renderScreen(<AudienceBuilderPage />, { path: PATH, landingRoutes: LANDING });

    await user.click(screen.getByRole('button', { name: 'Annuler' }));

    await waitFor(() => {
      expect(view.router.state.location.pathname).toBe('/audiences');
    });
  });
});

/**
 * D26-010 et D26-012 — LES BORNES DE SAISIE DE CET ÉCRAN.
 *
 * Mesures du 2026-08-22 :
 *  - D26-012 : `register('name', { maxLength: { value: 120, message: 'Max 120
 *    caractères' } })` était posé JUSTE À CÔTÉ de `maxLength={120}` en HTML.
 *    L'attribut tronque à 120 : la règle ne pouvait pas rougir, et son message
 *    était inatteignable par construction. Idem pour la description, dont la
 *    règle n'avait même pas de message et dont le `Field` ne recevait aucune
 *    prop `error`.
 *  - D26-010 : ni compteur, ni texte d'aide, ni message devant ces deux bornes —
 *    un collage de 700 caractères en laissait 500, sans que rien ne le dise.
 *
 * Le mécanisme retenu est l'attribut HTML (le retirer laisserait partir vers
 * l'API une valeur plus longue que la colonne) ; la lisibilité vient du
 * compteur, pas d'un message qui ne s'affiche jamais.
 */
describe('AudienceBuilderPage — bornes de saisie (D26-010 / D26-012)', () => {
  it('affiche un compteur quand le nom approche sa borne', async () => {
    const user = userEvent.setup();
    await renderScreen(<AudienceBuilderPage />, { path: PATH, landingRoutes: LANDING });

    const champ = screen.getByPlaceholderText(/PME Île-de-France IT/);
    await user.type(champ, 'court');
    expect(document.querySelector('[data-compteur-de-saisie]')).toBeNull();

    await user.clear(champ);
    await user.paste('x'.repeat(140));

    const compteur = document.querySelector('[data-compteur-de-saisie]');
    expect(
      compteur !== null,
      'D26-010 : aucun compteur devant `maxLength={120}` sur le nom de ' +
        'l’audience. L’attribut HTML tronque un collage sans rien dire. ' +
        'GESTE : rétablir le `<CompteurDeSaisie>` dans ' +
        '`src/features/audiences/AudienceBuilderPage.tsx`.',
    ).toBe(true);
    expect(compteur?.textContent).toContain('/ 120');
  });

  it('ne double plus l’attribut HTML d’une règle react-hook-form morte', async () => {
    // ⚠️ CETTE GARDE LIT LE SOURCE, et le dit. Une règle qui ne peut jamais se
    // déclencher ne produit AUCUN effet observable à l'écran : il n'y a rien à
    // mesurer au rendu, seulement une règle à ne pas réécrire.
    const { readFileSync } = await import('node:fs');
    const { fileURLToPath } = await import('node:url');
    const nodePath = await import('node:path');
    const ici = nodePath.dirname(fileURLToPath(import.meta.url));
    const source = readFileSync(
      nodePath.resolve(ici, '../../src/features/audiences/AudienceBuilderPage.tsx'),
      'utf8',
    );

    const reglesMortes = source.match(/register\([^)]*maxLength/g) ?? [];
    expect(
      reglesMortes.length,
      `D26-012 : ${reglesMortes.length} règle(s) react-hook-form \`maxLength\` ` +
        'sont revenues doubler l’attribut HTML du même champ. L’attribut tronque ' +
        'AVANT la longueur qui déclencherait la règle : le message est ' +
        'inatteignable par construction, et il donne l’illusion d’une validation. ' +
        'GESTE : un seul mécanisme par champ — garder `maxLength={…}` en HTML et ' +
        'retirer la règle de `register(...)` dans ' +
        '`src/features/audiences/AudienceBuilderPage.tsx`.',
    ).toBe(0);
  });
});

describe('AudienceBuilderPage — éditeur ET / OU / SAUF (DM1-CIB)', () => {
  it('production : sans annonce du serveur, l’éditeur n’apparaît pas', async () => {
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [getJson('/listes-manuelles', { data: [{ id: 3, nom: 'ZZ liste témoin' }] })],
    });
    // Les listes sont chargées (la réponse est arrivée) : l'éditeur aurait eu le temps de paraître.
    expect((await screen.findAllByText('ZZ liste témoin')).length).toBeGreaterThan(0);
    expect(screen.queryByText('Éditeur des critères (ET / OU / SAUF)')).toBeNull();
  });

  it('le serveur l’annonce (`meta.gestes_ciblage` des listes) : l’éditeur apparaît', async () => {
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [getJson('/listes-manuelles', { data: [], meta: { gestes_ciblage: true } })],
    });
    expect(await screen.findByText('Éditeur des critères (ET / OU / SAUF)')).toBeInTheDocument();
  });
});

describe('AudienceBuilderPage — aperçus trop longs ou dépassés', () => {
  const APERCUS = ['/audiences/preview', '/audiences/apercu-destinataires'];

  it('un critère qui change ANNULE les deux appels en cours : ni erreur, ni réponse périmée', async () => {
    const user = userEvent.setup();
    const envois = vi.spyOn(api, 'post');
    const signaux = (chemin: string) => envois.mock.calls.filter(([url]) => url === chemin).map(([, , config]) => config?.signal);
    // La première réponse reste en vol ; la suivante arrive tout de suite.
    let premiers = 0;
    const lent = (chemin: string, corps: (n: number) => unknown) => {
      let n = 0;
      return http.post(apiUrl(chemin), async () => {
        n += 1;
        if (n > 1) return HttpResponse.json(corps(n) as never);
        premiers += 1;
        await delay(1500);
        return HttpResponse.json(corps(1) as never);
      });
    };
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: [
        lent('/audiences/preview', (n) => ({ companies: n === 1 ? 111 : 222, contacts: 3 })),
        http.post(apiUrl('/audiences/apercu-destinataires'), async () => {
          premiers += 1;
          await delay('infinite');
        }),
      ],
    });
    await waitFor(() => { expect(premiers).toBe(2); }, DEBOUNCE);
    for (const chemin of APERCUS) expect(signaux(chemin)[0]?.aborted).toBe(false);

    await user.click(puce('75', 'Paris'));
    for (const chemin of APERCUS) expect(signaux(chemin)[0]?.aborted).toBe(true);

    expect(await screen.findByText('222', {}, DEBOUNCE)).toBeVisible();
    await new Promise((fini) => { setTimeout(fini, 1200); }); // la première réponse serait arrivée
    expect(screen.queryByText('111')).toBeNull();
    expect(screen.queryByText(/indisponible/)).toBeNull();
    envois.mockRestore();
  });

  it('un calcul coupé par le serveur le DIT, dans les deux aperçus', async () => {
    const corps = { error: 'requete_trop_longue', message: 'La recherche prend trop de temps, affinez les filtres.' };
    await renderScreen(<AudienceBuilderPage />, {
      path: PATH,
      landingRoutes: LANDING,
      handlers: APERCUS.map((chemin) => postStatus(chemin, 503, corps)),
    });

    await waitFor(() => { expect(screen.getAllByText(corps.message)).toHaveLength(2); }, DEBOUNCE);
  });
});

describe('AudienceBuilderPage — puces sans code technique', () => {
  it('statut, taille et nature : le mot seul, jamais le code ; le département garde son numéro', async () => {
    await renderScreen(<AudienceBuilderPage />, { path: PATH, landingRoutes: LANDING });
    await waitFor(() => { expect(puce('75', 'Paris')).toBeVisible(); }, DEBOUNCE);
    const textes = screen.getAllByRole('button').map((b) => b.textContent ?? '');
    expect(textes).toContain('Contactables (e-mail exploitable)');
    expect(textes).toContain('TPE');
    expect(textes).toContain('Cabinet (conseil, avocats)');
    expect(textes.filter((t) => /ready_for_outreach|partial_email|archived_no_email|^pending|^tpe/.test(t))).toEqual([]);
  });
});
