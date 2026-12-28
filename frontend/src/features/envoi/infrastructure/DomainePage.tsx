/** DM2-INF — fiche d’un domaine sur 30 jours : volume, refus, plaintes, DNS, signature DKIM, DMARC, listes noires. */
import { Link, useParams } from '@tanstack/react-router';
import { heureDeParis } from '../creation/outils';
import { Button, KpiCard, StatusPill } from '@/components/ui';
import { STATUT_LIBELLE, STATUT_TON } from '../campagnes/composants/libelles';
import { useDomaine, useVerifierDns, type FicheDomaine } from './composants/api';
import { BlocDmarc, BlocListesNoires, TableauDns, dnsVerts } from './composants/BlocsDomaine';
import { Entete } from './composants/Entete';
import { Etats } from './composants/Etats';
import { BOUTON_TACTILE } from './composants/Formulaire';
import { dateCourte, nombre, phraseDmarc, pourcent } from './composants/format';
import { GraphiqueJours, totaux } from './composants/GraphiqueJours';
import { PastilleFeu } from './composants/Pastilles';
import { SignatureDkim } from './composants/SignatureDkim';

/** U1 — la journée du domaine (limites de la porte) et les campagnes qui en partent. Lecture seule. */
function JourneeEtCampagnes({ fiche: { aujourdhui: j, campagnes } }: { fiche: FicheDomaine }) {
  return (
    <div className="grid grid-cols-1 gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
      <section aria-labelledby="jour-titre" className="rounded-xl bg-white p-4 ring-1 ring-slate-200">
        <h2 id="jour-titre" className="text-lg font-bold text-slate-900">Aujourd’hui</h2>
        <p className="mt-2 text-2xl font-semibold tabular-nums text-slate-900">{`${nombre(j.envoyes)} / ${nombre(j.quota)}`}</p>
        <p className="text-sm text-slate-600">envoyés sur le quota du jour</p>
        {j.en_pause ? <p className="mt-2 text-sm font-medium text-rose-800">En pause : rien ne part.</p> : null}
      </section>
      <section aria-labelledby="camp-titre" className="rounded-xl bg-white p-4 ring-1 ring-slate-200">
        <h2 id="camp-titre" className="text-lg font-bold text-slate-900">Campagnes en cours</h2>
        {campagnes.length === 0 ? <p className="mt-2 text-sm text-slate-600">Aucune campagne en cours sur ce domaine.</p> : null}
        <ul className="mt-2 divide-y divide-slate-100 text-sm">
          {campagnes.map((c) => (
            <li key={String(c.id)} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
              <Link to="/envoi/campagnes/$campagneId" params={{ campagneId: String(c.id) }} className="min-w-0 break-words font-semibold text-produit hover:underline">{c.nom}</Link>
              <StatusPill tone={STATUT_TON[c.statut]}>{STATUT_LIBELLE[c.statut]}</StatusPill>
              <span className="break-words text-slate-600">{c.public}{c.repli ? ' · premier domaine prêt, sans boîte choisie' : ''}</span>
            </li>
          ))}
        </ul>
      </section>
    </div>
  );
}

/** « 6/9 en place », ou « pas encore contrôlé » : jamais un 0 qui ferait croire à un échec. */
const etatDns = (f: FicheDomaine): string => (f.dns_controle_le === null ? 'pas encore contrôlé' : `${dnsVerts(f.dns)}/${f.dns.length} en place`);

