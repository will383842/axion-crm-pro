/** Aperçu réel d'un message pour un destinataire choisi, en ordinateur ou en téléphone. */
import { useEffect, useState } from 'react';
import { isAxiosError } from 'axios';
import { Puces, CHAMP, Bloc } from '../../creation/composants';
import { apercuMessage, useExemples } from '../../creation/api';
import { cn } from '@/components/ui';

type Format = 'ordinateur' | 'telephone';

/** Texte refusé (422) : l'aperçu dit que ce message ne partira pas et quoi corriger, jamais un rendu inventé. */
function motifApercu(e: unknown): string {
  const motifs = isAxiosError<{ details?: { contenu?: string[] } }>(e) ? e.response?.data.details?.contenu : undefined;
  return motifs !== undefined && motifs.length > 0 ? `Ce message ne peut pas partir. ${motifs.join(' ')}` : 'L’aperçu n’a pas pu être préparé. Réessayez dans un instant.';
}

export function ApercuMessage({ objet, corps, blocInformation }: { objet: string; corps: string; blocInformation: boolean }) {
  const exemples = useExemples();
  const [format, setFormat] = useState<Format>('ordinateur');
  const [exempleId, setExempleId] = useState<string | undefined>(undefined);
  const [rendu, setRendu] = useState<{ objet: string; corps: string; de: string; pied: string | null } | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);
  // Le destinataire montré dans la liste est celui de l'aperçu, dès l'ouverture.
  const choisi = exempleId ?? exemples.data?.[0]?.id;

  // Objet ou texte vide : le serveur refuse (422). On n'appelle pas et on dit quoi faire.
  const vide = objet.trim() === '' || corps.trim() === '';

  useEffect(() => {
    if (vide) return;
    let annule = false;
    const minuterie = window.setTimeout(() => {
      apercuMessage({ objet, corps, bloc_information: blocInformation, ...(choisi ? { destinataire_exemple_id: choisi } : {}) })
        .then((r) => { if (!annule) { setRendu(r); setErreur(null); } })
        .catch((e: unknown) => { if (!annule) setErreur(motifApercu(e)); });
    }, 250);
    return () => { annule = true; window.clearTimeout(minuterie); };
  }, [vide, objet, corps, blocInformation, choisi]);

  return (
    <Bloc titre="Aperçu réel" etiquette="Aperçu réel">
      <Puces<Format>
        libelle="Format de l’aperçu"
        options={[{ id: 'ordinateur', libelle: 'Ordinateur' }, { id: 'telephone', libelle: 'Téléphone' }]}
        valeur={format}
        onChange={setFormat}
      />
      <div
        data-testid="apercu-mail"
        data-format={format}
        className={cn('mt-3 rounded-xl bg-slate-50 p-4 text-sm text-slate-900 ring-1 ring-slate-200', format === 'telephone' && 'mx-auto max-w-[320px]')}
      >
        {vide ? (
          <p className="text-slate-600">Écrivez l’objet et le texte pour voir l’aperçu.</p>
        ) : erreur !== null ? (
          <p role="alert" className="break-words text-rose-800">{erreur}</p>
        ) : rendu === null ? (
          <p className="text-slate-600">Préparation de l’aperçu…</p>
        ) : (
          <>
            <p className="text-xs text-slate-600">De : {rendu.de}</p>
            <p className="mt-1 break-words"><strong>Objet :</strong> {rendu.objet}</p>
            <hr className="my-3 border-slate-200" />
            <p className="whitespace-pre-wrap break-words">{rendu.corps}</p>
            {rendu.pied !== null ? (
              <p data-testid="apercu-pied" className="mt-3 whitespace-pre-wrap break-words border-t border-slate-200 pt-3 text-slate-700">{rendu.pied}</p>
            ) : (
              <p role="alert" className="mt-3 break-words text-rose-800">Identité de l’expéditeur incomplète : rien ne partira. Complétez-la dans Réglages, Identité de l’expéditeur.</p>
            )}
          </>
        )}
      </div>
      <div className="mt-3">
        <label htmlFor="voir-pour" className="mb-1 block text-xs font-medium text-slate-600">Voir pour</label>
        <select id="voir-pour" className={CHAMP} value={choisi ?? ''} onChange={(e) => { setExempleId(e.target.value); }}>
          {(exemples.data ?? []).map((x) => <option key={x.id} value={x.id}>{x.libelle}</option>)}
        </select>
      </div>
    </Bloc>
  );
}
