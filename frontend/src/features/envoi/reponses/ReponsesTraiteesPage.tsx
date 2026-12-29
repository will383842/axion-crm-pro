/** DM2-REP — les réponses déjà traitées : classement, date, lien. Rien n'est supprimé. */
import { useId, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Archive } from 'lucide-react';
import { Button, EmptyState, Modal, PageHeader, QueryErrorState, Skeleton, useConfirmeParRelecture, useEcranQuitte, useFermetureRetenue } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { messageErreur } from '@/features/envoi/infrastructure/composants/format';
import { NOM_DU_PRODUIT, useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { useFiltreAdresse } from '../composants/useFiltreAdresse';
import { OngletsReponses } from './OngletsReponses';
import { Initiales, PastilleClassement } from './composants/PastilleClassement';
import { MessagesEchec, useMessagesEffaces } from './composants/MessagesEchec';
import { ModaleStop } from './composants/ModaleStop';
import { oublierStop, useStopsNonEnregistres } from './composants/stops';
import { PagePrecedente, PagesReponses } from './composants/PagesReponses';
import { useMesPermissions } from '@/lib/permissions';
import { SANS_DROIT, STOP_SANS_DROIT, CLASSEMENTS, CLASSEMENTS_AVEC_TACHE, CLASSEMENT_HORS_LIGNE, EXTENSION, EXTENSION_A_REDEMANDER, REPONSE_PARTIE, STOP_A_REDEMANDER, etatEntreprise, formaterDate, initiales, nomComplet, type Classement, type Reponse } from './composants/libelles';
import { classementHorsLigne, useAnnuler, useClasser, useListeReponses, useNotifierNomme } from './composants/requetes';

const FILTRES = Object.keys(CLASSEMENTS).filter((c) => c !== 'a_rattacher') as Classement[];
const PHRASE_STOP = 'Opposition définitive : elle ne s’annule pas depuis cet écran.';

type Geste = { type: 'corriger' | 'annuler' | 'stop' | 'etendre'; reponse: Reponse };

export function ReponsesTraiteesPage() {
  const produit = useProduitCourant();
  const idRecherche = useId();
  const idFiltre = useId();
  const [q, setQ] = useState('');
  const [classement, setClassement] = useFiltreAdresse<string>('classe', ['', ...Object.keys(CLASSEMENTS)], '');
  const [geste, setGeste] = useState<Geste | null>(null);
  const { liste, haut, pagination } = useListeReponses('traitees', q, classement, null, geste?.type === 'stop' || geste?.type === 'etendre');
  const reponses = liste.data?.data ?? [];
  const client = useQueryClient();
  const stops = useStopsNonEnregistres();
  const effaces = useMessagesEffaces();
  const classer = useClasser();
  const annuler = useAnnuler();
  const [refus, setRefus] = useState<string | null>(null);
  const [extension, setExtension] = useState<keyof typeof EXTENSION | null>(null);
  const [stopPerdu, setStopPerdu] = useState(false);

  const sansDroit = useMesPermissions().refuse('gererEspace');
  function fermer() {
    setGeste(null);
    setStopPerdu(false);
  }
  const retenue = useFermetureRetenue(classer.isPending || annuler.isPending, fermer, annuler.isPaused || classer.isPaused);
  const quittee = useEcranQuitte();
  const notifier = useNotifierNomme();
  const enEchec = (e: unknown, r: Reponse) => {
    const texte = reponsePerdue(e) ? `${GESTE_PERDU} Regardez le classement affiché dans la liste ; s’il n’a pas changé, recommencez.` : `${messageErreur(e)} Rien n’a été modifié.`;
    if (quittee()) { notifier('error', `Classement de ${nomComplet(r)} : ${texte}`); return; }
    setRefus(texte);
    fermer();
  };
  // Extension à la réponse perdue : la ligne relue dit si l'entreprise est maintenant exclue pour de bon.
  const relue = geste?.type === 'etendre' ? reponses.find((r) => r.id === geste.reponse.id) : undefined;
  useConfirmeParRelecture(classer, relue?.extension_stop?.etat === 'enregistree', () => { setExtension('enregistree'); fermer(); });
  /** Hors ligne, ou réponse partie de la liste relue : rien n'est parti et rien ne partira seul, dit dans la page, fenêtre fermée. Jamais pour un STOP. */
  function refuse(r: Reponse, classement: Classement): boolean {
    const partie = classement !== 'stop' && liste.data !== undefined && !reponses.some((x) => x.id === r.id);
    const raison = classementHorsLigne(classement) ? CLASSEMENT_HORS_LIGNE : partie ? REPONSE_PARTIE : null;
    if (raison !== null) { setRefus(raison); fermer(); }
    return raison !== null;
  }
  function corriger(r: Reponse, classement: Classement, toutesOrganisation = false, dejaStop = false) {
    setRefus(null);
    setExtension(null);
    setStopPerdu(false);
    if (refuse(r, classement)) return;
    // Des promesses : les rappels de `mutate(...)` se taisent dès que la page est quittée.
    classer.mutateAsync(
      { id: String(r.id), classement, ...(CLASSEMENTS_AVEC_TACHE.includes(classement) ? { creer_tache: true } : {}), ...(toutesOrganisation ? { toute_organisation: true } : {}), ...(dejaStop ? { dejaStop } : {}), reponse: r },
    ).then(
      (rendu) => { setExtension(rendu.resume_crm?.extension_organisation ?? null); fermer(); },
      (e: unknown) => {
        // Page quittée : un STOP est déjà dit par `useClasser`.
        if (classement === 'stop' && quittee()) return;
        // STOP perdu : la fenêtre reste, c'est de là qu'on le redemande.
        if (classement === 'stop' && reponsePerdue(e)) setStopPerdu(true);
        // Un STOP refusé est gardé, et dit en nommant la personne (`stops.ts`).
        else if (classement === 'stop' && !dejaStop) fermer();
        else enEchec(e, r);
      },
    );
  }
  function annulerClassement(r: Reponse) {
    setRefus(null);
    if (refuse(r, r.classement)) return;
    annuler.mutateAsync({ id: String(r.id) }).then(fermer, (e: unknown) => { enEchec(e, r); });
  }
  // Fenêtre de ce STOP encore ouverte : elle le dit déjà.
  const messages = [...effaces, ...stops.filter((s) => (geste?.type !== 'stop' && geste?.type !== 'etendre') || geste.reponse.id !== s.reponse.id)
    .map((s) => ({ cle: String(s.reponse.id), texte: `${nomComplet(s.reponse)} : ${s.texte}`, masquer: () => { oublierStop(client, String(s.reponse.id)); } }))];
  const aTraiter = liste.data?.par_file.a_traiter;

  return (
    <div ref={haut} tabIndex={-1} className="outline-none">
      <PageHeader title="Réponses traitées" surTitre={NOM_DU_PRODUIT[produit]} subtitle="Les réponses déjà classées. Les données sont toujours conservées." />
      <OngletsReponses />
      {aTraiter !== undefined ? (
        <p role="status" aria-label="Réponses à traiter" className="mt-3 text-sm text-slate-600">
          À traiter : <span className="font-semibold text-slate-900">{aTraiter}</span>
        </p>
      ) : null}
      {refus ? (
        <p role="alert" className="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{refus}</p>
      ) : null}
      {sansDroit ? <p className="mt-3 text-sm text-slate-700">{SANS_DROIT} {STOP_SANS_DROIT}</p> : null}
      <MessagesEchec messages={messages} apresMasquer={() => haut.current?.focus()} />
      {extension !== null ? (
        <p role="status" className={`mt-3 rounded-lg border p-3 text-sm ${extension === 'enregistree' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-red-200 bg-red-50 text-red-800'}`}>{EXTENSION[extension]}</p>
      ) : null}
      <div className="mt-4 flex flex-wrap items-end gap-3">
        <div className="flex min-w-0 flex-1 flex-col gap-1 sm:max-w-xs">
          <label htmlFor={idRecherche} className="text-xs font-medium text-slate-600">Rechercher une adresse e-mail exacte</label>
          <input id={idRecherche} type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="prenom.nom@exemple.fr" className="h-9 w-full rounded-lg bg-white px-3 text-base md:text-sm ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-produit max-md:h-11" />
        </div>
        <div className="flex flex-col gap-1">
          <label htmlFor={idFiltre} className="text-xs font-medium text-slate-600">Classement</label>
          <select id={idFiltre} value={classement} onChange={(e) => setClassement(e.target.value)} className="h-9 rounded-lg bg-white px-3 text-base md:text-sm ring-1 ring-slate-200 max-md:h-11">
            <option value="">Tous</option>
            {FILTRES.map((c) => <option key={c} value={c}>{CLASSEMENTS[c].libelle}</option>)}
          </select>
        </div>
      </div>
      <div className="mt-4">
        {liste.isPending ? (
          <div role="status" aria-label="Chargement en cours" className="space-y-2"><Skeleton className="h-16 w-full" /><Skeleton className="h-16 w-full" /><Skeleton className="h-16 w-full" /></div>
        ) : liste.isError ? (
          <QueryErrorState error={liste.error} contexte="les réponses traitées" onRetry={() => void liste.refetch()} />
        ) : reponses.length === 0 ? (
          <EmptyState icon={<Archive />} title="Aucune réponse traitée" description={q.trim() === '' ? 'Les réponses classées apparaîtront ici.' : 'La recherche trouve seulement l’adresse e-mail exacte, écrite en entier.'} />
        ) : (
          <ul aria-label="Réponses traitées" className="space-y-2">
            {reponses.map((r) => (
              <li key={String(r.id)} aria-label={`Réponse de ${nomComplet(r)}`} className="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-3">
                <Initiales texte={initiales(r)} />
                <div className="min-w-0 flex-1">
                  <p className="flex flex-wrap items-center justify-between gap-x-2">
                    <span className="truncate text-sm font-semibold text-slate-900">{nomComplet(r)}</span>
                    <PastilleClassement classement={r.classement} />
                  </p>
                  <p className="truncate text-xs text-slate-500">{[r.organisation, r.de].filter(Boolean).join(' · ')}</p>
                  <p className="truncate text-xs text-slate-500">« {r.extrait} » · {formaterDate(r.recue_le)}</p>
                </div>
                {r.classement === 'stop' ? (
                  <div className="flex basis-full flex-col items-start gap-2 text-xs text-slate-600 sm:max-w-xs sm:basis-auto">
                    <p className="font-medium">{PHRASE_STOP}</p>
                    <p>{etatEntreprise(r.extension_stop ?? { etat: 'inconnu', exclue: null })}</p>
                    {r.extension_stop?.etat === 'possible' ? (
                      <Button variant="secondary" disabled={sansDroit} className="max-md:h-11" aria-label={`Étendre à toute l’organisation le STOP de ${nomComplet(r)}`} onClick={() => setGeste({ type: 'etendre', reponse: r })}>Étendre à toute l’organisation</Button>
                    ) : null}
                  </div>
                ) : (
                  <div className="flex gap-2">
                    <Button variant="secondary" disabled={sansDroit} className="max-md:h-11" aria-label={`Corriger le classement de ${nomComplet(r)}`} onClick={() => setGeste({ type: 'corriger', reponse: r })}>Corriger</Button>
                    <Button variant="secondary" disabled={sansDroit} className="max-md:h-11" aria-label={`Annuler le classement de ${nomComplet(r)}`} onClick={() => setGeste({ type: 'annuler', reponse: r })}>Annuler</Button>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
        {liste.isError ? <PagePrecedente {...pagination} /> : <PagesReponses {...pagination} />}
      </div>
      {geste?.type === 'corriger' ? (
        <Modal
          open
          onClose={retenue.fermer}
          title={`Corriger le classement de ${nomComplet(geste.reponse)}`}
          description="Choisissez le bon classement. Les arrêts et les tâches déjà créés sont conservés."
          footer={<Button variant="secondary" className="max-md:h-11" onClick={retenue.fermer}>Fermer</Button>}
        >
          <ul aria-label="Classements possibles" className="flex flex-wrap gap-2">
            {FILTRES.filter((c) => c !== geste.reponse.classement).map((c) => (
              <li key={c}>
                <Button
                  variant="secondary"
                  className="max-md:h-11"
                  loading={classer.isPending}
                  onClick={() => (c === 'stop' ? setGeste({ type: 'stop', reponse: geste.reponse }) : corriger(geste.reponse, c))}
                >
                  {CLASSEMENTS[c].libelle}
                </Button>
              </li>
            ))}
          </ul>
          {retenue.avis}
        </Modal>
      ) : null}
      {geste?.type === 'stop' || geste?.type === 'etendre' ? (
        <ModaleStop key={geste.type} reponse={geste.reponse} deja={geste.type === 'etendre'} ouverte enCours={classer.isPending} horsLigne={classer.isPaused} erreur={stopPerdu ? `${GESTE_PERDU} ${geste.type === 'etendre' ? EXTENSION_A_REDEMANDER : STOP_A_REDEMANDER}` : null} onAnnuler={fermer} onConfirmer={(toute) => corriger(geste.reponse, 'stop', toute, geste.type === 'etendre')} />
      ) : null}
      {geste?.type === 'annuler' ? (
        <Modal
          open
          onClose={retenue.fermer}
          title={`Annuler le classement de ${nomComplet(geste.reponse)} ?`}
          description="Le classement est annulé ; les arrêts et les tâches déjà créés sont conservés."
          footer={
            <>
              <Button variant="secondary" className="max-md:h-11" onClick={retenue.fermer}>Garder le classement</Button>
              <Button className="max-md:h-11" loading={annuler.isPending} onClick={() => annulerClassement(geste.reponse)}>Annuler le classement</Button>
            </>
          }
        >
          {retenue.avis}
        </Modal>
      ) : null}
    </div>
  );
}
