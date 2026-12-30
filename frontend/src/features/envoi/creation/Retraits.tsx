/** Aperçu avant l'envoi : les fiches non écrites en 6 lignes, le détail au clic, et « Voir 20 exemples » (calculés à la demande, jamais gardés). */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { ChevronRight } from 'lucide-react';
import { api } from '@/lib/api';
import { messageErreur } from '../infrastructure/composants/format';
import { lignesDeRetrait } from './motifs';
import type { Cible } from './api';

interface Exemple {
  entreprise: string | null;
  ville: string | null;
  personne: string | null;
  adresse: string | null;
}

/** Monté avec une clé qui suit la cible et ses comptes : des exemples périmés ne restent jamais à l'écran. */
export function VoirExemples({ brouillonId, cible, motif, nom }: { brouillonId: string; cible: Cible; motif: string; nom: string }) {
  const [ouvert, setOuvert] = useState(false);
  const lecture = useMutation({
    mutationFn: async () => (await api.post<{ data: Exemple[] }>(`/envoi/brouillons/${brouillonId}/cible/exemples`, { type: cible.type, reference: cible.reference, motif })).data.data,
  });

  return (
    <div>
      <button
        type="button"
        className="min-h-11 rounded-lg px-1 text-sm font-semibold text-produit underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-produit"
        aria-expanded={ouvert}
        aria-label={`${ouvert ? 'Masquer' : 'Voir 20'} exemples : ${nom}`}
        onClick={() => { if (!ouvert) lecture.mutate(); setOuvert(!ouvert); }}
      >
        {ouvert ? 'Masquer les exemples' : 'Voir 20 exemples'}
      </button>
      {!ouvert ? null : lecture.isPending ? (
        <p className="text-sm text-slate-600">Lecture en cours…</p>
      ) : lecture.isError ? (
        <p role="alert" className="text-sm text-rose-800">{messageErreur(lecture.error, 'Les exemples n’ont pas pu être lus.')}</p>
      ) : lecture.data?.length === 0 ? (
        <p className="text-sm text-slate-600">Aucun exemple à montrer.</p>
      ) : (
        <ul aria-label={`Exemples : ${nom}`} className="mt-1 space-y-1 text-sm text-slate-700">
          {(lecture.data ?? []).map((x, i) => (
            <li key={i} className="break-words">
              <strong className="font-semibold text-slate-900">{x.entreprise ?? 'Fiche retirée'}</strong>
              {[x.ville, x.personne, x.adresse].filter((v) => v !== null && v !== '').map((v) => ` · ${v}`).join('')}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export function Retraits({ exclusions, brouillonId, cible, version }: { exclusions: Record<string, number>; brouillonId: string; cible: Cible; version: string }) {
  const lignes = lignesDeRetrait(exclusions);
  if (lignes.length === 0) return null;
  return (
    <ul aria-label="Raisons des retraits" className="mt-1">
      {lignes.map((l) => (
        <li key={l.cle}>
          <details className="group">
            <summary className="flex min-h-11 cursor-pointer items-center text-sm text-slate-900 focus-visible:outline-2 focus-visible:outline-produit">
              <ChevronRight className="mr-1 h-4 w-4 shrink-0 text-slate-600 transition-transform group-open:rotate-90" aria-hidden />
              <span>{l.libelle} : <strong>{l.total.toLocaleString('fr-FR')}</strong></span>
            </summary>
            <ul className="mb-2 space-y-1 border-l-2 border-slate-200 pl-3">
              {l.raisons.map((r) => (
                <li key={r.cle}>
                  <p className="text-sm text-slate-600">{r.libelle} ({r.total.toLocaleString('fr-FR')})</p>
                  {r.exemples === null ? null : <VoirExemples key={`${version}:${r.exemples}`} brouillonId={brouillonId} cible={cible} motif={r.exemples} nom={r.libelle} />}
                </li>
              ))}
            </ul>
          </details>
        </li>
      ))}
    </ul>
  );
}
