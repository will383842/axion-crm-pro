/** Les deux délais entre deux campagnes différentes : de 0 à 365 jours, dans les deux sens, avec confirmation. Inscrits au journal par le serveur. */
import { useEffect, useId, useState } from 'react';
import { Button, Modal } from '@/components/ui';
import { useEnregistrerDelais } from '@/features/envoi/conformite/composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, CLASSE_CHAMP, Etiquette, messageDErreur } from '@/features/envoi/conformite/composants/commun';

const MAX = 365;

const jours = (n: number): string => n === 0 ? 'aucun délai' : `${n} ${n > 1 ? 'jours' : 'jour'}`;

const permis = (texte: string): boolean => /^\d{1,3}$/.test(texte) && Number(texte) <= MAX;

export function DelaisCampagnes({ entreprise, personne }: { entreprise: number; personne: number }) {
  const id = useId();
  const [texteEntreprise, setEntreprise] = useState(String(entreprise));
  const [textePersonne, setPersonne] = useState(String(personne));
  const [ouverte, setOuverte] = useState(false);
  const [message, setMessage] = useState<{ texte: string; ton: 'ok' | 'erreur' } | null>(null);
  const enregistrer = useEnregistrerDelais();
  useEffect(() => {
    setEntreprise(String(entreprise));
    setPersonne(String(personne));
  }, [entreprise, personne]);

  const justes = permis(texteEntreprise) && permis(textePersonne);
  const change = texteEntreprise !== String(entreprise) || textePersonne !== String(personne);
  const reduit = justes && (Number(texteEntreprise) < entreprise || Number(textePersonne) < personne);
  const champs = [
    { cle: 'entreprise', libelle: 'Même entreprise : au moins … jours entre deux campagnes', valeur: texteEntreprise, changer: setEntreprise },
    { cle: 'personne', libelle: 'Même personne : au moins … jours entre deux campagnes', valeur: textePersonne, changer: setPersonne },
  ];

  async function confirmer() {
    setMessage(null);
    try {
      await enregistrer.mutateAsync({ delai_entreprise_jours: Number(texteEntreprise), delai_personne_jours: Number(textePersonne) });
      setMessage({ texte: 'Délais enregistrés.', ton: 'ok' });
    } catch (e) {
      setMessage({ texte: messageDErreur(e, 'L’enregistrement a échoué. Réessayez.'), ton: 'erreur' });
    }
    setOuverte(false);
  }

  return (
    <Bloc titre="Délai entre deux campagnes">
      <div className="grid gap-4 sm:grid-cols-2">
        {champs.map((c) => (
          <div key={c.cle}>
            <Etiquette htmlFor={`${id}-${c.cle}`}>{c.libelle}</Etiquette>
            <div className="flex items-center gap-2">
              <input
                id={`${id}-${c.cle}`}
                type="number"
                inputMode="numeric"
                min={0}
                max={MAX}
                step={1}
                value={c.valeur}
                onChange={(e) => { c.changer(e.target.value); }}
                className={`${CLASSE_CHAMP} max-w-28`}
              />
              <span className="text-sm text-slate-600">jours</span>
            </div>
          </div>
        ))}
      </div>
      <p className="mt-2 text-sm text-slate-600">De 0 à {MAX} jours. 0 : aucun délai. Une même campagne n’écrit de toute façon jamais deux fois à la même entreprise.</p>
      {justes ? null : <p role="alert" className="mt-2 text-sm text-amber-900">Indiquez pour chaque délai un nombre entier de 0 à {MAX} jours.</p>}
      <div className="mt-3">
        <Button droit="gererEspace" variant="secondary" disabled={!justes || !change} className={CLASSE_BOUTON_MOBILE} onClick={() => { setOuverte(true); }}>
          Enregistrer les délais
        </Button>
        <Annonce message={message?.texte ?? null} ton={message?.ton ?? 'ok'} />
      </div>
      <Modal
        open={ouverte}
        onClose={() => { setOuverte(false); }}
        size="sm"
        title="Changer les délais ?"
        footer={
          <>
            <Button variant="ghost" className={CLASSE_BOUTON_MOBILE} onClick={() => { setOuverte(false); }}>Annuler</Button>
            <Button className={CLASSE_BOUTON_MOBILE} loading={enregistrer.isPending} onClick={() => void confirmer()}>Confirmer</Button>
          </>
        }
      >
        <ul className="space-y-1 text-sm text-slate-900">
          <li>Même entreprise : {jours(entreprise)} → {jours(Number(texteEntreprise))}</li>
          <li>Même personne : {jours(personne)} → {jours(Number(textePersonne))}</li>
        </ul>
        {reduit ? <p className="mt-2 text-sm font-medium text-amber-900">Des entreprises pourront recevoir une autre campagne plus tôt.</p> : null}
        <p className="mt-2 text-sm text-slate-600">Ce changement est inscrit au journal.</p>
      </Modal>
    </Bloc>
  );
}
