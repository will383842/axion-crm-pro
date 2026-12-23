/** V1-44 — fiche d’un site : recette (lecture, import), versions, essai, réglages, passages. « Lancer en réel » reste inactif, avec son motif. */
import { useState } from 'react';
import { useParams } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, EmptyState, Input, PageHeader, QueryErrorState, Skeleton, StatusPill, Tabs } from '@/components/ui';
import { messageApiLisible } from '@/lib/api';
import {
  ESSAI_DISPONIBLE, MOTIF_ESSAI, archiverSite, changerReglages, importerRecette, lancerEssai, lireRecette, lireSite, listerPassages, listerVersions, useDroitsSites,
} from './api';
import { RecetteEditeur } from './RecetteEditeur';
import { ReparationClaude, useReparation } from './ReparationClaude';
import { etatDuPassage } from '../motifs';
import { LIBELLE_ISSUE, LIBELLE_ORIGINE, LIBELLE_STATUT, formaterDate, libelleIssue, motifPlage, type SiteReglages } from './types';

type Onglet = 'recette' | 'versions' | 'essai' | 'reglages' | 'passages';
const ONGLETS: Array<{ id: Onglet; label: string }> = [
  { id: 'recette', label: 'Recette' }, { id: 'versions', label: 'Versions' }, { id: 'essai', label: 'Essai' },
  { id: 'reglages', label: 'Réglages' }, { id: 'passages', label: 'Passages' },
];
export const MOTIF_REEL = 'La collecte réelle est fermée (COLLECTE_SITES_REEL_ENABLED=false) : seuls les essais sont possibles.';

const Chargement = ({ nom }: { nom: string }) => <div role="status" aria-label={`Chargement : ${nom}`}><Skeleton className="h-24 w-full" /></div>;

export function SiteDetailPage() {
  const siteId = useParams({ strict: false }).siteId ?? '';
  const [onglet, setOnglet] = useState<Onglet>('recette');
  const [versReparation, setVersReparation] = useState(false);
  const site = useQuery({ queryKey: ['collecte-site', siteId], queryFn: () => lireSite(siteId), retry: false });
  const recette = useQuery({ queryKey: ['collecte-recette', siteId], queryFn: () => lireRecette(siteId), retry: false });
  const reparation = useReparation(recette.data?.id);

  if (site.isLoading) return <Chargement nom="le site" />;
  if (site.error !== null || !site.data) return <QueryErrorState error={site.error} contexte="ce site" onRetry={() => void site.refetch()} />;
  const s = site.data;
  return (
    <div className="space-y-6">
      <PageHeader
        title={s.nom ?? s.domaine}
        subtitle={s.domaine}
        badge={<StatusPill tone={s.statut === 'actif' ? 'success' : 'info'}>{LIBELLE_STATUT[s.statut]}</StatusPill>}
        actions={
          <div className="flex flex-col items-end gap-1">
            <Button disabled aria-describedby="motif-reel">Lancer en réel</Button>
            <p id="motif-reel" className="max-w-xs text-right text-xs text-slate-600">{MOTIF_REEL}</p>
          </div>
        }
      />
      {reparation.data?.a_reparer ? (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <span>Recette à réparer : elle ne lit plus ce site comme avant.</span>
          <Button variant="secondary" onClick={() => { setOnglet('recette'); setVersReparation(true); }}>Voir la réparation avec Claude</Button>
        </div>
      ) : null}
      <Tabs items={ONGLETS} value={onglet} onChange={setOnglet} />
      {onglet === 'recette' ? <OngletRecette id={siteId} domaine={s.domaine} versReparation={versReparation} /> : null}
      {onglet === 'versions' ? <OngletVersions id={siteId} /> : null}
      {onglet === 'essai' ? <OngletEssai id={siteId} archive={s.statut === 'archive'} /> : null}
      {onglet === 'reglages' ? <OngletReglages site={s} /> : null}
      {onglet === 'passages' ? <OngletPassages id={siteId} /> : null}
    </div>
  );
}

