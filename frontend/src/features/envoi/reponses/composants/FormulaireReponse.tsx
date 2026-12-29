import { useId, useRef, useState, type FormEvent } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Send } from 'lucide-react';
import { Button, useEcranQuitte } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { messageErreur } from '../../infrastructure/composants/format';
import { garderBrouillon, lireBrouillon, useBrouillonGarde, type Brouillon } from './brouillons';
import { FICHE_RELIEE, GESTE_HORS_LIGNE, PERDU_ENVOI, PREMIER_INCERTAIN, REGLE_REPONSE, REPONSE_CHANGEE, SANS_DROIT, type Reponse } from './libelles';
import { ModaleNouvelleFiche } from './ModaleNouvelleFiche';
import { EnvoiRetenu, HorsLigne, pasParti, useEnvois, useRaccourcis, useRepondre } from './requetes';

const texteEchec = (e: unknown) => (e instanceof HorsLigne ? GESTE_HORS_LIGNE : e instanceof EnvoiRetenu ? e.message : reponsePerdue(e) ? `${GESTE_PERDU} ${PERDU_ENVOI}` : messageErreur(e, 'La réponse n’a pas pu partir. Rien n’est perdu : réessayez dans un instant.'));

/** « Répondre » : même fil, même boîte. Réponses rapides, attribution à un collègue. */
export function FormulaireReponse({ id, reponse, partie = false, onEchec }: { id: string; /** Pour la nommer si son texte reste gardé une fois partie de la liste. */ reponse?: Reponse; /** La réponse a quitté la liste : l'envoi se confirme. */ partie?: boolean; /** L'échec d'un envoi dont la fiche n'est plus à l'écran ; `null` : on recommence. */ onEchec?: (texte: string | null) => void }) {
  const client = useQueryClient();
  const idTexte = useId();
  const idCollegue = useId();
  const idRegle = useId();
  const quittee = useEcranQuitte();
  const sansDroit = useMesPermissions().refuse('gererEspace');
  const envois = useEnvois(id);
  const dernier = envois.at(-1);
  /** Le dernier essai n'est pas parti, mais un essai d'avant, peut-être : ce doute reste dit. */
  const premierIncertain = pasParti(dernier?.erreur) && envois.some((e) => e.statut === 'error' && !pasParti(e.erreur));
  /** Refus du serveur que relier la réponse à la fiche de la personne peut lever. */
  const aRelier = reponse !== undefined && isAxiosError<{ error?: string }>(dernier?.erreur) && dernier.erreur.response?.data.error === 'origine_introuvable';
  const [relier, setRelier] = useState<'ouvert' | 'fait' | 'changee' | null>(null);
  /** Fiche rouverte : le texte déjà écrit, envoyé ou non, y reprend sa place. */
  const [{ corps, raccourciId, collegue }, setSaisie] = useState<Brouillon>(() => lireBrouillon(client, id) ?? { corps: '', raccourciId: undefined, collegue: '' });
  function saisir(change: { corps?: string; raccourciId?: string; collegue?: string }) {
    const saisie = { corps, raccourciId, collegue, ...change };
    setSaisie(saisie);
    garderBrouillon(client, id, { ...saisie, reponse });
  }
  // Parti : le texte gardé a été oublié, le champ se vide. Complété pendant l'envoi, il est encore gardé, et il reste.
  const garde = useBrouillonGarde(id);
  const [gardeVu, setGardeVu] = useState(garde);
  if (garde !== gardeVu) {
    setGardeVu(garde);
    if (!garde) setSaisie({ corps: '', raccourciId: undefined, collegue });
  }
  const [aConfirmer, setAConfirmer] = useState(false);
  /** Les boutons de la confirmation disparaissent avec elle : le clavier repart du formulaire. */
  const formulaire = useRef<HTMLFormElement>(null);
  const fermerConfirmation = () => { setAConfirmer(false); formulaire.current?.focus(); };
  const raccourcis = useRaccourcis();
  const repondre = useRepondre();

  function soumettre(e: FormEvent) {
    e.preventDefault();
    if (partie) setAConfirmer(true);
    else envoyer();
  }
  function envoyer() {
    if (corps.trim() === '') return;
    onEchec?.(null);
    setRelier(null);
    // Texte oublié entre-temps (STOP, autre compte) : plus rien à renvoyer, donc rien à dire.
    repondre({ id, corps: corps.trim(), ...(raccourciId ? { raccourci_id: raccourciId } : {}), attribuer_a: collegue === '' ? null : collegue })
      .catch((e: unknown) => { if (quittee() && lireBrouillon(client, id) !== undefined) onEchec?.(texteEchec(e)); });
  }

  return (
    <>
    <form ref={formulaire} tabIndex={-1} onSubmit={soumettre} className="space-y-3 outline-none" aria-label="Répondre dans le même fil">
      <p className="text-xs text-slate-500">Même fil, même boîte</p>
      <p id={idRegle} className="text-xs text-slate-600">{REGLE_REPONSE}</p>
      <div role="group" aria-label="Réponses rapides" className="flex flex-wrap gap-2">
        {(raccourcis.data?.data ?? []).map((r) => (
          <button
            key={r.id}
            type="button"
            onClick={() => { saisir({ corps: r.corps, raccourciId: r.id }); }}
            className="inline-flex min-h-9 items-center rounded-full bg-white px-3 text-xs font-medium text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 max-md:min-h-11"
          >
            {r.nom}
          </button>
        ))}
      </div>
      <div className="flex flex-col gap-1">
        <label htmlFor={idTexte} className="text-xs font-medium text-slate-600">
          Votre réponse
        </label>
        <textarea
          id={idTexte}
          aria-describedby={idRegle}
          value={corps}
          onChange={(e) => saisir({ corps: e.target.value })}
          rows={4}
          className="w-full rounded-lg bg-white p-3 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-produit"
        />
      </div>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1">
          <label htmlFor={idCollegue} className="text-xs font-medium text-slate-600">
            Attribuer à
          </label>
          <select
            id={idCollegue}
            value={collegue}
            onChange={(e) => saisir({ collegue: e.target.value })}
            className="h-9 rounded-lg bg-white px-3 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 max-md:h-11"
          >
            <option value="">Moi</option>
            {(raccourcis.data?.collegues ?? []).map((c) => (
              <option key={c.id} value={c.nom}>
                {c.nom}
              </option>
            ))}
          </select>
        </div>
        <Button type="submit" variant="secondary" className="max-md:h-11" iconLeft={<Send className="h-4 w-4" aria-hidden />} loading={dernier?.statut === 'pending'} disabled={sansDroit || corps.trim() === ''} title={sansDroit ? SANS_DROIT : undefined}>
          Envoyer la réponse
        </Button>
      </div>
      {aConfirmer && partie ? (
        <div role="alert" className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <p>{envois.some((e) => reponsePerdue(e.erreur)) ? 'Nous ne savons pas si votre premier envoi est parti.' : 'Rien n’est encore parti.'} Cette réponse n’est plus dans la liste : quelqu’un l’a peut-être déjà traitée. Envoyer votre message quand même ?</p>
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" className="max-md:h-11" onClick={fermerConfirmation}>Ne pas envoyer</Button>
            <Button type="button" className="max-md:h-11" onClick={() => { fermerConfirmation(); envoyer(); }}>Envoyer quand même</Button>
          </div>
        </div>
      ) : null}
      {dernier?.statut === 'error' && relier !== 'fait' && relier !== 'changee' ? <p role="alert" className="text-sm text-rose-700">{texteEchec(dernier.erreur)}{premierIncertain ? ` ${PREMIER_INCERTAIN}` : ''}</p> : null}
      {aRelier && relier === 'changee' ? <p role="alert" className="text-sm text-rose-700">{REPONSE_CHANGEE}</p> : null}
      {aRelier && relier !== 'fait' ? <Button type="button" variant="secondary" className="max-md:h-11" onClick={() => setRelier('ouvert')}>Relier à une fiche</Button> : null}
      {relier === 'fait' ? <p role="status" className="text-sm text-slate-700">{FICHE_RELIEE}</p> : null}
    </form>
    {/* Hors du formulaire : valider la fiche n'envoie pas la réponse. */}
    {aRelier && relier === 'ouvert' ? <ModaleNouvelleFiche reponse={reponse} ouverte leverDoute bloquee={false} onFermer={() => setRelier(null)} onPerdue={() => undefined} onCreee={(r) => { setRelier(r.doute_leve === true ? 'fait' : 'changee'); formulaire.current?.focus(); }} /> : null}
    </>
  );
}
