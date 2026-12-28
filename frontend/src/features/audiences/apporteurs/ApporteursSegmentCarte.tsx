/** V2-14b — les apporteurs dans l'écran des segments : critères du registre et compte. Rien n'est envoyé ni enregistré. */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { Card, SiDroit } from '@/components/ui';
import { CompteurApporteurs, CriteresApporteurs } from './CriteresApporteurs';
import { SEGMENT_VIDE, type Segment } from './criteres';

export function ApporteursSegmentCarte() {
  const [segment, setSegment] = useState<Segment>(SEGMENT_VIDE);
  const actif = Object.keys(segment.criteres).length > 0;

  return (
    <Card padding="md" className="mt-6 space-y-4" data-testid="segment-apporteurs">
      <div>
        <h2 className="text-base font-semibold">Segment d’apporteurs</h2>
        <p className="text-sm text-slate-500 dark:text-slate-400">Les apporteurs au contrat, par critères. Des nombres seulement ; aucun message ne part d’ici.</p>
      </div>
      <CriteresApporteurs segment={segment} changer={setSegment} />
      {actif ? <CompteurApporteurs segment={segment} /> : null}
      <p className="text-sm md:text-xs text-slate-500">
        Ce segment n’est pas enregistré.
        <SiDroit droit="gererEspace"> Les critères se saisissent de nouveau dans <Link to="/envoi/campagnes/nouvelle" className="underline">la nouvelle campagne</Link>.</SiDroit>
      </p>
    </Card>
  );
}