function OngletRecette({ id, domaine, versReparation }: { id: string; domaine: string; versReparation: boolean }) {
  const qc = useQueryClient();
  const [edition, setEdition] = useState(false);
  const droits = useDroitsSites();
  const [texte, setTexte] = useState('');
  const [erreurJson, setErreurJson] = useState<string | null>(null);
  const recette = useQuery({ queryKey: ['collecte-recette', id], queryFn: () => lireRecette(id), retry: false });
  const import_ = useMutation({
    mutationFn: (def: unknown) => importerRecette(id, def),
    onSuccess: () => { setTexte(''); void qc.invalidateQueries({ queryKey: ['collecte-recette', id] }); void qc.invalidateQueries({ queryKey: ['collecte-versions', id] }); },
  });
  const erreursImport = (import_.error as { response?: { data?: { erreurs?: Record<string, string> } } } | null)?.response?.data?.erreurs;
  const importer = () => {
    try {
      const def: unknown = JSON.parse(texte);
      if (typeof def !== 'object' || def === null || Array.isArray(def)) throw new Error('objet attendu');
      setErreurJson(null);
      import_.mutate(def);
    } catch {
      setErreurJson('Ce texte n’est pas une recette valide : collez la recette complète, telle qu’elle vous a été remise.');
    }
  };
  if (edition) return <RecetteEditeur id={id} domaine={domaine} courante={recette.data?.definition ?? null} peutRegler={droits.regler} onFini={() => setEdition(false)} />;
  return (
    <div className="space-y-4">
      <Button variant="secondary" disabled={!(droits.regler && recette.isSuccess)} onClick={() => setEdition(true)}>{recette.data ? 'Modifier la recette à l’écran' : 'Écrire la recette à l’écran'}</Button>
      {recette.error !== null && recette.data === undefined ? (
        <QueryErrorState error={recette.error} contexte="la recette" onRetry={() => void recette.refetch()} />
      ) : recette.isLoading ? <Chargement nom="la recette" /> : recette.data == null ? (
        <EmptyState title="Pas encore de recette" description="Importez une recette ci-dessous, ou demandez à Claude de la créer." />
      ) : (
        <div>
          <p className="text-sm text-slate-700">Version {recette.data.version} · {recette.data.moteur === 'http' ? 'lecture simple' : 'navigateur'} · {LIBELLE_ORIGINE[recette.data.origine] ?? recette.data.origine}</p>
          <pre role="group" aria-label="Contenu de la recette" tabIndex={0} className="mt-2 max-h-96 overflow-auto rounded-lg bg-slate-50 p-3 text-xs">{JSON.stringify(recette.data.definition, null, 2)}</pre>
        </div>
      )}
      {recette.data?.id ? <ReparationClaude siteId={id} recetteId={recette.data.id} focus={versReparation} /> : null}
      <div className="space-y-2">
        <label className="block text-sm font-medium text-slate-800" htmlFor="import-recette">Importer une recette (texte collé)</label>
        <textarea id="import-recette" className="h-32 w-full rounded-lg border border-slate-300 p-2 font-mono text-xs" value={texte} onChange={(e) => setTexte(e.target.value)} />
        {erreurJson ? <p role="alert" className="text-sm text-rose-700">{erreurJson}</p> : null}
        {erreursImport ? <ul role="alert" className="text-sm text-rose-700">{Object.entries(erreursImport).map(([c, m]) => <li key={c}>{c} : {m}</li>)}</ul> : import_.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(import_.error) ?? 'L’import a échoué.'}</p> : null}
        {import_.isSuccess ? <p role="status" className="text-sm text-emerald-800">Recette importée : une nouvelle version est créée.</p> : null}
        <Button disabled={texte.trim() === '' || !droits.regler} loading={import_.isPending} onClick={importer}>Importer</Button>
        {droits.motif('scraping.config', droits.regler) ? <p className="text-xs text-slate-600">{droits.motif('scraping.config', droits.regler)}</p> : null}
      </div>
    </div>
  );
}

