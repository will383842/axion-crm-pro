/**
 * Tableau d'une campagne : « Visés, Retenus, Partis, Écartés » avec les raisons, les passages de la même campagne et les nouvelles
 * entreprises. « Envoyer aux nouveaux » crée une COPIE EN BROUILLON de la même campagne : rien ne part sans validation puis lancement.
 */
import { useId, useRef, useState } from 'react';
import { Link, useNavigate } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Card, KpiCard, Modal, StatusPill } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { nouvelleCleIdempotence, texteRefus, useGestesCampagne, useNouvellesEntreprises, usePassages, type BilanCampagne, type Campagne, type FicheCampagne } from '../api';
import { jourEtMois, nombre, STATUT_FORME, STATUT_LIBELLE, STATUT_TON } from './libelles';

const RESERVE = 'Réservé au propriétaire de l’espace.';

function Bilan({ bilan }: { bilan: BilanCampagne }) {
  const motifs = bilan.motifs.filter((m) => m.nombre > 0);
  return (
    <Card className="p-4">
      <h2 className="text-lg font-bold text-slate-900">Visés, retenus, partis, écartés</h2>
      {bilan.provisoire ? <p className="mt-1 text-sm text-amber-900">La préparation avance encore : ces nombres vont monter.</p> : null}
      <div className="mt-3 grid grid-cols-2 gap-3 xl:grid-cols-4" data-testid="bilan-campagne">
        <KpiCard label="Visés" value={nombre(bilan.vises)} sublabel="entreprises du public choisi" />
        <KpiCard label="Retenus" value={nombre(bilan.retenus)} sublabel="prêts à recevoir" />
        <KpiCard label="Partis" value={nombre(bilan.partis)} sublabel="ont reçu un message" />
        <KpiCard label="Écartés" value={nombre(bilan.ecartes)} sublabel="raisons ci-dessous" tone="slate" />
      </div>
      {motifs.length > 0 ? (
        <>
          <h3 className="mt-4 text-sm font-semibold text-slate-900">Pourquoi ils sont écartés</h3>
          <ul className="mt-2 grid grid-cols-1 gap-x-6 text-sm text-slate-700 sm:grid-cols-2" data-testid="motifs-ecartes">
            {motifs.map((m) => (
              <li key={m.cle} className="flex justify-between gap-3 border-b border-slate-100 py-1">
                <span>{m.libelle}</span>
                <span className="font-semibold tabular-nums text-slate-900">{nombre(m.nombre)}</span>
              </li>
            ))}
          </ul>
        </>
      ) : null}
    </Card>
  );
}

/** « Relance PME (passage 2) » devient « Relance PME (passage 3) » : le numéro se remplace, il ne s'ajoute pas. */
export function nomDuPassage(nom: string, passage: number): string {
  const suffixe = ` (passage ${passage})`;
  return nom.replace(/ \(passage \d+\)$/, '').slice(0, 200 - suffixe.length) + suffixe;
}

function Confirmation({ campagne, passage, cle, onClose }: { campagne: Campagne; passage: number; cle: string; onClose: () => void }) {
  const { dupliquer } = useGestesCampagne();
  const naviguer = useNavigate();
  const nom = nomDuPassage(campagne.nom, passage);
  const creer = () =>
    dupliquer.mutate(
      { id: String(campagne.id), cle, corps: { nom, garder_cible: true, garder_messages: true, exclure_deja_recus: true, meme_campagne: true } },
      {
        onSuccess: (copie) => {
          toast.success(`La copie « ${copie.nom} » est créée en brouillon. Rien n’est parti.`);
          void naviguer({ to: '/envoi/campagnes/nouvelle', search: { brouillon: String(copie.id) } });
        },
      },
    );
  return (
    <Modal
      open
      onClose={onClose}
      size="sm"
      title="Envoyer aux nouveaux"
      footer={
        <>
          <Button variant="secondary" className="max-md:h-11" onClick={onClose}>
            Annuler
          </Button>
          <Button className="max-md:h-11" loading={dupliquer.isPending} onClick={creer}>
            Préparer la copie
          </Button>
        </>
      }
    >
      <p className="text-sm text-slate-700">
        Une copie en brouillon de cette campagne sera créée, avec le même public et les mêmes messages. Les entreprises qui l’ont déjà reçue ne la recevront pas une seconde fois.
      </p>
      <p className="mt-2 text-sm font-semibold text-slate-900">Rien ne part tant que vous n’avez pas validé puis lancé la copie.</p>
      {dupliquer.isError ? (
        <p role="alert" className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">
          {reponsePerdue(dupliquer.error) ? `${GESTE_PERDU} Regardez la liste des campagnes avant de recommencer.` : texteRefus(dupliquer.error) ?? 'La copie n’a pas été créée. Réessayez dans un instant.'}
        </p>
      ) : null}
    </Modal>
  );
}

