/**
 * L'ASSISTANT DE CAMPAGNE, DU CÔTÉ DE CELUI QUI TAPE — D26-005, D26-008, D26-010.
 *
 * Trois défauts mesurés le 2026-08-22, tous dans `CollecteAssistantPage` :
 *
 *  - D26-005 : les champs numériques bornaient la valeur à CHAQUE frappe.
 *    Sur « Durée max (minutes) » (`min={5}`), taper « 12 » donnait « 1 » →
 *    borné à 5 → le champ affichait 5, et la frappe suivante produisait « 52 ».
 *  - D26-008 : une limite saisie pour une source ensuite désélectionnée
 *    n'apparaissait plus NULLE PART (le panneau ne montre que les sources
 *    retenues) et partait quand même au serveur, où elle était persistée.
 *  - D26-010 : sept champs tronquent un collage sans compteur ni message.
 *
 * Ces gardes pilotent l'assistant comme un utilisateur : elles traversent les
 * quatre étapes et lisent ce qui part réellement dans `api.post`. Tester
 * `buildPayload()` isolément aurait supposé de l'extraire ; on aurait alors
 * prouvé qu'une fonction filtre, pas que l'assistant envoie une charge propre.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';

const posts: Array<{ url: string; payload: Record<string, unknown> }> = [];

vi.mock('@tanstack/react-router', () => ({
  useNavigate: () => () => {},
  useBlocker: () => {},
  Link: ({ children, to }: { children?: ReactNode; to?: string }) => <a href={to}>{children}</a>,
}));

vi.mock('@/lib/api', () => ({
  api: {
    // L'endpoint `/coverage` n'est qu'un décor ici : il ajoute des compteurs aux
    // zones. Une réponse vide suffit, les zones référentielles sont en dur.
    get: () => Promise.resolve({ data: { cells: [] } }),
    post: (url: string, payload: Record<string, unknown>) => {
      posts.push({ url, payload });
      return Promise.resolve({ data: { id: 7 } });
    },
  },
}));

vi.mock('sonner', () => ({ toast: { success: () => {}, error: () => {} } }));

const { CollecteAssistantPage } = await import('@/features/collectes/CollecteAssistantPage');

function afficher() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  return render(
    <QueryClientProvider client={client}>
      <CollecteAssistantPage />
    </QueryClientProvider>,
  );
}

/** Étape 1 → 2 : un nom suffit. */
async function passerLIdentite(utilisateur: ReturnType<typeof userEvent.setup>, nom = 'Campagne de garde') {
  await utilisateur.type(screen.getByPlaceholderText(/Prospection PME Paris IT/i), nom);
  await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));
}

/** Étape 2 → 3 : une zone suffit. */
async function choisirUneZone(utilisateur: ReturnType<typeof userEvent.setup>) {
  await utilisateur.type(screen.getByPlaceholderText(/Rechercher un dépt/i), 'Paris');
  await utilisateur.click(screen.getByRole('button', { name: /75\s+Paris/ }));
  await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));
}

beforeEach(() => {
  posts.length = 0;
});

describe('D26-005 — les champs numériques ne corrigent plus la frappe', () => {
  it('taper « 12 » dans « Durée max » laisse « 12 », et non « 52 »', async () => {
    const utilisateur = userEvent.setup();
    afficher();
    await passerLIdentite(utilisateur);
    await choisirUneZone(utilisateur);
    await utilisateur.click(screen.getByRole('button', { name: 'Continuer' })); // étape 3 → 4

    const duree = screen.getByRole('spinbutton', { name: /Durée max/i });
    await utilisateur.clear(duree);
    await utilisateur.type(duree, '12');

    expect(
      (duree as HTMLInputElement).value,
      'D26-005 : le champ « Durée max » borne de nouveau la valeur à CHAQUE ' +
        'frappe. Avec `min={5}`, le « 1 » de « 12 » est remonté à 5 et la frappe ' +
        'suivante produit « 52 » : le champ corrige l’utilisateur pendant qu’il ' +
        'écrit. GESTE : garder la saisie en chaîne dans `NumberField` ' +
        '(`src/features/collectes/CollecteAssistantPage.tsx`) et ne borner que sur ' +
        '`onBlur`.',
    ).toBe('12');
  });

  it('borne à la sortie du champ, et n’envoie jamais de valeur hors bornes', async () => {
    const utilisateur = userEvent.setup();
    afficher();
    await passerLIdentite(utilisateur);
    await choisirUneZone(utilisateur);
    await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));

    const duree = screen.getByRole('spinbutton', { name: /Durée max/i });
    await utilisateur.clear(duree);
    await utilisateur.type(duree, '2');
    await utilisateur.tab();

    expect(
      (duree as HTMLInputElement).value,
      'D26-005 : « 2 » n’a pas été borné à la sortie du champ. Déplacer le ' +
        'bornage vers `onBlur` sans le FAIRE à `onBlur` remplace une gêne ' +
        'd’ergonomie par un envoi invalide. GESTE : vérifier le `onBlur` de ' +
        '`NumberField`.',
    ).toBe('5');

    await utilisateur.click(screen.getByRole('button', { name: 'Créer en brouillon' }));
    expect(posts[0]?.payload['max_duration_minutes']).toBe(5);
  });
});

