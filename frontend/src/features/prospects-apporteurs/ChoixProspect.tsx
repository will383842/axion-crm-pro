/** Choisir une autre fiche prospect par son nom : on tape, on choisit dans la liste. L'identifiant technique ne se montre ni ne se colle jamais. */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Input } from '@/components/ui';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { api } from '@/lib/api';
import type { ProspectApporteur, Reponse } from './ProspectsApporteursPage';

const PROPOSEES = 8;

export interface ProspectChoisi { id: string; nom: string; detail: string }

export function ChoixProspect({ sauf, choisi, saisie, onSaisie, onChoix }: {
  /** La fiche ouverte : elle ne se propose pas à elle-même. */
  sauf: string;
  choisi: ProspectChoisi | null;
  saisie: string;
  onSaisie: (texte: string) => void;
  onChoix: (fiche: ProspectChoisi) => void;
}) {
  const [quittee, setQuittee] = useState(false);
  const mot = useAntiRebond(saisie).trim();
  const assez = mot.length >= 2;
  const recherche = useQuery({
    queryKey: ['prospects-apporteurs', 'choix', mot],
    // Une de plus que ce qu'on montre : la fiche ouverte peut être dans la réponse.
    queryFn: async ({ signal }) => (await api.get<Reponse>('/prospects-apporteurs', { signal, params: { q: mot, page: 1, limite: PROPOSEES + 1 } })).data,
    enabled: assez && choisi === null,
    gcTime: 0,
  });
  const domaines = new Map((recherche.data?.sites ?? []).map((s) => [s.id, s.domaine]));
  const decrire = (p: ProspectApporteur): string => [p.telephone, [p.code_postal, p.departement].filter(Boolean).join(' '), domaines.get(p.site_id)].filter(Boolean).join(' · ');
  const autres = (recherche.data?.data ?? []).filter((p) => p.id !== sauf).slice(0, PROPOSEES);
  const enPlus = (recherche.data?.total ?? 0) > PROPOSEES;

  return (
    <div className="max-w-xl">
      <label className="flex flex-col gap-1 text-xs font-semibold">Nom de l’autre fiche
        <Input value={saisie} maxLength={100} autoComplete="off" placeholder="Tapez au moins 2 lettres" onChange={(e) => { onSaisie(e.target.value); }} onBlur={() => { setQuittee(true); }} />
      </label>
      <div aria-live="polite" className="mt-2 text-sm text-slate-700 dark:text-slate-200">
        {choisi !== null ? <p>Fiche choisie : <strong>{choisi.nom}</strong>{choisi.detail === '' ? '' : ` (${choisi.detail})`}</p>
          : !assez ? (quittee && saisie.trim() !== '' ? <p>Tapez au moins 2 lettres.</p> : null)
            : recherche.isError ? <p>La recherche n’a pas pu se faire. <Button size="sm" variant="secondary" onClick={() => { void recherche.refetch(); }}>Réessayer</Button></p>
              : recherche.data === undefined ? <p>Recherche…</p>
                : autres.length === 0 ? <p>Aucune autre fiche ne correspond à « {mot} ».</p>
                  : enPlus ? <p>Les {PROPOSEES} premières fiches : précisez le nom pour en voir d’autres.</p> : null}
      </div>
      {choisi === null && assez && autres.length > 0 ? (
        <ul aria-label="Fiches trouvées" className="mt-2 divide-y divide-slate-100 rounded-lg ring-1 ring-slate-200 dark:divide-slate-800 dark:ring-slate-700">
          {autres.map((p) => (
            <li key={p.id}>
              <button type="button" className="flex min-h-11 w-full flex-col justify-center px-3 py-1.5 text-left text-sm hover:bg-slate-50 dark:hover:bg-slate-800" onClick={() => { onChoix({ id: p.id, nom: p.nom ?? 'Prospect sans nom', detail: decrire(p) }); }}>
                <span className="font-medium">{p.nom ?? 'Prospect sans nom'}</span>
                <span className="text-xs text-slate-600 dark:text-slate-300">{decrire(p)}</span>
              </button>
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}
