/** Les deux filtres « déjà contactée » des listes. Ils portent les mêmes noms que ceux du serveur. */
import { useId } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Champ } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import { listerCampagnes } from '@/features/envoi/campagnes/api';

export interface ValeursFiltresEnvoi {
  jamais_contactee: string;
  contactee_depuis: string;
  campagne: string;
}

export const FILTRES_ENVOI_VIDES: ValeursFiltresEnvoi = { jamais_contactee: '', contactee_depuis: '', campagne: '' };
export const CLES_FILTRES_ENVOI = ['jamais_contactee', 'contactee_depuis', 'campagne'] as const;

/** Le serveur a refusé un filtre : son message suit. */
export const TITRE_FILTRE_REFUSE = 'Filtre à revoir';

/** La liste des campagnes est réservée : sans ce droit, le choix n'est pas proposé (sauf s'il filtre déjà la liste). */
export function useChoixCampagne(campagne: string): boolean {
  const { refuse } = useMesPermissions();
  return campagne !== '' || !refuse('gererUtilisateurs');
}

const DUREES = [30, 90, 180, 365];
const JAMAIS = 'jamais';

const CLS =
  'h-9 max-w-[calc(100vw-3rem)] rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700';

/** `onChange` remplace « jamais » et « depuis » ensemble : les deux ne se cumulent pas. */
export function FiltresEnvoi({ valeurs, onChange }: { valeurs: ValeursFiltresEnvoi; onChange: (plus: Partial<ValeursFiltresEnvoi>) => void }) {
  const id = useId();
  const choixCampagne = useChoixCampagne(valeurs.campagne);
  const campagnes = useQuery({ enabled: choixCampagne, queryKey: ['envoi', 'campagnes', 'liste', ''], queryFn: () => listerCampagnes(''), retry: false });
  // Un brouillon n'a jamais rien envoyé : il n'est pas proposé.
  const liste = (campagnes.data?.data ?? []).filter((c) => c.statut !== 'brouillon');
  const depuis = valeurs.contactee_depuis;
  const choix = valeurs.jamais_contactee !== '' ? JAMAIS : depuis;
  const durees = depuis !== '' && !DUREES.includes(Number(depuis)) ? [...DUREES, Number(depuis)] : DUREES;

  return (
    <>
      <Champ label="Dernier message" htmlFor={`${id}-envoi`}>
        <select
          id={`${id}-envoi`}
          className={CLS}
          value={choix}
          onChange={(e) =>
            onChange({ jamais_contactee: e.target.value === JAMAIS ? '1' : '', contactee_depuis: e.target.value === JAMAIS ? '' : e.target.value })
          }
        >
          <option value="">Peu importe</option>
          <option value={JAMAIS}>Jamais contactée</option>
          {durees.map((n) => (
            <option key={n} value={String(n)}>{`Il y a moins de ${n} ${n > 1 ? 'jours' : 'jour'}`}</option>
          ))}
        </select>
      </Champ>
      {choixCampagne ? (
        <Champ label="A reçu la campagne" htmlFor={`${id}-campagne`}>
          <select id={`${id}-campagne`} className={CLS} value={valeurs.campagne} onChange={(e) => onChange({ campagne: e.target.value })}>
            <option value="">Peu importe</option>
            {liste.map((c) => (
              <option key={c.id} value={c.id}>
                {c.nom}
              </option>
            ))}
            {valeurs.campagne !== '' && !liste.some((c) => c.id === valeurs.campagne) ? <option value={valeurs.campagne}>Campagne choisie</option> : null}
          </select>
          {campagnes.isError ? <p className="text-sm text-amber-900">Liste des campagnes non lue.</p> : null}
        </Champ>
      ) : null}
    </>
  );
}
