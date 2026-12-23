/**
 * V2-36e — campagne au réseau (flux « reseau », choisi par le serveur) : critères, compte, texte gardé en direct, validation
 * humaine journalisée. Aucun envoi n'est déclenché : la campagne reste un brouillon.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { api } from '@/lib/api';
import { CompteurApporteurs, CriteresApporteurs } from '@/features/audiences/apporteurs/CriteresApporteurs';
import { corpsSegment, motifApporteurs, useCompteApporteurs, type Segment } from '@/features/audiences/apporteurs/criteres';
import { CHAMP } from './composants';
import { useEstimation } from './api';
import { segmentDe, type Saisie } from './saisie';

const DELAI_GARDE = 400;

function useGardeContenu(texte: string) {
  const [lu, setLu] = useState(texte);
  useEffect(() => {
    const t = window.setTimeout(() => { setLu(texte); }, DELAI_GARDE);
    return () => { window.clearTimeout(t); };
  }, [texte]);
  const q = useQuery({
    queryKey: ['reseau-controle', lu],
    enabled: lu.trim() !== '',
    retry: false,
    queryFn: async () => (await api.post<{ data: { refus: string | null } }>('/crm/reseau-segments/controle-contenu', { texte: lu })).data.data.refus,
  });
  return { refus: lu.trim() === '' ? null : q.data, erreur: q.error, aJour: lu === texte && (lu.trim() === '' || q.data !== undefined) };
}

/** « Tout le monde » : deux flux distincts, comptés à part. La validation d'ensemble n'est pas ouverte, et on le dit. */
function ToutLeMonde({ brouillonId, segment }: { brouillonId: string | null; segment: Segment }) {
  const contacts = useEstimation(brouillonId, { type: 'tous', reference: 'tous', libelle: 'Tous les contacts du CRM' });
  return (
    <div className="space-y-3">
      <p className="text-sm text-slate-900" data-testid="compte-contacts">
        {contacts.isError ? (
          'Contacts du CRM : compte indisponible.'
        ) : (
          <>Contacts du CRM (flux « prospection ») : <strong>{contacts.data?.restant.toLocaleString('fr-FR') ?? '…'}</strong> fiche(s) après oppositions.</>
        )}
      </p>
      <CompteurApporteurs segment={segment} />
      <p role="note" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
        Cette campagne reste en brouillon : l’envoi aux deux publics n’est pas encore branché (les doublons entre les deux flux ne sont pas retirés).
        Pour valider, créez une campagne « Tous les contacts du CRM » et une campagne « Tous les apporteurs ».
      </p>
    </div>
  );
}

function Lettre({ saisie, modifier, segment }: { saisie: Saisie; modifier: (patch: Partial<Saisie>) => void; segment: Segment }) {
  const garde = useGardeContenu(saisie.texte);
  const compte = useCompteApporteurs(segment);
  const valider = useMutation({
    mutationFn: async () =>
      (await api.post<{ data: { id: number; compte: number } }>('/crm/reseau-segments/validations', { nom: saisie.nom.trim(), texte: saisie.texte, ...corpsSegment(segment) })).data.data,
  });
  // Tout changement rend la validation précédente caduque à l'écran.
  const { reset } = valider;
  const empreinte = JSON.stringify([saisie.nom, saisie.texte, corpsSegment(segment)]);
  useEffect(() => { reset(); }, [empreinte, reset]);

  const motif =
    saisie.nom.trim() === '' ? 'Donnez un nom à la campagne.'
    : saisie.texte.trim() === '' ? 'Écrivez le texte de la lettre.'
    : garde.erreur !== null ? motifApporteurs(garde.erreur)
    : !garde.aJour ? 'Vérification du texte en cours…'
    : typeof garde.refus === 'string' ? 'Le texte est refusé par la garde de contenu.'
    : compte.data === undefined ? 'Le nombre de destinataires n’est pas connu.'
    : compte.data.compte === 0 ? 'Aucun destinataire : rien ne se valide.'
    : null;

  return (
    <div className="space-y-3">
      <CompteurApporteurs segment={segment} />
      <div>
        <label htmlFor="texte-reseau" className="mb-1 block text-xs font-medium text-slate-600">Texte de la lettre du réseau</label>
        <textarea
          id="texte-reseau"
          className={`${CHAMP} min-h-40`}
          value={saisie.texte}
          maxLength={20000}
          aria-describedby="texte-reseau-garde"
          aria-invalid={typeof garde.refus === 'string'}
          onChange={(e) => { modifier({ texte: e.target.value }); }}
        />
        <p id="texte-reseau-garde" aria-live="polite" className="mt-1 text-xs text-slate-600">
          {typeof garde.refus === 'string' ? (
            <span className="text-red-700">Contenu refusé (« {garde.refus} ») : ni objectif, ni obligation, ni avantage d’argent, ni barème.</span>
          ) : (
            'Information, animation ou proposition facultative seulement. Une relecture humaine reste nécessaire.'
          )}
        </p>
      </div>
      {valider.isError ? <p role="alert" className="text-sm text-red-700">{motifApporteurs(valider.error)}</p> : null}
      {valider.data !== undefined ? (
        <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">
          Validation journalisée (n° {valider.data.id}) pour {valider.data.compte} destinataire(s). Aucun message n’est parti : la campagne reste un brouillon.
        </p>
      ) : null}
      <div className="flex flex-wrap items-center gap-3">
        <Button type="button" variant="primary" loading={valider.isPending} disabled={motif !== null || valider.data !== undefined} onClick={() => { valider.mutate(); }}>
          Valider (journalisé, sans envoi)
        </Button>
        {motif !== null ? <span className="text-sm text-slate-600">{motif}</span> : null}
      </div>
    </div>
  );
}

export function PublicReseau({ saisie, modifier, brouillonId }: { saisie: Saisie; modifier: (patch: Partial<Saisie>) => void; brouillonId: string | null }) {
  const segment = segmentDe(saisie);
  return (
    <div className="mt-4 space-y-3">
      <p className="text-sm text-slate-700">Flux « réseau » : choisi automatiquement pour les apporteurs.</p>
      {saisie.public === 'segment' ? <CriteresApporteurs segment={segment} changer={(s) => { modifier({ criteres: s.criteres, periode: s.periode }); }} /> : null}
      {saisie.public === 'tout' ? <ToutLeMonde brouillonId={brouillonId} segment={segment} /> : <Lettre saisie={saisie} modifier={modifier} segment={segment} />}
    </div>
  );
}
