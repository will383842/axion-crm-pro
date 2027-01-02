/** Gabarit des contacts : la page entière, ses cinq états, la liste, le tableau et l'aperçu. Données inventées. */
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { AxiosError, AxiosHeaders } from 'axios';
import { Building2, Circle } from 'lucide-react';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { BoutonContactPris } from '@/components/contacts/BoutonContactPris';
import { CanauxLigne } from '@/components/contacts/CanauxLigne';
import { EcrireA } from '@/components/contacts/EcrireA';
import { BoutonCopier } from '@/components/contacts/BoutonCopier';
import { adresseDeSite, lienAppel } from '@/components/contacts/liens';
import { PageContacts } from '@/components/contacts/PageContacts';
import type { ContactPris, Filtres, Lecture } from '@/components/contacts/types';
import { postJson } from '../msw/handlers';
import { server } from '../msw/server';
import { renderScreen } from '../helpers/renderScreen';

interface Fiche { id: string; nom: string }
const FICHES: Fiche[] = [{ id: '1', nom: 'Atelier Exemple' }, { id: '2', nom: 'Maison Témoin' }];
const NEUTRE: Filtres = { statut: '', nom: '', tri: '' };
const lecture = (plus: Partial<Lecture<Fiche>> = {}): Lecture<Fiche> => ({
  lignes: FICHES, total: 2, chargement: false, precedent: false, erreur: null, recharger: vi.fn(),
  pagination: { genre: 'pages', page: 1, derniere: 3, suite: true, aller: vi.fn() }, ...plus,
});

const refus = (status: number) => {
  const config = { headers: new AxiosHeaders() };
  return new AxiosError('échec', undefined, config, null, { status, statusText: '', headers: {}, config, data: {} });
};
const largeur = (large: boolean) => {
  vi.stubGlobal('matchMedia', (media: string) => ({ media, matches: large, addEventListener: () => {}, removeEventListener: () => {} }));
};
afterEach(() => { vi.unstubAllGlobals(); });

let changer: (v: Filtres) => void;
let choisies: ReadonlySet<string>;
let relire: (l: Lecture<Fiche>) => void;
function Essai({ lue: premiere, depart = {} }: { lue: Lecture<Fiche>; depart?: Filtres }) {
  const [lue, setLue] = useState(premiere);
  relire = setLue;
  const [etat, setEtat] = useState({ ...NEUTRE, ...depart });
  const [cles, setCles] = useState<ReadonlySet<string>>(new Set());
  choisies = cles;
  const [pris, setPris] = useState<Record<string, ContactPris | null>>({});
  changer = (v) => { setEtat((a) => ({ ...a, ...v })); };
  return (
    <PageContacts<Fiche>
      title="Essai" subtitle="Des fiches inventées." ton="vert" nom={{ un: 'fiche', des: 'fiches', feminin: true }}
      cases={[{ id: 'toutes', libelle: 'Toutes', icone: Circle, pose: {}, nombre: 2 }]} clesCase={['statut']}
      etat={etat} neutre={NEUTRE} filtrer={changer} recherche={{ cle: 'nom', label: 'Recherche', placeholder: 'Nom' }} enLigne={[]}
      tri={{ cle: 'tri', options: [{ value: '', label: 'Par nom' }, { value: 'recent', label: 'Plus récentes' }] }}
      lecture={lue}
      ligne={(f) => ({ cle: f.id, nom: f.nom, carre: { icone: Building2, mot: 'PME' }, ligne2: 'Ville inventée', pastille: { ton: 'success', mot: 'Cliente' }, fiche: { to: '/fiche/$id', params: { id: f.id } } })}
      canaux={() => ({ telephone: { etat: 'absent' } })}
      colonnes={[{ titre: 'Ville', rendre: () => 'Ville inventée' }]}
      apercu={(f) => <><BoutonContactPris sujet="entreprise" id={Number(f.id)} initial={pris[f.id] ?? null} onChange={(v) => { setPris((a) => ({ ...a, [f.id]: v })); }} /><p>Détail de {f.nom}</p><BoutonCopier nom="l’adresse" valeur={() => Promise.resolve(`contact${f.id}@exemple.test`)} /></>}
      selection={{ cles, max: 1, changer: setCles, barre: <button type="button">Exporter la sélection</button> }}
      videSansFiltre={{ titre: 'Aucune fiche pour l’instant', texte: 'Ajoutez la première.' }}
    />
  );
}
const monter = async (lue: Lecture<Fiche>, depart?: Filtres, large = true) => {
  largeur(large);
  return renderScreen(<Essai lue={lue} {...(depart ? { depart } : {})} />, { landingRoutes: ['/fiche/$id'] });
};

