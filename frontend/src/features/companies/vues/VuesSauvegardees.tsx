import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, useAvantDePerdre } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { PERMISSION_MODIFIER_ENTREPRISES, PERMISSION_SUPPRIMER_ENTREPRISES, permissionsDe } from '@/features/origines/droits';
import type { Filter } from '../filtresUrl';
import {
  CLE_VUES,
  chargerVues,
  definirVueParDefaut,
  enregistrerVue,
  filtreDeLaVue,
  filtreVide,
  renommerVue,
  supprimerVue,
  type VueSauvegardee,
} from './vuesSauvegardees';

const CHAMP =
  'h-9 rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300 max-sm:h-11';

/** Choisir une vue enregistrée, ou enregistrer les filtres du moment. */
export function VuesSauvegardees({ filtre, onAppliquer }: { filtre: Filter; onAppliquer: (f: Filter) => void }) {
  const qc = useQueryClient();
  // Le serveur reste l'autorité (403) : l'écran ne montre que les gestes permis. Droits inconnus = rien proposé.
  const moi = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const droits = permissionsDe(moi.data);
  const peutModifier = droits.has(PERMISSION_MODIFIER_ENTREPRISES);
  const peutSupprimer = droits.has(PERMISSION_SUPPRIMER_ENTREPRISES);
  const [formulaire, setFormulaire] = useState(false);
  const [nom, setNom] = useState('');
  useAvantDePerdre(formulaire && nom.trim() !== '');
  const vues = useQuery({ queryKey: CLE_VUES, queryFn: chargerVues });
  const [gestion, setGestion] = useState(false);
  const defautAppliquee = useRef(false);

  // La vue par défaut s'ouvre UNE fois, et seulement si l'écran arrive sans aucun filtre
  // (un lien filtré, p. ex. `?pays=RO`, n'est jamais écrasé).
  useEffect(() => {
    if (defautAppliquee.current || vues.data === undefined) return;
    defautAppliquee.current = true;
    const defaut = vues.data.find((v) => v.is_default);
    if (defaut && filtreVide(filtre)) onAppliquer(filtreDeLaVue(defaut));
  }, [vues.data, filtre, onAppliquer]);

  const apresChangement = () => void qc.invalidateQueries({ queryKey: CLE_VUES });
  const enErreur = (defaut: string) => (e: unknown) => toast.error(messageApiLisible(e) ?? defaut);
  const renommer = useMutation({
    mutationFn: ({ id, nom: n }: { id: number; nom: string }) => renommerVue(id, n),
    onSuccess: apresChangement,
    onError: enErreur('La vue n’a pas pu être renommée.'),
  });
  const parDefaut = useMutation({
    mutationFn: ({ id, valeur }: { id: number; valeur: boolean }) => definirVueParDefaut(id, valeur),
    onSuccess: apresChangement,
    onError: enErreur('La vue par défaut n’a pas pu être changée.'),
  });
  const supprimer = useMutation({
    mutationFn: (id: number) => supprimerVue(id),
    onSuccess: () => {
      toast.success('Vue supprimée. Aucune entreprise n’est touchée.');
      apresChangement();
    },
    onError: enErreur('La vue n’a pas pu être supprimée.'),
  });

  const enregistrer = useMutation({
    mutationFn: () => enregistrerVue(nom, filtre),
    onSuccess: (vue) => {
      toast.success(`Vue « ${vue.name} » enregistrée.`);
      setNom('');
      setFormulaire(false);
      void qc.invalidateQueries({ queryKey: CLE_VUES });
    },
    onError: (e: unknown) => toast.error(messageApiLisible(e) ?? 'La vue n’a pas pu être enregistrée.'),
  });

  return (
    <div className="flex flex-wrap items-center gap-2">
      {(vues.data?.length ?? 0) > 0 ? (
        <select
          aria-label="Vues enregistrées"
          className={CHAMP}
          value=""
          onChange={(e) => {
            const vue = vues.data?.find((v) => String(v.id) === e.target.value);
            if (vue) onAppliquer(filtreDeLaVue(vue));
          }}
        >
          <option value="">Vues enregistrées</option>
          {vues.data?.map((v) => (
            <option key={v.id} value={v.id}>
              {v.name}
            </option>
          ))}
        </select>
      ) : null}
      {(vues.data?.length ?? 0) > 0 ? (
        <Button variant="ghost" size="md" aria-expanded={gestion} onClick={() => setGestion((o) => !o)}>
          Gérer mes vues
        </Button>
      ) : null}
      {gestion && vues.data ? (
        <ul aria-label="Mes vues" className="flex w-full flex-col gap-1 rounded-lg bg-white p-2 ring-1 ring-slate-200">
          {vues.data.map((v) => (
            <LigneVue
              key={v.id}
              vue={v}
              peutModifier={peutModifier}
              peutSupprimer={peutSupprimer}
              onRenommer={(n) => renommer.mutate({ id: v.id, nom: n })}
              onParDefaut={() => parDefaut.mutate({ id: v.id, valeur: !v.is_default })}
              onSupprimer={() => supprimer.mutate(v.id)}
            />
          ))}
        </ul>
      ) : null}
      {formulaire ? (
        <form
          className="flex flex-wrap items-center gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            if (nom.trim() !== '') enregistrer.mutate();
          }}
        >
          <input
            type="text"
            aria-label="Nom de la vue"
            placeholder="Nom de la vue"
            maxLength={120}
            value={nom}
            onChange={(e) => setNom(e.target.value)}
            className={CHAMP}
          />
          <Button type="submit" variant="secondary" size="md" disabled={nom.trim() === ''} loading={enregistrer.isPending}>
            Enregistrer
          </Button>
          <Button type="button" variant="ghost" size="md" onClick={() => setFormulaire(false)}>
            Annuler
          </Button>
        </form>
      ) : peutModifier ? (
        <Button variant="ghost" size="md" onClick={() => setFormulaire(true)}>
          Enregistrer cette vue
        </Button>
      ) : null}
    </div>
  );
}

