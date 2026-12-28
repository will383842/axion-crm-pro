/** V2-16b — réparer la recette courante avec Claude : 3 adresses, essai de la proposition, puis validation humaine. */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Input, useAvantDePerdre } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { messageApiLisible } from '@/lib/api';
import { lireReparation, reparerAvecClaude, useDroitsSites, validerReparation } from './api';
import { motifSimple } from './motsRecette';
import { formaterMicro, libelleIssue, type ChampMesure } from './types';

/** `attendue` : une réparation demandée ailleurs tourne, sa proposition va arriver. */
export const useReparation = (recetteId: string | undefined, attendue = false) =>
  useQuery({
    queryKey: ['collecte-reparation', recetteId],
    queryFn: () => lireReparation(recetteId ?? ''),
    enabled: recetteId !== undefined,
    retry: false,
    // Tant que l'essai de la proposition n'a pas fini, on redemande son résultat.
    refetchInterval: (q) => {
      const p = q.state.data?.proposition;
      return attendue || (p && (p.essai === null || p.essai === 'en_cours')) ? 5000 : false;
    },
  });

const motifServeur = (e: unknown) =>
  motifSimple((e as { response?: { data?: { motif?: string } } } | null)?.response?.data?.motif ?? messageApiLisible(e) ?? 'La demande a échoué.');

const CHAMPS = [['reference', 'Fiche de référence'], ['une', 'Fiche actuelle 1'], ['deux', 'Fiche actuelle 2']] as const;

const pourcent = (t: number) => `${Math.round(t * 100)} %`;
const ALERTES = { vide: 'aucune fiche remplie', baisse: 'en baisse' } as const;

/** Tous les champs mesurés à l'essai, y compris à 0 % : un champ perdu se voit avant de valider. */
function ChampsMesures({ champs }: { champs: ChampMesure[] }) {
  if (champs.length === 0) return null;
  const perdus = champs.filter((c) => c.alerte !== null);
  return (
    <div className="space-y-1 text-xs text-slate-600">
      {perdus.length > 0 ? (
        <p role="alert" className="font-medium text-amber-800">À vérifier avant de valider : {perdus.map((c) => c.champ).join(', ')}. Ces taux deviendront la référence du site.</p>
      ) : null}
      <ul aria-label="Champs remplis à l’essai">
        {champs.map((c) => (
          <li key={c.champ} className={c.alerte ? 'font-medium text-amber-800' : undefined}>
            {c.champ} : {pourcent(c.taux)}{c.reference === null ? '' : ` (référence ${pourcent(c.reference)})`}{c.alerte ? ` · ${ALERTES[c.alerte]}` : ''}
          </li>
        ))}
      </ul>
    </div>
  );
}

