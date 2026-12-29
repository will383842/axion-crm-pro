/**
 * Chercher un envoi (DM2-PIL) — une adresse donne tous ses messages, avec
 * le code du serveur traduit en français, la raison et la date.
 */
import { useState, type FormEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Search } from 'lucide-react';
import { Button, Card, PageHeader } from '@/components/ui';
import { api } from '@/lib/api';
import { SiDroit } from '@/components/ui/SiDroit';
import type { components } from '@/features/envoi/api/pilotage';
import type { operations } from '@/features/envoi/api/registre';
import { messageErreur } from '../infrastructure/composants/format';
import { OngletsSante } from './OngletsSante';
import { Chargement, Panne, Vide } from './composants/Etats';
import { formaterDateHeure, telechargerCsv } from './composants/formats';

// Lu à l'appel (et non au chargement du module) pour que les tests puissent le simuler.
const enDemo = () => import.meta.env.VITE_DEMO === '1';

type RechercheEnvoi = components['schemas']['RechercheEnvoi'];
type Ligne = RechercheEnvoi['data'][number];

const LIBELLES: Record<Ligne['classe'], string> = {
  depart: 'Message parti',
  depart_incertain: 'Départ incertain : commencé, sans confirmation du serveur',
  essai_temoin: 'Essai vers une boîte témoin (pas un message de campagne)',
  reponse_humaine: 'Le destinataire a répondu',
  auto_reponse: 'Réponse automatique (absence, accusé)',
  desinscription: 'Désinscription demandée',
  hostile: 'Signalé comme indésirable ou réponse hostile',
  rebond_dur: 'Refusé : adresse refusée par le serveur du destinataire',
  rebond_mou: 'Refus temporaire : nouvel essai prévu',
  validation_demandee: 'Retenu par un anti-spam : à valider à la main',
};

/** La classe du serveur, dite en clair. */
export function enClair(l: Ligne): string {
  const precisions = [l.campagne ? `campagne « ${l.campagne} »` : null, l.etape ? (l.etape === 1 ? 'message 1' : `relance ${l.etape - 1}`) : null].filter((x) => x !== null);
  return `${LIBELLES[l.classe] ?? l.classe}${precisions.length > 0 ? ` : ${precisions.join(', ')}` : ''}`;
}

type LigneRegistre = operations['exporterRegistrePersonne']['responses'][200]['content']['application/json']['data'][number];
/** Pourquoi un objet manque dans l'export. */
const CONTENU: Record<string, string> = { masque: 'contenu masqué', sans_droit: 'réservé au titulaire de la boîte', sans_contenu: 'non conservé' };

const LECTURES = { departs: 'les messages partis', retours: 'les réponses et les refus reçus' } as const;