function LigneVue({
  vue,
  peutModifier,
  peutSupprimer,
  onRenommer,
  onParDefaut,
  onSupprimer,
}: {
  vue: VueSauvegardee;
  peutModifier: boolean;
  peutSupprimer: boolean;
  onRenommer: (nom: string) => void;
  onParDefaut: () => void;
  onSupprimer: () => void;
}) {
  const [edition, setEdition] = useState(false);
  const [nom, setNom] = useState(vue.name);
  return (
    <li className="flex flex-wrap items-center gap-2 text-sm">
      {edition ? (
        <form
          className="flex items-center gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            if (nom.trim() !== '' && nom.trim() !== vue.name) onRenommer(nom);
            setEdition(false);
          }}
        >
          <input
            type="text"
            aria-label={`Nouveau nom de la vue ${vue.name}`}
            maxLength={120}
            value={nom}
            onChange={(e) => setNom(e.target.value)}
            className={CHAMP}
          />
          <Button type="submit" variant="secondary" size="md">
            Valider
          </Button>
        </form>
      ) : (
        <span className="min-w-0 flex-1 truncate">
          {vue.name}
          {vue.is_default ? <span className="ml-2 text-xs text-slate-500">(par défaut)</span> : null}
        </span>
      )}
      {!edition ? (
        <>
          {peutModifier ? (
            <>
              <Button variant="ghost" size="md" onClick={() => setEdition(true)} aria-label={`Renommer la vue ${vue.name}`}>
                Renommer
              </Button>
              <Button variant="ghost" size="md" onClick={onParDefaut} aria-label={`${vue.is_default ? 'Retirer' : 'Mettre'} la vue ${vue.name} par défaut`}>
                {vue.is_default ? 'Retirer le défaut' : 'Par défaut'}
              </Button>
            </>
          ) : null}
          {peutSupprimer ? (
            <Button variant="ghost" size="md" onClick={onSupprimer} aria-label={`Supprimer la vue ${vue.name}`}>
              Supprimer
            </Button>
          ) : null}
        </>
      ) : null}
    </li>
  );
}
