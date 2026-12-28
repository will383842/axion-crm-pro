/**
 * Connexion au CRM (DM2-CNF) : l'adaptateur actif (CRM Pro), la santé de la
 * connexion, ce qui passe et ne passe pas. Maquette : `maquettes/reglages-envoi.html`.
 */
import { PlugZap, RefreshCw } from 'lucide-react';
import { Button, PageHeader, StatusPill, type StatusTone } from '@/components/ui';
import { useConnexionCrm, useTesterConnexionCrm, type ConnexionCrm } from '@/features/envoi/conformite/composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, Etat, messageDErreur } from '@/features/envoi/conformite/composants/commun';
import { dateEtHeure } from '@/features/envoi/conformite/composants/format';
import { OngletsReglages } from './OngletsReglages';

const ADAPTATEUR: Record<ConnexionCrm['adaptateur'], string> = { interne: 'CRM de l’application (interne)', crm_pro: 'CRM Pro', generique: 'CRM générique', aucun: 'Aucun CRM (carnet d’Envoi)' };
const SANTE: Record<ConnexionCrm['etat'], { libelle: string; ton: StatusTone }> = {
  vert: { libelle: 'Connexion en bonne santé', ton: 'success' },
  ambre: { libelle: 'Connexion à surveiller', ton: 'warning' },
  rouge: { libelle: 'Connexion interrompue', ton: 'danger' },
  bleu: { libelle: 'Connexion en cours', ton: 'info' },
  gris: { libelle: 'Connexion inconnue', ton: 'neutral' },
};

function Liste({ titre, lignes }: { titre: string; lignes: string[] }) {
  return (
    <Bloc titre={titre}>
      <ul className="list-disc space-y-1 pl-5 text-sm text-slate-700">
        {lignes.map((l) => (
          <li key={l}>{l}</li>
        ))}
      </ul>
    </Bloc>
  );
}

/** Le résultat du test, en une phrase : un clic ne reste jamais sans réponse. */
function resultat(c: ConnexionCrm): string {
  if (c.etat === 'rouge') return 'Test raté : les contacts du CRM n’ont pas pu être lus. Réessayez dans un instant.';
  if (c.etat !== 'vert') return 'Test fait, sans conclusion : l’état de la connexion reste inconnu.';
  return c.contacts_vus === 0 ? 'Test réussi : le CRM répond, mais il ne contient aucun contact.' : `Test réussi : le CRM répond, ${c.contacts_vus.toLocaleString('fr-FR')} ${c.contacts_vus > 1 ? 'contacts lus' : 'contact lu'}.`;
}

export function ConnexionCrmPage() {
  const requete = useConnexionCrm();
  const tester = useTesterConnexionCrm();
  return (
    <div>
      <PageHeader
        title="Connexion au CRM"
        surTitre="Envoi"
        subtitle="Envoi se branche sur un CRM par un adaptateur ; le CRM Pro est le premier."
        actions={
          <Button droit="gererEspace" iconLeft={<RefreshCw className="h-4 w-4" aria-hidden />} loading={tester.isPending} className={CLASSE_BOUTON_MOBILE} onClick={() => tester.mutate()}>
            Tester la connexion
          </Button>
        }
      />
      <OngletsReglages />
      <Annonce message={tester.isError ? messageDErreur(tester.error, 'Le test n’a pas pu se faire. Réessayez dans un instant.') : null} ton="erreur" />
      <Annonce message={tester.data && !tester.isPending ? resultat(tester.data) : null} ton={tester.data?.etat === 'rouge' ? 'erreur' : 'ok'} />
      <Etat requete={requete} contexte="la connexion au CRM">
        {(c) => (
          <div className="space-y-4">
            <Bloc titre="Adaptateur actif" icone={<PlugZap className="h-5 w-5" />} droite={<StatusPill tone={SANTE[c.etat].ton}>{SANTE[c.etat].libelle}</StatusPill>}>
              <p className="text-2xl font-semibold text-slate-900 md:text-3xl">{ADAPTATEUR[c.adaptateur]}</p>
              <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                <div><dt className="text-xs text-slate-500">Dernière synchronisation</dt><dd className="text-slate-800">{c.derniere_synchro_le ? dateEtHeure(c.derniere_synchro_le) : c.adaptateur === 'interne' ? 'Aucune à faire : lecture directe' : 'Jamais'}</dd></div>
                <div><dt className="text-xs text-slate-500">Contacts vus</dt><dd className="text-slate-800">{c.etat === 'rouge' ? 'Non lus' : c.contacts_vus.toLocaleString('fr-FR')}</dd></div>
              </dl>
            </Bloc>
            <div className="grid gap-4 lg:grid-cols-2">
              <Liste titre="Ce qui passe" lignes={c.ce_qui_passe} />
              <Liste titre="Ce qui ne passe pas" lignes={c.ce_qui_ne_passe_pas} />
            </div>
          </div>
        )}
      </Etat>
    </div>
  );
}
