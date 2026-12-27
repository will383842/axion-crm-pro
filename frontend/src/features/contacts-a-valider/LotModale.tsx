/** Un lot, de la lecture de chaque ligne au bilan. Rien ne part avant « Valider ». Quitter pendant l'envoi se confirme : le lot s'arrête alors après la ligne en cours. */
import { useEffect, useRef, useState } from 'react';
import { Link, useBlocker } from '@tanstack/react-router';
import { Button, Modal } from '@/components/ui';
import { useSaisieInscrite } from '@/components/ui/useAvantDePerdre';
import { AnnulerLotModale } from './AnnulerLotModale';
import { envoyerLot, preparerLot, type Prete, type Restee } from './lot';
import { pluriel } from './types';

const QUITTER = 'Un lot est en cours. Si vous quittez cette page, il s’arrête après la ligne en cours, et vous ne verrez pas le bilan : seul le journal dira ce qui est validé. Quitter quand même ?';

type Etape =
  | { nom: 'lecture'; fait: number; total: number; attente: boolean }
  | { nom: 'envoi'; fait: number; total: number; attente: boolean }
  | { nom: 'confirmer'; pretes: Prete[]; restees: Restee[] }
  | { nom: 'bilan'; total: number; validees: number; lot: string | null; restees: Restee[] };

