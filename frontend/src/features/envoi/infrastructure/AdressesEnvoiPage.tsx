/**
 * ENV-ECRAN-BOITES — onglet « Adresses d'envoi » : une carte par boîte (domaine, palier, envoyés/125, plaintes, rebonds durs,
 * état et motif). Deux gestes seulement, tous deux prudents : « Reculer » (le palier du DOMAINE de la boîte) et « Mettre en pause ».
 * Jamais de « Monter », d'« Avancer » ni de réactivation ici. Lecture seule pour le reste.
 */
import { useState } from 'react';
import { Button, EmptyState, Modal, StatusPill } from '@/components/ui';
import { useAdressesEnvoi, useReculerChauffe, useSuspendreBoite, type AdresseEnvoi } from './composants/api';
import { Entete } from './composants/Entete';
import { Etats } from './composants/Etats';
import { BOUTON_TACTILE } from './composants/Formulaire';
import { messageErreur } from './composants/format';
import { Jauge } from './composants/Pastilles';
import { OngletsBoites } from './OngletsBoites';

const ETAT: Record<AdresseEnvoi['etat'], { mot: string; ton: 'success' | 'warning' | 'danger' | 'neutral' }> = {
  active: { mot: 'Active', ton: 'success' },
  en_pause: { mot: 'En pause', ton: 'neutral' },
  bloquee: { mot: 'Bloquée', ton: 'danger' },
  marquee_spam: { mot: 'Marquée spam', ton: 'danger' },
};

type Retour = { genre: 'fait' | 'erreur'; texte: string };

function Carte({ a }: { a: AdresseEnvoi }) {
  const reculer = useReculerChauffe();
  const suspendre = useSuspendreBoite();
  const [dialogue, setDialogue] = useState<'reculer' | 'pause' | null>(null);
  const [retour, setRetour] = useState<Retour | null>(null);
  const { mot, ton } = ETAT[a.etat];

  function lancerRecul() {
    setDialogue(null);
    reculer.mutate(a.chauffe_id, {
      onSuccess: () => setRetour({ genre: 'fait', texte: `Palier du domaine ${a.domaine} reculé d’un cran. Le budget du jour baisse.` }),
      onError: (e) => setRetour({ genre: 'erreur', texte: messageErreur(e) }),
    });
  }
  function lancerPause() {
    setDialogue(null);
    suspendre.mutate(a.id, {
      onSuccess: () => setRetour({ genre: 'fait', texte: `${a.adresse} est en pause : elle n’envoie plus.` }),
      onError: (e) => setRetour({ genre: 'erreur', texte: messageErreur(e) }),
    });
  }

  return (
    <li aria-label={`Adresse ${a.adresse}`} className="min-w-0 space-y-3 rounded-xl bg-white p-4 ring-1 ring-slate-200">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <strong className="min-w-0 break-all text-sm text-slate-900">{a.adresse}</strong>
        <StatusPill tone={ton}>{mot}</StatusPill>
      </div>
      {a.motif ? <p className="text-xs text-slate-700">{a.motif}</p> : null}
      <Jauge libelle="Envoyés" valeur={a.envoyes_aujourdhui} max={a.limite_envoi} texte={`${a.envoyes_aujourdhui}/${a.limite_envoi}`} ton={a.etat === 'active' ? 'info' : 'warning'} />
      <dl className="grid grid-cols-2 gap-2 text-sm">
        <div className="min-w-0"><dt className="text-xs text-slate-500">Domaine</dt><dd className="break-all font-semibold text-slate-900">{a.domaine}</dd></div>
        <div><dt className="text-xs text-slate-500">Palier</dt><dd className="font-semibold text-slate-900">{a.palier}</dd></div>
        <div><dt className="text-xs text-slate-500">Plaintes (7 jours)</dt><dd className="font-semibold text-slate-900">{a.plaintes_7j}</dd></div>
        <div><dt className="text-xs text-slate-500">Rebonds durs (7 jours)</dt><dd className="font-semibold text-slate-900">{a.rebonds_durs_7j}</dd></div>
      </dl>
      {a.peut_reculer || a.peut_pauser ? (
        <div className="flex flex-wrap gap-2">
          {a.peut_reculer ? (
            <Button variant="secondary" className={BOUTON_TACTILE} aria-label={`Reculer d’un palier : ${a.adresse}`} loading={reculer.isPending} onClick={() => setDialogue('reculer')}>Reculer d’un palier</Button>
          ) : null}
          {a.peut_pauser ? (
            <Button variant="secondary" className={BOUTON_TACTILE} aria-label={`Mettre en pause : ${a.adresse}`} loading={suspendre.isPending} onClick={() => setDialogue('pause')}>Mettre en pause</Button>
          ) : null}
        </div>
      ) : null}
      <div role={retour ? (retour.genre === 'erreur' ? 'alert' : 'status') : undefined} aria-live="polite" className={retour?.genre === 'erreur' ? 'text-sm font-medium text-rose-700' : 'text-sm text-slate-700'}>
        {retour?.texte}
      </div>
      <Modal
        open={dialogue === 'reculer'}
        onClose={() => setDialogue(null)}
        title={`Reculer ${a.domaine} d’un palier ?`}
        size="sm"
        footer={<><Button variant="secondary" onClick={() => setDialogue(null)}>Annuler</Button><Button onClick={lancerRecul}>Reculer</Button></>}
      >
        <p className="text-sm text-slate-700">La montée se règle par domaine : toutes les adresses de {a.domaine} ralentissent. Un seul recul par jour.</p>
      </Modal>
      <Modal
        open={dialogue === 'pause'}
        onClose={() => setDialogue(null)}
        title={`Mettre ${a.adresse} en pause ?`}
        size="sm"
        footer={<><Button variant="secondary" onClick={() => setDialogue(null)}>Annuler</Button><Button onClick={lancerPause}>Mettre en pause</Button></>}
      >
        <p className="text-sm text-slate-700">Cette adresse n’envoie plus rien. Les autres continuent.</p>
      </Modal>
    </li>
  );
}

export function AdressesEnvoiPage() {
  const requete = useAdressesEnvoi();
  const n = requete.data?.length ?? 0;
  return (
    <div>
      <Entete title="Adresses d’envoi" phrase={requete.data && n > 0 ? <><strong>{n} adresse{n > 1 ? 's' : ''}</strong> d’envoi, une carte chacune.</> : undefined} />
      <OngletsBoites />
      <Etats
        requete={requete}
        contexte="les adresses d’envoi"
        estVide={(d) => d.length === 0}
        vide={<EmptyState title="Aucune adresse d’envoi" description="Les adresses apparaissent ici dès qu’une boîte est ajoutée." />}
      >
        {(adresses) => (
          <>
            <p className="mb-3 text-xs text-slate-600">Plaintes et refus sont comptés par domaine. « Reculer » ralentit le domaine ; il n’existe aucun geste pour accélérer.</p>
            <ul aria-label="Adresses d’envoi" className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
              {adresses.map((a) => <Carte key={a.id} a={a} />)}
            </ul>
          </>
        )}
      </Etats>
    </div>
  );
}
