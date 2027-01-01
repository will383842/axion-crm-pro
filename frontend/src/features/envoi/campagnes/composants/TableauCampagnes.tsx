/**
 * DM2-CAM — tableau des campagnes. Sur grand écran, une table ; en dessous,
 * une carte par campagne (aucun défilement horizontal). Les rôles ARIA sont
 * posés à la main : l'affichage change, la structure lue ne change pas.
 */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { StatusPill } from '@/components/ui';
import type { Campagne } from '../api';
import { BarreProgression } from './BarreProgression';
import { GestesCampagne } from './GestesCampagne';
import { dateRelative, estEnAttente, messagesEnvoyes, phraseBlocage, STATUT_LIBELLE, STATUT_FORME, STATUT_TON, texteDomaine } from './libelles';

const GRILLE = 'xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1.8fr)_6.5rem_minmax(0,1.1fr)_6rem_6.5rem_minmax(0,1.7fr)]';
const BOUTON_LIEN =
  'inline-flex h-9 items-center justify-center rounded-lg bg-white px-4 text-sm font-medium text-slate-900 shadow-sm ring-1 ring-slate-200 hover:bg-slate-50 max-md:h-11';

function Reponses({ c }: { c: Campagne }) {
  if (c.envoyes === 0) return <span className="text-slate-500">—</span>;
  const interessees = c.reponses_interessees;
  return (
    <span>
      <strong className="font-semibold text-slate-900">{c.reponses}</strong>
      {interessees > 0 ? <span className="text-slate-600"> ({interessees} {interessees > 1 ? 'intéressées' : 'intéressée'})</span> : null}
    </span>
  );
}

/** B8-B : pastille « Bloquée » + raison en texte (lisible sans couleur) + lien vers le suivi. Rien si `blocage` est nul. */
function Blocage({ c }: { c: Campagne }) {
  if (c.blocage === null || c.blocage === undefined) return null;
  return (
    <p id={`blocage-${String(c.id)}`} data-testid="blocage-ligne" className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-slate-700">
      <StatusPill tone={estEnAttente(c.blocage.code) ? 'warning' : 'danger'}>{estEnAttente(c.blocage.code) ? 'Retenue' : 'Bloquée'}</StatusPill>
      <span>{estEnAttente(c.blocage.code) ? c.blocage.message : phraseBlocage(c.blocage.code)}</span>
      <Link to="/envoi/campagnes/$campagneId" params={{ campagneId: String(c.id) }} className="font-medium text-produit underline" aria-label={`Voir pourquoi : ${c.nom}`}>
        Voir pourquoi
      </Link>
    </p>
  );
}

export function TableauCampagnes({ campagnes, maintenant, recuLe }: { campagnes: readonly Campagne[]; maintenant: string; recuLe?: number | undefined }) {
  // Filtre « Bloquées » : côté écran, sur la page chargée seulement.
  const [seulementBloquees, setSeulementBloquees] = useState(false);
  const nbBloquees = campagnes.filter((c) => c.blocage !== null && c.blocage !== undefined).length;
  const visibles = seulementBloquees ? campagnes.filter((c) => c.blocage !== null && c.blocage !== undefined) : campagnes;
  return (
    <>
      <div className="mb-2 flex items-center gap-3">
        <button
          type="button"
          aria-pressed={seulementBloquees}
          onClick={() => setSeulementBloquees((v) => !v)}
          className="inline-flex h-9 items-center rounded-full px-3 text-sm font-medium text-slate-800 ring-1 ring-slate-300 hover:bg-slate-50 aria-pressed:bg-slate-900 aria-pressed:text-white max-md:h-11"
        >
          Bloquées ({nbBloquees})
        </button>
      </div>
      {seulementBloquees && visibles.length === 0 ? (
        <p role="status" className="rounded-xl bg-white px-4 py-6 text-sm text-slate-700 ring-1 ring-slate-200">
          Aucune campagne bloquée sur cette page.
        </p>
      ) : (
        <Table campagnes={visibles} maintenant={maintenant} recuLe={recuLe} />
      )}
    </>
  );
}

