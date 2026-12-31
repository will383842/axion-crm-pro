/**
 * L'assistant « Nouvelle campagne » : 5 étapes, brouillon enregistré tout seul,
 * rien ne part sans le code reçu par e-mail.
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useBlocker, useNavigate } from '@tanstack/react-router';
import { useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { Frise } from './Frise';
import { EtapeCible } from './EtapeCible';
import { nomEtiquette } from '@/lib/etiquettes';
import { EtapeMessage } from './EtapeMessage';
import { EtapeDepart } from './EtapeDepart';
import { EtapeControles } from './EtapeControles';
import { EtapeValidation } from './EtapeValidation';
import { Recapitulatif } from './Recapitulatif';
import { appliquer, cibleDeContrat, contenuEtape, DOMAINE_SANS_BOITE, domaineSansBoite, estReseau, motifIncomplet, premierJourOuvre, saisieDepuis, SAISIE_INITIALE, sansMessage, type Saisie } from './saisie';
import { creerBrouillon, demanderCode, enregistrerEtape, estModifieAilleurs, lireBrouillon, useContexte, useEstimation, useMessagesTypes, type Brouillon, type CibleProposee } from './api';
import { messageErreur } from '../infrastructure/composants/format';
import { heureDeParis, jourDeParis } from './outils';

const DELAI_ENREGISTREMENT = 600;
const NON_ENREGISTRE = 'Le brouillon n’a pas pu être enregistré. Vous restez sur cette étape : réessayez dans un instant.';
const QUITTER = 'Votre dernière saisie n’a pas pu être enregistrée. Quitter cette page et la perdre ?';

/** Étape qu'on ne peut pas enregistrer telle quelle (il manque une valeur) : le motif se dit tel quel. */
class SaisieIncomplete extends Error {}