describe('PageContacts — les cinq états', () => {
  it('chargement : un squelette annoncé, aucun « vide »', async () => {
    await monter(lecture({ lignes: [], total: null, chargement: true }));
    expect(screen.getByRole('status', { name: 'Chargement de la liste' })).toBeInTheDocument();
    expect(screen.queryByText('Aucune fiche pour l’instant')).toBeNull();
    expect(screen.getByTestId('compte')).toHaveTextContent('… fiches');
  });

  it('panne : le serveur le dit, et l’on peut réessayer', async () => {
    const recharger = vi.fn();
    await monter(lecture({ lignes: [], total: null, erreur: refus(500), recharger }));
    expect(screen.getByRole('alert')).toHaveTextContent('Le serveur est en panne');
    await userEvent.click(screen.getByRole('button', { name: 'Réessayer' }));
    expect(recharger).toHaveBeenCalled();
  });

  it('accès refusé : pas un « vide »', async () => {
    await monter(lecture({ lignes: [], total: null, erreur: refus(403) }));
    expect(screen.getByRole('alert')).toHaveTextContent('pas les droits');
    expect(screen.queryByText('Aucune fiche pour l’instant')).toBeNull();
  });

  it('vide sans filtre', async () => {
    await monter(lecture({ lignes: [], total: 0 }));
    expect(screen.getByText('Aucune fiche pour l’instant')).toBeVisible();
  });

  it('vide avec filtre : on propose de les enlever', async () => {
    await monter(lecture({ lignes: [], total: 0 }), { nom: 'zzz' });
    expect(screen.getByText('Aucun résultat avec ces filtres')).toBeVisible();
    expect(screen.queryByText('Aucune fiche pour l’instant')).toBeNull();
  });
});

