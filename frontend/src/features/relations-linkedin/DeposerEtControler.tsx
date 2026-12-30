/**
 * Écrans 1 et 2 : déposer le fichier, lire le contrôle à blanc, dire oui. Rien ne part au serveur avant
 * « Contrôler » ; rien n'est ajouté avant le oui, qui porte l'empreinte du fichier et les nombres affichés.
 */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button, Card } from '@/components/ui';
import { messageServeur } from '@/features/contacts/ajout-rapide/types';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { controler, importer, type Bilan, type Controle, type LigneRelation, type Notice } from './api';
import { lireFichierRelations } from './lireRelations';
import { AjoutFerme, NoticeInformation } from './Notice';
import { AJOUT_FERME, AUCUN_EMAIL, nombre, numeros, pluriel } from './textes';

const CRM_CHANGE = 'Le CRM a changé depuis le contrôle : relisez les nombres avant de confirmer.';

const reponse = (e: unknown) => (e as { response?: { status?: number; data?: { error?: string; controle?: Controle } } }).response;

function refus(e: unknown, defaut: string): string {
  if (reponse(e)?.status === 429) return 'Trop de demandes en peu de temps : patientez une minute.';
  return messageServeur(e) ?? defaut;
}

/** La notice incomplète se dit d'abord (avec ce qui manque) ; sinon le réglage encore fermé. */
function Ferme({ ouvert, notice }: { ouvert: boolean; notice: Notice | undefined }) {
  if (!notice?.pret) return <AjoutFerme notice={notice} />;
  return ouvert ? null : <p role="note" className="rounded-lg bg-slate-100 p-3 text-sm font-medium text-slate-900">{AJOUT_FERME}</p>;
}

export function DeposerEtControler({ ouvert, notice, onFini, onQuitter }: { ouvert: boolean; notice: Notice | undefined; onFini: () => void; onQuitter?: () => void }) {
  const client = useQueryClient();
  const [fichier, setFichier] = useState<{ nom: string; lignes: LigneRelation[] } | null>(null);
  const [controle, setControle] = useState<Controle | null>(null);
  const [bilan, setBilan] = useState<Bilan | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const geste = useCleDeGeste();
  const relire = () => void client.invalidateQueries({ queryKey: ['crm', 'relations-linkedin'] });

  const choisir = async (f: File | undefined) => {
    setMessage(null);
    setFichier(null);
    if (f === undefined) return;
    const lu = await lireFichierRelations(f).catch(() => ({ erreur: 'Ce fichier n’a pas pu être lu.' }));
    if ('erreur' in lu) setMessage(lu.erreur);
    else setFichier({ nom: f.name, lignes: lu.lignes });
  };

  const verifier = useMutation({
    mutationFn: controler,
    onSuccess: (c) => {
      setMessage(null);
      setControle(c);
    },
    onError: (e) => setMessage(refus(e, 'Le contrôle n’a pas pu se faire.')),
  });

  const ajouter = useMutation({
    mutationFn: (c: Controle) => {
      const corps = { lignes: fichier!.lignes, empreinte: c.empreinte, comptes: c.comptes };
      return importer(corps, geste.pour(corps));
    },
    onSuccess: (b) => {
      setMessage(null);
      setBilan(b);
      relire();
    },
    onError: (e) => {
      const r = reponse(e);
      if (r?.data?.error === 'comptes_changes' && r.data.controle) {
        setControle(r.data.controle);
        setMessage(CRM_CHANGE);
        return;
      }
      if (r?.data?.error === 'fichier_change') setControle(null);
      setMessage(reponsePerdue(e) ? `${GESTE_PERDU} Confirmez de nouveau : rien ne sera ajouté deux fois.` : refus(e, 'L’ajout n’a pas pu se faire.'));
      relire();
    },
  });

  const alerte = message === null ? null : (
    <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{message}</div>
  );

  if (bilan !== null) {
    return (
      <Card className="flex flex-col gap-3 p-5">
        <h2 className="text-lg font-semibold text-slate-900">C’est fait</h2>
        <p role="status" className="text-sm text-slate-700">
          {pluriel(bilan.ajoutees, 'personne ajoutée', 'personnes ajoutées')} à vos relations. {pluriel(bilan.reliees, 'reliée à une fiche du CRM', 'reliées à des fiches du CRM')}.
        </p>
        <div>
          <Button onClick={onFini}>Voir mes relations</Button>
        </div>
      </Card>
    );
  }

  if (controle !== null && fichier !== null) {
    return (
      <LireLeControle ouvert={ouvert} notice={notice} controle={controle} lignes={fichier.lignes} alerte={alerte} enCours={ajouter.isPending}
        onOui={() => ajouter.mutate(controle)} onAnnuler={() => { setControle(null); setFichier(null); setMessage(null); }} />
    );
  }

  return (
    <Card className="flex flex-col gap-4 p-5">
      <h2 className="text-lg font-semibold text-slate-900">Déposer le fichier</h2>
      <p className="text-sm text-slate-700">
        Choisissez le fichier Connections.csv de votre archive LinkedIn. Rien n’est enregistré à cette étape.
      </p>
      <NoticeInformation notice={notice} />
      <Ferme ouvert={ouvert} notice={notice} />
      <label className="flex flex-col gap-1 text-sm font-medium text-slate-700">
        Fichier des relations
        <input type="file" accept=".csv,.txt,.zip,.xlsx,.xls" disabled={verifier.isPending}
          className="w-full max-w-md text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:text-slate-900"
          onChange={(e) => void choisir(e.target.files?.[0])} />
      </label>
      {fichier !== null ? (
        <p role="status" className="break-words text-sm text-slate-700">
          {pluriel(fichier.lignes.length, 'personne lue', 'personnes lues')} dans le fichier « {fichier.nom} ».
        </p>
      ) : null}
      {alerte}
      <div className="flex flex-wrap gap-2">
        <Button disabled={fichier === null} loading={verifier.isPending} onClick={() => verifier.mutate(fichier!.lignes)}>Contrôler</Button>
        {onQuitter ? <Button variant="secondary" onClick={onQuitter}>Annuler</Button> : null}
      </div>
    </Card>
  );
}