function Table({ campagnes, maintenant, recuLe }: { campagnes: readonly Campagne[]; maintenant: string; recuLe?: number | undefined }) {
  return (
    <div role="table" aria-label="Campagnes" className="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
      <div role="row" className={`hidden gap-3 border-b border-slate-100 bg-slate-50 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500 xl:grid ${GRILLE}`}>
        <div role="columnheader">Campagne</div>
        <div role="columnheader">Domaine et public</div>
        <div role="columnheader">Statut</div>
        <div role="columnheader">Progression</div>
        <div role="columnheader">Réponses</div>
        <div role="columnheader">Prochain envoi</div>
        <div role="columnheader">Actions</div>
      </div>
      <div role="rowgroup" className="divide-y divide-slate-100">
        {campagnes.map((c) => {
          const id = String(c.id);
          const prochain = (c.statut === 'en_cours' || c.statut === 'programmee') && c.prochain_envoi_le !== null ? dateRelative(c.prochain_envoi_le, maintenant) : '—';
          // Seul un brouillon mène à l'assistant ; « à valider » retourne au suivi.
          const lien =
            c.statut === 'brouillon' ? (
              <Link to="/envoi/campagnes/nouvelle" search={{ brouillon: id }} className={BOUTON_LIEN} aria-label={`Ouvrir : ${c.nom}`}>
                Ouvrir
              </Link>
            ) : c.statut === 'a_valider' ? (
              <Link to="/envoi/campagnes/$campagneId" params={{ campagneId: id }} className={BOUTON_LIEN} aria-label={`Relire et valider : ${c.nom}`}>
                Relire et valider
              </Link>
            ) : null;
          return (
            <div key={id} role="row" className={`grid gap-x-3 gap-y-2 px-4 py-3 text-sm ${GRILLE} xl:items-center`}>
              <div role="cell" className="min-w-0">
                <Link to="/envoi/campagnes/$campagneId" params={{ campagneId: id }} className="font-semibold text-produit hover:underline">
                  {c.nom}
                </Link>
                <Blocage c={c} />
              </div>
              <div role="cell" className="min-w-0 break-words text-slate-700">
                <span className="block">
                  <span className="mr-1 whitespace-nowrap text-xs text-slate-500">Domaine :</span>
                  <span>{texteDomaine(c.domaine)}</span>
                </span>
                <span className="block">
                  <span className="mr-1 whitespace-nowrap text-xs text-slate-500">Public :</span>
                  <span>{c.cible.libelle}</span>
                  {c.cible.total > 0 ? <span className="text-slate-500"> · {c.cible.total.toLocaleString('fr-FR')}</span> : null}
                </span>
              </div>
              <div role="cell">
                <StatusPill tone={STATUT_TON[c.statut]} forme={STATUT_FORME[c.statut]} pulse={c.statut === 'en_cours'}>
                  {STATUT_LIBELLE[c.statut]}
                </StatusPill>
                {c.statut === 'programmee' ? <span className="mt-0.5 block text-xs font-medium text-amber-800">À lancer</span> : null}
              </div>
              <div role="cell" className="min-w-0">
                <span className="mb-1 block text-xs text-slate-500 xl:hidden">Progression</span>
                <BarreProgression touches={c.touches} total={c.total} nom={c.nom} />
                {c.envoyes > 0 ? <span className="mt-0.5 block text-xs text-slate-500">{messagesEnvoyes(c.envoyes)}</span> : null}
              </div>
              <div role="cell">
                <span className="mr-1 text-xs text-slate-500 xl:hidden">Réponses :</span>
                <Reponses c={c} />
              </div>
              <div role="cell" className="text-slate-700">
                <span className="mr-1 text-xs text-slate-500 xl:hidden">Prochain envoi :</span>
                {prochain}
              </div>
              <div role="cell">
                <GestesCampagne campagne={c} maintenant={maintenant} recuLe={recuLe} variante="ligne" avant={lien} blocage={c.blocage && !estEnAttente(c.blocage.code) ? { idRaison: `blocage-${id}` } : null} />
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}
