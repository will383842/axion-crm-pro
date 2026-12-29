/**
 * L8-F10 — « Boîtes d’envoi » : tuiles et quota du jour de chacune. F3-B2 : le propriétaire
 * (`workspaces.manage`) seul voit « Ajouter une boîte » (code de confirmation, puis mot de passe).
 */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { Button, EmptyState, KpiCard } from '@/components/ui';
import { useBoites, useChauffe, type Boite, type ListeBoites } from './composants/api';
import { AjoutBoite } from './composants/AjoutBoite';
import { Entete } from './composants/Entete';
import { Etats } from './composants/Etats';
import { BOUTON_TACTILE } from './composants/Formulaire';
import { LIBELLE_STATUT, nombre, pourcent } from './composants/format';
import { Jauge, PastilleFeu } from './composants/Pastilles';
import { useDroitsBoites } from './composants/permissions';
import { OngletsBoites } from './OngletsBoites';

function phrase(boites: Boite[]): string {
  const compte = (s: Boite['statut']) => boites.filter((b) => b.statut === s).length;
  const morceaux = [
    [compte('prete'), compte('prete') > 1 ? 'prêtes' : 'prête'],
    [compte('ralentie'), compte('ralentie') > 1 ? 'ralenties' : 'ralentie'],
    [compte('en_chauffe'), 'en chauffe'],
    [compte('suspendue'), compte('suspendue') > 1 ? 'suspendues' : 'suspendue'],
    [compte('inconnu'), 'à l’état inconnu'],
  ] as const;
  return morceaux.filter(([n]) => n > 0).map(([n, mot]) => `${n} ${mot}`).join(', ');
}

const BORNE = { boites: '', budget: ' (budget du jour)', plafond: ' (plafond du jour de l’espace)', arret: ' (envois arrêtés)' } as const;

/** « Possibles » : calculé par le serveur, le même nombre que dans Santé des envois. */
const possibles = (v: ListeBoites['volume_jour']): string => (v === undefined ? '— possibles' : `${nombre(v.possibles)} ${v.possibles > 1 ? 'possibles' : 'possible'}${BORNE[v.limite]}`);

function Tuile({ b }: { b: Boite }) {
  const ton = b.etat === 'ambre' ? 'warning' : b.etat === 'rouge' ? 'danger' : b.etat === 'vert' ? 'success' : 'info';
  return (
    <Link
      to="/envoi/boites/$boiteId"
      params={{ boiteId: b.id }}
      className="block rounded-xl bg-white p-4 ring-1 ring-slate-200 transition hover:ring-slate-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit"
    >
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <strong className="block break-all text-sm text-slate-900">{b.adresse}</strong>
          <span className="mt-1 inline-flex items-center gap-2 text-xs text-slate-600">
            <PastilleFeu etat={b.etat} /> {LIBELLE_STATUT[b.statut]}
          </span>
        </div>
      </div>
      <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
        <div><dt className="text-xs text-slate-500">Envoyés</dt><dd className="font-semibold text-slate-900">{b.envoyes_aujourdhui}/{b.quota_jour}</dd></div>
        <div><dt className="text-xs text-slate-500">Refus</dt><dd className="font-semibold text-slate-900">{b.taux_refus === null ? 'non mesuré' : pourcent(b.taux_refus)}</dd></div>
      </dl>
      <div className="mt-3">
        <Jauge libelle="Quota" valeur={b.envoyes_aujourdhui} max={Math.max(1, b.quota_jour)} texte={`${b.envoyes_aujourdhui} / ${b.quota_jour}`} ton={ton} />
      </div>
    </Link>
  );
}

export function BoitesPage() {
  const requete = useBoites();
  // D8 : la chauffe se suit par IP et domaine, pas par boîte : le même compte que la page « Chauffe ».
  const chauffe = useChauffe();
  const droits = useDroitsBoites();
  const [ajout, setAjout] = useState(false);
  const ajouter = droits.reactiver ? (
    <Button variant="primary" className={BOUTON_TACTILE} onClick={() => setAjout(true)}>Ajouter une boîte</Button>
  ) : undefined;
  return (
    <div>
      <Entete
        title="Boîtes d’envoi"
        phrase={requete.data && requete.data.data.length > 0 ? <><strong>{requete.data.data.length} boîte{requete.data.data.length > 1 ? 's' : ''}</strong> · {phrase(requete.data.data)}.</> : undefined}
        actions={ajouter}
      />
      <OngletsBoites />
      <p role="note" className="mb-3 text-sm text-slate-600">
        Une boîte ajoutée ici est créée suspendue : elle n’envoie rien. Pour la réactiver, ouvrez-la, puis « Réactiver » (réservé au propriétaire),
        quand son domaine est prêt. La boîte fourre-tout, qui ne sert qu’à recevoir les retours, reste suspendue.
      </p>
      <Etats
        requete={requete}
        contexte="les boîtes d’envoi"
        estVide={(d) => d.data.length === 0}
        vide={<EmptyState title="Aucune boîte d’envoi" description="Le propriétaire de l’espace peut ajouter une boîte avec le bouton « Ajouter une boîte »." />}
      >
        {({ data: boites, volume_jour }) => (
          <>
            <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4">
              <KpiCard label="Boîtes" value={boites.length} sublabel={`${new Set(boites.map((b) => b.domaine_id)).size} domaines`} tone="sky" />
              <KpiCard label="Prêtes" value={boites.filter((b) => b.statut === 'prete').length} tone="emerald" />
              <KpiCard label="Ralenties" value={boites.filter((b) => b.statut === 'ralentie').length} tone="amber" />
              <KpiCard label="En chauffe" value={chauffe.data ? chauffe.data.ressources.length : '—'} sublabel="IP et domaines · voir la chauffe" tone="sky" />
            </div>
            <p className="mb-3 text-xs text-slate-600">
              Aujourd’hui : {nombre(boites.reduce((n, b) => n + b.envoyes_aujourdhui, 0))} envoyés sur {possibles(volume_jour)}.
            </p>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
              {boites.map((b) => <Tuile key={b.id} b={b} />)}
            </div>
          </>
        )}
      </Etats>
      <AjoutBoite ouvert={ajout} fermer={() => setAjout(false)} />
    </div>
  );
}
