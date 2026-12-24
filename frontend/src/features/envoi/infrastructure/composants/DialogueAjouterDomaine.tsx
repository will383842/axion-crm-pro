/** DM2-INF — « Ajouter un domaine » : rend les enregistrements DNS à créer. */
import { useState } from 'react';
import { Modal, Button, useFermetureRetenue } from '@/components/ui';
import { useAjouterDomaine, type EnregistrementDns, type FluxDomaine } from './api';
import { BOUTON_TACTILE, ChampChoix, ChampTexte, MessageErreur } from './Formulaire';
import { messageErreur } from './format';
import { TableauDns } from './BlocsDomaine';

// Lu à l'appel (et non au chargement du module) pour que les tests puissent le simuler.
const enDemo = () => import.meta.env.VITE_DEMO === '1';

export function DialogueAjouterDomaine({ ouvert, fermer }: { ouvert: boolean; fermer: () => void }) {
  const ajouter = useAjouterDomaine();
  const [nom, setNom] = useState('');
  const [flux, setFlux] = useState<FluxDomaine>('prospection');
  const [dns, setDns] = useState<EnregistrementDns[] | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const fermerTout = () => {
    setNom('');
    setFlux('prospection');
    setDns(null);
    setErreur(null);
    fermer();
  };
  const retenue = useFermetureRetenue(ajouter.isPending, fermerTout, ajouter.isPaused);

  const envoyer = async () => {
    setErreur(null);
    try {
      const r = await ajouter.mutateAsync({ nom: nom.trim(), flux });
      setDns(r.dns);
    } catch (e) {
      setErreur(messageErreur(e));
    }
  };

  return (
    <Modal
      open={ouvert}
      onClose={retenue.fermer}
      size="lg"
      title={dns ? 'Domaine ajouté : enregistrements à créer' : 'Ajouter un domaine'}
      description={dns ? 'Créez ces enregistrements chez votre hébergeur de domaine, puis ouvrez la fiche du domaine pour les vérifier.' : 'Le domaine servira à écrire en votre nom. Nous vous disons ensuite quoi créer côté DNS.'}
      footer={
        dns ? (
          <Button variant="primary" className={BOUTON_TACTILE} onClick={fermerTout}>Terminer</Button>
        ) : (
          <>
            <Button variant="secondary" className={BOUTON_TACTILE} onClick={retenue.fermer}>Annuler</Button>
            <Button variant="primary" className={BOUTON_TACTILE} loading={ajouter.isPending} onClick={() => void envoyer()}>Ajouter le domaine</Button>
          </>
        )
      }
    >
      {dns ? (
        <TableauDns dns={dns} />
      ) : (
        <div className="space-y-3">
          <ChampTexte label="Nom du domaine" value={nom} {...(enDemo() ? { placeholder: 'prospection-e.example' } : {})} onChange={(e) => setNom(e.target.value)} autoComplete="off" {...(enDemo() ? { aide: 'En démonstration, les domaines finissent par « .example ».' } : {})} />
          <ChampChoix label="Flux" value={flux} onChange={(e) => setFlux(e.target.value as FluxDomaine)}>
            <option value="prospection">Prospection</option>
            <option value="lettre">Lettre d’information</option>
            <option value="reseau">Réseau d’apporteurs</option>
          </ChampChoix>
          {erreur ? <MessageErreur>{erreur}</MessageErreur> : null}
          {retenue.avis}
        </div>
      )}
    </Modal>
  );
}