export function LotModale({ lignes, onFermer }: { lignes: Array<{ id: number; nom: string }>; onFermer: () => void }) {
  const [etape, setEtape] = useState<Etape>({ nom: 'lecture', fait: 0, total: lignes.length, attente: false });
  const [annuler, setAnnuler] = useState<string | null>(null);
  const arrete = useRef(false);
  const [arretDemande, setArretDemande] = useState(false);
  const choisies = useRef(lignes);
  const suivi = {
    arrete: () => arrete.current,
    avance: (fait: number) => { setEtape((e) => (e.nom === 'lecture' || e.nom === 'envoi' ? { ...e, fait } : e)); },
    attente: (attente: boolean) => { setEtape((e) => (e.nom === 'lecture' || e.nom === 'envoi' ? { ...e, attente } : e)); },
  };
  const suiviCourant = useRef(suivi);

  useEffect(() => {
    let parti = false;
    arrete.current = false;
    void preparerLot(choisies.current, { ...suiviCourant.current, arrete: () => parti }).then((r) => { if (!parti) setEtape({ nom: 'confirmer', ...r }); });
    return () => { parti = true; arrete.current = true; };
  }, []);

  // Lien, « Précédent » : l'application demande. Onglet fermé ou rechargé : le navigateur prévient avec ses mots.
  const enEnvoi = etape.nom === 'envoi';
  const consenti = useSaisieInscrite(enEnvoi, QUITTER);
  useEffect(() => {
    if (!enEnvoi) return undefined;
    const prevenir = (e: BeforeUnloadEvent): void => { e.preventDefault(); };
    window.addEventListener('beforeunload', prevenir);
    return () => { window.removeEventListener('beforeunload', prevenir); };
  }, [enEnvoi]);
  useBlocker({
    disabled: !enEnvoi,
    enableBeforeUnload: false, // fait ci-dessus
    shouldBlockFn: ({ current, next }) => current.pathname !== next.pathname && !consenti() && !window.confirm(QUITTER),
  });

  const envoyer = async (pretes: Prete[]): Promise<void> => {
    setEtape({ nom: 'envoi', fait: 0, total: pretes.length, attente: false });
    const r = await envoyerLot(pretes, suivi);
    setEtape({ nom: 'bilan', total: pretes.length, ...r });
  };

  if (annuler !== null) return <AnnulerLotModale lot={annuler} onFermer={onFermer} />;

  if (etape.nom === 'lecture' || etape.nom === 'envoi') {
    const envoi = etape.nom === 'envoi';
    // Le lot lit la référence ; l'écran le dit tout de suite, sans attendre la fin de la pause ou de la ligne en cours.
    const arreter = (): void => { if (envoi) { arrete.current = true; setArretDemande(true); } else onFermer(); };
    return (
      <Modal
        open
        closeOnOverlay={false}
        onClose={arreter}
        title={envoi ? 'Validation en cours' : 'Lecture des lignes choisies'}
        footer={<Button variant="secondary" className="max-md:h-11" onClick={arreter}>{envoi ? 'Arrêter après cette ligne' : 'Fermer'}</Button>}
      >
        <p>{etape.fait} sur {etape.total}</p>
        <div role="progressbar" aria-label="Avancement" aria-valuemin={0} aria-valuemax={etape.total} aria-valuenow={etape.fait} aria-valuetext={`${etape.fait} sur ${etape.total}`} className="my-3 h-2 overflow-hidden rounded-full bg-slate-200">
          <div className="h-full bg-produit" style={{ width: `${(etape.fait / Math.max(1, etape.total)) * 100}%` }} />
        </div>
        <p role="status" className="text-sm text-slate-600 dark:text-slate-300">
          {arretDemande ? 'Arrêt demandé. Aucune autre ligne ne partira.' : etape.attente ? 'Le serveur demande une courte pause. La suite repart toute seule.' : envoi ? 'Gardez cette page ouverte.' : 'Rien n’est encore validé.'}
        </p>
      </Modal>
    );
  }

  if (etape.nom === 'confirmer') {
    const { pretes, restees } = etape;
    const nouvelles = pretes.filter((p) => p.action === 'creer').length;
    return (
      <Modal
        open
        onClose={onFermer}
        title={pretes.length === 0 ? 'Aucune ligne à valider ensemble' : `Valider ${pluriel(pretes.length, 'ligne', 'lignes')} ?`}
        footer={(
          <>
            <Button variant="secondary" className="max-md:h-11" onClick={onFermer}>Fermer</Button>
            {pretes.length > 0 ? <Button className="max-md:h-11" onClick={() => { void envoyer(pretes); }}>Valider</Button> : null}
          </>
        )}
      >
        {pretes.length > 0 ? (
          <>
            <dl className="text-sm">
              <div className="flex justify-between py-1"><dt>Nouvelles fiches</dt><dd className="font-medium">{nouvelles}</dd></div>
              <div className="flex justify-between py-1"><dt>Fiches mises à jour</dt><dd className="font-medium">{pretes.length - nouvelles}</dd></div>
            </dl>
            <p className="mt-2 text-sm">Aucune valeur existante n’est remplacée. Le lot s’annule pendant 90 jours.</p>
          </>
        ) : null}
        <Restees titre={pluriel(restees.length, 'ligne mise de côté', 'lignes mises de côté')} lignes={restees} />
      </Modal>
    );
  }

  const { total, validees, lot, restees } = etape;
  return (
    <Modal
      open
      onClose={onFermer}
      title={`${pluriel(validees, 'ligne', 'lignes')} sur ${total} ${validees > 1 ? 'validées' : 'validée'}`}
      footer={(
        <>
          {lot !== null ? <Button variant="secondary" className="max-md:h-11" onClick={() => { setAnnuler(lot); }}>Annuler ce lot</Button> : null}
          <Button className="max-md:h-11" onClick={onFermer}>Fermer</Button>
        </>
      )}
    >
      {restees.length === 0 ? <p className="text-sm">Tout est enregistré. Le détail est au journal.</p> : null}
      <Restees titre={pluriel(restees.length, 'ligne non validée', 'lignes non validées')} lignes={restees} />
    </Modal>
  );
}

function Restees({ titre, lignes }: { titre: string; lignes: Restee[] }) {
  if (lignes.length === 0) return null;
  return (
    <>
      <h3 className="mb-1 mt-4 text-sm font-semibold">{titre}</h3>
      {/* Zone qui défile : atteignable au clavier. */}
      <div role="group" aria-label={titre} tabIndex={0} className="max-h-[40vh] overflow-y-auto rounded-lg border border-slate-200 px-3 text-sm dark:border-slate-700">
        <ul className="divide-y divide-slate-100 dark:divide-slate-800">
          {lignes.map((l) => (
            <li key={l.id} className="py-2 break-words">
              <Link to="/contacts-a-valider/$transmissionId" params={{ transmissionId: String(l.id) }} className="font-medium underline">{l.nom}</Link>
              <span className="block text-slate-600 dark:text-slate-300">{l.raison}</span>
            </li>
          ))}
        </ul>
      </div>
    </>
  );
}
