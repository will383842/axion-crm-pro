/** L'écran Podcasts, sur le gabarit commun des contacts. L'ancienne vue reste dans `MediaListPage` : revenir = changer la route. */
import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from '@tanstack/react-router';
import { Download } from 'lucide-react';
import { toast } from 'sonner';
import { CanauxLigne } from '@/components/contacts/CanauxLigne';
import { caseActive } from '@/components/contacts/filtres';
import { PageContacts } from '@/components/contacts/PageContacts';
import type { Canaux, Colonne, Coordonnee, Ligne } from '@/components/contacts/types';
import { Button, Tabs } from '@/components/ui';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { api, messageExport } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { ONGLETS_MEDIAS, type OngletMedias } from '../MediasHubPage';
import { audioOuVideo, jour, nouveaute, region } from '../Podcasts';
import { ApercuPodcast } from './ApercuPodcast';
import {
  CARRES, CLES_CASE, DEPART, EN_LIGNE, GROUPES, NEUTRE, OPTIONS_TRI, PERMIS, PRESENCES,
  casesPodcasts, filtresServeur, triServeur, type Etat, type LignePodcast, type Nombres,
} from './ecran';

interface Reponse {
  degraded?: boolean; indice?: string; message?: string;
  data: LignePodcast[];
  meta: { total: number | null; last_page: number };
}
interface Stats { total: number | null; avec_site_fiable: number | null; avec_email: number | null; computed_at?: string | null; podcasts?: Nombres }

/** « il y a 3 jours » : en jours entiers, sans fuseau. */
function ilYA(date: string | null | undefined): string {
  if (!date) return 'à une date inconnue';
  const jours = Math.floor((Date.now() - Date.parse(date.slice(0, 10))) / 86_400_000);
  if (jours <= 0) return 'aujourd’hui';
  return jours === 1 ? 'hier' : `il y a ${jours.toLocaleString('fr-FR')} jours`;
}

function ligne(m: LignePodcast): Ligne {
  return {
    cle: String(m.id),
    nom: m.name,
    carre: CARRES[audioOuVideo(m.podcast?.format, m.podcast?.video)],
    ligne2: <span>{m.animateur ? `Par ${m.animateur}` : 'Animateur non indiqué'}</span>,
    ligne3: [`Dernier épisode ${ilYA(m.podcast?.dernier_episode)}`, m.podcast?.activite].filter(Boolean).join(' · '),
    ...(m.contact_pris ? { pastille: { ton: 'success' as const, mot: 'Contact pris' } }
      : m.podcast?.nouveau === 'oui' ? { pastille: { ton: 'warning' as const, mot: 'Nouveau' } } : {}),
    fiche: { to: '/media/$mediaId', params: { mediaId: String(m.id) } },
  };
}

/** Une coordonnée dans le tableau : la valeur, ou pourquoi elle n'y est pas. */
function cellule(c: Coordonnee | undefined, refus: string): string {
  if (c?.etat === 'ouvert') return c.valeur ?? '—';
  if (c?.etat === 'a_demander') return 'Sur la fiche';
  if (c?.etat === 'masque') return 'Masqué';
  if (c?.etat === 'oppose') return refus;
  return c?.etat === 'inconnu' ? 'À vérifier' : '—';
}

const liens = (m: LignePodcast): Canaux => ({ ...(m.canaux?.youtube ? { youtube: m.canaux.youtube } : {}), ...(m.canaux?.linkedin ? { linkedin: m.canaux.linkedin } : {}) });

const COLONNES: Colonne<LignePodcast>[] = [
  { titre: 'Animateur', rendre: (m) => m.animateur ?? '—' },
  { titre: 'Audio ou vidéo', rendre: (m) => audioOuVideo(m.podcast?.format, m.podcast?.video) },
  { titre: 'Liens', rendre: (m) => <CanauxLigne canaux={liens(m)} nom={m.name} /> },
  { titre: 'Note', rendre: (m) => (m.podcast?.note === null || m.podcast?.note === undefined ? '—' : `${m.podcast.note} / 100`) },
  { titre: 'Nouveau', rendre: (m) => nouveaute(m.podcast) },
  { titre: 'Dernier épisode', rendre: (m) => jour(m.podcast?.dernier_episode) },
  { titre: 'Premier épisode', rendre: (m) => jour(m.podcast?.premier_episode) },
  { titre: 'Épisodes', rendre: (m) => m.podcast?.nombre_episodes ?? '—' },
  { titre: 'Sujet', rendre: (m) => m.podcast?.activite ?? '—' },
  { titre: 'Région', rendre: (m) => region(m.podcast) },
  { titre: 'Ville', rendre: (m) => m.city ?? '—' },
  { titre: 'Adresse e-mail', rendre: (m) => cellule(m.canaux?.email, 'ne pas écrire') },
  { titre: 'Téléphone', rendre: (m) => cellule(m.canaux?.telephone, 'ne pas appeler') },
];