/** Ce que l'écran connaît du brouillon : sert à voir si une version plus récente dit autre chose. */
const empreinte = (b: Brouillon) => JSON.stringify([b.nom, b.contenu]);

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
        ? { ...SAISIE_INITIALE, cible: { type: cibleInitiale.type, reference: cibleInitiale.reference, libelle: nomEtiquette(cibleInitiale.reference, cibleInitiale.libelle) }, nom: `Campagne ${nomEtiquette(cibleInitiale.reference, cibleInitiale.libelle)}` }
        : { ...SAISIE_INITIALE, public: publicInitial ?? SAISIE_INITIALE.public },
  );
  // Brouillon rouvert (par ex. copie sans ses destinataires) mais sans cible : on le dit.
  const [rechoisirCible] = useState(() => brouillonInitial !== null && saisieDepuis(brouillonInitial).cible === null && !brouillonInitial.contenu.reseau);
  // Sans cible du CRM, on ne reprend qu'à l'étape 1.
  const reprise = brouillonInitial?.contenu.cible ? Math.min(5, Math.max(1, brouillonInitial.etape_courante)) : 1;
  const [etape, setEtape] = useState(reprise);
  // Les étapes déjà faites, et la suivante, restent ouvertes.
  const [plusLoin, setPlusLoin] = useState(brouillonInitial?.contenu.cible ? Math.max(reprise, ...brouillonInitial.etapes_faites.map((n) => n + 1)) : reprise);
  const [bloquants, setBloquants] = useState<number | null>(null);
  const [version, setVersion] = useState(0);
  const [enregistreA, setEnregistreA] = useState<string | null>(brouillonInitial ? heureDeParis(brouillonInitial.mis_a_jour_le) : null);
  const [brouillonId, setBrouillonId] = useState<string | null>(brouillonInitial?.id ?? null);
  const [erreurSuite, setErreurSuite] = useState<string | null>(null);
  const [campagneId, setCampagneId] = useState<string | null>(brouillonInitial?.campagne_id ?? null);
  // Un code a été demandé : la campagne est figée jusqu'à la validation ou au retour au brouillon.
  const [aValider, setAValider] = useState(brouillonInitial?.statut === 'a_valider');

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
  const contenuConnu = useRef(brouillonInitial === null ? null : empreinte(brouillonInitial));
  // Les enregistrements se suivent : chacun part avec la version rendue par le précédent.
  const file = useRef<Promise<unknown>>(Promise.resolve());
  const enFile = useCallback(<T,>(geste: () => Promise<T>): Promise<T> => {
    const suite = file.current.then(geste, geste);
    file.current = suite;
    return suite;
  }, []);
  /**
   * Étapes pas encore enregistrées, retenues À LA SAISIE (l'étape affichée peut changer avant l'enregistrement). Vrai : la personne a saisi
   * quelque chose ; faux : seulement une valeur proposée par l'écran (premier message, boîtes prêtes), qui n'empêche pas de revenir en arrière.
   */
  const enAttente = useRef(new Map<number, boolean>());
  const enVol = useRef(0);
  const saisieEnVol = useRef(0);
  const minuterie = useRef<number | null>(null);
  const zoneEtape = useRef<HTMLDivElement>(null);
  const premierRendu = useRef(true);

  // Le serveur n'estime que la cible ENREGISTRÉE : avant le premier enregistrement, aucune requête (chacune laisse une ligne au journal).
  const brouillonEstimable = enregistreA !== null ? brouillonId : null;
  const estimation = useEstimation(brouillonEstimable, cibleDeContrat(saisie));
  const messages = useMessagesTypes(false);
  const contexte = useContexte();
  const restant = estimation.data?.restant ?? null;

  // Écran quitté : une réponse tardive ne doit plus y ramener la personne.
  const affiche = useRef(true);
  useEffect(() => {
    affiche.current = true;
    return () => { affiche.current = false; };
  }, []);

  /** Le brouillon naît au premier enregistrement (vrai changement, ou « Continuer »), jamais à l'ouverture. */
  const assurerBrouillon = useCallback(async (): Promise<string> => {
    if (idRef.current !== null) return idRef.current;
    creationRef.current ??= creerBrouillon(saisieRef.current.nom.trim() === '' ? 'Nouvelle campagne' : saisieRef.current.nom).then((b) => {
      idRef.current = b.id;
      versionRef.current = b.version ?? 1;
      contenuConnu.current = empreinte(b);
      if (!affiche.current) return b.id;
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

  /** L'étape à enregistrer, s'il y en a une. */
  const aEnregistrer = useCallback(
    (): number | null => (arret.current ? null : [...enAttente.current.keys()].sort().find((n) => !sansMessage(n, saisieRef.current)) ?? null),
    [],
  );
  /** Une saisie de la personne n'est pas encore sur le serveur. */
  const saisieEnAttente = useCallback(() => !arret.current && [...enAttente.current.values()].includes(true), []);

  /** Refus de version : tout s'arrête et le bandeau le dit. */
  const siModifieAilleurs = useCallback((e: unknown) => {
    if (!estModifieAilleurs(e)) return;
    arret.current = true;
    setErreurSuite(null);
    setModifieAilleurs(true);
  }, []);

  const direRefus = useCallback((e: unknown) => {
    if (!arret.current) setErreurSuite(e instanceof SaisieIncomplete ? e.message : messageErreur(e, NON_ENREGISTRE)); // sinon le bandeau le dit
  }, []);

  const sauver = useCallback(
    async (numero: number, fermeture = false): Promise<void> => {
      if (minuterie.current !== null) {
        window.clearTimeout(minuterie.current);
        minuterie.current = null;
      }
      const saisi = enAttente.current.get(numero) === true ? 1 : 0;
      enVol.current += 1;
      saisieEnVol.current += saisi;
      const b = await enFile(async () => {
        if (arret.current) throw new Error('Modifié ailleurs, rechargez.');
        const id = await assurerBrouillon();
        const motif = motifIncomplet(numero, saisieRef.current);
        if (motif !== null) throw new SaisieIncomplete(motif);
        // Une saisie faite à partir d'ici remet l'étape en attente ; un refus aussi.
        const attendue = enAttente.current.get(numero);
        enAttente.current.delete(numero);
        try {
          const rendu = await enregistrerEtape(id, numero, contenuEtape(numero, saisieRef.current), versionRef.current, fermeture);
          versionRef.current = rendu.version ?? versionRef.current + 1;
          contenuConnu.current = empreinte(rendu);
          return rendu;
        } catch (e) {
          if (attendue !== undefined) enAttente.current.set(numero, attendue || enAttente.current.get(numero) === true);
          siModifieAilleurs(e);
          throw e;
        }
      }).finally(() => { enVol.current -= 1; saisieEnVol.current -= saisi; });
      setErreurSuite(null);
      // La cible vient d'être enregistrée : le serveur peut maintenant évaluer les exclusions.
      // Au message aussi : « déjà reçu ce message » se compte dès qu'il est choisi.
      if (numero === 1 || numero === 2) void client.invalidateQueries({ queryKey: ['envoi', 'estimation'] });
      setEnregistreA(heureDeParis(b.mis_a_jour_le));
      setAValider(b.statut === 'a_valider');
      setVersion((v) => v + 1);
    },
    [assurerBrouillon, enFile, client, siModifieAilleurs],
  );

  /** Attend ce qui part déjà, puis enregistre tout ce qui reste, y compris ce qui est saisi entre-temps. Échoue au premier refus. */
  const viderAttente = useCallback(async (): Promise<void> => {
    await file.current.catch(() => { /* Un refus remet l'étape en attente : retentée ci-dessous. */ });
    for (let n = aEnregistrer(); n !== null; n = aEnregistrer()) await sauver(n);
  }, [aEnregistrer, sauver]);

  /** Après un geste du serveur qui change la version (code, validation, annulation) : on la relit, sans jamais adopter un contenu non affiché. */
  const relire = useCallback(() => {
    void enFile(async () => {
      if (idRef.current === null || arret.current) return;
      const b = await lireBrouillon(idRef.current);
      if (contenuConnu.current !== null && empreinte(b) !== contenuConnu.current) {
        arret.current = true;
        setModifieAilleurs(true);
        return;
      }
      versionRef.current = b.version ?? versionRef.current;
      setAValider(b.statut === 'a_valider');
    }).catch(() => {
      // Version non relue : le prochain enregistrement sera refusé et le dira.
    });
  }, [enFile]);

  /** Le code part pour la version affichée. Même en échec, le serveur a pu faire avancer la version : elle est relue. */
  const demander = async (id: string) => {
    try {
      return await enFile(() => demanderCode(id, versionRef.current));
    } catch (e) {
      siModifieAilleurs(e);
      throw e;
    } finally {
      relire();
    }
  };

  const modifier = useCallback((patch: Partial<Saisie>, proposee = false) => {
    setSaisie((s) => appliquer(s, patch));
    enAttente.current.set(etapeRef.current, !proposee || enAttente.current.get(etapeRef.current) === true);
    setBloquants(null);
  }, []);

  // Enregistrement tout seul, un court instant après la dernière saisie (étapes 1 à 3).
  useEffect(() => {
    if (aEnregistrer() === null) return;
    if (minuterie.current !== null) window.clearTimeout(minuterie.current);
    minuterie.current = window.setTimeout(() => {
      minuterie.current = null;
      const n = aEnregistrer();
      if (n !== null) void sauver(n).catch(direRefus);
    }, DELAI_ENREGISTREMENT);
    return () => {
      if (minuterie.current !== null) window.clearTimeout(minuterie.current);
    };
  }, [saisie, sauver, aEnregistrer, direRefus]);

  // Page cachée (onglet changé, téléphone verrouillé) ou fermée : la saisie en attente part tout de suite.
  // À la fermeture, le navigateur prévient aussi tant que le serveur n'a pas répondu : un refus ne se verrait plus.
  useEffect(() => {
    const partir = () => {
      const n = aEnregistrer();
      if (n !== null) void sauver(n, true).catch(direRefus);
    };
    const siCachee = () => { if (document.visibilityState === 'hidden') partir(); };
    const prevenir = (e: BeforeUnloadEvent) => {
      if (saisieEnAttente() || saisieEnVol.current > 0) e.preventDefault();
      partir();
    };
    document.addEventListener('visibilitychange', siCachee);
    window.addEventListener('beforeunload', prevenir);
    window.addEventListener('pagehide', partir);
    return () => {
      document.removeEventListener('visibilitychange', siCachee);
      window.removeEventListener('beforeunload', prevenir);
      window.removeEventListener('pagehide', partir);
    };
  }, [aEnregistrer, saisieEnAttente, sauver, direRefus]);

  // Autre page de l'application : enregistrer d'abord ; en cas de refus, demander avant de perdre la saisie.
  useBlocker({
    enableBeforeUnload: false, // fait ci-dessus
    shouldBlockFn: async ({ current, next }) => {
      if (current.pathname === next.pathname || (aEnregistrer() === null && enVol.current === 0)) return false;
      const saisi = saisieEnAttente() || saisieEnVol.current > 0;
      try {
        await viderAttente();
        if (!arret.current) return false;
      } catch (e) {
        direRefus(e);
      }
      return saisi && !window.confirm(QUITTER);
    },
  });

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
  /**
   * Seul chemin d'une étape à l'autre (« Continuer », « Retour », frise) : la saisie en attente est enregistrée d'abord, à SON étape.
   * Refusée, on reste sur place et le motif est dit. `enregistrer` : « Continuer » marque l'étape faite même sans changement.
   */
  const changerEtape = (vers: number, enregistrer = false) => {
    if (!enregistrer && aEnregistrer() === null && enVol.current === 0) {
      aller(vers);
      return;
    }
    setErreurSuite(null);
    void (async () => {
      if (enregistrer) await sauver(etapeRef.current);
      await viderAttente();
      if (!arret.current) aller(vers);
    })().catch((e: unknown) => {
      if (!enregistrer && vers < etapeRef.current && !arret.current && !saisieEnAttente()) aller(vers);
      else direRefus(e);
    });
  };

  /** Repart de ce que le serveur a gardé ; rien de la saisie locale ne doit plus partir. */
  const recharger = () => {
    arret.current = true;
    void file.current.catch(() => undefined).then(() => { if (idRef.current !== null) onRecharger(idRef.current); });
  };

  // Au réseau, ou sans cible, tout se joue à l'étape 1 : ni message, ni départ, ni envoi.
  // Un domaine voulu sans boîte arrête aussi la frise à l'étape 3, comme « Continuer ».
  const sansBoite = domaineSansBoite(saisie);
  const accessible = estReseau(saisie) || saisie.cible === null ? 1 : sansBoite ? Math.min(3, plusLoin) : bloquants !== null && bloquants === 0 ? 5 : Math.min(4, plusLoin);

  const raisonGrisees =
    estReseau(saisie) ? 'une campagne au réseau se règle entièrement à l’étape 1.'
    : saisie.cible === null ? 'elles s’ouvrent quand la cible est choisie.'
    : sansBoite ? DOMAINE_SANS_BOITE.charAt(0).toLowerCase() + DOMAINE_SANS_BOITE.slice(1)
    : bloquants !== null && bloquants > 0 ? 'corrigez d’abord ce qui est marqué « Bloquant » à l’étape 4, Contrôle.'
    : 'terminez d’abord les étapes qui précèdent.';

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
      <Frise courante={etape} accessible={accessible} raison={raisonGrisees} onAller={changerEtape} />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
        <div ref={zoneEtape} tabIndex={-1} className="min-w-0 outline-none">
          {modifieAilleurs ? (
            <div role="alert" className="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
              <p className="min-w-0 flex-1">
                <strong className="font-semibold">Modifié ailleurs, rechargez.</strong> Ce brouillon a changé depuis que vous l’avez ouvert. Rien n’a été écrasé, mais votre dernière saisie n’est pas enregistrée.
              </p>
              <Button variant="primary" onClick={recharger}>Recharger</Button>
            </div>
          ) : null}
          {erreurSuite !== null ? (
            <div role="alert" className="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
              <p>{erreurSuite}</p>
              <div className="mt-2 flex flex-wrap gap-2">
                <Button variant="secondary" onClick={() => { void viderAttente().then(() => { setErreurSuite(null); }, direRefus); }}>Réessayer</Button>
                {brouillonId !== null ? <Button variant="ghost" onClick={recharger}>Reprendre la version enregistrée</Button> : null}
              </div>
            </div>
          ) : null}
          {etape <= 2 && messages.isError && messages.data === undefined ? (
            <div role="alert" className="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
              <p className="min-w-0 flex-1">Vos messages types n’ont pas pu être lus : vous en aurez besoin à l’étape 2. Votre saisie est gardée.</p>
              <Button variant="secondary" loading={messages.isFetching} onClick={() => { void messages.refetch(); }}>Réessayer</Button>
            </div>
          ) : null}
          <fieldset disabled={modifieAilleurs} className="min-w-0">
            {etape === 1 ? (
              <EtapeCible saisie={saisie} modifier={modifier} cibles={cibles} brouillonId={brouillonEstimable} rechoisir={rechoisirCible && saisie.cible === null} suite={() => { changerEtape(2, true); }} />
            ) : null}
            {etape === 2 ? (
              <EtapeMessage
                saisie={saisie}
                brouillonId={brouillonId}
                modifier={modifier}
                suite={() => { changerEtape(3, true); }}
                retour={() => { changerEtape(1); }}
              />
            ) : null}
            {etape === 3 ? (
              <EtapeDepart saisie={saisie} modifier={modifier} restant={restant ?? 0} suite={() => { changerEtape(4, true); }} retour={() => { changerEtape(2); }} />
            ) : null}
            {etape === 4 ? (
              <EtapeControles brouillonId={brouillonId} empreinte={String(version)} suite={() => { changerEtape(5); }} retour={() => { changerEtape(3); }} onBloquants={setBloquants} />
            ) : null}
            {etape === 5 && brouillonId !== null ? (
              <EtapeValidation
                brouillonId={brouillonId}
                saisie={saisie}
                restant={restant ?? 0}
                campagneDejaValidee={campagneId}
                annulableJusqua={brouillonInitial?.annulable_jusqua}
                maintenant={contexte.data?.maintenant}
                recuLe={contexte.dataUpdatedAt}
                aValider={aValider}
                retour={() => { changerEtape(4); }}
                onChangement={() => { setCampagneId(null); setVersion((v) => v + 1); relire(); }}
                demander={() => demander(brouillonId)}
              />
            ) : null}
          </fieldset>
        </div>
        <Recapitulatif saisie={saisie} restant={restant} nomsMessages={nomsMessages} enregistreA={enregistreA} jourDepart={jourDepart} />
      </div>
    </div>
  );
}
