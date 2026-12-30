/** Registre des oppositions : liste, recherche, inscription. JAMAIS de retrait. */
import { useEffect, useId, useRef, useState } from 'react';
import { Plus } from 'lucide-react';
import { Button, HORS_LIGNE, Modal, SearchInput } from '@/components/ui';
import { reponsePerdue } from '@/lib/api';
import { useApercuNumero, useInscrireOpposition, useRegistre, type ApercuNumero, type Opposition } from './api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, CLASSE_CHAMP, Etat, Etiquette, messageDErreur } from './commun';
import { LIBELLE_PORTEE, LIBELLE_SOURCE, dateCourte } from './format';

const CHAMP_VALEUR: Record<Opposition['portee'], string> = {
  adresse: 'Adresse ou domaine à inscrire',
  domaine: 'Adresse ou domaine à inscrire',
  organisation: 'SIREN de l’organisation (9 chiffres)',
  telephone: 'Numéro à inscrire',
};

/** Dit AVANT d'enregistrer un numéro que plusieurs personnes ou une entreprise portent. Aucun nom. */
function phraseNumeroPartage({ fiches, entreprise }: ApercuNumero): string {
  if (fiches === 1) return `1 fiche${entreprise ? ' d’entreprise' : ''} porte ce numéro. Il sera fermé aux appels et aux SMS, sans marquer la fiche comme opposée.`;
  return `${fiches} fiches portent ce numéro${entreprise ? ', dont une entreprise' : ''}. Il sera fermé aux appels et aux SMS, sans marquer ces personnes comme opposées.`;
}

/** Dit combien d'AUTRES numéros de la même personne seront fermés, et s'ils servent à d'autres (standard). Aucun numéro cité. */
function phraseAutresNumeros(n: number, partages: number): string {
  const avecQui = 'avec d’autres personnes ou une entreprise (un standard, par exemple)';
  if (n === 1) return `1 autre numéro de cette personne sera aussi fermé aux appels et aux SMS.${partages > 0 ? ` Il est partagé ${avecQui}.` : ''}`;
  return `${n} autres numéros de cette personne seront aussi fermés aux appels et aux SMS${partages > 0 ? `, dont ${partages} ${partages > 1 ? 'partagés' : 'partagé'} ${avecQui}` : ''}.`;
}

/** Le serveur a compris la demande et la refuse (numéro illisible) : à corriger. Toute autre panne n'empêche pas d'inscrire. */
const estARefaire = (e: unknown) => (e as { response?: { status?: number } } | null)?.response?.status === 422;

/** Le temps de voir l'avertissement : le second clic d'un double clic tombe sur « Inscrire quand même », au même endroit. */
const DELAI_LECTURE_MS = 1000;

