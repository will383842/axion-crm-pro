/** V1-44 — fiche d’un site : recette (lecture, import), versions, essai, réglages, passages. « Lancer en réel » suit l'interrupteur rendu par le serveur. */
import { useState } from 'react';
import { Link, useParams } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, EmptyState, FicheModifieeAilleurs, Input, Modal, PageHeader, QueryErrorState, Skeleton, StatusPill, Tabs, useAvantDePerdre } from '@/components/ui';
import { demanderAvantDePerdre } from '@/components/ui/useAvantDePerdre';
import { rechercheDeLaListe } from '@/hooks/useEtatListe';
import { messageApiLisible } from '@/lib/api';
import { RESERVE_AU_PROPRIETAIRE } from '@/lib/permissions';
import { estConflitDeVersion } from '@/lib/version';
import {
  archiverSite, changerReglages, desarchiverSite, lireRecette, lireSite, listerVersions, useDroitsSites,
} from './api';
import { ActivationSite } from './ActivationSite';
import { AnalyserSite, useAnalyseSite, type Analyse } from './AnalyserSite';
import { OngletEssai } from './OngletEssai';
import { etatVersion, libelleChemin, libelleReglage } from './motsRecette';
import { RecetteEditeur } from './RecetteEditeur';
import { useImportUnique } from './useImportUnique';
import { ReparationClaude, useReparation } from './ReparationClaude';
import { ConfirmerLancement, PassagesPage, messageRefus, useLancerReel, useMotifFerme } from '../PassagesPage';
import { LIBELLE_ORIGINE, LIBELLE_STATUT, formaterDate, motifPlage, type SiteReglages } from './types';

type Onglet = 'recette' | 'versions' | 'essai' | 'reglages' | 'passages';
const ONGLETS: Array<{ id: Onglet; label: string }> = [
  { id: 'recette', label: 'Recette' }, { id: 'versions', label: 'Versions' }, { id: 'essai', label: 'Essai' },
  { id: 'reglages', label: 'Réglages' }, { id: 'passages', label: 'Passages' },
];

const JOURS = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

const Chargement = ({ nom }: { nom: string }) => <div role="status" aria-label={`Chargement : ${nom}`}><Skeleton className="h-24 w-full" /></div>;

