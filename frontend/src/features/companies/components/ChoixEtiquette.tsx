/**
 * Choix d'une étiquette PAR SON NOM et AU CLAVIER : fiche entreprise, sélection et filtre de la liste des entreprises.
 *
 * L'ancienne liste déroulante chargeait TOUTES les étiquettes de l'espace (plus de 5 000 : 400 000 caractères de texte dans
 * la page, illisibles et lents). Ici rien n'est demandé tant qu'on n'a rien tapé, puis le serveur rend quelques noms.
 *
 * Clavier (motif « combobox ») : ↓ / ↑ parcourir · Entrée choisir · Échap fermer. La liste est annoncée, le nombre de
 * réponses aussi.
 */
import { useId, useState, type KeyboardEvent } from 'react';
import { useQuery } from '@tanstack/react-query';

import { cn } from '@/components/ui';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { nomEtiquette } from '@/lib/etiquettes';
import { api, messageApiLisible } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';

export interface EtiquetteProposee {
  id: number;
  slug: string;
  name: string;
}

export const PROPOSITIONS_MAX = 10;

export async function chercherEtiquettes(q: string, posables: boolean, signal: AbortSignal): Promise<{ data: EtiquetteProposee[]; meta?: { total?: number } }> {
  // `posables` : ni verrouillées ni de provenance ; `sans_comptes` : le nombre de fiches ne sert pas ici.
  const params = new URLSearchParams({ q, ...(posables ? { posables: '1' } : {}), sans_comptes: '1', per_page: String(PROPOSITIONS_MAX) });
  return refuserDegrade((await api.get<{ data: EtiquetteProposee[]; meta?: { total?: number } }>(`/tags?${params.toString()}`, { signal })).data);
}

const AUCUNE: ReadonlySet<string> = new Set();

export function ChoixEtiquette({ valeur, onChange, posees = AUCUNE, libelle = 'Étiquette à ajouter', posables = true }: {
  valeur: EtiquetteProposee | null;
  onChange: (etiquette: EtiquetteProposee | null) => void;
  /** Déjà sur la fiche : jamais proposées. */
  posees?: ReadonlySet<string>;
  libelle?: string;
  /** Faux pour un filtre : une étiquette verrouillée ou de provenance ne se pose pas, mais elle se cherche. */
  posables?: boolean;
}) {
  const id = useId();
  const [saisie, setSaisie] = useState('');
  const [ouvert, setOuvert] = useState(false);
  const [actif, setActif] = useState(-1);

  const texte = valeur === null ? saisie : nomEtiquette(valeur.slug, valeur.name);
  const cherche = saisie.trim();
  const differee = useAntiRebond(cherche);
  const recherche = useQuery({
    queryKey: ['tags', 'choix-fiche', differee, posables],
    queryFn: ({ signal }) => chercherEtiquettes(differee, posables, signal),
    enabled: ouvert && valeur === null && differee !== '',
    staleTime: 30_000,
    retry: false,
  });

  const aJour = ouvert && valeur === null && cherche !== '' && cherche === differee;
  const recues = aJour ? (recherche.data?.data ?? []) : [];
  const options = recues.filter((t) => !posees.has(t.slug)).slice(0, PROPOSITIONS_MAX);
  const indexActif = actif < options.length ? actif : -1;
  const autres = (recherche.data?.meta?.total ?? 0) - recues.length;

  let etat = '';
  if (ouvert && valeur === null && cherche !== '') {
    if (!aJour || recherche.isFetching) etat = 'Recherche en cours…';
    else if (recherche.isError) etat = messageApiLisible(recherche.error) ?? 'La recherche n’a pas abouti. Réessayez dans un instant.';
    else if (options.length === 0) etat = recues.length > 0 ? 'Déjà sur cette fiche. Précisez le nom.' : 'Aucune étiquette de ce nom.';
    else etat = `${options.length} proposition${options.length > 1 ? 's' : ''}${autres > 0 ? ', d’autres existent : précisez le nom' : ''}.`;
  }

  const choisir = (t: EtiquetteProposee) => {
    onChange(t);
    setSaisie('');
    setOuvert(false);
    setActif(-1);
  };

  const surTouche = (e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      setOuvert(true);
      if (options.length === 0) return;
      setActif(e.key === 'ArrowDown' ? (indexActif + 1) % options.length : (indexActif <= 0 ? options.length : indexActif) - 1);
    } else if (e.key === 'Enter') {
      const choix = options[indexActif];
      if (choix !== undefined) {
        e.preventDefault();
        choisir(choix);
      }
    } else if (e.key === 'Escape' && ouvert) {
      e.preventDefault();
      setOuvert(false);
      setActif(-1);
    }
  };

  return (
    <div className="relative min-w-0 flex-1">
      <input
        type="text"
        role="combobox"
        aria-label={libelle}
        aria-autocomplete="list"
        aria-expanded={options.length > 0}
        aria-controls={`${id}-liste`}
        aria-activedescendant={indexActif >= 0 ? `${id}-${indexActif}` : undefined}
        aria-describedby={`${id}-etat`}
        autoComplete="off"
        spellCheck={false}
        maxLength={120}
        value={texte}
        placeholder="Chercher une étiquette…"
        onChange={(e) => {
          // Modifier le texte après un choix l'annule : jamais une étiquette différente de ce qui est écrit.
          if (valeur !== null) onChange(null);
          setSaisie(e.target.value);
          setOuvert(true);
          setActif(-1);
        }}
        onFocus={() => setOuvert(true)}
        onBlur={() => { setOuvert(false); setActif(-1); }}
        onKeyDown={surTouche}
        className="h-11 w-full rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 placeholder:text-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-400 sm:h-9 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
      />
      <ul
        id={`${id}-liste`}
        role="listbox"
        aria-label="Étiquettes trouvées"
        hidden={options.length === 0}
        className="absolute inset-x-0 top-full z-20 mt-1 max-h-72 overflow-y-auto rounded-lg bg-white py-1 shadow-lg ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700"
      >
        {options.map((t, i) => (
          <li
            key={t.id}
            id={`${id}-${i}`}
            role="option"
            aria-selected={i === indexActif}
            // Sans cela le champ perd le focus, la liste se ferme, et le clic n'atteint jamais l'option.
            onMouseDown={(e) => { e.preventDefault(); choisir(t); }}
            className={cn('cursor-pointer px-3 py-2 text-sm text-slate-800 dark:text-slate-100', i === indexActif ? 'bg-slate-100 dark:bg-slate-800' : 'hover:bg-slate-50 dark:hover:bg-slate-800')}
          >
            {nomEtiquette(t.slug, t.name)}
          </li>
        ))}
      </ul>
      <p id={`${id}-etat`} role="status" className="mt-1 min-h-4 text-sm text-slate-600 dark:text-slate-300">{etat}</p>
    </div>
  );
}
