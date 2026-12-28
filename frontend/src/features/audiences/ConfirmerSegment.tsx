/** Les gestes sur un segment qui changent sa liste ou le retirent des campagnes : on dit d'abord ce qui va se passer. */
import { Confirmation } from '@/components/ui';
import type { EmailAudience } from './AudiencesListPage';
import { libelleMembres } from './listeAudiences';

export type GesteSegment = 'remplacer' | 'desactiver' | 'chaque-nuit';

const TEXTES: Record<GesteSegment, { titre: string; libelle: string; effet: string }> = {
  remplacer: {
    titre: 'Remplacer la liste gardée ?',
    libelle: 'Remplacer la liste',
    effet: 'Ce segment est figé : sa liste gardée sera remplacée par celle d’aujourd’hui. L’ancienne liste ne pourra pas être retrouvée.',
  },
  desactiver: {
    titre: 'Désactiver ce segment ?',
    libelle: 'Désactiver',
    effet: 'Il ne sera plus mis à jour la nuit et aucune campagne ne pourra l’utiliser. Sa liste est gardée, et vous pourrez le réactiver.',
  },
  'chaque-nuit': {
    titre: 'Mettre à jour ce segment chaque nuit ?',
    libelle: 'Mettre à jour chaque nuit',
    effet: 'Sa liste gardée sera remplacée dès cette nuit, puis chaque nuit. La liste d’aujourd’hui ne pourra pas être retrouvée.',
  },
};

export function ConfirmerSegment({ geste, segment, enCours, horsLigne, onConfirmer, onFermer }: {
  geste: GesteSegment;
  segment: EmailAudience;
  enCours: boolean;
  horsLigne: boolean;
  onConfirmer: () => void;
  onFermer: () => void;
}) {
  const t = TEXTES[geste];
  return (
    <Confirmation titre={t.titre} libelle={t.libelle} destructif={geste !== 'chaque-nuit'} enCours={enCours} horsLigne={horsLigne} onConfirmer={onConfirmer} onFermer={onFermer}>
      <p>« {segment.name} » ({libelleMembres(segment)}).</p>
      <p>{t.effet}</p>
    </Confirmation>
  );
}
