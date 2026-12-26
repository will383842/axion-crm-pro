/**
 * V1-43 — « Ajouter un site » : domaine et ajout (doublon 409 affiché), puis, sur le site créé, « Analyser le site »,
 * « Essayer sur 5 fiches » et « Créer avec Claude » (avec la dépense du mois). L'analyse vise un site EXISTANT
 * (`/sites/{id}/analyse`) : elle n'est donc proposée qu'après l'ajout. Chaque geste suit la raison rendue par le serveur
 * avec la fiche du site : permis, ou grisé avec cette raison écrite à côté.
 */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Input, Modal, useFermetureRetenue } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { messageApiLisible } from '@/lib/api';
import {
  ESSAI_INCONNU, REFUS_INCONNU, ajouterSite, analyserSite, creerAvecClaude, lancerEssai, lireDepense, lireSite, useDroitsSites,
} from './api';
import { bilanAnalyse } from './analyse';
import { motifSimple } from './motsRecette';
import { formaterMicro, type SiteReglages } from './types';

function messageErreur(e: unknown, defaut: string): string {
  const r = (e as { response?: { status?: number; data?: { motif?: string; erreurs?: Record<string, string> } } }).response;
  if (typeof r?.data?.motif === 'string') return `${messageApiLisible(e)?.replace(/\.$/, '') ?? 'Demande refusée'} : ${motifSimple(r.data.motif)}.`;
  if (r?.status === 409) return 'Ce site existe déjà dans votre espace.';
  if (r?.status === 403) return 'Vous n’avez pas le droit de faire cela.';
  const champ = r?.data?.erreurs ? Object.values(r.data.erreurs)[0] : undefined;
  return champ ?? messageApiLisible(e) ?? defaut;
}

