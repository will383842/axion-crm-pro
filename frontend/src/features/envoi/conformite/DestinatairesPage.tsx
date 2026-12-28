/**
 * Destinataires (DM2-CNF) : le carnet d'Envoi sans CRM (offre « Envoi seul »).
 * Le registre « ne plus écrire » s'applique avant chaque envoi, carnet ou non.
 */
import { useEffect, useId, useRef, useState } from 'react';
import { Link } from '@tanstack/react-router';
import { Plus } from 'lucide-react';
import { toast } from 'sonner';
import { Button, Modal, PageHeader, SearchInput, useFermetureRetenue } from '@/components/ui';
import { OngletsCampagnes } from '@/features/envoi/campagnes/OngletsCampagnes';
import { isAxiosError } from 'axios';
import { CREATION_PERDUE, reponsePerdue } from '@/lib/api';
import { useAjouterAuCarnet, useCarnet } from './composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, CLASSE_CHAMP, Etat, Etiquette, messageDErreur } from './composants/commun';
import { dateCourte } from './composants/format';

/** Montée à l'ouverture seulement : une saisie abandonnée ne revient pas. */
function Ajout({ onClose }: { onClose: () => void }) {
  const idAdresse = useId();
  const idPrenom = useId();
  const idNom = useId();
  const idOrg = useId();
  const ajouter = useAjouterAuCarnet();
  const [champs, setChamps] = useState({ adresse: '', prenom: '', nom: '', organisation: '' });
  const [erreur, setErreur] = useState<string | null>(null);
  const maj = (cle: keyof typeof champs) => (e: { target: { value: string } }) => setChamps((c) => ({ ...c, [cle]: e.target.value }));

  const retenue = useFermetureRetenue(ajouter.isPending, onClose, ajouter.isPaused);
  /** Fenêtre quittée avec la page : l'échec se dit quand même, sans citer la personne. */
  const quittee = useRef(false);
  useEffect(() => { quittee.current = false; return () => { quittee.current = true; }; }, []);

  async function valider() {
    setErreur(null);
    try {
      await ajouter.mutateAsync(champs);
      if (!quittee.current) onClose();
    } catch (e) {
      if (quittee.current) toast.error(reponsePerdue(e) ? `Ajout d’un destinataire : ${CREATION_PERDUE}` : 'Un destinataire n’a pas été ajouté au carnet. Recommencez depuis « Destinataires ».');
      else setErreur(reponsePerdue(e) ? CREATION_PERDUE : messageDErreur(e, 'L’ajout a échoué. Réessayez.'));
    }
  }

  return (
    <Modal
      open
      onClose={retenue.fermer}
      title="Ajouter un destinataire"
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer} className={CLASSE_BOUTON_MOBILE}>Annuler</Button>
          <Button onClick={() => void valider()} loading={ajouter.isPending} className={CLASSE_BOUTON_MOBILE}>Ajouter</Button>
        </>
      }
    >
      <fieldset disabled={ajouter.isPending} className="min-w-0 space-y-3">
        <div><Etiquette htmlFor={idAdresse}>Adresse e-mail</Etiquette><input id={idAdresse} type="email" value={champs.adresse} onChange={maj('adresse')} className={CLASSE_CHAMP} /></div>
        <div className="grid grid-cols-2 gap-3">
          <div><Etiquette htmlFor={idPrenom}>Prénom</Etiquette><input id={idPrenom} value={champs.prenom} onChange={maj('prenom')} className={CLASSE_CHAMP} /></div>
          <div><Etiquette htmlFor={idNom}>Nom</Etiquette><input id={idNom} value={champs.nom} onChange={maj('nom')} className={CLASSE_CHAMP} /></div>
        </div>
        <div><Etiquette htmlFor={idOrg}>Organisation</Etiquette><input id={idOrg} value={champs.organisation} onChange={maj('organisation')} className={CLASSE_CHAMP} /></div>
      </fieldset>
      <Annonce message={erreur} ton="erreur" />
      {retenue.avis}
    </Modal>
  );
}

export function DestinatairesPage() {
  const [recherche, setRecherche] = useState('');
  const [ouvert, setOuvert] = useState(false);
  const requete = useCarnet(recherche);
  // Le serveur ferme le carnet quand un CRM est branché : aucun ajout proposé.
  const ferme = isAxiosError(requete.error) && requete.error.response?.status === 409;
  return (
    <div>
      <PageHeader
        title="Destinataires"
        surTitre="Envoi"
        subtitle="Votre carnet d’adresses d’envoi, sans CRM."
        actions={ferme ? undefined :
          <Button droit="gererEspace" iconLeft={<Plus className="h-4 w-4" aria-hidden />} className={CLASSE_BOUTON_MOBILE} onClick={() => setOuvert(true)}>
            Ajouter un destinataire
          </Button>
        }
      />
      <OngletsCampagnes />
      <Bloc titre="Carnet" droite={<SearchInput value={recherche} onChange={setRecherche} label="Rechercher un destinataire" />}>
        {ferme ? (
          // Le serveur dit lui-même pourquoi le carnet n'est pas disponible : ni filtre fautif, ni panne.
          <Annonce message={messageDErreur(requete.error, 'Le carnet de destinataires n’est pas disponible.')} ton="erreur" />
        ) : (
        <Etat requete={requete} contexte="le carnet de destinataires" vide={(d) => d.data.length === 0}>
          {(d) => (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <caption className="sr-only">Carnet de destinataires</caption>
                <thead className="text-xs text-slate-500">
                  <tr>
                    <th scope="col" className="py-2 pr-3 font-medium">Adresse</th>
                    <th scope="col" className="py-2 pr-3 font-medium">Nom</th>
                    <th scope="col" className="py-2 pr-3 font-medium">Organisation</th>
                    <th scope="col" className="py-2 font-medium">Ajouté le</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {d.data.map((e) => (
                    <tr key={e.id}>
                      <td className="max-w-[16rem] break-all py-2 pr-3 font-medium text-slate-900">{e.adresse}</td>
                      <td className="py-2 pr-3 text-slate-600">{[e.prenom, e.nom].filter(Boolean).join(' ') || '—'}</td>
                      <td className="py-2 pr-3 text-slate-600">{e.organisation ?? '—'}</td>
                      <td className="whitespace-nowrap py-2 text-slate-600">{dateCourte(e.ajoute_le)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Etat>
        )}
      </Bloc>
      <p className="mt-3 text-xs text-slate-500">
        Le registre « ne plus écrire » s’applique avant chaque envoi.{' '}
        <Link to="/envoi/desinscriptions" className="font-medium text-produit underline-offset-2 hover:underline">Voir les désinscriptions</Link>
      </p>
      {ouvert ? <Ajout onClose={() => setOuvert(false)} /> : null}
    </div>
  );
}
