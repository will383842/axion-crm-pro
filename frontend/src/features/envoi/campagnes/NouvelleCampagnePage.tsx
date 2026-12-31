/**
 * Nouvelle campagne : l'assistant en 5 étapes (cible, message, quand,
 * vérification, lancement). Pré-remplie par `?etiquette=`, `?audience=` ou `?entreprise=`,
 * reprise d'un brouillon par `?brouillon=`. Lot DM2-ASS.
 * V2-36f — arrivée depuis la console du site : `?public=apporteurs&origine=console`.
 */
import { useState } from 'react';
import { Link, Navigate, useSearch } from '@tanstack/react-router';
import { Tags } from 'lucide-react';
import { Button, EmptyState, PageHeader, QueryErrorState, Skeleton } from '@/components/ui';
import { NOM_DU_PRODUIT, useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { estArrivee, rechercheNettoyee } from '@/lib/arrivee-console';
import { useMesPermissions } from '@/lib/permissions';
import { Assistant } from '../creation/Assistant';
import { PorteReseau } from '../creation/PorteReseau';
import { AUDIENCE_VALIDE, useBrouillon, useCibles, useRechercheCibles } from '../creation/api';

function texte(valeur: unknown): string | null {
  return typeof valeur === 'string' || typeof valeur === 'number' ? String(valeur) : null;
}

export function NouvelleCampagnePage() {
  const produit = useProduitCourant();
  const brute: Record<string, unknown> = useSearch({ strict: false });
  const recherche: Record<string, unknown> = estArrivee(brute) ? { ...rechercheNettoyee(brute) } : brute;
  // Lus une fois : l'adresse change ensuite (le brouillon s'y ajoute) sans rien recharger.
  const [etiquette] = useState(() => texte(recherche['etiquette']));
  const [entreprise] = useState(() => texte(recherche['entreprise']));
  const [audience] = useState(() => {
    const a = texte(recherche['audience']);
    return a !== null && AUDIENCE_VALIDE.test(a) ? a : null;
  });
  const [idBrouillon, setIdBrouillon] = useState(() => texte(recherche['brouillon']));

  // Arrivée de la console, sauf brouillon déjà commencé : celui-ci porte son propre public.
  const [arrivee] = useState(() => recherche['public'] === 'apporteurs' && idBrouillon === null);
  const [auReseau, setAuReseau] = useState(arrivee);
  const cibles = useCibles(entreprise, audience);
  // « Recharger » après une modification faite ailleurs : le brouillon est relu et l'assistant repart de ce qu'il contient.
  const [lecture, setLecture] = useState(0);
  const brouillon = useBrouillon(idBrouillon, lecture);

  // L'étiquette de l'adresse peut être hors des 50 premières : elle est alors lue à part.
  const horsListe = etiquette !== null && cibles.data !== undefined && !cibles.data.some((c) => c.type === 'etiquette' && c.reference === etiquette);
  const demandee = useRechercheCibles('etiquette', '', etiquette, horsListe);

  const sansDroit = useMesPermissions().refuse('gererEspace');

  const entete = (
    <PageHeader
      title="Nouvelle campagne"
      surTitre={NOM_DU_PRODUIT[produit]}
      subtitle={
        <>
          Étiquette, segment ou liste · 5 étapes · <strong className="font-semibold text-slate-700">rien ne part seul</strong>.
        </>
      }
    />
  );

  if (sansDroit) {
    return (
      <div>
        {entete}
        <EmptyState title="Réservé au propriétaire" description="Seul le propriétaire de l’espace peut créer une campagne." action={<Link to="/envoi/campagnes" className="text-sm font-medium text-produit underline">Voir les campagnes</Link>} />
      </div>
    );
  }
  // Une relecture en panne ne ferme pas l'assistant ouvert : sa saisie serait perdue.
  if ((cibles.isError && cibles.data === undefined) || (brouillon.isError && brouillon.data === undefined)) {
    return (
      <div>
        {entete}
        <QueryErrorState
          error={cibles.error ?? brouillon.error}
          contexte="la création de campagne"
          onRetry={() => {
            void cibles.refetch();
            void brouillon.refetch();
          }}
        />
      </div>
    );
  }
  if (cibles.isPending || (idBrouillon !== null && brouillon.isPending) || (horsListe && demandee.isLoading)) {
    return (
      <div>
        {entete}
        <div role="status" aria-label="Chargement en cours" className="space-y-3">
          <Skeleton className="h-12 w-full" />
          <Skeleton className="h-72 w-full" />
        </div>
      </div>
    );
  }
  if (cibles.data.length === 0 && !auReseau && idBrouillon === null) {
    return (
      <div>
        {entete}
        <EmptyState
          icon={<Tags />}
          title="Rien à cibler"
          description="Créez un segment, une liste ou une étiquette dans le CRM pour pouvoir écrire à des personnes."
          action={
            <div className="flex flex-wrap justify-center gap-2">
              <Link to="/audiences" className="inline-flex h-9 items-center rounded-lg bg-produit px-4 text-sm font-medium text-white hover:bg-produit-fonce">Ouvrir les segments</Link>
              <Button variant="secondary" onClick={() => { setAuReseau(true); }}>Écrire aux apporteurs</Button>
            </div>
          }
        />
      </div>
    );
  }

  // Déjà validée : l'assistant n'a plus rien à lui faire. Sa fiche porte « Lancer » et, pendant 5 minutes, « Annuler la validation ».
  if (brouillon.data?.campagne_id) {
    return <Navigate to="/envoi/campagnes/$campagneId" params={{ campagneId: brouillon.data.campagne_id }} replace />;
  }

  const cibleInitiale =
    (etiquette !== null ? [...cibles.data, ...(demandee.data ?? [])].find((c) => c.type === 'etiquette' && c.reference === etiquette) : undefined) ??
    (audience !== null ? cibles.data.find((c) => c.type === 'audience' && c.reference === audience) : undefined) ??
    (entreprise !== null ? cibles.data.find((c) => c.type === 'carnet') : undefined) ??
    null;

  const assistant = (
    <Assistant
      key={lecture}
      cibles={cibles.data}
      brouillonInitial={brouillon.data ?? null}
      cibleInitiale={cibleInitiale}
      {...(auReseau ? { publicInitial: 'apporteurs' as const } : {})}
      onRecharger={(id) => { setIdBrouillon(id); setLecture((n) => n + 1); }}
    />
  );
  return (
    <div>
      {entete}
      {arrivee ? <PorteReseau>{assistant}</PorteReseau> : assistant}
    </div>
  );
}
