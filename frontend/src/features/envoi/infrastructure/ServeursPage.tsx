/** DM2-INF — « Serveurs et adresses IP » : santé, file, paliers de chauffe. Les adresses IP s’inscrivent dans Réglages d’envoi. */
import { Link } from '@tanstack/react-router';
import { EmptyState, KpiCard } from '@/components/ui';
import { useConfiguration, useSanteServeur, useServeurs, type Serveur } from './composants/api';
import { useIpDomaines } from '../conformite/composants/api';
import { BoutonRaisonne } from '../creation/composants';
import { ESSAIS_FERMES } from '../composants/EssaisFermes';
import { Entete } from './composants/Entete';
import { Etats } from './composants/Etats';
import { BOUTON_TACTILE } from './composants/Formulaire';
import { dateHeure, nombre } from './composants/format';
import { Jauge, PastilleFeu } from './composants/Pastilles';
import { OngletsServeurs } from './OngletsServeurs';

const FLUX = { prospection: 'Prospection', lettre: 'Lettre d’information', reseau: 'Réseau d’apporteurs' } as const;

function BlocServeur({ serveur }: { serveur: Serveur }) {
  const sante = useSanteServeur(serveur.id);
  const s = sante.data;
  return (
    <section aria-labelledby={`srv-${serveur.id}`} className="space-y-3 rounded-xl bg-white p-4 ring-1 ring-slate-200">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id={`srv-${serveur.id}`} className="text-lg font-bold text-slate-900">{serveur.nom}</h2>
        <div className="flex items-center gap-2"><PastilleFeu etat={serveur.etat} /><span className="text-xs text-slate-600">{serveur.version_configuration === null ? 'configuration inconnue' : `configuration version ${serveur.version_configuration}`}</span></div>
      </div>
      {s ? (
        <div className="grid grid-cols-2 gap-3 md:grid-cols-3">
          <KpiCard label="En ligne depuis" value={s.en_ligne_depuis_jours === null ? 'Non mesuré' : `${s.en_ligne_depuis_jours} jours`} tone="emerald" />
          <KpiCard label="En file" value={s.en_file === null ? 'Non mesuré' : nombre(s.en_file)} sublabel="messages à envoyer" tone="sky" />
          {s.test ? (
            <KpiCard label="Test du matin" value={`${s.test.etapes.filter((e) => e.ok).length}/${s.test.etapes.length}`} sublabel={dateHeure(s.test.fait_le)} tone={s.test.etapes.every((e) => e.ok) ? 'emerald' : 'amber'} />
          ) : (
            <KpiCard label="Test du matin" value="Aucun test" tone="slate" />
          )}
        </div>
      ) : null}
      {s && s.paliers.length > 0 ? (
        <div className="space-y-2">
          <h3 className="text-sm font-semibold text-slate-900">Paliers de chauffe des adresses IP</h3>
          {s.paliers.map((p) => (
            <Jauge key={p.adresse} libelle={p.adresse} valeur={p.jour} max={p.sur} texte={`jour ${p.jour} sur ${p.sur} · ${p.plafond_aujourdhui} par jour`} />
          ))}
        </div>
      ) : null}
      <BoutonRaisonne variant="secondary" className={BOUTON_TACTILE} raison={ESSAIS_FERMES}>Lancer le test</BoutonRaisonne>
      {s?.test ? (
        <ul className="text-sm text-slate-600" aria-label={`Dernier test de ${serveur.nom}`}>
          {s.test.etapes.map((e) => <li key={e.libelle}>{e.ok ? 'Réussi' : 'À corriger'} : {e.libelle}</li>)}
        </ul>
      ) : null}
    </section>
  );
}

/** L'inventaire de l'espace, le même que dans Réglages d'envoi : un seul endroit où une adresse IP s'inscrit. */
function AdressesIp() {
  const requete = useIpDomaines();
  return (
    <section aria-labelledby="ips-titre" className="rounded-xl bg-white p-4 ring-1 ring-slate-200">
      <h2 id="ips-titre" className="text-lg font-bold text-slate-900">Adresses IP</h2>
      <p className="mt-1 text-sm text-slate-600">
        Rien ne s’ajoute sur cette page : une adresse IP saisie ici ne serait pas gardée. Elle s’inscrit dans{' '}
        <Link to="/envoi/reglages" className="font-medium text-produit underline">Réglages d’envoi</Link>.
      </p>
      <div className="mt-3">
        <Etats requete={requete} contexte="les adresses IP" estVide={(d) => d.ips.length === 0} vide={<p className="text-sm text-slate-600">Aucune adresse IP inscrite.</p>}>
          {(d) => (
            <div className="relative overflow-x-auto">
              <table className="w-full min-w-[28rem] text-left text-sm">
                <caption className="sr-only">Adresses IP d’envoi</caption>
                <thead><tr className="text-xs text-slate-500">
                  <th scope="col" className="py-1 pr-3 font-medium">Adresse</th><th scope="col" className="py-1 pr-3 font-medium">Usage</th><th scope="col" className="py-1 pr-3 font-medium">Domaines</th><th scope="col" className="py-1 font-medium">État</th>
                </tr></thead>
                <tbody>
                  {d.ips.map((i) => (
                    <tr key={i.ip} className="border-t border-slate-100">
                      <td className="py-2 pr-3 font-medium text-slate-900">{i.ip}</td>
                      <td className="py-2 pr-3">{FLUX[i.flux]}</td>
                      <td className="break-all py-2 pr-3">{i.domaines.join(', ') || 'aucun'}</td>
                      <td className="py-2">{i.en_service ? 'En service' : 'Hors service'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Etats>
      </div>
    </section>
  );
}

export function ServeursPage() {
  const requete = useServeurs();
  const config = useConfiguration();
  const nbIp = useIpDomaines().data?.ips.filter((i) => i.en_service).length;
  return (
    <div>
      <Entete
        title="Serveurs et adresses IP"
        phrase={requete.data && requete.data.length > 0 ? <>{requete.data.length} serveur{requete.data.length > 1 ? 's' : ''}{nbIp === undefined ? null : <> · {nbIp} {nbIp > 1 ? 'adresses IP' : 'adresse IP'}</>}{config.data?.prete ? <> · version {config.data.prete.numero} prête</> : null}.</> : undefined}
      />
      <OngletsServeurs />
      <div className="mt-4 space-y-4">
        <Etats
          requete={requete}
          contexte="les serveurs d’envoi"
          estVide={(d) => d.length === 0}
          vide={<EmptyState title="Aucun serveur d’envoi" description="Le premier serveur d’envoi apparaîtra ici dès qu’il sera relié." />}
        >
          {(serveurs) => <>{serveurs.map((s) => <BlocServeur key={s.id} serveur={s} />)}</>}
        </Etats>
        <AdressesIp />
      </div>
    </div>
  );
}
