/** L'aperçu d'un podcast : écrire, noter le contact, ses coordonnées publiées et ses repères. Rien n'est envoyé d'ici. */
import type { ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { BoutonContactPris } from '@/components/contacts/BoutonContactPris';
import { BoutonCopier } from '@/components/contacts/BoutonCopier';
import { EcrireA } from '@/components/contacts/EcrireA';
import { adresseDeSite, lienAppel } from '@/components/contacts/liens';
import type { Canal } from '@/components/contacts/types';
import { QueryErrorState } from '@/components/ui';
import { api } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { audioOuVideo, jour, nouveaute, region, type ContactPublie } from '../Podcasts';
import type { LignePodcast } from './ecran';

interface FichePodcast { data: { podcast?: { contact_publie?: ContactPublie | null } | null } }

const LIEN = 'font-semibold text-produit underline underline-offset-2 max-md:inline-flex max-md:min-h-11 max-md:items-center';
const NOMS: Partial<Record<Canal, string>> = { youtube: 'Chaîne YouTube', linkedin: 'LinkedIn', email: 'e-mail', telephone: 'téléphone' };

export function ApercuPodcast({ ligne }: { ligne: LignePodcast }) {
  const client = useQueryClient();
  const canaux = ligne.canaux ?? {};
  const fiche = useQuery<FichePodcast>({
    queryKey: ['media', 'apercu', ligne.id],
    queryFn: async ({ signal }) => refuserDegrade((await api.get<FichePodcast>(`/media/${ligne.id}`, { signal })).data),
    enabled: canaux.email?.etat === 'a_demander',
  });
  // Un contact publié opposé ferme tous les moyens à la fois.
  const refuse = canaux.youtube?.etat === 'oppose';
  const publie = fiche.data?.data.podcast?.contact_publie;
  const email = canaux.email?.etat === 'ouvert' ? canaux.email.valeur
    : canaux.email?.etat === 'a_demander' ? publie?.email ?? publie?.autres_emails?.split(' ')[0] : undefined;
  const ouvert = (canal: Canal): string | undefined => (canaux[canal]?.etat === 'ouvert' ? canaux[canal].valeur : undefined);
  const masques = (Object.keys(canaux) as Canal[]).filter((c) => canaux[c]?.etat === 'masque').map((c) => NOMS[c]);
  const p = ligne.podcast;

  const web = (canal: 'linkedin' | 'youtube', nom: string): ReactNode => {
    const href = adresseDeSite(ouvert(canal) ?? '');
    if (!ouvert(canal) || href === null) return null;
    return (
      <li className="flex flex-wrap items-center justify-between gap-2">
        <span className="min-w-0 break-all">{href.replace(/^https?:\/\/(www\.)?/, '')}{canaux[canal]?.a_verifier ? ' (à vérifier)' : ''}</span>
        <a href={href} target="_blank" rel="noopener noreferrer" className={LIEN} aria-label={`Ouvrir ${nom} de ${ligne.name}`}>Ouvrir</a>
      </li>
    );
  };
  const faits: [string, ReactNode][] = [
    ['Animateur', ligne.animateur ?? '—'],
    ['Audio ou vidéo', audioOuVideo(p?.format, p?.video)],
    ['Sujet', p?.activite ?? '—'],
    ['Nouveau', nouveaute(p)],
    ['Premier épisode', jour(p?.premier_episode)],
    ['Dernier épisode', jour(p?.dernier_episode)],
    ['Épisodes', p?.nombre_episodes ?? 'nombre inconnu'],
    ['Note', p?.note === null || p?.note === undefined ? '—' : `${p.note} sur 100`],
    ['Région', region(p)],
    ['Ville', ligne.city ?? '—'],
  ];

  return (
    <div className="grid gap-3">
      {refuse ? <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">Ce podcast a demandé à ne pas être contacté.</p> : null}
      {email ? <EcrireA adresse={email} /> : null}
      {refuse ? null : (
        <BoutonContactPris sujet="media" id={ligne.id} initial={ligne.contact_pris ?? null}
          onChange={() => { void client.invalidateQueries({ queryKey: ['media', 'fiches'] }); }} />
      )}
      {fiche.isError ? <QueryErrorState error={fiche.error} contexte="l’adresse e-mail" onRetry={() => void fiche.refetch()} /> : null}
      {fiche.isFetching && !email ? <p role="status" className="text-sm text-slate-600">Lecture de l’adresse…</p> : null}
      <ul className="grid gap-2 text-sm">
        {email ? (
          <li className="flex flex-wrap items-center justify-between gap-2">
            <span className="min-w-0 break-all">{email}</span>
            <BoutonCopier nom="l’adresse e-mail" valeur={() => Promise.resolve(email)} />
          </li>
        ) : null}
        {web('linkedin', 'le profil LinkedIn')}
        {web('youtube', 'la chaîne YouTube')}
        {ouvert('telephone') ? (
          <li className="flex flex-wrap items-center justify-between gap-2">
            <span>{ouvert('telephone')}</span>
            <a href={lienAppel(ouvert('telephone') ?? '')} className={LIEN} aria-label={`Appeler ${ligne.name}`}>Appeler</a>
          </li>
        ) : null}
      </ul>
      {masques.length > 0 ? <p className="text-sm text-slate-600">Masqué pour votre compte : {masques.join(', ')}.</p> : null}
      <p className="text-sm text-slate-700">À contacter à la main seulement : jamais ajouté à une campagne.</p>
      <dl className="grid gap-1 text-sm">
        {faits.map(([nom, valeur]) => (
          <div key={nom} className="flex justify-between gap-3 border-b border-slate-100 py-1">
            <dt className="text-slate-600">{nom}</dt>
            <dd className="min-w-0 text-right font-medium">{valeur}</dd>
          </div>
        ))}
      </dl>
    </div>
  );
}
