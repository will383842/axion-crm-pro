/**
 * CRM2-01 — menu à deux niveaux + en-tête minimal.
 * Niveau 1 : barre étroite ; niveau 2 : panneau de la rubrique active (ouvert selon l'URL).
 */
import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';

import { DRAPEAUX_FERMES } from '@/components/layout/navigationRegistre';
import {
  ENTREES_SANS_ROUTE,
  NIVEAU_1,
  construireRubriques,
  rubriqueActive,
} from '@/components/layout/navigationDeuxNiveaux';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to, ...reste }: { children?: ReactNode; to: string }) => (
    <a href={to} {...reste}>
      {children}
    </a>
  ),
}));

const { MenuDeuxNiveaux } = await import('@/components/layout/MenuDeuxNiveaux');

const TOUT_OUVERT = { ...DRAPEAUX_FERMES, console_v2: true, vivier: true, linkedin: true, envoi: true, apporteurs_reseau: true, owner: true };
// Filet modifié : pourquoi — « Demandes RGPD » demande `rgpd.view`, droit du serveur : il manquait à « tous les droits ».
const TOUS_LES_DROITS = new Set(['companies.view', 'rgpd.view', 'scraping.run', 'workspaces.manage', 'users.manage', 'contacts.view_pii', 'audit.view']);
const rubriques = (d = TOUT_OUVERT, p: ReadonlySet<string> | undefined = TOUS_LES_DROITS) => construireRubriques(d, p);
const libelles = (id: string) => rubriques().find((r) => r.id === id)?.entrees.map((e) => e.label);

describe('CRM2-01 — niveau 1', () => {
  it('garde l’ordre demandé', () => {
    expect(NIVEAU_1.map((r) => r.label)).toEqual([
      'Accueil', 'À faire', 'Ma base', 'Affaires', 'E-mails', 'Presse', 'Collecte', 'Rapports', 'Réglages',
    ]);
    expect(rubriques().map((r) => r.label)).toEqual(NIVEAU_1.map((r) => r.label));
  });

  it('rend le bouton Créer en premier, puis les rubriques dans l’ordre, dans une nav nommée', () => {
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/" pastilles={{}} />);
    const nav = screen.getByRole('navigation', { name: 'Navigation principale' });
    const noms = within(nav).getAllByRole('button').map((b) => b.textContent);
    expect(noms[0]).toBe('Créer');
    const liens = [...nav.querySelectorAll('[data-niveau1]')].map((n) => n.getAttribute('data-niveau1'));
    expect(liens).toEqual(['accueil', 'a-faire', 'ma-base', 'affaires', 'emails', 'presse', 'collecte', 'rapports', 'reglages']);
  });
});

describe('CRM2-01 — niveau 2', () => {
  it('A faire, Ma base, E-mails, Presse, Collecte, Rapports, Réglages', () => {
    expect(libelles('a-faire')).toEqual(['Mes tâches', 'À traiter']);
    expect(libelles('ma-base')).toEqual(['Entreprises', 'Contacts', 'Mes relations LinkedIn', 'Newsletter et guide', 'Candidats', 'Apporteurs', 'Prospects apporteurs d’affaires', 'Segments', 'Listes']);
    expect(libelles('emails')).toEqual([
      'Campagnes', 'Séquences', 'Messages types', 'Réponses', 'Résultats', 'Santé des envois', 'Désinscriptions',
    ]);
    expect(libelles('presse')).toEqual(['Médias', 'Journalistes', 'Envois et retombées', 'Fédérations et ordres', 'Événements']);
    expect(libelles('collecte')).toEqual(['Vue d’ensemble', 'Collectes d’entreprises', 'Passages', 'Sites de commerciaux', 'À contacter sur LinkedIn']);
    expect(libelles('rapports')).toEqual(['Carte de France', 'D’où viennent les contacts']);
    expect(libelles('reglages')).toEqual(['Paramètres', 'Secteurs', 'Utilisateurs', 'Étiquettes', 'Réglages d’envoi', 'Demandes RGPD', 'Registre de l’IA', 'Journal des actions', 'État des serveurs du CRM']);
  });

  it('Accueil et Affaires n’ont pas de niveau 2 : ce sont des liens directs', () => {
    expect(libelles('accueil')).toEqual([]);
    expect(libelles('affaires')).toEqual([]);
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/" pastilles={{}} />);
    expect(screen.getByRole('link', { name: 'Affaires' })).toHaveAttribute('href', '/affaires');
    expect(screen.queryByRole('navigation', { name: 'Affaires' })).toBeNull();
  });

  it('chaque entrée est unique : aucune adresse dans deux rubriques', () => {
    const adresses = rubriques().flatMap((r) => [...r.entrees.map((e) => e.to), ...(r.to ? [r.to] : [])]);
    expect(new Set(adresses).size).toBe(adresses.length);
  });

  it('liste les entrées sans route au lieu de les afficher', () => {
    expect(ENTREES_SANS_ROUTE).toEqual(['Collecte › Importer', 'Presse › Retombées', 'Rapports › Tableau de bord']);
    const tous = rubriques().flatMap((r) => r.entrees.map((e) => e.label));
    expect(tous).not.toContain('Importer');
    expect(tous).not.toContain('Retombées');
    expect(tous).not.toContain('Tableau de bord');
  });
});