describe('PageContacts — liste et aperçu', () => {
  it('aucune ligne choisie d’office ; à l’écran large, l’aperçu s’ouvre à droite et se ferme', async () => {
    await monter(lecture());
    expect(screen.queryByText(/Détail de/)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Atelier Exemple' }));
    const apercu = screen.getByRole('complementary', { name: 'Aperçu' });
    expect(within(apercu).getByText('Détail de Atelier Exemple')).toBeVisible();
    expect(within(apercu).getByRole('link', { name: 'Voir la fiche complète' })).toHaveAttribute('href', '/fiche/1');
    await userEvent.click(within(apercu).getByRole('button', { name: 'Fermer l’aperçu' }));
    expect(screen.queryByText(/Détail de/)).toBeNull();
  });

  it('écran étroit : l’aperçu s’ouvre en fenêtre, qu’Échap ferme', async () => {
    await monter(lecture(), undefined, false);
    await userEvent.click(screen.getByRole('button', { name: 'Maison Témoin' }));
    expect(screen.getByRole('dialog')).toHaveTextContent('Détail de Maison Témoin');
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('tableau : mêmes fiches, aperçu en fenêtre', async () => {
    await monter(lecture());
    await userEvent.click(screen.getByRole('tab', { name: 'Tableau' }));
    expect(screen.getByRole('table')).toHaveClass('tableau-en-fiches');
    await userEvent.click(screen.getByRole('button', { name: 'Atelier Exemple' }));
    expect(screen.getByRole('dialog')).toHaveTextContent('Détail de Atelier Exemple');
  });

  it('sélection : plafonnée, vidée quand un filtre change, gardée au tri', async () => {
    await monter(lecture());
    await userEvent.click(screen.getByRole('button', { name: 'Sélectionner' }));
    await userEvent.click(screen.getByRole('checkbox', { name: 'Sélectionner Atelier Exemple' }));
    expect(screen.getByRole('checkbox', { name: 'Sélectionner Maison Témoin' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Exporter la sélection' })).toBeVisible();
    act(() => { changer({ tri: 'recent' }); });
    expect(choisies.size).toBe(1);
    act(() => { changer({ nom: 'x' }); });
    expect(choisies.size).toBe(0);
  });

  it('avis du serveur, total, pagination et relecture perdue', async () => {
    const aller = vi.fn();
    await monter(lecture({ erreur: refus(500), avis: { ton: 'attention', message: 'Filtre refusé.' }, pagination: { genre: 'pages', page: 1, derniere: 3, suite: true, aller } }));
    expect(screen.getByText('Filtre refusé.')).toBeVisible();
    expect(screen.getByTestId('compte')).toHaveTextContent('2 fiches');
    expect(screen.getByRole('button', { name: 'Relire' })).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
    expect(aller).toHaveBeenCalledWith(2);
  });
});

describe('PageContacts — corrections de relecture', () => {
  const choisir = (nom: string) => userEvent.click(screen.getByRole('button', { name: nom }));

  it('« Copié » d’une fiche ne reste pas sous la suivante', async () => {
    await monter(lecture());
    const utilisateur = userEvent.setup();
    await utilisateur.click(screen.getByRole('button', { name: 'Atelier Exemple' }));
    await utilisateur.click(screen.getByRole('button', { name: 'Copier l’adresse' }));
    expect(await screen.findByText('Copié')).toBeVisible();
    await utilisateur.click(screen.getByRole('button', { name: 'Maison Témoin' }));
    expect(screen.queryByText('Copié')).toBeNull();
  });

  it('la ligne choisie sortie de la liste est oubliée : son retour ne rouvre rien', async () => {
    await monter(lecture());
    await choisir('Atelier Exemple');
    act(() => { relire(lecture({ lignes: [FICHES[1]!] })); });
    act(() => { relire(lecture()); });
    expect(screen.queryByText(/Détail de/)).toBeNull();
  });

  it('passer en « Tableau » n’ouvre aucune fenêtre tout seul', async () => {
    await monter(lecture());
    await choisir('Atelier Exemple');
    await userEvent.click(screen.getByRole('tab', { name: 'Tableau' }));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('Échap puis « Fermer » rendent le focus à la ligne choisie', async () => {
    await monter(lecture());
    await choisir('Maison Témoin');
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByText(/Détail de/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Maison Témoin' })).toHaveFocus();
    await choisir('Atelier Exemple');
    await userEvent.click(screen.getByRole('button', { name: 'Fermer l’aperçu' }));
    expect(screen.getByRole('button', { name: 'Atelier Exemple' })).toHaveFocus();
  });

  it('pendant la relecture, les anciennes lignes ne se cochent pas', async () => {
    await monter(lecture({ precedent: true }));
    await userEvent.click(screen.getByRole('button', { name: 'Sélectionner' }));
    expect(screen.getByRole('checkbox', { name: 'Sélectionner Atelier Exemple' })).toBeDisabled();
    expect(screen.getByRole('checkbox', { name: 'Sélectionner Maison Témoin' })).toBeDisabled();
  });

  it('un numéro avec « (0) » après l’indicatif s’appelle sans ce zéro', () => {
    expect(lienAppel('+33 (0)1 23 45 67 89')).toBe('tel:+33123456789');
    expect(lienAppel('01 23 45 67 89')).toBe('tel:0123456789');
  });
});

describe('PageContacts — contact pris dans l’aperçu', () => {
  it('noté, puis retrouvé en revenant sur la fiche ; la fiche voisine reste à noter', async () => {
    document.cookie = 'XSRF-TOKEN=essai';
    await monter(lecture());
    server.use(
      http.get('https://api.localhost/sanctum/csrf-cookie', () => new HttpResponse(null, { status: 204 })),
      postJson('/crm/contacts-pris', { data: { id: 5, le: new Date().toISOString(), par: 'Camille Exemple', par_moi: true }, deja_note: false }, 201),
    );
    const noter = () => screen.queryByRole('button', { name: 'J’ai pris contact aujourd’hui' });
    await userEvent.click(screen.getByRole('button', { name: 'Atelier Exemple' }));
    await userEvent.click(noter()!);
    expect(await screen.findByText(/Contact noté aujourd’hui/)).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Maison Témoin' }));
    expect(noter()).toBeVisible();
    expect(screen.queryByText(/Contact noté/)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Atelier Exemple' }));
    expect(screen.getByText(/Contact noté aujourd’hui/)).toBeVisible();
  });
});

describe('Coordonnées', () => {
  it('une valeur n’est un lien que si le canal est ouvert ; le reste se dit en mots', async () => {
    const demander = vi.fn();
    await renderScreen(<CanauxLigne nom="Atelier Exemple" demander={demander} ordre={['site', 'telephone', 'email', 'linkedin', 'youtube']}
      canaux={{ site: { etat: 'ouvert', valeur: 'exemple.test' }, telephone: { etat: 'oppose', valeur: '0000' }, email: { etat: 'a_demander' }, linkedin: { etat: 'masque' }, youtube: { etat: 'absent' } }} />);
    expect(screen.getByRole('link', { name: 'Site de Atelier Exemple' })).toHaveAttribute('href', 'https://exemple.test/');
    expect(screen.getByText('ne pas appeler')).toBeVisible();
    expect(screen.getByText('LinkedIn masqué')).toBeVisible();
    expect(screen.getByText('pas de YouTube')).toBeVisible();
    expect(screen.getAllByRole('link')).toHaveLength(1);
    await userEvent.click(screen.getByRole('button', { name: 'E-mail de Atelier Exemple' }));
    expect(demander).toHaveBeenCalled();
  });

  it('une adresse de site douteuse ne devient jamais un lien', () => {
    expect(adresseDeSite('javascript:alert(1)')).toBeNull();
    expect(adresseDeSite('data:text/html,x')).toBeNull();
    expect(adresseDeSite('http://exemple.test/a')).toBe('http://exemple.test/a');
  });

  it('copie impossible : le texte reste à l’écran, à copier à la main', async () => {
    await renderScreen(<BoutonCopier nom="l’adresse" valeur={() => Promise.resolve('contact@exemple.test')} />);
    const utilisateur = userEvent.setup();
    vi.spyOn(navigator.clipboard, 'writeText').mockRejectedValue(new Error('refusé'));
    await utilisateur.click(screen.getByRole('button', { name: 'Copier l’adresse' }));
    expect(await screen.findByText('contact@exemple.test')).toBeVisible();
  });

  it('écrire ouvre la messagerie et le dit ; une adresse ne glisse aucun paramètre', async () => {
    await renderScreen(<EcrireA adresse="contact@exemple.test?bcc=autre@exemple.test" />);
    const lien = screen.getByRole('link', { name: /Écrire/ });
    expect(lien).toHaveTextContent('dans votre messagerie, rien n’est envoyé');
    expect(lien.getAttribute('href')).not.toContain('?');
  });
});
