/**
 * V1-43 — « Ajouter un site » : domaine, « Analyser » (site inaccessible → message), ajout (doublon 409 affiché),
 * puis « Essayer sur 5 fiches » et « Créer avec Claude » (avec la dépense du mois).
 */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Input, Modal } from '@/components/ui';
import { messageApiLisible } from '@/lib/api';
import { ajouterSite, analyserDomaine, creerAvecClaude, lancerEssai, lireDepense, useDroitsSites } from './api';
import { formaterMicro, type SiteReglages } from './types';

function messageErreur(e: unknown, defaut: string): string {
  const r = (e as { response?: { status?: number; data?: { erreurs?: Record<string, string> } } }).response;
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

  const depense = useQuery({ queryKey: ['collecte-depense'], queryFn: lireDepense, enabled: open && cree !== null && droits.voirDepense, retry: false });

  const analyse = useMutation({ mutationFn: () => analyserDomaine(domaine.trim().toLowerCase()) });
  const ajout = useMutation({
    mutationFn: () => ajouterSite(domaine.trim().toLowerCase(), nom),
    onSuccess: (site) => { setCree(site); void qc.invalidateQueries({ queryKey: ['collecte-sites'] }); },
  });
  const essai = useMutation({ mutationFn: () => lancerEssai(cree!.id, 5), onSuccess: () => setInfo('Essai demandé sur 5 fiches. Suivez-le dans l’onglet Passages.') });
  const claude = useMutation({ mutationFn: () => creerAvecClaude(cree!.id), onSuccess: (r) => setInfo(`Claude prépare la version ${r.version} de la recette.`) });

  const fermer = () => { setDomaine(''); setNom(''); setCree(null); setInfo(null); analyse.reset(); ajout.reset(); essai.reset(); claude.reset(); onClose(); };
  const vide = domaine.trim() === '';

  return (
    <Modal open={open} onClose={fermer} title="Ajouter un site" description="Donnez le nom du site, sans « http:// » ni chemin. Exemple : exemple.test" size="md">
      {cree === null ? (
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (!vide) ajout.mutate(); }}>
          <label className="block text-sm font-medium text-slate-800">
            Nom de domaine
            <Input value={domaine} onChange={(e) => { setDomaine(e.target.value); analyse.reset(); ajout.reset(); }} placeholder="exemple.test" />
          </label>
          <label className="block text-sm font-medium text-slate-800">
            Nom affiché (facultatif)
            <Input value={nom} onChange={(e) => setNom(e.target.value)} maxLength={200} />
          </label>
          {ajout.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(ajout.error, 'Le site n’a pas pu être ajouté. Réessayez.')}</p> : null}
          {analyse.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(analyse.error, 'L’analyse n’a pas pu se faire. Réessayez.')}</p> : null}
          {analyse.data && !analyse.data.accessible ? (
            <p role="alert" className="text-sm text-amber-800">
              Ce site est inaccessible pour le moment{analyse.data.motif ? ` (${analyse.data.motif})` : ''}. Vérifiez le nom, ou ajoutez-le quand même et réessayez plus tard.
            </p>
          ) : null}
          {analyse.data?.accessible ? <p role="status" className="text-sm text-emerald-800">Site joignable. {analyse.data.resume ?? ''}</p> : null}
          <div className="flex flex-wrap justify-end gap-2">
            <Button type="button" variant="secondary" disabled={vide} loading={analyse.isPending} onClick={() => analyse.mutate()}>Analyser</Button>
            <Button type="submit" disabled={vide || !droits.regler} loading={ajout.isPending}>Ajouter le site</Button>
          </div>
          {droits.charges && !droits.regler ? <p className="text-xs text-slate-600">Il vous manque la permission scraping.config.</p> : null}
        </form>
      ) : (
        <div className="space-y-4">
          <p role="status" className="text-sm text-emerald-800">Le site {cree.domaine} est ajouté. Il reste en brouillon : rien n’est lu pour l’instant.</p>
          <div className="flex flex-wrap gap-2">
            <Button variant="secondary" disabled={!droits.essayer} loading={essai.isPending} onClick={() => essai.mutate()}>Essayer sur 5 fiches</Button>
            <Button variant="secondary" disabled={!droits.regler} loading={claude.isPending} onClick={() => claude.mutate()}>Créer avec Claude</Button>
          </div>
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
            <Button variant="ghost" onClick={fermer}>Fermer</Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