export function ReparationClaude({ siteId, recetteId, focus }: { siteId: string; recetteId: string; focus: boolean }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  /** La proposition affichée quand on a appris qu'une autre réparation tournait : la suivante sera la sienne. */
  const [attente, setAttente] = useState<{ avant: number | null } | null>(null);
  const etat = useReparation(recetteId, attente !== null);
  const uneFois = useUneFois();
  const [urls, setUrls] = useState({ reference: '', une: '', deux: '' });
  const premier = useRef<HTMLInputElement>(null);
  // Les adresses déjà envoyées à Claude ne sont plus une saisie à perdre.
  const [envoyees, setEnvoyees] = useState(() => JSON.stringify(urls));
  useAvantDePerdre(JSON.stringify(urls) !== envoyees);
  const rafraichir = () => {
    for (const cle of [['collecte-reparation', recetteId], ['collecte-recette', siteId], ['collecte-versions', siteId]]) void qc.invalidateQueries({ queryKey: cle });
  };
  const reparer = useMutation({ mutationFn: () => reparerAvecClaude(recetteId, urls.reference.trim(), [urls.une.trim(), urls.deux.trim()]), onMutate: () => JSON.stringify(urls), onSettled: () => { uneFois.liberer(); rafraichir(); }, onSuccess: (r, _v, envoye) => { setEnvoyees(envoye); setAttente(r.version === null ? { avant: etat.data?.proposition?.version ?? null } : null); } });
  const valider = useMutation({ mutationFn: (version: number) => validerReparation(recetteId, version), onSuccess: rafraichir });

  const e = etat.data;
  const arrivee = attente !== null && (e?.proposition?.version ?? null) !== attente.avant;
  useEffect(() => {
    if (attente === null) return undefined;
    // Elle a pu échouer sans proposition : on n'attend pas plus que la durée d'une réparation.
    const fin = setTimeout(() => setAttente(null), arrivee ? 0 : 5 * 60_000);
    return () => clearTimeout(fin);
  }, [attente, arrivee]);
  const motif = droits.motif('scraping.assist', droits.assister) ?? (e?.motif ? motifSimple(e.motif) : null) ?? (etat.isError ? motifServeur(etat.error) : null);
  const inactif = !droits.assister || !e?.disponible;
  const pret = !inactif && Object.values(urls).every((u) => u.trim() !== '');

  useEffect(() => {
    if (focus && !inactif) premier.current?.focus();
  }, [focus, inactif]);

  return (
    <section aria-labelledby="titre-reparation" className="space-y-2 rounded-xl border border-slate-200 p-4">
      <h2 id="titre-reparation" className="text-sm font-semibold text-slate-900">Réparation avec Claude</h2>
      <p className="text-sm md:text-xs text-slate-600">La recette actuelle reste active tant que vous n’avez pas validé la nouvelle, après un essai réussi.</p>
      {e ? <p className="text-sm md:text-xs text-slate-600">Dépense Claude ce mois-ci : {formaterMicro(e.depense_micro)} sur {formaterMicro(e.plafond_micro)}</p> : null}
      <form className="space-y-2" onSubmit={(ev) => { ev.preventDefault(); if (pret) uneFois.lancer(() => reparer.mutate()); }}>
        {CHAMPS.map(([cle, libelle], i) => (
          <label key={cle} className="block text-sm font-medium text-slate-800">
            {libelle}
            <Input ref={i === 0 ? premier : undefined} type="url" placeholder="Adresse d’une fiche du site" disabled={inactif} value={urls[cle]} onChange={(ev) => setUrls({ ...urls, [cle]: ev.target.value })} />
          </label>
        ))}
        <Button type="submit" disabled={!pret} loading={reparer.isPending} aria-describedby={motif ? 'motif-reparation' : undefined}>Réparer avec Claude</Button>
        {motif ? <p id="motif-reparation" className="text-sm md:text-xs text-slate-600">{motif}</p> : null}
      </form>
      {reparer.isPending ? <p role="status" className="text-sm text-slate-700">Réparation en cours : lecture de 3 fiches puis demande à Claude…</p> : null}
      {reparer.isError ? <p role="alert" className="text-sm text-rose-700">{motifServeur(reparer.error)}</p> : null}
      {reparer.isSuccess && reparer.data.version !== null ? <p role="status" className="text-sm text-emerald-800">Version {reparer.data.version} proposée. Son essai est lancé.</p> : null}
      {attente !== null ? <p role="status" className="text-sm text-slate-700">Une réparation est déjà en cours : sa proposition s’affichera ici. Rien de plus n’est dépensé.</p> : null}
      {e?.proposition ? (
        <div className="space-y-2 border-t border-slate-200 pt-2">
          <p className="text-sm text-slate-700">Proposition en version {e.proposition.version} · essai : {e.proposition.essai === null ? 'pas encore commencé' : libelleIssue(e.proposition.essai)}</p>
          <ChampsMesures champs={e.proposition.champs} />
          <pre aria-label="Recette proposée" tabIndex={0} className="max-h-64 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">{JSON.stringify(e.proposition.definition, null, 2)}</pre>
          <Button
            type="button"
            disabled={!droits.assister || e.proposition.essai !== 'reussi'}
            loading={valider.isPending}
            onClick={() => valider.mutate(e.proposition?.version ?? 0)}
          >
            Valider la version {e.proposition.version}
          </Button>
          {valider.isError ? <p role="alert" className="text-sm text-rose-700">{motifServeur(valider.error)}</p> : null}
        </div>
      ) : null}
      {valider.isSuccess ? <p role="status" className="text-sm text-emerald-800">Version {valider.data.version} validée : c’est la recette active.</p> : null}
    </section>
  );
}