function Passages({ fiche }: { fiche: FicheCampagne }) {
  const campagne = fiche.campagne;
  const id = String(campagne.id);
  const passages = usePassages(id);
  const nouveaux = useNouvellesEntreprises(id);
  const [confirmer, setConfirmer] = useState(false);
  // Une seule clé pour cette page : deux clics rapides, ou un nouvel essai après une réponse perdue, rendent la même copie.
  const cle = useRef(nouvelleCleIdempotence());
  const sansDroit = useMesPermissions().refuse('gererEspace');
  const idReserve = useId();
  // Public supprimé : il n'y a plus de nouvelles entreprises à y chercher (le bandeau de la page le dit).
  const preparee = fiche.preparation?.etat === 'terminee' && fiche.preparation.cible_supprimee !== true;
  const compte = nouveaux.data;
  const liste = passages.data ?? [];
  const aucuneTrouvee = compte !== undefined && !compte.complet && compte.nombre === 0;
  const proposer = compte !== undefined && (compte.nombre > 0 || !compte.complet);
  return (
    <Card className="p-4">
      <h2 className="text-lg font-bold text-slate-900">Passages de cette campagne</h2>
      {passages.isError ? <p role="status" className="mt-2 text-sm text-amber-900">Les passages n’ont pas pu être lus. Rechargez la page dans un instant.</p> : null}
      <ul className="mt-2 divide-y divide-slate-100 text-sm" data-testid="passages">
        {liste.map((p, i) => (
          <li key={String(p.id)} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
            <span className="min-w-0 flex-1 break-words">
              <span className="text-slate-500">{i + 1}. </span>
              {p.courant ? (
                <strong className="font-semibold text-slate-900">{p.nom} (affiché)</strong>
              ) : (
                <Link to="/envoi/campagnes/$campagneId" params={{ campagneId: String(p.id) }} className="font-medium text-produit underline">
                  {p.nom}
                </Link>
              )}
              <span className="block text-slate-600">
                Créé le {jourEtMois(p.cree_le)} · {nombre(p.retenus)} {p.retenus > 1 ? 'retenus' : 'retenu'} · {nombre(p.partis)} {p.partis > 1 ? 'partis' : 'parti'}
              </span>
            </span>
            <StatusPill tone={STATUT_TON[p.statut]} forme={STATUT_FORME[p.statut]}>
              {STATUT_LIBELLE[p.statut]}
            </StatusPill>
          </li>
        ))}
      </ul>

      {preparee ? (
        <div className="mt-3 space-y-2">
          {compte !== undefined ? (
            <p role="status" className="text-sm text-slate-800" data-testid="compte-nouveaux">
              {aucuneTrouvee ? (
                'Le compte s’est arrêté avant la fin, sans trouver de nouvelle entreprise pour l’instant. Il peut en rester : la copie les cherchera toutes.'
              ) : (
                <>
                  <strong className="font-semibold">
                    {compte.complet ? '' : 'Au moins '}
                    {nombre(compte.nombre)} {compte.nombre > 1 ? 'nouvelles entreprises' : 'nouvelle entreprise'}
                  </strong>{' '}
                  depuis le {jourEtMois(compte.depuis)}
                  {compte.nombre === 0 ? (jourEtMois(compte.depuis).endsWith('.') ? '' : '.') : compte.nombre > 1 ? ' : elles n’ont pas reçu cette campagne et peuvent la recevoir.' : ' : elle n’a pas reçu cette campagne et peut la recevoir.'}
                </>
              )}
            </p>
          ) : null}
          {nouveaux.isError ? (
            <p role="alert" className="text-sm text-amber-900">Le compte n’a pas pu être fait pour le moment. Réessayez dans un instant.</p>
          ) : null}
          <div className="flex flex-wrap gap-2">
            <Button variant="secondary" className="max-md:h-11" loading={nouveaux.isFetching} onClick={() => void nouveaux.refetch()}>
              Compter les nouvelles entreprises
            </Button>
            {proposer ? (
              <Button className="max-md:h-11" disabled={sansDroit} aria-describedby={sansDroit ? idReserve : undefined} onClick={() => setConfirmer(true)}>
                Envoyer aux nouveaux
              </Button>
            ) : null}
          </div>
          {sansDroit && proposer ? <p id={idReserve} className="text-sm text-slate-600">{RESERVE}</p> : null}
        </div>
      ) : null}
      {confirmer ? <Confirmation campagne={campagne} passage={Math.max(2, liste.length + 1)} cle={cle.current} onClose={() => setConfirmer(false)} /> : null}
    </Card>
  );
}

export function TableauDeBord({ fiche }: { fiche: FicheCampagne }) {
  const bilan = fiche.bilan ?? null;
  if (fiche.campagne.statut === 'brouillon' || fiche.campagne.statut === 'a_valider') return null;
  return (
    <div className="space-y-4">
      {bilan !== null ? <Bilan bilan={bilan} /> : null}
      <Passages fiche={fiche} />
    </div>
  );
}