export function SiteDetailPage() {
  const siteId = useParams({ strict: false }).siteId ?? '';
  const [onglet, setOnglet] = useState<Onglet>('recette');
  // Changer d'onglet démonte le précédent : ce qui y est saisi serait perdu.
  const changerOnglet = (cible: Onglet): boolean => {
    if (cible !== onglet && !demanderAvantDePerdre()) return false;
    setOnglet(cible);
    return true;
  };
  // Ici et non dans l'onglet : l'analyse en cours, son bilan ou son erreur survivent au changement d'onglet.
  const analyse = useAnalyseSite(siteId);
  const [versReparation, setVersReparation] = useState(false);
  const [rechargements, setRechargements] = useState(0);
  const site = useQuery({ queryKey: ['collecte-site', siteId], queryFn: () => lireSite(siteId), retry: false });
  const recette = useQuery({ queryKey: ['collecte-recette', siteId], queryFn: () => lireRecette(siteId), retry: false });
  const reparation = useReparation(recette.data?.id);
  const lancer = useLancerReel(siteId);
  const [aConfirmer, setAConfirmer] = useState(false);
  // État inconnu (ancien serveur) : fermé, on n'affirme jamais que la collecte est ouverte.
  const motifReel = useMotifFerme(site.data?.reel_ouvert === true);

  if (site.isLoading) return <Chargement nom="le site" />;
  if (site.error !== null || !site.data) return <QueryErrorState error={site.error} contexte="ce site" onRetry={() => void site.refetch()} />;
  const s = site.data;
  return (
    <div className="space-y-6">
      <PageHeader
        title={s.nom ?? s.domaine}
        subtitle={<>{s.domaine} · <Link to="/collecte/sites" search={rechercheDeLaListe('/collecte/sites')} className="underline">Tous les sites</Link></>}
        badge={<StatusPill tone={s.statut === 'actif' ? 'success' : 'info'}>{LIBELLE_STATUT[s.statut]}</StatusPill>}
        actions={
          <div className="flex flex-col items-end gap-1">
            <Button disabled={motifReel !== null} loading={lancer.isPending} aria-describedby={motifReel === null ? undefined : 'motif-reel'} onClick={() => setAConfirmer(true)}>Lancer en réel</Button>
            <ConfirmerLancement ouvert={aConfirmer} onFermer={() => setAConfirmer(false)} onLancer={() => lancer.mutate(undefined, { onSuccess: () => changerOnglet('passages') })} />
            {motifReel === null ? null : <p id="motif-reel" className="max-w-xs text-right text-sm md:text-xs text-slate-600">{motifReel}</p>}
            {lancer.error !== null ? <p role="alert" className="max-w-xs text-right text-sm text-rose-700">{messageRefus(lancer.error)}</p> : null}
            {lancer.isSuccess ? <p role="status" className="text-sm text-emerald-800">Passage lancé.</p> : null}
          </div>
        }
      />
      {reparation.data?.a_reparer ? (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <span>Recette à réparer : elle ne lit plus ce site comme avant.</span>
          <Button variant="secondary" onClick={() => { if (changerOnglet('recette')) setVersReparation(true); }}>Voir la réparation avec Claude</Button>
        </div>
      ) : null}
      <ActivationSite site={s} />
      <Tabs items={ONGLETS} value={onglet} onChange={changerOnglet} />
      {onglet === 'recette' ? <OngletRecette site={s} versReparation={versReparation} analyse={analyse} /> : null}
      {onglet === 'versions' ? <OngletVersions id={siteId} /> : null}
      {onglet === 'essai' ? <OngletEssai site={s} /> : null}
      {onglet === 'reglages' ? (
        <OngletReglages
          key={rechargements} site={s} enRechargement={site.isFetching}
          onRecharger={() => void site.refetch({ throwOnError: true }).then(() => setRechargements((n) => n + 1), () => undefined)}
        />
      ) : null}
      {onglet === 'passages' ? <PassagesPage siteId={siteId} reelOuvert={s.reel_ouvert === true} /> : null}
    </div>
  );
}

function OngletRecette({ site, versReparation, analyse }: { site: SiteReglages; versReparation: boolean; analyse: Analyse }) {
  const { id, domaine } = site;
  const [edition, setEdition] = useState(false);
  const droits = useDroitsSites();
  const [texte, setTexte] = useState('');
  const [erreurJson, setErreurJson] = useState<string | null>(null);
  const recette = useQuery({ queryKey: ['collecte-recette', id], queryFn: () => lireRecette(id), retry: false });
  const import_ = useImportUnique(id, () => setTexte(''));
  useAvantDePerdre(texte.trim() !== '');
  const erreursImport = (import_.error as { response?: { data?: { erreurs?: Record<string, string> } } } | null)?.response?.data?.erreurs;
  const importer = () => {
    try {
      const def: unknown = JSON.parse(texte);
      if (typeof def !== 'object' || def === null || Array.isArray(def)) throw new Error('objet attendu');
      setErreurJson(null);
      import_.importer(def);
    } catch {
      setErreurJson('Ce texte n’est pas une recette valide : collez la recette complète, telle qu’elle vous a été remise.');
    }
  };
  if (edition) return <RecetteEditeur id={id} domaine={domaine} courante={recette.data?.definition ?? null} peutRegler={droits.regler} onFini={() => setEdition(false)} />;
  return (
    <div className="space-y-4">
      <AnalyserSite site={site} etat={analyse} />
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
        <textarea id="import-recette" readOnly={import_.isPending} className="h-32 w-full rounded-lg border border-slate-300 p-2 font-mono text-base md:text-sm" value={texte} onChange={(e) => setTexte(e.target.value)} />
        {erreurJson ? <p role="alert" className="text-sm text-rose-700">{erreurJson}</p> : null}
        {erreursImport ? <ul role="alert" className="text-sm text-rose-700">{Object.entries(erreursImport).map(([c, m]) => <li key={c}>{libelleChemin(c)} : {m}</li>)}</ul> : import_.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(import_.error) ?? 'L’import a échoué.'}</p> : null}
        {import_.isSuccess ? <p role="status" className="text-sm text-emerald-800">Recette importée : une nouvelle version est créée.</p> : null}
        <Button disabled={texte.trim() === '' || !droits.regler} loading={import_.isPending} onClick={importer}>Importer</Button>
        {droits.motif('scraping.config', droits.regler) ? <p className="text-sm md:text-xs text-slate-600">{droits.motif('scraping.config', droits.regler)}</p> : null}
      </div>
    </div>
  );
}