function LireLeControle({ ouvert, notice, controle, lignes, alerte, enCours, onOui, onAnnuler }: {
  ouvert: boolean; notice: Notice | undefined; controle: Controle; lignes: LigneRelation[]; alerte: React.ReactNode; enCours: boolean; onOui: () => void; onAnnuler: () => void;
}) {
  const c = controle.comptes;
  const aAjouter = c.nouvelles + c.a_verifier;
  const repetees = new Set(controle.repetees);
  const oui = aAjouter > 0
    ? (aAjouter > 1 ? `Ajouter ces ${nombre(aAjouter)} personnes` : 'Ajouter cette personne')
    : c.deja_crm > 0 ? (c.deja_crm > 1 ? `Relier ces ${nombre(c.deja_crm)} fiches` : 'Relier cette fiche') : null;

  return (
    <Card className="flex flex-col gap-4 p-5">
      <h2 className="text-lg font-semibold text-slate-900">Ce qui va se passer</h2>
      <p className="text-base font-semibold text-slate-900">
        {pluriel(c.total, 'personne lue', 'personnes lues')} : {nombre(c.deja_crm + c.deja_presse + c.deja_la)} déjà dans le CRM,{' '}
        {pluriel(c.nouvelles, 'nouvelle', 'nouvelles')}, {nombre(c.a_verifier)} à vérifier.
      </p>
      <ul className="flex list-disc flex-col gap-1 pl-5 text-sm text-slate-700">
        {c.deja_crm > 0 ? <li>{pluriel(c.deja_crm, 'personne a déjà sa fiche : elle y sera reliée', 'personnes ont déjà leur fiche : elles y seront reliées')}, sans la modifier.</li> : null}
        {c.a_verifier > 0 ? <li>« À vérifier » : une fiche porte le même nom. Rien n’est fusionné, vous trancherez.</li> : null}
        {c.homonymes > 0 ? <li>{pluriel(c.homonymes, 'porte', 'portent')} le nom d’une fiche qui a un autre profil : comptées comme nouvelles.</li> : null}
        {c.plusieurs_fiches > 0 ? <li>{pluriel(c.plusieurs_fiches, 'profil figure', 'profils figurent')} sur plusieurs fiches : la plus ancienne est retenue.</li> : null}
        {controle.illisibles.length > 0 ? <li>{pluriel(c.illisibles, 'ligne illisible', 'lignes illisibles')}, {c.illisibles > 1 ? 'jamais gardées' : 'jamais gardée'} ({numeros(controle.illisibles)}).</li> : null}
        {controle.refusees.length > 0 ? <li>{pluriel(c.refusees, 'personne refusée', 'personnes refusées')}, {c.refusees > 1 ? 'jamais ajoutées' : 'jamais ajoutée'} ({numeros(controle.refusees)}).</li> : null}
        {controle.dates_illisibles.length > 0 ? <li>{pluriel(controle.dates_illisibles.length, 'date non lue', 'dates non lues')} : {controle.dates_illisibles.length > 1 ? 'personnes ajoutées' : 'personne ajoutée'} sans date ({numeros(controle.dates_illisibles)}).</li> : null}
        {controle.repetees.length > 0 ? (
          <li>
            {pluriel(c.repetees, 'ligne répétée dans le fichier, comptée une seule fois', 'lignes répétées dans le fichier, comptées une seule fois')} ({numeros(controle.repetees)}) :{' '}
            {lignes.filter((l) => repetees.has(l.ligne)).slice(0, 50).map((l) => `${l.prenom} ${l.nom}`.trim()).join(', ')}.
          </li>
        ) : null}
      </ul>
      <p className="rounded-lg bg-slate-100 p-3 text-sm font-medium text-slate-900">{AUCUN_EMAIL}</p>
      <Ferme ouvert={ouvert} notice={notice} />
      {alerte}
      {oui === null ? <p className="text-sm text-slate-700">Rien à ajouter : tout est déjà connu ou écarté.</p> : null}
      <div className="flex flex-wrap gap-2">
        {oui !== null ? <Button disabled={!ouvert || !notice?.pret} loading={enCours} onClick={onOui}>{oui}</Button> : null}
        <Button variant="secondary" disabled={enCours} onClick={onAnnuler}>Annuler</Button>
      </div>
    </Card>
  );
}