describe('CRM2-01 — rubrique active selon l’URL', () => {
  it.each([
    ['/', 'accueil'],
    ['/taches', 'a-faire'],
    ['/a-traiter', 'a-faire'],
    ['/companies/42', 'ma-base'],
    ['/affaires', 'affaires'],
    ['/envoi/campagnes', 'emails'],
    ['/envoi/campagnes/messages/7', 'emails'],
    ['/envoi/sante/reputation', 'emails'],
    ['/journalists/3', 'presse'],
    ['/collectes/new', 'collecte'],
    ['/coverage', 'rapports'],
    ['/audit-logs', 'reglages'],
    ['/envoi/reglages/identite', 'reglages'],
    ['/collecte', 'collecte'],
    ['/collecte/passages', 'collecte'],
    ['/collecte/sites/5', 'collecte'],
    ['/federations/9', 'presse'],
  ])('%s ouvre %s', (chemin, attendu) => {
    expect(rubriqueActive(rubriques(), chemin)).toBe(attendu);
  });

  it('ouvre seul le panneau de la rubrique, titré du nom de la rubrique, avec aria-current sur la page', () => {
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/envoi/campagnes/messages" pastilles={{}} />);
    const panneau = screen.getByRole('navigation', { name: 'E-mails' });
    expect(within(panneau).getByText('E-mails')).toBeVisible();
    expect(within(panneau).getByRole('link', { name: 'Messages types' })).toHaveAttribute('aria-current', 'page');
    expect(within(panneau).getByRole('link', { name: 'Campagnes' })).not.toHaveAttribute('aria-current');
    expect(screen.queryByRole('navigation', { name: 'Presse' })).toBeNull();
    expect(screen.getByRole('button', { name: 'E-mails' })).toHaveAttribute('aria-expanded', 'true');
  });

  it('recliquer sur la rubrique ouverte la referme : ses entrées quittent la page, et l’état annoncé suit', async () => {
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/companies" pastilles={{}} />);
    const bouton = screen.getByRole('button', { name: 'Ma base' });
    expect(screen.getByRole('link', { name: 'Entreprises' })).toBeInTheDocument();
    await userEvent.click(bouton);
    expect(bouton).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('link', { name: 'Entreprises' })).toBeNull();
    await userEvent.click(bouton);
    expect(bouton).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('link', { name: 'Entreprises' })).toBeInTheDocument();
  });

  it('affiche les pastilles de A faire, Réponses et Santé des envois', () => {
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/envoi/reponses" pastilles={{ a_traiter: 4, reponses_a_traiter: 2, alertes_ouvertes: 1 }} />);
    expect(screen.getAllByText('2').length).toBeGreaterThan(0);
    expect(screen.getByRole('img', { name: /2 réponses/ })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: /1 alerte/ })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: /4/ })).toBeInTheDocument();
  });

  it('le bloc d’état des envois est un voyant (le lien est dans la liste, une seule fois) et porte l’emplacement « Tout arrêter »', () => {
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/envoi/campagnes" pastilles={{}} blocEnvois={<button type="button">Tout arrêter</button>} />);
    const bloc = screen.getByTestId('bloc-etat-envois');
    expect(within(bloc).getByText('État des envois')).toBeInTheDocument();
    expect(within(bloc).queryByRole('link')).toBeNull();
    expect(screen.getByRole('link', { name: 'Santé des envois' })).toHaveAttribute('href', '/envoi/sante');
    expect(within(bloc).getByRole('button', { name: 'Tout arrêter' })).toBeInTheDocument();
  });

  it('Mes vues : les vues enregistrées sont sous Ma base, et le bloc disparaît sans vue', () => {
    const { rerender } = render(
      <MenuDeuxNiveaux rubriques={rubriques()} chemin="/companies" pastilles={{}} vues={[{ id: 1, nom: 'Hôtels du Sud', to: '/companies', search: { q: 'hotel' } }]} />,
    );
    expect(screen.getByRole('region', { name: 'Mes vues' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Hôtels du Sud' })).toBeInTheDocument();
    rerender(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/companies" pastilles={{}} vues={[]} />);
    expect(screen.queryByRole('region', { name: 'Mes vues' })).toBeNull();
  });
});

describe('CRM2-01 — permissions et drapeaux', () => {
  it('cache l’entrée sans la permission, et la rubrique si plus rien ne reste', () => {
    const droits = new Set(['companies.view']);
    const r = rubriques(TOUT_OUVERT, droits);
    const reglages = r.find((x) => x.id === 'reglages')?.entrees.map((e) => e.label);
    expect(reglages).not.toContain('Utilisateurs');
    expect(reglages).not.toContain('État des serveurs du CRM');
    expect(reglages).not.toContain('Journal des actions');
    expect(reglages).toContain('Paramètres');
    expect(r.find((x) => x.id === 'collecte')?.entrees.map((e) => e.label)).not.toContain('À contacter sur LinkedIn');
    const aucun = rubriques(TOUT_OUVERT, new Set());
    // « Apporteurs » n'a aucun droit dans le registre : il reste seul, comme dans l'ancien menu.
    expect(aucun.find((x) => x.id === 'ma-base')?.entrees.map((e) => e.label)).toEqual(['Apporteurs']);
    expect(aucun.find((x) => x.id === 'a-faire')).toBeUndefined();
    expect(aucun.find((x) => x.id === 'affaires')).toBeUndefined();
  });

  it('sans l’espace Envoi, la rubrique E-mails et l’entrée Réglages › Envoi disparaissent', () => {
    const r = rubriques({ ...TOUT_OUVERT, envoi: false });
    expect(r.find((x) => x.id === 'emails')).toBeUndefined();
    expect(r.find((x) => x.id === 'reglages')?.entrees.map((e) => e.label)).not.toContain('Envoi');
  });

  it('console fermée : l’ancien écran Contacts remplace le nouveau', () => {
    const r = rubriques({ ...TOUT_OUVERT, console_v2: false });
    const contacts = r.find((x) => x.id === 'ma-base')?.entrees.find((e) => e.label === 'Contacts');
    expect(contacts?.to).toBe('/contacts');
  });
});

describe('CRM2-01 — tiroir du téléphone (pleineLargeur)', () => {
  it('suit la largeur du tiroir au lieu des 296 px fixes, et garde des cibles de 44 px', () => {
    const { container } = render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/envoi/campagnes" pastilles={{}} pleineLargeur />);
    const racine = container.firstElementChild as HTMLElement;
    expect(racine.className).toContain('w-full');
    expect(racine.className).not.toContain('shrink-0');
    const niveau2 = screen.getByRole('navigation', { name: 'E-mails' });
    expect(niveau2.className).toContain('flex-1');
    expect(niveau2.className).not.toContain('w-56');
    for (const lien of within(niveau2).getAllByRole('link')) expect(lien.className).toContain('min-h-[44px]');
  });

  it('sur le bureau : largeurs fixes inchangées', () => {
    const { container } = render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/envoi/campagnes" pastilles={{}} />);
    expect((container.firstElementChild as HTMLElement).className).toContain('shrink-0');
    expect(screen.getByRole('navigation', { name: 'E-mails' }).className).toContain('w-56');
  });

  it('pose en haut de la barre ce que le menu branché lui confie (espace, produit)', () => {
    render(<MenuDeuxNiveaux rubriques={rubriques()} chemin="/" pastilles={{}} haut={<div data-testid="haut" />} />);
    expect(within(screen.getByRole('navigation', { name: 'Navigation principale' })).getByTestId('haut')).toBeInTheDocument();
  });
});