export function BoutonInscrire() {
  const [ouvert, setOuvert] = useState(false);
  return (
    <>
      <Button droit="gererEspace" variant="secondary" iconLeft={<Plus className="h-4 w-4" aria-hidden />} className={CLASSE_BOUTON_MOBILE} onClick={() => setOuvert(true)}>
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
  const [avis, setAvis] = useState<{ texte: string; lisible: boolean } | null>(null);
  /** Fermeture demandée pendant l'envoi : la fenêtre dit pourquoi elle reste ouverte. */
  const [attente, setAttente] = useState(false);
  /** Change à chaque clic, correction ou fermeture : une vérification partie avant n'a plus le droit d'inscrire. */
  const saisie = useRef(0);

  useEffect(() => {
    if (avis === null || avis.lisible) return undefined;
    const minuterie = setTimeout(() => setAvis({ ...avis, lisible: true }), DELAI_LECTURE_MS);
    return () => clearTimeout(minuterie);
  }, [avis]);

  function arreterVerification() {
    saisie.current += 1;
    apercu.reset();
  }

  /** Une inscription partie ne s'annule pas : la fenêtre reste ouverte jusqu'à la réponse, un échec se voit et garde la saisie. */
  function fermer() {
    if (inscrire.isPending) {
      setAttente(true);
      return;
    }
    viderEtFermer();
  }

  function viderEtFermer() {
    arreterVerification();
    setValeur('');
    setMotif('');
    setAvis(null);
    setErreur(null);
    onClose();
  }

  /** L'avertissement à montrer d'abord, ou null. Une vérification en panne prévient aussi, elle ne bloque jamais. */
  async function verifier(): Promise<string | null> {
    if (portee !== 'telephone' || avis !== null) return null;
    try {
      const r = await apercu.mutateAsync(valeur);
      const { autres_numeros: autres = 0, autres_partages: partages = 0 } = r;
      const phrases = [...(r.partage ? [phraseNumeroPartage(r)] : []), ...(autres > 0 ? [phraseAutresNumeros(autres, partages)] : [])];
      return phrases.length > 0 ? phrases.join(' ') : null;
    } catch (e) {
      if (estARefaire(e)) throw e;
      return 'Impossible de vérifier qui porte ce numéro. Vous pouvez l’inscrire quand même.';
    }
  }

  async function valider() {
    setErreur(null);
    setAttente(false);
    saisie.current += 1;
    const laMienne = saisie.current;
    const abandonnee = () => saisie.current !== laMienne;
    let envoyee = false;
    try {
      const texte = await verifier();
      if (abandonnee()) return;
      if (texte !== null) {
        setAvis({ texte, lisible: false });
        return;
      }
      envoyee = true;
      await inscrire.mutateAsync({ portee, valeur, motif: motif.trim() || 'Ajoutée à la main' });
      viderEtFermer();
    } catch (e) {
      if (abandonnee() && !envoyee) return; // une inscription envoyée puis refusée se dit toujours
      setErreur(reponsePerdue(e) ? 'La réponse du serveur s’est perdue : nous ne savons pas si l’opposition est inscrite. Inscrivez-la de nouveau : la demander deux fois est sans risque.' : messageDErreur(e, 'L’inscription a échoué. Réessayez.'));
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
          <Button variant="secondary" onClick={fermer} disabled={inscrire.isPending} className={CLASSE_BOUTON_MOBILE}>
            Annuler
          </Button>
          <Button onClick={() => void valider()} loading={inscrire.isPending || apercu.isPending} disabled={avis?.lisible === false} className={CLASSE_BOUTON_MOBILE}>
            {avis === null ? 'Inscrire' : 'Inscrire quand même'}
          </Button>
        </>
      }
    >
      <fieldset disabled={inscrire.isPending} className="min-w-0 space-y-3">
        <div>
          <Etiquette htmlFor={idValeur}>{CHAMP_VALEUR[portee]}</Etiquette>
          <input
            id={idValeur}
            type={portee === 'telephone' ? 'tel' : 'text'}
            value={valeur}
            onChange={(e) => {
              arreterVerification();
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
              arreterVerification();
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
          <input id={idMotif} type="text" value={motif} onChange={(e) => {
              arreterVerification();
              setMotif(e.target.value);
            }}
            placeholder="Ajoutée à la main" className={CLASSE_CHAMP} />
        </div>
        {avis === null ? null : (
          <p role="alert" className="break-words rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
            {avis.texte}
          </p>
        )}
        <Annonce message={erreur} ton="erreur" />
      </fieldset>
      <Annonce message={inscrire.isPaused ? HORS_LIGNE : attente && inscrire.isPending ? 'Inscription en cours : cette fenêtre reste ouverte jusqu’à la réponse du serveur, pour que l’opposition ne se perde pas.' : null} />
    </Modal>
  );
}

export function RegistreOpposition({ recherche, onRecherche }: { recherche: string; onRecherche: (q: string) => void }) {
  const [vue, setVue] = useState({ recherche, page: 1 });
  // Une nouvelle recherche repart de la première page.
  const page = vue.recherche === recherche ? vue.page : 1;
  const requete = useRegistre(recherche, page);
  const allerA = (p: number) => setVue({ recherche, page: p });
  return (
    <Bloc titre="Registre des oppositions" droite={<SearchInput value={recherche} onChange={onRecherche} label="Rechercher dans le registre" />}>
      <Annonce message={requete.isRefetchError ? 'Le registre n’a pas pu être relu : la liste affichée peut dater d’avant.' : null} ton="erreur" />
      <Etat requete={requete} contexte="le registre des oppositions" vide={(d) => d.data.length === 0}>
        {(d) => (
          <>
          <div role="group" aria-label="Registre des oppositions, tableau défilant" tabIndex={0} className="overflow-x-auto">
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
                    <td className="min-w-[11rem] max-w-[16rem] break-all py-2 pr-3 font-medium text-slate-900">{o.valeur}</td>
                    <td className="whitespace-nowrap py-2 pr-3 text-slate-600">{dateCourte(o.inscrite_le)}</td>
                    <td className="py-2 pr-3 text-slate-600">{LIBELLE_SOURCE[o.source]}</td>
                    <td className="py-2 text-slate-600">{LIBELLE_PORTEE[o.portee]}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {d.meta.pages > 1 ? (
            <nav aria-label="Pages du registre" className="mt-3 flex flex-wrap items-center gap-3 text-sm text-slate-700">
              <Button variant="secondary" className={CLASSE_BOUTON_MOBILE} disabled={page <= 1} onClick={() => allerA(page - 1)}>Page précédente</Button>
              <span aria-live="polite">Page {d.meta.page} sur {d.meta.pages} · {d.meta.total} oppositions</span>
              <Button variant="secondary" className={CLASSE_BOUTON_MOBILE} disabled={page >= d.meta.pages} onClick={() => allerA(page + 1)}>Page suivante</Button>
            </nav>
          ) : null}
          </>
        )}
      </Etat>
    </Bloc>
  );
}
