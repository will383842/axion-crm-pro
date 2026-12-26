/** U4 : plusieurs noms partagent l'adresse d'une demande. Avant la remise, l'écran dit combien de fiches sont à vérifier et laisse désigner celles du demandeur. */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { api } from '@/lib/api';

interface FicheLue {
  ref: string;
  table: string;
  nom: string | null;
  precision: string | null;
  a_la_corbeille: boolean;
}

const GENRE: Record<string, string> = {
  contacts: 'Contact',
  candidates: 'Candidature',
  personnes: 'Abonné ou demandeur du site',
  journalists: 'Journaliste',
  health_practitioners: 'Praticien de santé',
  comptes: 'Compte du CRM',
};

/** « 2 fiches et 1 compte » */
function denombrer(fiches: FicheLue[]): string {
  const comptes = fiches.filter((f) => f.table === 'comptes').length;
  const dire = (n: number, mot: string) => (n === 0 ? [] : [`${n} ${mot}${n > 1 ? 's' : ''}`]);
  return [...dire(fiches.length - comptes, 'fiche'), ...dire(comptes, 'compte')].join(' et ');
}

/** `pret` : les fiches sont lues, l'écran a donc pu prévenir ; pas de remise avant. */
export function useFichesAVerifier(demande: number | null) {
  const [choix, setChoix] = useState<{ demande: number; empreinte: string; refs: string[] } | null>(null);
  const lecture = useQuery({
    queryKey: ['rgpd-fiches', demande],
    queryFn: async () => (await api.get<{ partagee: boolean; fiches: FicheLue[]; designees: string[]; empreinte: string }>(`/rgpd/requests/${demande}/fiches`)).data,
    enabled: demande !== null,
    staleTime: 0,
    gcTime: 0,
    refetchOnWindowFocus: false, // sinon « Marquer comme traitée » se griserait au retour sur l'onglet
  });
  const fiches = lecture.data?.fiches ?? [];
  const empreinte = lecture.data?.empreinte;
  // Les fiches ont changé depuis le choix : il ne vaut plus, tout est à relire.
  const dejaChoisi = choix !== null && choix.demande === demande;
  const voulues = dejaChoisi ? (choix.empreinte === empreinte ? choix.refs : []) : lecture.data?.designees ?? [];
  const refs = fiches.map((f) => f.ref).filter((r) => voulues.includes(r));
  return {
    lecture,
    fiches,
    refs,
    /** À joindre à la remise : le serveur refuse si les fiches ne sont plus celles qu'on a lues ici. */
    corps: { ...(empreinte ? { empreinte } : {}), ...(refs.length > 0 ? { fiches: refs } : {}) },
    pret: demande === null || (lecture.data !== undefined && !lecture.isFetching && !lecture.isError),
    basculer: (ref: string) => { if (demande !== null && empreinte !== undefined) setChoix({ demande, empreinte, refs: refs.includes(ref) ? refs.filter((r) => r !== ref) : [...refs, ref] }); },
    oublier: () => setChoix(null),
  };
}

export function FichesAVerifier({ lecture, fiches, refs, basculer, bloque }: ReturnType<typeof useFichesAVerifier> & { bloque: boolean }) {
  if (lecture.isError) {
    return (
      <div role="alert" className="mt-3 space-y-2 text-sm text-rose-700 dark:text-rose-300">
        <p>Impossible de vérifier si cette adresse est à une seule personne. Le dossier ne peut pas être remis sans cela.</p>
        <Button size="sm" variant="secondary" loading={lecture.isFetching} onClick={() => void lecture.refetch()}>Vérifier à nouveau</Button>
      </div>
    );
  }
  if (lecture.data === undefined) return <p role="status" className="mt-3 text-sm text-slate-700 dark:text-slate-200">Recherche des fiches de cette adresse…</p>;
  if (fiches.length === 0) return null;
  const retenues = fiches.filter((f) => !refs.includes(f.ref));
  return (
    <fieldset disabled={bloque} className="mt-3 min-w-0 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <legend className="float-left mb-1 font-semibold">{denombrer(fiches)} à vérifier : cette adresse porte plusieurs noms</legend>
      <p className="clear-both mb-2">Cochez seulement celles de la personne qui fait la demande. Au doute, ne cochez pas.</p>
      <ul className="max-h-48 space-y-1 overflow-y-auto">
        {fiches.map((f) => (
          <li key={f.ref}>
            <label className="flex min-h-9 items-start gap-2 py-1">
              <input type="checkbox" className="mt-0.5 h-4 w-4 shrink-0" checked={refs.includes(f.ref)} onChange={() => basculer(f.ref)} />
              <span className="min-w-0 break-words">
                <strong>{f.nom ?? 'Sans nom'}</strong> · {GENRE[f.table] ?? f.table}
                {f.precision ? ` · ${f.precision}` : ''}
                {f.a_la_corbeille ? ' · à la corbeille' : ''}
              </span>
            </label>
          </li>
        ))}
      </ul>
      <p role="status" className="mt-2 font-medium">
        {retenues.length === 0 ? 'Tout partira dans le dossier.' : `${denombrer(retenues)} ne ${retenues.length > 1 ? 'partiront' : 'partira'} pas. Le dossier le dira.`}
      </p>
    </fieldset>
  );
}
