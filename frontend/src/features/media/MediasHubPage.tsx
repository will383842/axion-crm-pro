/**
 * V2-58 — L'écran « Médias » à onglets. Il REPREND les écrans existants, sans appel nouveau :
 *  - Médias → liste des médias ; Journalistes → leur liste ;
 *  - Communiqués envoyés → registre `/presse/envois` ;
 *  - À rattacher → V2-55 (trois piles).
 * L'onglet vient de l'adresse (`?onglet=…`) : un lien ou « page précédente » rouvrent le bon onglet.
 */
import { useNavigate, useSearch } from '@tanstack/react-router';
import { PageHeader, Tabs, TitreDansOngletContext, type TabItem } from '@/components/ui';
import { MediaListPage } from './MediaListPage';
import { JournalistsListPage } from './JournalistsListPage';
import { EnvoisPressePage } from './EnvoisPressePage';
import { JournalistesARattacherPage } from './JournalistesARattacherPage';

export type OngletMedias = 'medias' | 'journalistes' | 'communiques' | 'a-rattacher';

export const ONGLETS_MEDIAS: ReadonlyArray<{ id: OngletMedias; label: string }> = [
  { id: 'medias', label: 'Médias' },
  { id: 'journalistes', label: 'Journalistes' },
  { id: 'communiques', label: 'Communiqués envoyés' },
  { id: 'a-rattacher', label: 'Journalistes à rattacher' },
];

export function ongletMediasDeLAdresse(valeur: unknown): OngletMedias {
  return ONGLETS_MEDIAS.find((o) => o.id === valeur)?.id ?? 'medias';
}

export function MediasHubPage() {
  const recherche: Record<string, unknown> = useSearch({ strict: false });
  const navigate = useNavigate();
  const onglet = ongletMediasDeLAdresse(recherche['onglet']);
  const items: Array<TabItem<OngletMedias>> = ONGLETS_MEDIAS.map((o) => ({ id: o.id, label: o.label }));

  return (
    <div>
      <PageHeader title="Médias" subtitle="Les rédactions, leurs journalistes et ce qui leur a été envoyé." />
      <Tabs
        items={items}
        value={onglet}
        onChange={(suivant) => void navigate({ to: '/medias', search: { onglet: suivant } as never, replace: true })}
        className="mb-4"
      />
      <TitreDansOngletContext.Provider value>
        <div role="tabpanel" aria-label={ONGLETS_MEDIAS.find((o) => o.id === onglet)?.label}>
          {onglet === 'medias' ? <MediaListPage /> : null}
          {onglet === 'journalistes' ? <JournalistsListPage /> : null}
          {onglet === 'communiques' ? <EnvoisPressePage /> : null}
          {onglet === 'a-rattacher' ? <JournalistesARattacherPage /> : null}
        </div>
      </TitreDansOngletContext.Provider>
    </div>
  );
}
