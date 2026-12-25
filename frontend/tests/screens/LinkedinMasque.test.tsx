/** Le lien LinkedIn d'une personne, masqué par le serveur pour la lecture seule : dit en texte, comme l'adresse ; ni lien mort, ni bouton vide. Données fictives. */
import type { ReactNode } from 'react';
import { describe, expect, it } from 'vitest';
import { render, screen, within } from '@testing-library/react';

import { ContactsCard } from '@/features/companies/components/ContactsCard';
import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { JournalistDetailPage } from '@/features/media/JournalistDetailPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const MASQUE = 'linkedin.com/in/***';
const LIEN = 'https://www.linkedin.com/in/zz-fictif';
const etat = (masque: boolean) => (masque ? { linkedin_url: null, linkedin_masque: true } : { linkedin_url: LIEN });
const liens = () => screen.queryAllByRole('link').filter((l) => /linkedin/i.test(l.getAttribute('href') ?? ''));
const attendre = (masque: boolean) => {
  expect(screen.queryAllByText(MASQUE)).toHaveLength(masque ? 1 : 0);
  expect(liens().map((l) => l.getAttribute('href'))).toEqual(masque ? [] : [LIEN]);
};

describe.each([['masqué', true], ['témoin : visible', false]])('%s', (_nom, masque) => {
  it('contacts d’une entreprise', () => {
    render(<ContactsCard contacts={[{ id: 1, last_name: 'ZZ', ...etat(masque) }]} />);
    attendre(masque);
  });
  it.each<[string, ReactNode, string, string, string, object]>([
    ['liste des contacts', <ContactsListPage key="c" />, '/contacts', '/contacts', '/contacts', { data: [{ id: 1, last_name: 'ZZ', ...etat(masque) }], meta: { total: 1 } }],
    ['journaliste', <JournalistDetailPage key="j" />, '/journalists/$journalistId', '/journalists/7', '/journalists/7',
      { data: { id: 7, last_name: 'ZZ', linkedin_slug: masque ? null : 'zz-fictif', linkedin_masque: masque || undefined, lien_linkedin: 'inconnu' }, timeline: [] }],
  ])('%s', async (_ecran, ecran, path, url, api, reponse) => {
    await renderScreen(ecran, { path, url, handlers: [getJson(api, reponse)] });
    await screen.findAllByText('ZZ');
    attendre(masque);
  });
});

it('une personne opposée a le même texte masqué qu’une autre', () => {
  render(<ContactsCard contacts={[true, false].map((opposee, id) => ({ id, last_name: `ZZ${id}`, ...etat(true), linkedin_illisible: !opposee, opposition: { opposee, motifs: [] } }))} />);
  for (const ligne of screen.getAllByRole('listitem')) expect(within(ligne).getByText(MASQUE)).toBeVisible();
  expect(screen.queryByText(/non vérifiable/)).toBeNull();
});

it('prospect vu sur un profil LinkedIn : la page est dite masquée', async () => {
  await renderScreen(<ProspectFichePage />, {
    path: '/prospects-apporteurs/$prospectId', url: '/prospects-apporteurs/p1',
    handlers: [getJson('/prospects-apporteurs/p1', { data: { id: 'p1', site_id: 's', nom: 'ZZ Agent', url: null, telephone: null, sources: [], origines: [], oppositions: [], linkedin_masque: true } })],
  });
  expect(await screen.findByText(MASQUE)).toBeVisible();
});
