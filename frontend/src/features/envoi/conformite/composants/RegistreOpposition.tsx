/** Registre des oppositions : liste, recherche, inscription. JAMAIS de retrait. */
import { useId, useState } from 'react';
import { Plus } from 'lucide-react';
import { Button, Modal, SearchInput } from '@/components/ui';
import { useApercuNumero, useInscrireOpposition, useRegistre, type ApercuNumero, type Opposition } from './api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, CLASSE_CHAMP, Etat, Etiquette, messageDErreur } from './commun';
import { LIBELLE_PORTEE, LIBELLE_SOURCE, dateCourte } from './format';

const CHAMP_VALEUR: Record<Opposition['portee'], string> = {
  adresse: 'Adresse ou domaine à inscrire',
  domaine: 'Adresse ou domaine à inscrire',
  organisation: 'Adresse ou domaine à inscrire',
  telephone: 'Numéro à inscrire',
};

/** Dit AVANT d'enregistrer un numéro que plusieurs personnes ou une entreprise portent. Aucun nom. */
export function phraseNumeroPartage({ fiches, entreprise }: ApercuNumero): string {
  if (fiches === 1) return `1 fiche${entreprise ? ' d’entreprise' : ''} porte ce numéro. Il sera fermé aux appels et aux SMS, sans marquer la fiche comme opposée.`;
  return `${fiches} fiches portent ce numéro${entreprise ? ', dont une entreprise' : ''}. Il sera fermé aux appels et aux SMS, sans marquer ces personnes comme opposées.`;
}

/** Le serveur a compris la demande et la refuse (numéro illisible) : à corriger. Toute autre panne n'empêche pas d'inscrire. */
const estARefaire = (e: unknown) => (e as { response?: { status?: number } } | null)?.response?.status === 422;

export function BoutonInscrire() {
  const [ouvert, setOuvert] = useState(false);
  return (
    <>
      <Button variant="secondary" iconLeft={<Plus className="h-4 w-4" aria-hidden />} className={CLASSE_BOUTON_MOBILE} onClick={() => setOuvert(true)}>
        Ajouter au registre
      </Button>
      <FormulaireInscription ouvert={ouvert} onClose={() => setOuvert(false)} />
    </>
  );
}

function FormulaireInscription({ ouvert, onClose }: { ouvert: boolean; onClose: () => void }) {
  const idValeur = useId();
  const idPortee = useId();
  const idMotif = useId();
  const inscrire = useInscrireOpposition();
  const apercu = useApercuNumero();
  const [valeur, setValeur] = useState('');
  const [portee, setPortee] = useState<Opposition['portee']>('adresse');
  const [motif, setMotif] = useState('');
  const [erreur, setErreur] = useState<string | null>(null);
  /** Posé : l'opérateur est prévenu, le prochain clic inscrit. Toute correction de la saisie l'efface. */
  const [avis, setAvis] = useState<string | null>(null);

  function fermer() {
    setAvis(null);
    setErreur(null);
    onClose();
  }

  /** Rend vrai s'il faut d'abord prévenir. Une vérification en panne prévient aussi, elle ne bloque jamais. */
  async function prevenir(): Promise<boolean> {
    if (portee !== 'telephone' || avis !== null) return false;
    try {
      const r = await apercu.mutateAsync(valeur);
      if (!r.partage) return false;
      setAvis(phraseNumeroPartage(r));
    } catch (e) {
      if (estARefaire(e)) throw e;
      setAvis('Impossible de vérifier qui porte ce numéro. Vous pouvez l’inscrire quand même.');
    }
    return true;
  }

  async function valider() {
    setErreur(null);
    try {
      if (await prevenir()) return;
      await inscrire.mutateAsync({ portee, valeur, motif: motif.trim() || 'Demande RGPD' });
      setValeur('');
      setMotif('');
      fermer();
    } catch (e) {
      setErreur(messageDErreur(e, 'L’inscription a échoué. Réessayez.'));
    }
  }

  return (
    <Modal
      open={ouvert}
      onClose={fermer}
      title={portee === 'telephone' ? 'Ajouter au registre « ne plus appeler »' : 'Ajouter au registre « ne plus écrire »'}
      description="La ligne ne pourra jamais être retirée : elle sert de preuve."
      footer={
        <>
          <Button variant="secondary" onClick={fermer} className={CLASSE_BOUTON_MOBILE}>
            Annuler
          </Button>
          <Button onClick={() => void valider()} loading={inscrire.isPending || apercu.isPending} className={CLASSE_BOUTON_MOBILE}>
            {avis === null ? 'Inscrire' : 'Inscrire quand même'}
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <div>
          <Etiquette htmlFor={idValeur}>{CHAMP_VALEUR[portee]}</Etiquette>
          <input
            id={idValeur}
            type={portee === 'telephone' ? 'tel' : 'text'}
            value={valeur}
            onChange={(e) => {
              setValeur(e.target.value);
              setAvis(null);
            }}
            className={CLASSE_CHAMP}
            autoComplete="off"
          />
        </div>
        <div>
          <Etiquette htmlFor={idPortee}>Portée</Etiquette>
          <select id={idPortee} value={portee} onChange={(e) => {
              setPortee(e.target.value as Opposition['portee']);
              setAvis(null);
            }}
            className={CLASSE_CHAMP}
          >
            <option value="adresse">Adresse</option>
            <option value="domaine">Domaine entier</option>
            <option value="organisation">Toute l’organisation</option>
            <option value="telephone">Téléphone</option>
          </select>
        </div>
        <div>
          <Etiquette htmlFor={idMotif}>Motif</Etiquette>
          <input id={idMotif} type="text" value={motif} onChange={(e) => setMotif(e.target.value)} placeholder="Demande RGPD" className={CLASSE_CHAMP} />
        </div>
        {avis === null ? null : (
          <p role="alert" className="break-words rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
            {avis}
          </p>
        )}
        <Annonce message={erreur} ton="erreur" />
      </div>
    </Modal>
  );
}

export function RegistreOpposition({ recherche, onRecherche }: { recherche: string; onRecherche: (q: string) => void }) {
  const requete = useRegistre(recherche);
  return (
    <Bloc titre="Registre des oppositions" droite={<SearchInput value={recherche} onChange={onRecherche} label="Rechercher dans le registre" />}>
      <Etat requete={requete} contexte="le registre des oppositions" vide={(d) => d.data.length === 0}>
        {(d) => (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <caption className="sr-only">Registre des oppositions, de la plus récente à la plus ancienne</caption>
              <thead className="text-xs text-slate-500">
                <tr>
                  <th scope="col" className="py-2 pr-3 font-medium">Adresse, domaine ou numéro</th>
                  <th scope="col" className="py-2 pr-3 font-medium">Quand</th>
                  <th scope="col" className="py-2 pr-3 font-medium">Comment</th>
                  <th scope="col" className="py-2 font-medium">Portée</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {d.data.map((o) => (
                  <tr key={o.id}>
                    <td className="max-w-[16rem] break-all py-2 pr-3 font-medium text-slate-900">{o.valeur}</td>
                    <td className="whitespace-nowrap py-2 pr-3 text-slate-600">{dateCourte(o.inscrite_le)}</td>
                    <td className="py-2 pr-3 text-slate-600">{LIBELLE_SOURCE[o.source]}</td>
                    <td className="py-2 text-slate-600">{LIBELLE_PORTEE[o.portee]}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Etat>
    </Bloc>
  );
}