function OngletVersions({ id }: { id: string }) {
  const v = useQuery({ queryKey: ['collecte-versions', id], queryFn: () => listerVersions(id), retry: false });
  // La même lecture que l'onglet « Recette » : elle dit quelle version la collecte utilise.
  const recette = useQuery({ queryKey: ['collecte-recette', id], queryFn: () => lireRecette(id), retry: false });
  const actuelle = recette.data === null ? null : recette.data?.version;
  if (v.error !== null && v.data === undefined) return <QueryErrorState error={v.error} contexte="les versions de la recette" onRetry={() => void v.refetch()} />;
  if (v.isLoading) return <Chargement nom="les versions" />;
  if (!v.data?.length) return <EmptyState title="Aucune version" description="Les versions apparaissent après le premier import." />;
  return (
    <div role="group" aria-label="Tableau des versions" tabIndex={0} className="overflow-x-auto">
      <table className="min-w-[520px] w-full text-left text-sm">
        <thead><tr><th>Version</th><th>État</th><th>Origine</th><th>Auteur</th><th>Date</th></tr></thead>
        <tbody>
          {v.data.map((l) => (
            <tr key={l.version} className="border-t border-slate-200">
              <td>{l.version}</td><td>{etatVersion(l.version, actuelle)}</td><td>{LIBELLE_ORIGINE[l.origine] ?? l.origine}</td><td>{l.auteur}</td><td>{formaterDate(l.cree_le)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function OngletReglages({ site, onRecharger, enRechargement }: { site: SiteReglages; onRecharger: () => void; enRechargement: boolean }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  // t3 : figée avec les valeurs du formulaire ; une relecture de la fiche ne la rajeunit pas.
  const [version, setVersion] = useState(site.version);
  const [nom, setNom] = useState(site.nom ?? '');
  const [delai, setDelai] = useState(String(site.delai_ms));
  const [plafond, setPlafond] = useState(String(site.plafond_passage));
  const [robots, setRobots] = useState(site.respect_robots);
  const plafondJourAvant = site.plafond_jour === null ? '' : String(site.plafond_jour);
  const [plafondJour, setPlafondJour] = useState(plafondJourAvant);
  const [concurrence, setConcurrence] = useState(String(site.concurrence));
  const [plage, setPlage] = useState(site.plage_horaire);
  const [jours, setJours] = useState(site.jours ?? []);
  const joursChanges = site.jours !== undefined && jours.join() !== site.jours.join();
  const sansJour = joursChanges && jours.length === 0;
  // Une plage déjà enregistrée et refusée depuis est signalée, mais n'empêche pas de changer les autres réglages.
  const erreurPlage = motifPlage(plage.trim());
  const plageChangee = plage.trim() !== site.plage_horaire;
  // Ce qui est enregistré : la question ne se pose que si l'écran s'en écarte.
  const ecran = JSON.stringify([nom, delai, plafond, robots, plage, jours, plafondJour, concurrence]);
  const [enregistre, setEnregistre] = useState(ecran);
  useAvantDePerdre(droits.regler && ecran !== enregistre);
  const maj = useMutation({
    onMutate: () => ecran,
    mutationFn: () => changerReglages(site.id, {
      nom: nom.trim() === '' ? null : nom.trim(),
      delai_ms: Number(delai),
      ...(plageChangee ? { plage_horaire: plage.trim() } : {}),
      ...(joursChanges ? { jours } : {}),
      // Réservés au propriétaire : un admin ne les envoie pas (le serveur répondrait 403).
      ...(droits.proprietaire ? { plafond_passage: Number(plafond), respect_robots: robots } : {}),
      // Envoyés seulement s'ils changent ; vide = pas de plafond réglé.
      ...(droits.proprietaire && plafondJour !== plafondJourAvant ? { plafond_jour: plafondJour === '' ? null : Number(plafondJour) } : {}),
      ...(droits.proprietaire && concurrence !== String(site.concurrence) ? { concurrence: Number(concurrence) } : {}),
    }, version),
    onSuccess: (rendu, _v, envoye) => { setEnregistre(envoye); setVersion(rendu.version); void qc.invalidateQueries({ queryKey: ['collecte-site', site.id] }); void qc.invalidateQueries({ queryKey: ['collecte-sites'] }); },
  });
  const [aConfirmer, setAConfirmer] = useState(false);
  const archive = useMutation({
    mutationFn: (geste: 'archiver' | 'desarchiver') => (geste === 'archiver' ? archiverSite(site.id) : desarchiverSite(site.id)),
    onSettled: () => { setAConfirmer(false); },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['collecte-site', site.id] }); void qc.invalidateQueries({ queryKey: ['collecte-sites'] }); },
  });
  const erreurs = (maj.error as { response?: { data?: { erreurs?: Record<string, string> } } } | null)?.response?.data?.erreurs;
  const lecture = !droits.regler;
  return (
    <>
    <form className="max-w-md space-y-3" onSubmit={(e) => { e.preventDefault(); if (!(plageChangee && erreurPlage) && !sansJour) maj.mutate(); }}>
      <label className="block text-sm font-medium">Nom affiché<Input value={nom} disabled={lecture} onChange={(e) => setNom(e.target.value)} /></label>
      <label className="block text-sm font-medium">Pause entre deux pages (millisecondes)<Input type="number" value={delai} disabled={lecture} onChange={(e) => setDelai(e.target.value)} /></label>
      <label className="block text-sm font-medium">Plage horaire de lecture (heure de Paris)<Input value={plage} disabled={lecture} invalid={erreurPlage !== null} aria-invalid={erreurPlage !== null} aria-describedby={erreurPlage ? 'erreur-plage' : undefined} placeholder="09:00-19:00" onChange={(e) => setPlage(e.target.value)} /></label>
      {erreurPlage ? <p id="erreur-plage" role="alert" className="text-sm text-rose-700">{erreurPlage}</p> : null}
      {site.jours === undefined ? null : (
        <fieldset disabled={lecture} aria-describedby={sansJour ? 'erreur-jours' : undefined}>
          <legend className="text-sm font-medium">Jours de lecture</legend>
          <div className="mt-1 flex flex-wrap gap-x-4 gap-y-2">
            {JOURS.map((nom, i) => (
              <label key={nom} className="flex min-h-6 items-center gap-2 text-sm">
                <input type="checkbox" checked={jours.includes(i + 1)} onChange={(e) => setJours(e.target.checked ? [...jours, i + 1].sort((a, b) => a - b) : jours.filter((j) => j !== i + 1))} />{nom}
              </label>
            ))}
          </div>
          {sansJour ? <p id="erreur-jours" role="alert" className="text-sm text-rose-700">Choisissez au moins un jour.</p> : null}
        </fieldset>
      )}
      <label className="block text-sm font-medium">Fiches au plus par passage<Input type="number" value={plafond} disabled={lecture || !droits.proprietaire} onChange={(e) => setPlafond(e.target.value)} /></label>
      <label className="block text-sm font-medium">Pages au plus par jour (vide : 1 000)<Input type="number" min={1} value={plafondJour} disabled={lecture || !droits.proprietaire} onChange={(e) => setPlafondJour(e.target.value)} /></label>
      <label className="block text-sm font-medium">Pages lues en même temps
        <select value={concurrence} disabled={lecture || !droits.proprietaire} onChange={(e) => setConcurrence(e.target.value)} className="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-base md:text-sm disabled:opacity-60">
          <option value="1">1</option>
          <option value="2">2</option>
        </select>
      </label>
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={robots} disabled={lecture || !droits.proprietaire} onChange={(e) => setRobots(e.target.checked)} />Respecter le fichier robots.txt du site</label>
      {droits.charges && !lecture && !droits.proprietaire ? <p className="text-sm md:text-xs text-slate-600">Les champs grisés (fiches par passage, pages par jour, pages en même temps, robots.txt) sont réservés au propriétaire de l’espace.</p> : null}
      {estConflitDeVersion(maj.error) ? <FicheModifieeAilleurs enCours={enRechargement} onRecharger={onRecharger} /> : erreurs ? <ul role="alert" className="text-sm text-rose-700">{Object.entries(erreurs).map(([c, m]) => <li key={c}>{libelleReglage(c)} : {m}</li>)}</ul> : maj.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(maj.error) ?? 'Les réglages n’ont pas pu être enregistrés.'}</p> : null}
      {archive.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(archive.error) ?? (archive.variables === 'desarchiver' ? 'Le site n’a pas pu être désarchivé.' : 'Le site n’a pas pu être archivé.')}</p> : null}
      {maj.isSuccess ? <p role="status" className="text-sm text-emerald-800">Réglages enregistrés.</p> : null}
      <div className="flex gap-2">
        <Button type="submit" disabled={lecture || (plageChangee && erreurPlage !== null) || sansJour} loading={maj.isPending}>Enregistrer</Button>
        {site.statut === 'archive' ? (
          <Button type="button" variant="secondary" disabled={lecture || !droits.proprietaire} loading={archive.isPending} aria-describedby={droits.proprietaire ? undefined : 'motif-desarchiver'} onClick={() => archive.mutate('desarchiver')}>Désarchiver le site</Button>
        ) : (
          <Button type="button" variant="destructive" disabled={lecture} onClick={() => setAConfirmer(true)}>Archiver le site</Button>
        )}
      </div>
      {site.statut === 'archive' && droits.charges && !lecture && !droits.proprietaire ? <p id="motif-desarchiver" className="text-sm md:text-xs text-slate-600">Désarchiver : {RESERVE_AU_PROPRIETAIRE}</p> : null}
      {lecture && droits.motif('scraping.config', droits.regler) ? <p className="text-sm md:text-xs text-slate-600">Lecture seule. {droits.motif('scraping.config', droits.regler)}</p> : null}
    </form>
    {/* Hors du formulaire : ses boutons n’enregistrent pas les réglages. */}
      <Modal
        open={aConfirmer}
        onClose={() => setAConfirmer(false)}
        title="Archiver ce site ?"
        description="Il ne sera plus lu et quitte la liste. Rien n’est effacé : le propriétaire de l’espace peut le désarchiver ici, avec « Voir aussi les sites archivés »."
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setAConfirmer(false)} disabled={archive.isPending}>Garder le site</Button>
            <Button variant="destructive" loading={archive.isPending} onClick={() => archive.mutate('archiver')}>Archiver</Button>
          </>
        }
      />
    </>
  );
}
