/** DM2-INF — « Configuration » : versions, en lecture : appliquer et revenir restent fermés côté serveur. */
import { EmptyState, StatusPill } from '@/components/ui';
import { useConfiguration, type Configuration, type VersionConfiguration } from './composants/api';
import { Entete } from './composants/Entete';
import { Etats } from './composants/Etats';
import { BoutonRaisonne } from '../creation/composants';
import { CONFIGURATION_FERMEE } from '../composants/EssaisFermes';
import { BOUTON_TACTILE } from './composants/Formulaire';
import { dateHeure } from './composants/format';
import { OngletsServeurs } from './OngletsServeurs';

const RESULTAT: Record<VersionConfiguration['resultat'], { mot: string; ton: 'success' | 'neutral' | 'warning' | 'info' }> = {
  prete: { mot: 'Prête', ton: 'info' },
  appliquee: { mot: 'Appliquée', ton: 'success' },
  remplacee: { mot: 'Remplacée', ton: 'neutral' },
  retour_automatique: { mot: 'Retour automatique', ton: 'warning' },
  invalide: { mot: 'Refusée', ton: 'warning' },
  retour_arriere: { mot: 'Retour arrière', ton: 'warning' },
  derive_refusee: { mot: 'Dérive refusée', ton: 'warning' },
  incertaine: { mot: 'À vérifier', ton: 'warning' },
};
const SIGNE = { ajout: '+', retrait: '−', modification: '~' } as const;
const SORTE = { ajout: 'Ajout', retrait: 'Retrait', modification: 'Changement' } as const;

function Contenu({ config }: { config: Configuration }) {
  return (
    <div className="space-y-4">
      {config.prete ? (
        <section aria-labelledby="prete-titre" className="rounded-xl bg-sky-50 p-4 ring-1 ring-sky-200">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 id="prete-titre" className="text-lg font-bold text-slate-900">Version {config.prete.numero} prête</h2>
            <StatusPill tone="info">Prête</StatusPill>
          </div>
          <p className="mt-1 text-sm text-slate-700">{config.prete.changements.length > 0 ? 'Différences en clair ci-dessous.' : 'Le détail des différences n’est pas conservé.'}</p>
          <ul className="mt-3 space-y-1 text-sm">
            {config.prete.changements.map((c) => (
              <li key={c.libelle} className="flex gap-2"><span aria-hidden className="font-bold">{SIGNE[c.sorte]}</span><span className="sr-only">{SORTE[c.sorte]} : </span><span>{c.libelle}</span></li>
            ))}
          </ul>
          <div className="mt-3">
            <BoutonRaisonne variant="primary" className={BOUTON_TACTILE} raison={CONFIGURATION_FERMEE}>Appliquer la version {config.prete.numero}</BoutonRaisonne>
          </div>
        </section>
      ) : (
        <EmptyState title="Aucune version n’attend" description="Quand un réglage du serveur change, la version à relire apparaît ici." />
      )}
      <section aria-labelledby="histo-titre" className="rounded-xl bg-white p-4 ring-1 ring-slate-200">
        <h2 id="histo-titre" className="text-lg font-bold text-slate-900">Historique</h2>
        <div className="relative mt-2 overflow-x-auto">
          <table className="w-full min-w-[32rem] text-left text-sm">
            <caption className="sr-only">Versions de la configuration</caption>
            <thead><tr className="text-xs text-slate-500">
              <th scope="col" className="py-1 pr-3 font-medium">Version</th><th scope="col" className="py-1 pr-3 font-medium">Quand</th><th scope="col" className="py-1 pr-3 font-medium">Par</th><th scope="col" className="py-1 pr-3 font-medium">Résultat</th>
            </tr></thead>
            <tbody>
              {config.historique.map((v) => (
                <tr key={v.numero} className="border-t border-slate-100">
                  <th scope="row" className="py-2 pr-3 font-semibold text-slate-900">{v.numero}</th>
                  <td className="py-2 pr-3">{dateHeure(v.appliquee_le ?? v.creee_le)}</td>
                  <td className="py-2 pr-3">{v.par ?? '—'}</td>
                  <td className="py-2 pr-3"><StatusPill tone={RESULTAT[v.resultat].ton}>{RESULTAT[v.resultat].mot}</StatusPill></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>
    </div>
  );
}

export function ConfigurationPage() {
  const requete = useConfiguration();
  const c = requete.data;
  return (
    <div>
      <Entete
        title="Configuration"
        phrase={c && (c.courante || c.prete) ? <>{c.courante ? `Version ${c.courante.numero} en service` : 'Aucune version en service'}{c.prete ? ` · version ${c.prete.numero} prête` : ''}.</> : undefined}
      />
      <OngletsServeurs />
      <div className="mt-4">
        <Etats
          requete={requete}
          contexte="la configuration du serveur"
          estVide={(d) => !d.courante && !d.prete && d.historique.length === 0}
          vide={<EmptyState title="Aucune version de configuration" description="La première version apparaîtra ici dès le premier réglage du serveur." />}
        >
          {(config) => <Contenu config={config} />}
        </Etats>
      </div>
    </div>
  );
}