describe('D26-008 — aucune limite par source : aucune tâche ne la lit', () => {
  it('le bloc a disparu, et rien n’est envoyé pour les sources', async () => {
    const utilisateur = userEvent.setup();
    afficher();
    await passerLIdentite(utilisateur);
    await choisirUneZone(utilisateur);
    await utilisateur.click(screen.getByRole('button', { name: /France Travail/ }));
    await utilisateur.click(screen.getByRole('button', { name: 'Continuer' }));
    expect(screen.queryByRole('button', { name: /Limites par source/i })).toBeNull();

    await utilisateur.click(screen.getByRole('button', { name: 'Créer en brouillon' }));
    expect(posts[0]?.payload['sources']).toEqual(['insee', 'france_travail']);
    expect(posts[0]?.payload).not.toHaveProperty('per_source_limits');
  });
});

describe('D26-010 — la troncature se voit', () => {
  it('un compteur apparaît quand le nom approche sa borne de 120 caractères', async () => {
    const utilisateur = userEvent.setup();
    afficher();

    const champNom = screen.getByPlaceholderText(/Prospection PME Paris IT/i);
    // Sous le seuil : pas de compteur, sinon c'est du bruit permanent.
    await utilisateur.type(champNom, 'court');
    expect(document.querySelector('[data-compteur-de-saisie]')).toBeNull();

    await utilisateur.clear(champNom);
    await utilisateur.paste('x'.repeat(200));

    const compteur = document.querySelector('[data-compteur-de-saisie]');
    expect(
      compteur !== null,
      'D26-010 : aucun compteur devant `maxLength={120}`. L’attribut HTML ' +
        'tronque un collage SANS RIEN DIRE : 200 caractères collés en laissent ' +
        '120, et rien à l’écran ne l’annonce. GESTE : rétablir le ' +
        '`<CompteurDeSaisie>` du champ « Nom de la campagne » dans ' +
        '`src/features/collectes/CollecteAssistantPage.tsx`.',
    ).toBe(true);
    // On ne fige pas le nombre de gauche : selon que la couche de saisie
    // applique `maxLength` au collage ou non, il vaut 120 ou 200. Ce qui compte
    // et qui manquait, c'est que la borne et le dépassement soient DITS.
    expect(compteur?.textContent).toContain('/ 120');
    expect(compteur?.textContent).toContain('limite atteinte');
  });
});

describe('Date de démarrage en cours de frappe', () => {
  it('une année à cinq chiffres garde l’écran et la saisie, et ne laisse pas continuer', async () => {
    const utilisateur = userEvent.setup();
    afficher();
    const nom = screen.getByPlaceholderText(/Prospection PME Paris IT/i);
    await utilisateur.type(nom, 'Campagne datée');
    await utilisateur.click(screen.getByText('Planifier plus tard'));

    const date = screen.getByLabelText('Date et heure de démarrage');
    fireEvent.change(date, { target: { value: '20261-01-01T10:00' } });
    expect((date as HTMLInputElement).value).toBe('20261-01-01T10:00');
    expect((nom as HTMLInputElement).value).toBe('Campagne datée');
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Continuer' }).disabled).toBe(true);

    fireEvent.change(date, { target: { value: '2099-01-01T10:00' } });
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Continuer' }).disabled).toBe(false);
  });
});
