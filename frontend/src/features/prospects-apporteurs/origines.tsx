/** V2-04 — d'où vient une information : les mots et l'affichage, partagés par la fiche et par « Informations à vérifier ». */
import { formaterDate } from '@/features/collecte/types';

export interface Origine {
  origine: 'collecte' | 'manuelle' | 'inconnue';
  site: string | null;
  url: string | null;
  passage_id: string | null;
  passage_le: string | null;
  vu_le: string | null;
  revu_le: string | null;
}
export type Champ = 'nom' | 'telephone' | 'code_postal' | 'departement' | 'region';
export type ValeurVue = Origine & { valeur: string | null };

export const LIBELLES_CHAMPS: Record<Champ, string> = {
  nom: 'Nom', telephone: 'Téléphone', code_postal: 'Code postal', departement: 'Département', region: 'Région',
};

export function LigneOrigine({ o }: { o: Origine }) {
  if (o.origine === 'inconnue') return <>Origine non enregistrée (information plus ancienne que ce suivi)</>;
  if (o.origine === 'manuelle') return <>Saisie à la main le {formaterDate(o.vu_le)}</>;
  const revue = o.revu_le !== null && formaterDate(o.revu_le) !== formaterDate(o.vu_le);
  return (
    <>
      Vue sur{' '}
      {o.url === null ? (o.site ?? 'un site de collecte') : (
        <a href={o.url} target="_blank" rel="noreferrer noopener" className="break-all underline">{o.site ?? o.url}</a>
      )}{' '}
      le {formaterDate(o.vu_le)}{revue ? `, revue le ${formaterDate(o.revu_le)}` : ''}
      {o.passage_le !== null ? ` (passage de collecte du ${formaterDate(o.passage_le)})` : ''}
    </>
  );
}