function OngletVersions({ id }: { id: string }) {
  const v = useQuery({ queryKey: ['collecte-versions', id], queryFn: () => listerVersions(id), retry: false });
  if (v.error !== null && v.data === undefined) return <QueryErrorState error={v.error} contexte="les versions de la recette" onRetry={() => void v.refetch()} />;
  if (v.isLoading) return <Chargement nom="les versions" />;
  if (!v.data?.length) return <EmptyState title="Aucune version" description="Les versions apparaissent après le premier import." />;
  return (
    <table className="w-full text-left text-sm">
      <thead><tr><th>Version</th><th>État</th><th>Origine</th><th>Auteur</th><th>Date</th></tr></thead>
      <tbody>
        {v.data.map((l) => (
          <tr key={l.version} className="border-t border-slate-200">
            <td>{l.version}</td><td>{l.etat}</td><td>{LIBELLE_ORIGINE[l.origine] ?? l.origine}</td><td>{l.auteur}</td><td>{formaterDate(l.cree_le)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

function OngletEssai({ id, archive }: { id: string; archive: boolean }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  const essai = useMutation({ mutationFn: () => lancerEssai(id), onSuccess: () => void qc.invalidateQueries({ queryKey: ['collecte-passages', id] }) });
  // Tant que le moteur d'essai n'est pas sur la branche, le bouton reste grisé : le passage créé ne serait jamais terminé.
  const bloque = !ESSAI_DISPONIBLE || !droits.essayer || archive;
  const motif = !ESSAI_DISPONIBLE ? MOTIF_ESSAI : archive ? 'Ce site est archivé : aucun essai possible.' : droits.motif('scraping.run', droits.essayer);
  return (
    <div className="space-y-2">
      <p className="text-sm text-slate-700">Un essai lit quelques fiches pour vérifier la recette. Rien n’est gardé comme collecte réelle.</p>
      <Button disabled={bloque} aria-describedby="motif-essai" loading={essai.isPending} onClick={() => essai.mutate()}>Lancer un essai</Button>
      {motif ? <p id="motif-essai" className="text-xs text-slate-600">{motif}</p> : null}
      {essai.isSuccess ? <p role="status" className="text-sm text-emerald-800">Essai demandé. Suivez-le dans l’onglet Passages.</p> : null}
      {essai.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(essai.error) ?? 'L’essai n’a pas pu être lancé.'}</p> : null}
    </div>
  );
}

function OngletReglages({ site }: { site: SiteReglages }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  const [nom, setNom] = useState(site.nom ?? '');
  const [delai, setDelai] = useState(String(site.delai_ms));
  const [plafond, setPlafond] = useState(String(site.plafond_passage));
  const [robots, setRobots] = useState(site.respect_robots);
  const [plage, setPlage] = useState(site.plage_horaire);
  // Une plage déjà enregistrée et refusée depuis est signalée, mais n'empêche pas de changer les autres réglages.
  const erreurPlage = motifPlage(plage.trim());
  const plageChangee = plage.trim() !== site.plage_horaire;
  const maj = useMutation({
    mutationFn: () => changerReglages(site.id, {
      nom: nom.trim() === '' ? null : nom.trim(),
      delai_ms: Number(delai),
      ...(plageChangee ? { plage_horaire: plage.trim() } : {}),
      // Réservés au propriétaire : un admin ne les envoie pas (le serveur répondrait 403).
      ...(droits.proprietaire ? { plafond_passage: Number(plafond), respect_robots: robots } : {}),
    }),
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['collecte-site', site.id] }); void qc.invalidateQueries({ queryKey: ['collecte-sites'] }); },
  });
  const archive = useMutation({
    mutationFn: () => archiverSite(site.id),
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['collecte-site', site.id] }); void qc.invalidateQueries({ queryKey: ['collecte-sites'] }); },
  });
  const erreurs = (maj.error as { response?: { data?: { erreurs?: Record<string, string> } } } | null)?.response?.data?.erreurs;
  const lecture = !droits.regler;
  return (
    <form className="max-w-md space-y-3" onSubmit={(e) => { e.preventDefault(); if (!(plageChangee && erreurPlage)) maj.mutate(); }}>
      <label className="block text-sm font-medium">Nom affiché<Input value={nom} disabled={lecture} onChange={(e) => setNom(e.target.value)} /></label>
      <label className="block text-sm font-medium">Pause entre deux pages (millisecondes)<Input type="number" value={delai} disabled={lecture} onChange={(e) => setDelai(e.target.value)} /></label>
      <label className="block text-sm font-medium">Plage horaire de lecture (heure de Paris)<Input value={plage} disabled={lecture} invalid={erreurPlage !== null} aria-invalid={erreurPlage !== null} aria-describedby={erreurPlage ? 'erreur-plage' : undefined} placeholder="09:00-19:00" onChange={(e) => setPlage(e.target.value)} /></label>
      {erreurPlage ? <p id="erreur-plage" role="alert" className="text-sm text-rose-700">{erreurPlage}</p> : null}
      <label className="block text-sm font-medium">Fiches au plus par passage<Input type="number" value={plafond} disabled={lecture || !droits.proprietaire} onChange={(e) => setPlafond(e.target.value)} /></label>
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={robots} disabled={lecture || !droits.proprietaire} onChange={(e) => setRobots(e.target.checked)} />Respecter le fichier robots.txt du site</label>
      {droits.charges && !lecture && !droits.proprietaire ? <p className="text-xs text-slate-600">Les champs grisés (fiches par passage, robots.txt) sont réservés au propriétaire de l’espace.</p> : null}
      {erreurs ? <ul role="alert" className="text-sm text-rose-700">{Object.entries(erreurs).map(([c, m]) => <li key={c}>{c} : {m}</li>)}</ul> : maj.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(maj.error) ?? 'Les réglages n’ont pas pu être enregistrés.'}</p> : null}
      {archive.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(archive.error) ?? 'Le site n’a pas pu être archivé.'}</p> : null}
      {maj.isSuccess ? <p role="status" className="text-sm text-emerald-800">Réglages enregistrés.</p> : null}
      <div className="flex gap-2">
        <Button type="submit" disabled={lecture || (plageChangee && erreurPlage !== null)} loading={maj.isPending}>Enregistrer</Button>
        <Button type="button" variant="destructive" disabled={lecture || site.statut === 'archive'} loading={archive.isPending} onClick={() => archive.mutate()}>Archiver le site</Button>
      </div>
      {lecture && droits.motif('scraping.config', droits.regler) ? <p className="text-xs text-slate-600">Lecture seule. {droits.motif('scraping.config', droits.regler)}</p> : null}
    </form>
  );
}

function OngletPassages({ id }: { id: string }) {
  const p = useQuery({ queryKey: ['collecte-passages', id], queryFn: () => listerPassages(id), retry: false });
  if (p.error !== null && p.data === undefined) return <QueryErrorState error={p.error} contexte="les passages" onRetry={() => void p.refetch()} />;
  if (p.isLoading) return <Chargement nom="les passages" />;
  if (!p.data?.length) return <EmptyState title="Aucun passage" description="Les essais et les collectes de ce site apparaîtront ici." />;
  return (
    <ul className="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
      {p.data.map((l) => (
        <li key={l.id} className="flex flex-wrap justify-between gap-2 px-4 py-3 text-sm">
          <span>{l.mode === 'essai' ? 'Essai' : 'Réel'} · {formaterDate(l.debut_le)}</span>
          <span>{l.issue !== null && l.issue in LIBELLE_ISSUE ? etatDuPassage(LIBELLE_ISSUE, l.issue, l.motif_arret) : libelleIssue(l.issue)}</span>
        </li>
      ))}
    </ul>
  );
}
