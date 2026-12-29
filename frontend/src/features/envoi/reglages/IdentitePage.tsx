/**
 * Identité de l'expéditeur (DM2-CNF) : l'entité d'envoi (SAS française), le
 * bloc d'information des destinataires (art. 14) et le lien de rendez-vous.
 * Maquette : `maquettes/identite.html`.
 */
import { useEffect, useId, useState } from 'react';
import { ShieldCheck, UserRound } from 'lucide-react';
import { Button, PageHeader } from '@/components/ui';
import { useEnregistrerIdentite, useIdentite, type Identite } from '@/features/envoi/conformite/composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, CLASSE_CHAMP, Etat, Etiquette, messageDErreur } from '@/features/envoi/conformite/composants/commun';
import { NoteProprietaire } from '../composants/NoteProprietaire';
import { OngletsReglages } from './OngletsReglages';
import { LONGUEURS, manquantsIdentite, refusIdentite, texteArt14Propose } from './identite';

function Formulaire({ initiale }: { initiale: Identite }) {
  const id = useId();
  const [brouillon, setBrouillon] = useState(initiale);
  const [message, setMessage] = useState<{ texte: string; ton: 'ok' | 'erreur' } | null>(null);
  const enregistrer = useEnregistrerIdentite();
  useEffect(() => setBrouillon(initiale), [initiale]);

  const manque = manquantsIdentite(initiale);
  const proposition = texteArt14Propose(brouillon.raison_sociale);

  async function valider() {
    setMessage(null);
    const refus = refusIdentite(brouillon);
    if (refus !== null) {
      setMessage({ texte: refus, ton: 'erreur' });
      return;
    }
    try {
      await enregistrer.mutateAsync(brouillon);
      setMessage({ texte: 'Identité enregistrée.', ton: 'ok' });
    } catch (e) {
      setMessage({ texte: messageDErreur(e, 'L’enregistrement a échoué. Réessayez.'), ton: 'erreur' });
    }
  }

  return (
    <div className="grid gap-4 lg:grid-cols-2">
      {manque.length > 0 ? (
        <p role="alert" className="rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900 lg:col-span-2">
          Il manque {manque.join(', ')} : rien ne partira tant que ce n’est pas enregistré.
        </p>
      ) : null}
      <Bloc titre="Qui écrit" icone={<UserRound className="h-5 w-5" />}>
        <div className="space-y-3">
          <div>
            <Etiquette htmlFor={`${id}-ent`}>Entité</Etiquette>
            <input id={`${id}-ent`} value={brouillon.raison_sociale} onChange={(e) => setBrouillon({ ...brouillon, raison_sociale: e.target.value })} className={CLASSE_CHAMP} />
            <p className="mt-1 text-sm text-slate-500">Forme juridique : {brouillon.forme} (société par actions simplifiée, de droit français).</p>
          </div>
          <div>
            <Etiquette htmlFor={`${id}-adr`}>Adresse postale</Etiquette>
            <input id={`${id}-adr`} value={brouillon.adresse_postale} onChange={(e) => setBrouillon({ ...brouillon, adresse_postale: e.target.value })} className={CLASSE_CHAMP} />
          </div>
          <div>
            <Etiquette htmlFor={`${id}-rdv`}>Lien de rendez-vous</Etiquette>
            <input id={`${id}-rdv`} type="url" value={brouillon.lien_rendez_vous ?? ''} onChange={(e) => setBrouillon({ ...brouillon, lien_rendez_vous: e.target.value === '' ? null : e.target.value })} className={CLASSE_CHAMP} />
          </div>
          <div>
            <Etiquette htmlFor={`${id}-sig`}>Signature</Etiquette>
            <input id={`${id}-sig`} value={brouillon.signature} onChange={(e) => setBrouillon({ ...brouillon, signature: e.target.value })} className={CLASSE_CHAMP} />
          </div>
        </div>
      </Bloc>

      <Bloc titre="Bloc d’information (art. 14)" icone={<ShieldCheck className="h-5 w-5" />}>
        <Etiquette htmlFor={`${id}-art14`}>Texte placé sous chaque message (obligatoire)</Etiquette>
        <textarea id={`${id}-art14`} rows={9} maxLength={LONGUEURS.bloc_information} value={brouillon.bloc_information} onChange={(e) => setBrouillon({ ...brouillon, bloc_information: e.target.value })} className={`${CLASSE_CHAMP} h-auto py-2 md:h-auto`} />
        {brouillon.bloc_information.trim() === '' ? (
          <details className="mt-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-700">
            <summary className="cursor-pointer font-semibold text-slate-900">Voir un texte proposé</summary>
            <p className="mt-2 whitespace-pre-line">{proposition}</p>
            <p className="mt-2">Ce n’est qu’une proposition : relisez-la, complétez les passages entre crochets, puis enregistrez.</p>
            <Button variant="secondary" className="mt-2" onClick={() => setBrouillon({ ...brouillon, bloc_information: proposition })}>
              Reprendre ce texte dans le champ
            </Button>
          </details>
        ) : null}
        <ul className="mt-3 list-disc space-y-1 pl-5 text-sm text-slate-700">
          <li>Aucun clic n’est suivi : les liens de vos messages ne sont pas modifiés.</li>
        </ul>
      </Bloc>
      <div className="space-y-2 lg:col-span-2">
        <Button droit="gererEspace" loading={enregistrer.isPending} className={CLASSE_BOUTON_MOBILE} onClick={() => void valider()}>
          Enregistrer
        </Button>
        <Annonce message={message?.texte ?? null} ton={message?.ton ?? 'ok'} />
      </div>
    </div>
  );
}

export function IdentitePage() {
  const requete = useIdentite();
  return (
    <div>
      <PageHeader title="Identité de l’expéditeur" surTitre="Envoi" subtitle="Ce qui figure sous chaque message." />
      <OngletsReglages />
      <NoteProprietaire />
      <Etat requete={requete} contexte="l’identité de l’expéditeur">
        {(d) => <Formulaire initiale={d} />}
      </Etat>
    </div>
  );
}
