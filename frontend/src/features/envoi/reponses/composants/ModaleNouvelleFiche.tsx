import { useId, useState, type FormEvent } from 'react';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { GESTE_HORS_LIGNE } from './libelles';
import { HorsLigne, useCreerFiche, type ReponseApresGeste, type ReponseResume } from './requetes';

interface Props {
  reponse: ReponseResume;
  ouverte: boolean;
  /** Un rattachement de cette réponse est en route ou fait : pas de fiche en plus. */
  bloquee: boolean;
  onFermer: () => void;
  onCreee: (r: ReponseApresGeste) => void;
  onPerdue: () => void;
}

const CHAMP = 'h-9 w-full rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-produit max-md:h-11';

/** Créer une nouvelle personne dans le CRM à partir d'une réponse sans fiche, avec sa provenance. */
export function ModaleNouvelleFiche({ reponse, ouverte, bloquee, onFermer, onCreee, onPerdue }: Props) {
  const base = useId();
  const [prenom, setPrenom] = useState(reponse.prenom ?? '');
  const [nom, setNom] = useState(reponse.nom ?? '');
  const [organisation, setOrganisation] = useState(reponse.organisation ?? '');
  const [provenance, setProvenance] = useState('Réponse reçue d’une adresse inconnue');
  const creer = useCreerFiche(reponse.de);
  const retenue = useFermetureRetenue(creer.isPending, onFermer);

  function soumettre(e: FormEvent) {
    e.preventDefault();
    creer.mutate(
      { id: String(reponse.id), prenom, nom, organisation: organisation === '' ? null : organisation, provenance },
      { onSuccess: onCreee, onError: (e) => { if (reponsePerdue(e)) onPerdue(); } },
    );
  }

  const champs: ReadonlyArray<[string, string, string, (v: string) => void]> = [
    ['prenom', 'Prénom', prenom, setPrenom],
    ['nom', 'Nom', nom, setNom],
    ['organisation', 'Organisation', organisation, setOrganisation],
    ['provenance', 'Provenance', provenance, setProvenance],
  ];

  return (
    <Modal open={ouverte} onClose={retenue.fermer} title="Nouvelle fiche dans le CRM" description={`Adresse : ${reponse.de}`}>
      <form onSubmit={soumettre} className="space-y-3">
        <fieldset disabled={creer.isPending} className="min-w-0 space-y-3">
        {champs.map(([cle, libelle, valeur, changer]) => (
          <div key={cle} className="flex flex-col gap-1">
            <label htmlFor={`${base}-${cle}`} className="text-xs font-medium text-slate-600">{libelle}</label>
            <input id={`${base}-${cle}`} type="text" value={valeur} onChange={(e) => changer(e.target.value)} className={CHAMP} />
          </div>
        ))}
        </fieldset>
        {creer.isError ? <p role="alert" className="text-sm text-rose-700">{creer.error instanceof HorsLigne ? GESTE_HORS_LIGNE : reponsePerdue(creer.error) ? `${GESTE_PERDU} Si cette réponse est encore « à rattacher », recommencez.` : 'La fiche n’a pas pu être créée. Vérifiez les champs, puis réessayez.'}</p> : null}
        {bloquee ? <p role="status" className="text-sm text-slate-700">Un rattachement de cette réponse est déjà en route : attendez son résultat.</p> : null}
        {retenue.avis}
        <div className="flex flex-wrap justify-end gap-2 pt-2">
          <Button type="button" variant="secondary" className="max-md:h-11" onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" className="max-md:h-11" loading={creer.isPending} disabled={bloquee}>Créer la fiche</Button>
        </div>
      </form>
    </Modal>
  );
}