export function PodcastsPage() {
  const navigate = useNavigate();
  const { etat: brut, page, filtrer, allerPage } = useEtatListe<Etat>(NEUTRE, { permis: PERMIS, prives: ['search'], depart: DEPART });
  const etat = useMemo<Etat>(() => ({ ...NEUTRE, ...Object.fromEntries(Object.entries(brut).filter(([cle]) => cle !== 'page')) }), [brut]);
  // Les trois champs où l'on tape attendent la fin de la frappe.
  const search = useAntiRebond(etat.search);
  const theme = useAntiRebond(etat.theme);
  const department_code = useAntiRebond(etat.department_code);
  const interroge = useMemo<Etat>(() => ({ ...etat, search, theme, department_code }), [etat, search, theme, department_code]);

  const liste = useQuery<Reponse>({
    queryKey: ['media', 'fiches', page, interroge],
    queryFn: async ({ signal }) => {
      const params = new URLSearchParams({ vue: 'fiches', page: String(page), per_page: '50', ...filtresServeur(interroge), sort: triServeur(interroge) });
      return refuserDegrade((await api.get<Reponse>(`/media?${params.toString()}`, { signal })).data);
    },
    placeholderData: (avant) => avant,
  });
  // Les nombres des cases portent sur tous les podcasts ; la ligne sous la liste, sur la liste filtrée.
  const nombres = useQuery<Stats>({
    queryKey: ['media-stats', 'fiches-podcasts'],
    queryFn: async () => (await api.get<Stats>('/media/stats?vue=fiches&filter%5Bmedia_type%5D=podcast')).data,
    staleTime: 5 * 60 * 1000,
  });
  const selection = useQuery<Stats>({
    queryKey: ['media-stats', 'podcasts', interroge],
    queryFn: async () => (await api.get<Stats>(`/media/stats?${new URLSearchParams(filtresServeur(interroge)).toString()}`)).data,
    staleTime: 5 * 60 * 1000,
  });
  usePageBornee(page, liste.isPlaceholderData ? undefined : liste.data?.meta.last_page, allerPage);

  const total = liste.data?.meta.total ?? null;
  const toutes = casesPodcasts(nombres.data?.podcasts, nombres.data?.computed_at);
  const active = caseActive(toutes, CLES_CASE, etat, NEUTRE);
  // La case choisie dit le total de la liste à l'écran.
  const cases = toutes.map((c) => (c === active ? { ...c, nombre: total, calculeLe: null } : c));

  const [export_, setExport] = useState(false);
  async function exporter() {
    setExport(true);
    try {
      const r = await api.get<Blob>(`/media/export?${new URLSearchParams(filtresServeur(etat)).toString()}`, { responseType: 'blob' });
      const url = URL.createObjectURL(r.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = `podcasts-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      toast.success('Export CSV téléchargé');
    } catch (e) {
      toast.error(messageExport(e, 'Erreur lors de l’export'));
    } finally {
      setExport(false);
    }
  }

  const s = selection.data;
  return (
    <PageContacts<LignePodcast>
      title="Podcasts"
      parent={{ libelle: 'Médias', to: '/medias' }}
      subtitle="À contacter à la main seulement : jamais ajouté à une campagne."
      ton="prune"
      nom={{ un: 'podcast', des: 'podcasts' }}
      actions={
        <div className="flex flex-col items-end gap-1">
          <Button droit="exporter" variant="secondary" size="lg" iconLeft={<Download className="h-4 w-4" aria-hidden />} onClick={() => void exporter()} disabled={export_}>
            {export_ ? 'Export…' : 'Exporter'}
          </Button>
          <span className="text-sm text-slate-600">Les adresses publiées des podcasts n’y sont pas.</span>
        </div>
      }
      onglets={
        <Tabs<OngletMedias> className="mb-4" items={ONGLETS_MEDIAS.map((o) => ({ id: o.id, label: o.label }))} value="medias"
          onChange={(onglet) => void navigate({ to: '/medias', search: { onglet } as never })} />
      }
      cases={cases}
      clesCase={CLES_CASE}
      etat={etat}
      neutre={NEUTRE}
      filtrer={(v) => {
        const d = v['department_code'];
        filtrer({ ...v, ...(d === undefined ? {} : { department_code: d.toUpperCase().slice(0, 3) }) });
      }}
      recherche={{ cle: 'search', label: 'Recherche', placeholder: 'Podcast ou animateur' }}
      enLigne={EN_LIGNE}
      presences={PRESENCES}
      groupes={GROUPES}
      tri={{ cle: 'tri', options: OPTIONS_TRI }}
      lecture={{
        lignes: liste.data?.data ?? [],
        total,
        ...(liste.data?.indice && liste.data.message ? { avis: { ton: 'attention' as const, message: liste.data.message } } : {}),
        chargement: liste.isLoading,
        precedent: liste.isPlaceholderData,
        erreur: liste.error,
        recharger: () => void liste.refetch(),
        pagination: {
          genre: 'pages', page, derniere: liste.data?.meta.last_page ?? null,
          suite: page < (liste.data?.meta.last_page ?? 1), aller: allerPage,
        },
      }}
      ligne={ligne}
      canaux={(m) => m.canaux ?? {}}
      ordreCanaux={['youtube', 'linkedin', 'email']}
      colonnes={COLONNES}
      apercu={(m) => <ApercuPodcast ligne={m} />}
      bref={s && s.total !== null && s.total !== undefined && s.avec_site_fiable !== null
        ? `Sur cette liste : ${s.avec_site_fiable.toLocaleString('fr-FR')} avec un site vérifié et ${(s.avec_email ?? 0).toLocaleString('fr-FR')} avec un e-mail noté sur la fiche, sur ${s.total.toLocaleString('fr-FR')}.`
        : selection.isError ? 'Les indicateurs de cette liste sont indisponibles.' : null}
      videSansFiltre={{ titre: 'Aucun podcast pour l’instant', texte: 'Les podcasts relevés apparaîtront ici.' }}
    />
  );
}
