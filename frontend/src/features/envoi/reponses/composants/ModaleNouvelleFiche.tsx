import { useId, useState, type FormEvent } from 'react';
import { isAxiosError } from 'axios';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { GESTE_HORS_LIGNE, SANS_DROIT, nomComplet, refusConnu } from './libelles';
import { messageErreur } from '../../infrastructure/composants/format';
import { ChoixEntreprise, type EntrepriseChoisie } from '../../../crm-console/ChoixEntreprise';
import { HorsLigne, useCreerFiche, type FicheReliee, type ReponseResume } from './requetes';

interface Props {
  reponse: ReponseResume;
  ouverte: boolean;
  /** Un rattachement de cette réponse est en route ou fait : pas de fiche en plus. */
  bloquee: boolean;
  /** Après un refus « adresse d'origine introuvable » : relier la réponse lève ce contrôle, donc cela se confirme. */
  leverDoute?: boolean;
  onFermer: () => void;
  onCreee: (r: FicheReliee) => void;
  onPerdue: () => void;
}

const CHAMP = 'h-9 w-full rounded-lg bg-white px-3 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-produit max-md:h-11';

/** Créer une nouvelle personne dans le CRM à partir d'une réponse sans fiche, avec sa provenance. */
export function ModaleNouvelleFiche({ reponse, ouverte, bloquee, leverDoute = false, onFermer, onCreee, onPerdue }: Props) {
  const base = useId();
  const [prenom, setPrenom] = useState(reponse.prenom ?? '');
  const [nom, setNom] = useState(reponse.nom ?? '');
  const [entreprise, setEntreprise] = useState<EntrepriseChoisie | null>(null);
  const organisation = entreprise?.denomination ?? '';
  const [provenance, setProvenance] = useState('Réponse reçue d’une adresse inconnue');
  const [confirme, setConfirme] = useState(false);
  const resteAConfirmer = leverDoute && !confirme;
  /** La fiche déjà choisie reste : le serveur ignore alors l'identité envoyée. */
  const dejaReliee = leverDoute && reponse.destinataire_id !== null;
  const creer = useCreerFiche(reponse.de);
  const retenue = useFermetureRetenue(creer.isPending, onFermer);

  // L'entreprise n'est pas exigée ici : si une fiche porte déjà cette adresse, le serveur s'en passe ; sinon il la demande et le dit.
  const obligatoires = ['prenom', 'nom', 'provenance'];
  const incomplete = !dejaReliee && [prenom, nom, provenance].some((v) => v.trim() === '');

  function soumettre(e: FormEvent) {
    e.preventDefault();
    if (incomplete) return;
    creer.mutate(
      { id: String(reponse.id), prenom: dejaReliee ? nomComplet(reponse) : prenom, nom: dejaReliee ? nomComplet(reponse) : nom, organisation: organisation === '' ? null : organisation, ...(entreprise === null ? {} : { entreprise_id: entreprise.id }), provenance, ...(leverDoute ? { lever_doute: true } : {}) },
      { onSuccess: onCreee, onError: (e) => { if (reponsePerdue(e)) onPerdue(); } },
    );
  }

  const champs: ReadonlyArray<[string, string, string, (v: string) => void]> = [
    ['prenom', 'Prénom', prenom, setPrenom],
    ['nom', 'Nom', nom, setNom],
    ['provenance', 'Provenance', provenance, setProvenance],
  ];

  return (
    <Modal open={ouverte} onClose={retenue.fermer} title={leverDoute ? 'Relier à une fiche et lever un contrôle' : 'Nouvelle fiche dans le CRM'} description={`Adresse : ${reponse.de}`}>
      <form onSubmit={soumettre} className="space-y-3">
        {leverDoute ? (
          <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            Ce geste lève un contrôle. L’adresse à laquelle nous avions écrit est introuvable : si son domaine ou une adresse voisine est à l’écart des envois, nous ne pouvons pas le savoir. Votre confirmation est enregistrée à votre nom.
          </p>
        ) : null}
        {dejaReliee ? <p className="text-sm text-slate-700">Cette réponse est déjà reliée à la fiche de {nomComplet(reponse)} : elle le reste.</p> : null}
        <fieldset disabled={creer.isPending} className="min-w-0 space-y-3">
        {dejaReliee ? null : <p className="text-sm text-slate-600">Les champs marqués * sont obligatoires.</p>}
        {(dejaReliee ? [] : champs).map(([cle, libelle, valeur, changer]) => (
          <div key={cle} className="flex flex-col gap-1">
            <span className="text-xs font-medium text-slate-600">
              <label htmlFor={`${base}-${cle}`}>{libelle}</label>
              {obligatoires.includes(cle) ? <span aria-hidden> *</span> : null}
            </span>
            <input id={`${base}-${cle}`} type="text" required={obligatoires.includes(cle)} value={valeur} onChange={(e) => changer(e.target.value)} className={CHAMP} />
          </div>
        ))}
        {dejaReliee ? null : (
          <div role="group" aria-label="Entreprise de la fiche" aria-describedby={`${base}-aide-organisation`} className="flex flex-col gap-1">
            <ChoixEntreprise libelle="Organisation" valeur={entreprise} onChange={setEntreprise} suggestion={{ nom: reponse.organisation }} disabled={creer.isPending} />
            <p id={`${base}-aide-organisation`} className="text-sm text-slate-600">L’entreprise doit déjà exister au CRM. Nécessaire pour créer une fiche, sauf si une fiche porte déjà cette adresse.</p>
          </div>
        )}
        {leverDoute ? (
          <label className="flex items-start gap-2 text-sm text-slate-700">
            <input type="checkbox" className="mt-0.5 h-4 w-4 rounded border-slate-300" checked={confirme} onChange={(e) => setConfirme(e.target.checked)} />
            <span>Je sais qui est cette personne et je confirme qu’on peut lui répondre.</span>
          </label>
        ) : null}
        </fieldset>
        {creer.isError ? <EchecFiche erreur={creer.error} organisation={organisation} leverDoute={leverDoute} /> : null}
        {bloquee ? <p role="status" className="text-sm text-slate-700">Un rattachement de cette réponse est déjà en route : attendez son résultat.</p> : null}
        {retenue.avis}
        <div className="flex flex-wrap justify-end gap-2 pt-2">
          <Button type="button" variant="secondary" className="max-md:h-11" onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" className="max-md:h-11" loading={creer.isPending} disabled={bloquee || resteAConfirmer || incomplete}>{leverDoute ? 'Relier et lever le contrôle' : 'Créer la fiche'}</Button>
        </div>
      </form>
    </Modal>
  );
}

