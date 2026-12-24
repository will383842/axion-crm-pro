/**
 * L'onglet du navigateur dit le NOM DE L'ÉCRAN : il affichait « Axion CRM Pro » partout, dix onglets ouverts se
 * confondaient. Un même écran porte un seul nom : onglet, titre de la page, fil d'Ariane et menu.
 */
import { waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { libelleDeChemin } from '@/components/layout/AutoBreadcrumbs';
import { NIVEAU_1 } from '@/components/layout/navigationDeuxNiveaux';
import { titreOnglet } from '@/components/layout/useTitreOnglet';
import { adressesDesEcrans, EN_PANNE, FICHE, ouvrirEcran } from '../helpers/ecrans';

// La carte (maplibre, WebGL) ne vit pas sous jsdom : son démontage (`map.remove()`) fait échouer l'écran selon la charge.
vi.mock('@/features/coverage/FranceCoverageMap', () => ({ FranceCoverageMap: () => <div>carte</div> }));

/** Écrans sans paramètre : une fiche porte le nom de la fiche en titre, jamais dans l'onglet. */
const ECRANS = adressesDesEcrans().filter((a) => !a.includes(FICHE) && !/\/(1|federations)$/.test(a.replace(/^\/federations$/, '')));

describe('titre de l’onglet', () => {
  it.each([
    ['/companies', 'Entreprises · Axion CRM Pro'],
    ['/', 'Accueil · Axion CRM Pro'],
    ['/collecte/passages', 'Passages · Axion CRM Pro'],
    ['/envoi/campagnes', 'Envoi · Campagnes'],
    ['/login', 'Connexion · Axion CRM Pro'],
    ['/companies/42', 'Fiche · Entreprises · Axion CRM Pro'],
    [`/envoi/campagnes/${FICHE}`, 'Envoi · Fiche · Campagnes'],
  ])('%s → « %s »', (chemin, attendu) => { expect(titreOnglet(chemin)).toBe(attendu); });

  it('la fiche d’une personne ne met ni nom ni identifiant dans l’onglet', () => {
    for (const chemin of [`/console/personnes/${FICHE}`, `/console/lettre-et-guide/${FICHE}`, '/journalists/7', `/prospects-apporteurs/${FICHE}`]) {
      expect(titreOnglet(chemin)).toMatch(/^Fiche( · [^\d]+)? · Axion CRM Pro$/);
    }
  });

  it('le menu dit le nom de l’écran, le même que le fil d’Ariane', () => {
    const entrees = NIVEAU_1.flatMap((r) => (r.source ? [r.source] : r.entrees));
    expect(entrees.length).toBeGreaterThan(25);
    expect(entrees.filter((e) => e.label !== libelleDeChemin(e.to))).toEqual([]);
  });

  it.each(ECRANS)('%s : onglet et titre de la page disent le même nom', async (adresse) => {
    const ecran = await ouvrirEcran(adresse, EN_PANNE);
    await waitFor(() => { expect(document.title).toBe(titreOnglet(ecran.adresse())); });
    // En panne, un écran peut remplacer tout son contenu par l'erreur : on ne compare que les titres présents.
    const titre = document.querySelector('#main h1')?.textContent;
    // L'accueil salue la personne par son nom : dans la page seulement, jamais dans l'onglet.
    if (adresse === '/') expect(titre).toMatch(/^Bonjour/);
    else if (titre !== undefined && titre !== null) expect(titre).toBe(libelleDeChemin(ecran.adresse()));
  });
});
