/**
 * L'assistant « Nouvelle campagne » : 5 étapes, brouillon enregistré tout seul,
 * rien ne part sans le code reçu par e-mail.
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from '@tanstack/react-router';
import { useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { Frise } from './Frise';
import { EtapeCible } from './EtapeCible';
import { EtapeMessage } from './EtapeMessage';
import { EtapeDepart } from './EtapeDepart';
import { EtapeControles } from './EtapeControles';
import { EtapeValidation } from './EtapeValidation';
import { Recapitulatif } from './Recapitulatif';
import { MESSAGE_A_CHOISIR, appliquer, cibleDeContrat, contenuEtape, estReseau, premierJourOuvre, saisieDepuis, SAISIE_INITIALE, type Saisie } from './saisie';
import { creerBrouillon, enregistrerEtape, estModifieAilleurs, lireBrouillon, useContexte, useEstimation, useMessagesTypes, type Brouillon, type CibleProposee } from './api';
import { messageErreur } from '../infrastructure/composants/format';
import { heureDeParis, jourDeParis } from './outils';

const DELAI_ENREGISTREMENT = 600;

export function Assistant({
  cibles,
  brouillonInitial,
  cibleInitiale,
  onRecharger,
  publicInitial,
}: {
  cibles: readonly CibleProposee[];
  brouillonInitial: Brouillon | null;
  /** Cible pré-remplie par l'adresse (`?etiquette=` ou `?entreprise=`). */
  cibleInitiale: CibleProposee | null;
  /** Relit le brouillon sur le serveur et repart de ce qu'il contient. */
  onRecharger: (brouillonId: string) => void;
  /** Ouvre directement sur ce public (espace sans aucune cible du CRM). */
  publicInitial?: 'apporteurs';
}) {
  const navigate = useNavigate();
  const client = useQueryClient();
  const [saisie, setSaisie] = useState<Saisie>(() =>
    brouillonInitial
      ? saisieDepuis(brouillonInitial)
      : cibleInitiale
        ? { ...SAISIE_INITIALE, cible: { type: cibleInitiale.type, reference: cibleInitiale.reference, libelle: cibleInitiale.libelle }, nom: `Campagne ${cibleInitiale.libelle}` }
        : { ...SAISIE_INITIALE, public: publicInitial ?? SAISIE_INITIALE.public },
  );
  // Brouillon rouvert (par ex. copie sans ses destinataires) mais sans cible : on le dit.
  const [rechoisirCible] = useState(() => brouillonInitial !== null && saisieDepuis(brouillonInitial).cible === null && !brouillonInitial.contenu.reseau);
  // Sans cible du CRM, on ne reprend qu'à l'étape 1.
  const reprise = brouillonInitial?.contenu.cible ? Math.min(5, Math.max(1, brouillonInitial.etape_courante)) : 1;
  const [etape, setEtape] = useState(reprise);
  const [plusLoin, setPlusLoin] = useState(reprise);
  const [bloquants, setBloquants] = useState<number | null>(null);
  const [version, setVersion] = useState(0);
  const [enregistreA, setEnregistreA] = useState<string | null>(brouillonInitial ? heureDeParis(brouillonInitial.mis_a_jour_le) : null);
  const [brouillonId, setBrouillonId] = useState<string | null>(brouillonInitial?.id ?? null);
  const [erreurSuite, setErreurSuite] = useState<string | null>(null);
  const [campagneId, setCampagneId] = useState<string | null>(brouillonInitial?.campagne_id ?? null);

  // Modifié ailleurs (409) : plus aucun enregistrement ne part, l'écran le dit et ne laisse plus rien saisir jusqu'au rechargement.
  const [modifieAilleurs, setModifieAilleurs] = useState(false);
  const arret = useRef(false);

  const saisieRef = useRef(saisie);
  saisieRef.current = saisie;
  const etapeRef = useRef(etape);
  etapeRef.current = etape;
  const idRef = useRef<string | null>(brouillonId);
  const creationRef = useRef<Promise<string> | null>(null);
  const versionRef = useRef(brouillonInitial?.version ?? 1);
  // Les enregistrements se suivent : chacun part avec la version rendue par le précédent.
  const file = useRef<Promise<unknown>>(Promise.resolve());
  const enFile = useCallback(<T,>(geste: () => Promise<T>): Promise<T> => {
    const suite = file.current.then(geste, geste);
    file.current = suite;
    return suite;
  }, []);
  const sale = useRef(false);
  const enVol = useRef(0);
  const minuterie = useRef<number | null>(null);
  const zoneEtape = useRef<HTMLDivElement>(null);
  const premierRendu = useRef(true);

  const estimation = useEstimation(brouillonId, cibleDeContrat(saisie));
  const messages = useMessagesTypes(false);
  const contexte = useContexte();
  const restant = estimation.data?.restant ?? null;

  const assurerBrouillon = useCallback(async (): Promise<string> => {
    if (idRef.current !== null) return idRef.current;
    creationRef.current ??= creerBrouillon(saisieRef.current.nom.trim() === '' ? 'Nouvelle campagne' : saisieRef.current.nom).then((b) => {
      idRef.current = b.id;
      versionRef.current = b.version ?? 1;
      setBrouillonId(b.id);
      void navigate({
        to: '/envoi/campagnes/nouvelle',
        search: ((precedent: Record<string, unknown>) => ({ ...precedent, brouillon: b.id })) as never,
        replace: true,
      });
      return b.id;
    }, (e: unknown) => {
      // Une création en échec ne doit pas rester en mémoire : « Continuer » la retente.
      creationRef.current = null;
      throw e;
    });
    return creationRef.current;
  }, [navigate]);

  const sauver = useCallback(
    async (numero: number): Promise<void> => {
      if (minuterie.current !== null) {
        window.clearTimeout(minuterie.current);
        minuterie.current = null;
      }
      enVol.current += 1;
      const b = await enFile(async () => {
        if (arret.current) throw new Error('Modifié ailleurs, rechargez.');
        const id = await assurerBrouillon();
        sale.current = false;
        const rendu = await enregistrerEtape(id, numero, contenuEtape(numero, saisieRef.current), versionRef.current).catch((e: unknown) => {
          if (estModifieAilleurs(e)) {
            arret.current = true;
            setModifieAilleurs(true);
          }
          sale.current = true;
          throw e;
        }).finally(() => { enVol.current -= 1; });
        versionRef.current = rendu.version ?? versionRef.current + 1;
        return rendu;
      });
      // La cible vient d'être enregistrée : le serveur peut maintenant évaluer les exclusions.
      if (numero === 1) void client.invalidateQueries({ queryKey: ['envoi', 'estimation'] });
      setEnregistreA(heureDeParis(b.mis_a_jour_le));
      setVersion((v) => v + 1);
    },
    [assurerBrouillon, enFile, client],
  );

  /** Après un geste du serveur qui change la version (code, validation, annulation) : on la relit. */
  const relire = useCallback(() => {
    void enFile(async () => {
      // Après un conflit, adopter la version d'un collègue sans relire son contenu l'écraserait.
      if (idRef.current !== null && !arret.current) versionRef.current = (await lireBrouillon(idRef.current)).version ?? versionRef.current;
    }).catch(() => {
      // Version non relue : le prochain enregistrement sera refusé et le dira.
    });
  }, [enFile]);

  const modifier = useCallback((patch: Partial<Saisie>) => {
    setSaisie((s) => appliquer(s, patch));
    sale.current = true;
    setBloquants(null);
  }, []);

  // Enregistrement tout seul, un court instant après la dernière saisie (étapes 1 à 3).
  useEffect(() => {
    if (arret.current || !sale.current || etapeRef.current > 3) return;
    // Rien à enregistrer tant que l'étape neuve n'a pas reçu son premier message : le serveur le refuserait.
    if (etapeRef.current === 2 && saisie.sequence.some((l) => l.message_id === MESSAGE_A_CHOISIR)) return;
    if (minuterie.current !== null) window.clearTimeout(minuterie.current);
    minuterie.current = window.setTimeout(() => {
      minuterie.current = null;
      void sauver(etapeRef.current).catch(() => {
        // Réessayé à la saisie suivante ; l'étape suivante échoue visiblement si besoin.
      });
    }, DELAI_ENREGISTREMENT);
    return () => {
      if (minuterie.current !== null) window.clearTimeout(minuterie.current);
    };
  }, [saisie, sauver]);

  // Le serveur n'estime que pour un brouillon : une cible choisie (ou pré-remplie par l'adresse) le crée.
  const aUneCible = saisie.cible !== null;
  useEffect(() => {
    if (aUneCible) void assurerBrouillon().catch(() => { /* « Continuer » redira l'échec. */ });
  }, [aUneCible, assurerBrouillon]);

  // Le focus suit l'étape (clavier et lecteur d'écran), sauf à l'ouverture.
  useEffect(() => {
    if (premierRendu.current) {
      premierRendu.current = false;
      return;
    }
    zoneEtape.current?.focus();
  }, [etape]);

  const aller = (n: number) => {
    setErreurSuite(null);
    setEtape(n);
    setPlusLoin((p) => Math.max(p, n));
  };
  const avancer = async (de: number, vers = de + 1) => {
    try {
      // Une saisie faite pendant l'enregistrement repart avant de changer d'étape : rien d'affiché ne reste non enregistré.
      do await sauver(de); while (sale.current);
    } catch (e) {
      if (arret.current) return; // le bandeau le dit
      throw e;
    }
    aller(vers);
  };
  /** « Continuer » des étapes 1 et 3 : si l'enregistrement échoue, on le dit au lieu de ne rien faire. */
  const continuer = (de: number, vers = de + 1) => {
    setErreurSuite(null);
    void avancer(de, vers).catch((e: unknown) => {
      setErreurSuite(messageErreur(e, 'Le brouillon n’a pas pu être enregistré. Vous restez sur cette étape : réessayez dans un instant.'));
    });
  };

  /** Par la frise : on ne quitte pas l'étape de la cible sans l'avoir enregistrée, sinon une autre cible serait validée. */
  const ouvrirEtape = (n: number) => {
    if (etape === 1 && n > 1 && (sale.current || enVol.current > 0)) continuer(1, n);
    else aller(n);
  };

  // Au réseau, ou sans cible, tout se joue à l'étape 1 : ni message, ni départ, ni envoi.
  const accessible = estReseau(saisie) || saisie.cible === null ? 1 : bloquants !== null && bloquants === 0 ? 5 : Math.min(4, plusLoin);

  const nomsMessages = useMemo(
    () => saisie.sequence.map((l) => messages.data?.data.find((m) => m.id === l.message_id)?.nom).filter((n): n is string => n !== undefined),
    [saisie.sequence, messages.data],
  );
  const jourDepart = useMemo(() => {
    if (saisie.depart === 'immediat') return contexte.data ? premierJourOuvre(jourDeParis(new Date(contexte.data.maintenant))) : null;
    return saisie.jour !== '' ? premierJourOuvre(saisie.jour) : null;
  }, [saisie.depart, saisie.jour, contexte.data]);

  return (
    <div>
      <Frise courante={etape} accessible={accessible} onAller={ouvrirEtape} />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
        <div ref={zoneEtape} tabIndex={-1} className="min-w-0 outline-none">
          {modifieAilleurs ? (
            <div role="alert" className="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
              <p className="min-w-0 flex-1">
                <strong className="font-semibold">Modifié ailleurs, rechargez.</strong> Ce brouillon a changé depuis que vous l’avez ouvert. Rien n’a été écrasé, mais votre dernière saisie n’est pas enregistrée.
              </p>
              <Button variant="primary" onClick={() => { if (idRef.current !== null) onRecharger(idRef.current); }}>Recharger</Button>
            </div>
          ) : null}
          {erreurSuite !== null ? (
            <p role="alert" className="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{erreurSuite}</p>
          ) : null}
          <fieldset disabled={modifieAilleurs} className="min-w-0">
            {etape === 1 ? (
              <EtapeCible saisie={saisie} modifier={modifier} cibles={cibles} brouillonId={brouillonId} rechoisir={rechoisirCible && saisie.cible === null} suite={() => { continuer(1); }} />
            ) : null}
            {etape === 2 ? (
              <EtapeMessage
                saisie={saisie}
                brouillonId={brouillonId}
                modifier={modifier}
                suite={() => avancer(2)}
                retour={() => { aller(1); }}
                assurerBrouillon={async () => {
                  await sauver(2);
                  return assurerBrouillon();
                }}
              />
            ) : null}
            {etape === 3 ? (
              <EtapeDepart saisie={saisie} modifier={modifier} restant={restant ?? 0} suite={() => { continuer(3); }} retour={() => { aller(2); }} />
            ) : null}
            {etape === 4 ? (
              <EtapeControles brouillonId={brouillonId} empreinte={String(version)} suite={() => { aller(5); }} retour={() => { aller(3); }} onBloquants={setBloquants} />
            ) : null}
            {etape === 5 && brouillonId !== null ? (
              <EtapeValidation
                brouillonId={brouillonId}
                saisie={saisie}
                restant={restant ?? 0}
                campagneDejaValidee={campagneId}
                retour={() => { aller(4); }}
                onChangement={() => { setCampagneId(null); setVersion((v) => v + 1); relire(); }}
                onCode={relire}
              />
            ) : null}
          </fieldset>
        </div>
        <Recapitulatif saisie={saisie} restant={restant} nomsMessages={nomsMessages} enregistreA={enregistreA} jourDepart={jourDepart} />
      </div>
    </div>
  );
}