/** D10 : la vraie raison du refus ; organisation inconnue, le chemin possible (ce geste ne crée pas l'entreprise). */
function EchecFiche({ erreur, organisation, leverDoute }: { erreur: unknown; organisation: string; leverDoute: boolean }) {
  const statut = isAxiosError(erreur) ? erreur.response?.status : undefined;
  const echec = 'La fiche n’a pas pu être créée. Rien n’a été modifié.';
  const texte = erreur instanceof HorsLigne ? GESTE_HORS_LIGNE
    : reponsePerdue(erreur) ? `${GESTE_PERDU} ${leverDoute ? 'Recommencez : le demander deux fois est sans risque.' : 'Si cette réponse est encore « à rattacher », recommencez.'}`
    : statut === 403 ? refusConnu(erreur) ?? SANS_DROIT
    : statut !== undefined && statut >= 500 ? `${echec} Réessayez dans un instant.`
    : messageErreur(erreur, echec);
  if (statut !== 422 || !/organisation/i.test(texte)) return <p role="alert" className="text-sm text-rose-700">{texte}</p>;
  return (
    <div role="alert" className="text-sm text-rose-700">
      <p>{texte}</p>
      <p className="mt-1 text-slate-700">
        <a className="font-medium underline" target="_blank" rel="noreferrer" href={`/companies?search=${encodeURIComponent(organisation)}`}>Chercher dans Entreprises</a>
        {' '}pour reprendre son nom exact. Si elle n’y est pas, laissez la réponse dans « À rattacher » : rien n’est perdu.
      </p>
    </div>
  );
}
