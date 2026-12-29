/**
 * V2-36e — campagne au réseau (flux « reseau », choisi par le serveur) : critères, compte, objet et texte gardés en direct, validation
 * humaine journalisée. Aucun envoi n'est déclenché : la campagne reste un brouillon.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { api } from '@/lib/api';
import { CompteurApporteurs } from '@/features/audiences/apporteurs/CriteresApporteurs';
import { corpsSegment, motifApporteurs, useCompteApporteurs, type Segment } from '@/features/audiences/apporteurs/criteres';
import { CHAMP } from './composants';
import { useEstimation } from './api';
import { segmentDe, type Saisie } from './saisie';

const DELAI_GARDE = 400;

/** `champ` = 'objet' : le serveur applique la règle de l'objet, la même qu'à la validation. */
function useGardeContenu(texte: string, champ?: 'objet') {
  const [lu, setLu] = useState(texte);
  useEffect(() => {
    const t = window.setTimeout(() => { setLu(texte); }, DELAI_GARDE);
    return () => { window.clearTimeout(t); };
  }, [texte]);
  const q = useQuery({
    queryKey: ['reseau-controle', champ ?? 'texte', lu],
    enabled: lu.trim() !== '',
    retry: false,
    queryFn: async () => (await api.post<{ data: { refus: string | null; motif?: string | null } }>('/crm/reseau-segments/controle-contenu', { texte: lu, champ })).data.data,
  });
  const lue = lu.trim() === '' ? null : q.data;
  return { refus: lue === null ? null : lue?.refus, motif: lue?.motif, erreur: q.error, aJour: lu === texte && (lu.trim() === '' || q.data !== undefined) };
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
          <>Contacts du CRM (flux « prospection ») : <strong>{contacts.data?.restant.toLocaleString('fr-FR') ?? '…'}</strong> {(contacts.data?.restant ?? 0) > 1 ? 'fiches' : 'fiche'} après oppositions.</>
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
  const gardeObjet = useGardeContenu(saisie.objet, 'objet');
  const compte = useCompteApporteurs(segment);
  const valider = useMutation({
    mutationFn: async () =>
      (await api.post<{ data: { id: number; compte: number } }>('/crm/reseau-segments/validations', { nom: saisie.nom.trim(), objet: saisie.objet.trim(), texte: saisie.texte, ...corpsSegment(segment) })).data.data,
  });
  // Tout changement rend la validation précédente caduque à l'écran.
  const { reset } = valider;
  const empreinte = JSON.stringify([saisie.nom, saisie.objet, saisie.texte, corpsSegment(segment)]);
  useEffect(() => { reset(); }, [empreinte, reset]);

  const motif =
    saisie.nom.trim() === '' ? 'Donnez un nom à la campagne.'
    : saisie.objet.trim() === '' ? 'Écrivez l’objet de l’e-mail.'
    : saisie.texte.trim() === '' ? 'Écrivez le texte de la lettre.'
    : (gardeObjet.erreur ?? garde.erreur) !== null ? motifApporteurs(gardeObjet.erreur ?? garde.erreur)
    : !gardeObjet.aJour || !garde.aJour ? 'Vérification du texte en cours…'
    : typeof gardeObjet.refus === 'string' ? 'L’objet est refusé par la garde de contenu.'
    : typeof garde.refus === 'string' ? 'Le texte est refusé par la garde de contenu.'
    : compte.data === undefined ? 'Le nombre de destinataires n’est pas connu.'
    : compte.data.compte === 0 ? 'Aucun destinataire : rien ne se valide.'
    : null;

  return (
    <div className="space-y-3">
      <CompteurApporteurs segment={segment} />
      <div>
        <label htmlFor="objet-reseau" className="mb-1 block text-xs font-medium text-slate-600">Objet de l’e-mail</label>
        <input
          id="objet-reseau"
          type="text"
          className={CHAMP}
          value={saisie.objet}
          maxLength={300}
          aria-describedby="objet-reseau-garde"
          aria-invalid={typeof gardeObjet.refus === 'string'}
          onChange={(e) => { modifier({ objet: e.target.value }); }}
        />
        <p id="objet-reseau-garde" aria-live="polite" className="mt-1 text-sm text-red-700">
          {typeof gardeObjet.refus === 'string' ? (gardeObjet.motif ?? `Objet refusé (« ${gardeObjet.refus} ») : mêmes règles que pour le texte.`) : null}
        </p>
      </div>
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
        <p id="texte-reseau-garde" aria-live="polite" className="mt-1 text-sm text-slate-600">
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
          Validation journalisée (n° {valider.data.id}) pour {valider.data.compte} {valider.data.compte > 1 ? 'destinataires' : 'destinataire'}. Aucun message n’est parti : la campagne reste un brouillon.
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
      {saisie.public === 'tout' ? <ToutLeMonde brouillonId={brouillonId} segment={segment} /> : <Lettre saisie={saisie} modifier={modifier} segment={segment} />}
    </div>
  );
}