function Contenu({ fiche }: { fiche: FicheDomaine }) {
  const t = totaux(fiche.jours);
  return (
    <div className="space-y-4">
      {/* Un serveur plus ancien que l’écran ne dit pas la journée : rien n’est affiché à sa place. */}
      {fiche.aujourdhui ? <JourneeEtCampagnes fiche={fiche} /> : null}
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <KpiCard label="Envoyés (30 j)" value={nombre(t.envoyes)} tone="sky" />
        <KpiCard label="Refusés" value={pourcent(t.tauxRefus)} sublabel="limite 2 %" tone={t.tauxRefus > 2 ? 'amber' : 'emerald'} />
        <KpiCard label="Plaintes" value={t.plaintes} sublabel="limite 0,1 %" tone={t.tauxPlaintes > 0.1 ? 'rose' : 'emerald'} />
        {fiche.expire_le ? <KpiCard label="Expire le" value={dateCourte(fiche.expire_le)} sublabel="à renouveler chez l’hébergeur du domaine" tone="slate" /> : null}
      </div>
      <section aria-labelledby="d30" className="rounded-xl bg-white p-4 ring-1 ring-slate-200">
        <h2 id="d30" className="mb-2 text-lg font-bold text-slate-900">Historique 30 jours</h2>
        <GraphiqueJours jours={fiche.jours} libelle={fiche.domaine.nom} />
        <dl className="mt-3 grid grid-cols-3 gap-2 text-sm">
          <div><dt className="text-xs text-slate-500">Refus moyen</dt><dd className="font-semibold text-slate-900">{pourcent(t.tauxRefus)}</dd></div>
          <div><dt className="text-xs text-slate-500">Plaintes</dt><dd className="font-semibold text-slate-900">{t.plaintes}</dd></div>
          <div><dt className="text-xs text-slate-500">Réponses</dt><dd className="font-semibold text-slate-900">{t.reponses}</dd></div>
        </dl>
      </section>
      <section aria-labelledby="dns-titre" className="space-y-2">
        <h2 id="dns-titre" className="text-lg font-bold text-slate-900">DNS <span className="text-sm font-normal text-slate-600">{etatDns(fiche)}</span></h2>
        <p className="text-sm text-slate-600">À créer chez l’hébergeur du domaine. Le contrôle passe tout seul, chaque jour{fiche.dns_controle_le ? ` ; dernier passage le ${dateCourte(fiche.dns_controle_le)} à ${heureDeParis(fiche.dns_controle_le)}` : ''}.</p>
        <TableauDns dns={fiche.dns} verifie={fiche.dns_controle_le !== null} />
      </section>
      <SignatureDkim domaineId={fiche.domaine.id} />
      <BlocDmarc domaine={fiche.domaine} />
      <section aria-labelledby="ln-titre" className="space-y-2">
        <h2 id="ln-titre" className="text-lg font-bold text-slate-900">Listes noires</h2>
        <BlocListesNoires listes={fiche.listes_noires} />
      </section>
    </div>
  );
}

export function DomainePage() {
  const { domaineId = '' } = useParams({ strict: false });
  const requete = useDomaine(domaineId);
  const verifier = useVerifierDns(domaineId);
  const fiche = requete.data;
  return (
    <div>
      <Entete
        title={fiche?.domaine.nom ?? 'Domaine'}
        phrase={
          fiche ? (
            <span className="inline-flex flex-wrap items-center gap-2">
              <PastilleFeu etat={fiche.domaine.etat} />
              <span>{fiche.domaine.boites} boîte{fiche.domaine.boites > 1 ? 's' : ''}</span>
              <span>DNS : {etatDns(fiche)}</span>
              <StatusPill tone={fiche.domaine.dmarc_prochaine_etape ? 'warning' : fiche.domaine.dmarc === 'reject' ? 'success' : 'neutral'}>
                <span className="sr-only">DMARC : </span>
                {phraseDmarc(fiche.domaine.dmarc_prochaine_etape, fiche.domaine.dmarc)}
              </StatusPill>
            </span>
          ) : undefined
        }
        actions={fiche ? <Button droit="gererEspace" variant="secondary" className={BOUTON_TACTILE} loading={verifier.isPending} onClick={() => verifier.mutate()}>Relire le dernier contrôle DNS</Button> : undefined}
      />
      {verifier.data ? (
        <p role="status" className="mb-3 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-800 ring-1 ring-slate-200">
          {verifier.data.message} {verifier.data.controle_le ? `Dernier contrôle : ${dateCourte(verifier.data.controle_le)} à ${heureDeParis(verifier.data.controle_le)}.` : 'Aucun contrôle n’a encore eu lieu.'}
        </p>
      ) : null}
      {verifier.isError ? <p role="alert" className="mb-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">La lecture n’a pas abouti. Réessayez dans une minute.</p> : null}
      <Etats requete={requete} contexte="ce domaine">{(f) => <Contenu fiche={f} />}</Etats>
    </div>
  );
}