export function AjouterSiteModal({ open, onClose }: { open: boolean; onClose: () => void }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  const [domaine, setDomaine] = useState('');
  const [nom, setNom] = useState('');
  const [cree, setCree] = useState<SiteReglages | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [urlExemple, setUrlExemple] = useState('');

  const depense = useQuery({ queryKey: ['collecte-depense'], queryFn: lireDepense, enabled: open && cree !== null && droits.voirDepense, retry: false });

  const gestes = useUneFois();
  const analyse = useMutation({ mutationFn: () => analyserSite(cree!.id), onSuccess: (r) => setInfo(bilanAnalyse(r)), onSettled: () => gestes.liberer('analyse') });
  const ajout = useMutation({
    mutationFn: () => ajouterSite(domaine.trim().toLowerCase(), nom),
    onSuccess: (site) => { setCree(site); void qc.invalidateQueries({ queryKey: ['collecte-sites'] }); },
  });
  const essai = useMutation({ mutationFn: () => lancerEssai(cree!.id, 5), onSuccess: () => setInfo('Essai demandé sur 5 fiches. Suivez-le dans l’onglet Passages.') });
  const claude = useMutation({ mutationFn: () => creerAvecClaude(cree!.id, urlExemple.trim()), onSettled: () => gestes.liberer('claude'), onSuccess: (r) => {
    setInfo(`Claude a écrit la version ${r.version} de la recette. Son essai est lancé.`);
    // Une recette existe maintenant : l'essai peut devenir permis. Relecture manquée : la fiche du site le dira.
    void lireSite(cree!.id).then(setCree, () => undefined);
  } });

  const fermer = () => { setDomaine(''); setNom(''); setCree(null); setInfo(null); setUrlExemple(''); analyse.reset(); ajout.reset(); essai.reset(); claude.reset(); onClose(); };
  const retenue = useFermetureRetenue(ajout.isPending || analyse.isPending || essai.isPending || claude.isPending, fermer, ajout.isPaused || analyse.isPaused || essai.isPaused || claude.isPaused);
  const vide = domaine.trim() === '';
  /** Les droits d'abord, puis la raison du serveur ; une raison absente (serveur plus ancien) ferme le geste. */
  const raison = (permission: string, permis: boolean, refus: string | null | undefined, debut: string) =>
    droits.motif(permission, permis) ?? (refus === undefined ? REFUS_INCONNU : refus === null ? null : `${debut} : ${motifSimple(refus)}.`);
  const refusAnalyse = raison('scraping.run', droits.essayer, cree?.analyse_refus, 'Analyse impossible');
  const refusClaude = raison('scraping.assist', droits.assister, cree?.claude_refus, '« Créer avec Claude » est fermé')
    ?? (urlExemple.trim() === '' ? 'Pour « Créer avec Claude », donnez l’adresse d’une page d’exemple du site.' : null);
  const bloqueAnalyse = !droits.essayer || refusAnalyse !== null;
  const bloqueClaude = !droits.assister || refusClaude !== null;
  const refusEssai = cree?.essai_refus === undefined ? ESSAI_INCONNU : cree.essai_refus === null ? null : `Essai impossible : ${cree.essai_refus}.`;
  const bloqueEssai = !droits.essayer || refusEssai !== null;

  return (
    <Modal open={open} onClose={retenue.fermer} title="Ajouter un site" description="Donnez le nom du site, sans « http:// » ni chemin. Exemple : exemple.test" size="md">
      {cree === null ? (
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (!vide) ajout.mutate(); }}>
          <fieldset disabled={ajout.isPending} className="min-w-0 space-y-4">
          <label className="block text-sm font-medium text-slate-800">
            Nom de domaine
            <Input value={domaine} onChange={(e) => { setDomaine(e.target.value); ajout.reset(); }} placeholder="exemple.test" />
          </label>
          <label className="block text-sm font-medium text-slate-800">
            Nom affiché (facultatif)
            <Input value={nom} onChange={(e) => setNom(e.target.value)} maxLength={200} />
          </label>
          </fieldset>
          {ajout.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(ajout.error, 'Le site n’a pas pu être ajouté. Réessayez.')}</p> : null}
          <div className="flex flex-wrap justify-end gap-2">
            <Button type="submit" disabled={vide || !droits.regler} loading={ajout.isPending}>Ajouter le site</Button>
          </div>
          {droits.motif('scraping.config', droits.regler) ? <p className="text-xs text-slate-600">{droits.motif('scraping.config', droits.regler)}</p> : null}
        </form>
      ) : (
        <div className="space-y-4">
          <p role="status" className="text-sm text-emerald-800">Le site {cree.domaine} est ajouté. Il reste en brouillon : rien n’est lu pour l’instant.</p>
          <label className="block text-sm font-medium text-slate-800">
            Adresse d’une page d’exemple du site (pour « Créer avec Claude »)
            <Input value={urlExemple} readOnly={claude.isPending} onChange={(e) => setUrlExemple(e.target.value)} placeholder="https://exemple.test/fiche" />
          </label>
          <div className="flex flex-wrap gap-2">
            <Button variant="secondary" disabled={bloqueAnalyse} aria-describedby={refusAnalyse ? 'motif-analyse' : undefined} loading={analyse.isPending} onClick={() => gestes.lancer(() => analyse.mutate(), 'analyse')}>Analyser le site</Button>
            <Button variant="secondary" disabled={bloqueEssai} aria-describedby={refusEssai ? 'motif-essai-modal' : undefined} loading={essai.isPending} onClick={() => essai.mutate()}>Essayer sur 5 fiches</Button>
            <Button variant="secondary" disabled={bloqueClaude} aria-describedby={refusClaude ? 'motif-claude' : undefined} loading={claude.isPending} onClick={() => gestes.lancer(() => claude.mutate(), 'claude')}>Créer avec Claude</Button>
          </div>
          {refusAnalyse ? <p id="motif-analyse" className="text-xs text-slate-600">{refusAnalyse}</p> : null}
          {refusEssai ? <p id="motif-essai-modal" className="text-xs text-slate-600">{refusEssai}</p> : null}
          {refusClaude ? <p id="motif-claude" className="text-xs text-slate-600">{refusClaude}</p> : null}
          {analyse.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(analyse.error, 'L’analyse n’a pas pu se faire. Réessayez.')}</p> : null}
          {droits.voirDepense ? (
            <p className="text-sm text-slate-700">
              Dépense Claude ce mois-ci : {depense.data ? formaterMicro(depense.data.total_micro) : depense.isError ? 'indisponible pour le moment' : 'chargement…'}
            </p>
          ) : null}
          {info ? <p role="status" className="text-sm text-slate-800">{info}</p> : null}
          {essai.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(essai.error, 'L’essai n’a pas pu être lancé.')}</p> : null}
          {claude.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(claude.error, 'Claude n’a pas pu préparer la recette.')}</p> : null}
          <div className="flex justify-end gap-2">
            <Link to="/collecte/sites/$siteId" params={{ siteId: cree.id }} onClick={fermer} className="text-sm font-medium text-sky-700 underline">Ouvrir la fiche du site</Link>
            <Button variant="ghost" onClick={retenue.fermer}>Fermer</Button>
          </div>
        </div>
      )}
      {retenue.avis}
    </Modal>
  );
}
