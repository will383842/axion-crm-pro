import type { ReactNode } from 'react';
import { useMesPermissions, type Droit } from '@/lib/permissions';

/** R6 — n'affiche ses enfants que si le compte n'est pas privé du droit `droit` ; sinon `sinon` (rien par défaut). */
export function SiDroit({ droit, sinon = null, children }: { droit: Droit; sinon?: ReactNode; children: ReactNode }) {
  return <>{useMesPermissions().refuse(droit) ? sinon : children}</>;
}