export function ChercherEnvoiPage() {
  const [saisie, setSaisie] = useState('');
  const [vide, setVide] = useState(false);
  const [adresse, setAdresse] = useState<string | null>(null);
  const requete = useQuery({
    queryKey: ['envoi', 'chercher', adresse],
    enabled: adresse !== null,
    // Une saisie refusée ne changera pas en réessayant.
    retry: false,
    queryFn: async () => (await api.get<RechercheEnvoi>('/envoi/envois/chercher', { params: { adresse } })).data,
  });
  const lignes = requete.data?.data;
  const echecs = requete.data?.echecs ?? [];

  function exporter() {
    if (!lignes) return;
    telechargerCsv('envois-adresse.csv', [['Quand', 'Boîte', 'En clair'], ...lignes.map((l) => [formaterDateHeure(l.recu_le), l.boite, enClair(l)])]);
  }

  // Droit d'accès (RGPD) : le registre des messages partis vers cette personne, produit et tracé côté serveur. L'adresse voyage dans le corps.
  const registre = useMutation({
    mutationFn: async (personne: string) => (await api.post<{ data: LigneRegistre[] }>('/envoi/registre/export', { personne })).data.data,
    onSuccess: (data) => {
      telechargerCsv('registre-messages-personne.csv', [['Parti le', 'Origine', 'Étape', 'Objet'], ...data.map((l) => [formaterDateHeure(l.parti_le), l.origine, l.etape ?? '', l.objet ?? CONTENU[l.statut] ?? 'non conservé'])]);
    },
  });

  function chercher(ev: FormEvent) {
    ev.preventDefault();
    if (saisie.trim() === '') {
      setVide(true);
      return;
    }
    setVide(false);
    // Le résultat d'export affiché vaut pour l'adresse précédente, jamais pour la nouvelle.
    registre.reset();
    setAdresse(saisie.trim());
  }

  return (
    <div>
      <PageHeader title="Chercher un envoi" surTitre="Envoi" subtitle="Une adresse exacte donne ses messages partis, ses réponses et ses refus." />
      <OngletsSante />
      <form role="search" onSubmit={chercher} className="mt-4 flex flex-wrap items-end gap-3">
        <label className="min-w-0 flex-1 text-sm font-medium text-slate-800">
          Adresse e-mail
          <input type="search" value={saisie} onChange={(e) => { setSaisie(e.target.value); setVide(false); }} placeholder={enDemo() ? 'prenom.nom@example.test' : undefined} autoComplete="off"
            className="mt-1 block h-11 w-full rounded-lg border border-slate-300 px-3 text-base md:text-sm md:h-9" />
        </label>
        <Button type="submit" variant="primary" className="min-h-11 md:min-h-9" iconLeft={<Search className="h-4 w-4" aria-hidden />}>Chercher</Button>
      </form>
      {vide ? <p role="alert" className="mt-2 text-sm text-rose-700">Saisissez une adresse</p> : null}

      {adresse !== null && !requete.isError ? (
        <SiDroit droit="exporter">
          <div className="mt-3 flex flex-wrap items-center gap-3">
            <Button variant="secondary" className="min-h-11 md:min-h-9" loading={registre.isPending} onClick={() => registre.mutate(adresse)}>Exporter le registre de cette personne (RGPD)</Button>
            {registre.isSuccess ? <p role="status" className="text-sm text-slate-700">{registre.data.length === 0 ? 'Aucun message au registre pour cette adresse : le fichier est vide.' : `Registre exporté : ${registre.data.length} ${registre.data.length > 1 ? 'messages' : 'message'}.`}</p> : null}
            {registre.isError ? <p role="alert" className="text-sm text-rose-800">{messageErreur(registre.error, 'Le registre n’a pas pu être exporté. Réessayez dans un instant.')}</p> : null}
          </div>
        </SiDroit>
      ) : null}

      <div className="mt-6">
        {adresse === null ? <Vide titre="Saisissez une adresse" description="Le résultat montrera chaque message, la réponse du serveur et la raison." /> :
          requete.isLoading ? <Chargement libelle="Recherche en cours" /> :
          requete.isError ? (isAxiosError(requete.error) && requete.error.response?.status === 422
            ? <p role="alert" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{messageErreur(requete.error)}</p>
            : <Panne erreur={requete.error} contexte="la recherche d’un envoi" onReessayer={() => void requete.refetch()} />) :
          !lignes ? null : (
          <>
            {echecs.length > 0 ? (
              <div role="alert" className="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                <p>Résultat incomplet : {echecs.map((e) => LECTURES[e]).join(' et ')} n’ont pas pu être lus. On ne peut pas dire que rien n’est parti.</p>
                <Button variant="secondary" className="mt-2 min-h-11 md:min-h-9" loading={requete.isFetching} onClick={() => void requete.refetch()}>Réessayer</Button>
              </div>
            ) : null}
            {lignes.length === 0 ? (echecs.length > 0 ? null : <Vide titre="Aucun message pour cette adresse" description="Cette adresse n’a reçu aucun message d’Envoi, ou elle est inconnue de cet espace." />) : (
            <Card>
              <h2 className="mb-3 text-lg font-bold text-slate-900">{lignes.length} événement{lignes.length > 1 ? 's' : ''} pour cette adresse</h2>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[480px] text-left text-sm">
                  <caption className="sr-only">Événements</caption>
                  <thead className="text-xs text-slate-600"><tr><th scope="col" className="py-2 pr-3">Quand</th><th scope="col" className="py-2 pr-3">Boîte</th><th scope="col" className="py-2">En clair</th></tr></thead>
                  <tbody>{lignes.map((l, i) => (
                    <tr key={`${l.recu_le}-${i}`} className="border-t border-slate-100">
                      <td className="py-2 pr-3 whitespace-nowrap">{formaterDateHeure(l.recu_le)}</td>
                      <td className="py-2 pr-3">{l.boite !== '' ? l.boite : '—'}</td>
                      <td className="py-2">{enClair(l)}</td>
                    </tr>
                  ))}</tbody>
                </table>
              </div>
              <div className="mt-3"><Button variant="secondary" className="min-h-11 md:min-h-9" onClick={exporter}>Exporter</Button></div>
            </Card>
            )}
          </>
          )}
      </div>
    </div>
  );
}
