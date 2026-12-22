import { describe, it, expect, beforeEach } from 'vitest';
import { screen, within } from '@testing-library/react';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { ONGLETS } from '@/features/envoi/pilotage/OngletsSante';
import { lignesControles, type DonneesControles } from '@/features/envoi/pilotage/composants/TableauControles';
import { handlers } from '@/demo/handlers/envoi/pilotage.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

// CRM2 lot 6 : maquette « e-sante » (données fictives, aucun envoi réel).
const base: DonneesControles = {
  feu: 'vert', alertes: 0, test_du_matin: { temoins_ok: 3, temoins_total: 3, etat: 'vert' },
  domaines: [{ nom: 'a.example.test', etat: 'vert', chauffe: null, listes_noires: 0 }],
};
const ligne = (d: DonneesControles, nom: string) => lignesControles(d).find((l) => l.nom === nom)!;

describe('Santé des envois — maquette lot 6', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('la barre ne contient que des pages qui la montrent, et aucune page de la section n’est orpheline', () => {
    const cibles = ONGLETS.map((o) => o.to);
    for (const to of ['/envoi/sante', '/envoi/sante/reputation', '/envoi/sante/reputation/lot', '/envoi/sante/chercher', '/envoi/sante/feu-vert', '/envoi/sante/inscriptions']) {
      expect(cibles).toContain(to);
    }
    for (const to of ['/envoi/domaines', '/envoi/chauffe', '/envoi/alertes']) expect(cibles).not.toContain(to);
  });

  it('le tableau mène à chaque contrôle et la page garde des liens simples vers Domaines, Chauffe et Arrêts', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers });
    const tableau = await screen.findByRole('table', { name: /Contrôles de santé/ });
    expect(within(tableau).getByRole('columnheader', { name: 'Quoi faire' })).toBeVisible();
    for (const [nom, href] of [['Feu vert d’envoi', '/envoi/sante/feu-vert'], ['Chauffe', '/envoi/chauffe'], ['Alertes ouvertes', '/envoi/alertes'], ['Listes noires', '/envoi/domaines']] as const) {
      expect(within(tableau).getByRole('link', { name: nom })).toHaveAttribute('href', href);
    }
    expect(within(tableau).getByRole('link', { name: 'Boîtes témoins' }).getAttribute('href')).toMatch(/^\/envoi\/sante#h-temoins$/);
    expect(within(tableau).queryByRole('link', { name: 'Inscriptions aux outils' })).toBeNull();
    const voirAussi = screen.getByRole('navigation', { name: 'Voir aussi' });
    for (const [nom, href] of [['Domaines et listes noires', '/envoi/domaines'], ['Chauffe', '/envoi/chauffe'], ['Arrêts et alertes', '/envoi/alertes']] as const) {
      expect(within(voirAussi).getByRole('link', { name: nom })).toHaveAttribute('href', href);
    }
  });

  describe('lignesControles (états)', () => {
    it('tout est vert : rien à faire', () => {
      for (const l of lignesControles(base)) { expect(l.etat).toBe('vert'); expect(l.action).toBe('Rien'); }
    });
    it('listes noires > 0 : ambre, avec le compte', () => {
      const l = ligne({ ...base, domaines: [{ ...base.domaines[0]!, listes_noires: 2 }] }, 'Listes noires');
      expect(l.etat).toBe('ambre'); expect(l.detail).toBe('2 signalées'); expect(l.action).toBe('Voir les domaines');
    });
    it('alertes > 0 : ambre et « Les traiter »', () => {
      const l = ligne({ ...base, alertes: 3 }, 'Alertes ouvertes');
      expect(l.etat).toBe('ambre'); expect(l.detail).toBe('3'); expect(l.action).toBe('Les traiter');
    });
    it('feu non vert : « Ouvrir le feu vert »', () => {
      const l = ligne({ ...base, feu: 'rouge' }, 'Feu vert d’envoi');
      expect(l.etat).toBe('rouge'); expect(l.action).toBe('Ouvrir le feu vert');
    });
    it('chauffe : pire état des domaines en chauffe, action selon l’état', () => {
      const dom = (etat: 'vert' | 'ambre' | 'rouge') => ({ nom: 'x', etat, chauffe: {}, listes_noires: 0 });
      const l = ligne({ ...base, domaines: [dom('vert'), dom('rouge'), dom('ambre')] }, 'Chauffe');
      expect(l.etat).toBe('rouge'); expect(l.detail).toBe('3 domaines en chauffe'); expect(l.action).toBe('Traiter la chauffe');
      expect(ligne({ ...base, domaines: [dom('ambre')] }, 'Chauffe').action).toBe('Surveiller la chauffe');
      expect(ligne({ ...base, domaines: [dom('vert')] }, 'Chauffe').action).toBe('Rien');
    });
    it('témoins incomplets : état de la ligne et action « Voir les témoins »', () => {
      const l = ligne({ ...base, test_du_matin: { temoins_ok: 1, temoins_total: 3, etat: 'ambre' } }, 'Boîtes témoins');
      expect(l.etat).toBe('ambre'); expect(l.detail).toBe('1 témoin sur 3 reçus'); expect(l.action).toBe('Voir les témoins');
    });
    it('ne propose plus de ligne « Inscriptions aux outils »', () => {
      expect(lignesControles(base).map((l) => l.nom)).not.toContain('Inscriptions aux outils');
    });
  });
});
