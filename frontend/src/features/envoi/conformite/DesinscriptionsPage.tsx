/**
 * Désinscriptions (DM2-CNF) : le registre « ne plus écrire » (jamais effacé),
 * « Puis-je écrire à… ? » et l'export du registre en preuve.
 * Maquette : `maquettes/desinscriptions.html`.
 */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { Download } from 'lucide-react';
import { Button, KpiCard, PageHeader, SiDroit } from '@/components/ui';
import { messageExport } from '@/lib/api';
import { exporterRegistre, useRegistre } from './composants/api';
import { Annonce, CLASSE_BOUTON_MOBILE } from './composants/commun';
import { BoutonImporterListe } from './composants/ImportListeRefus';
import { PuisJeEcrire } from './composants/PuisJeEcrire';
import { BoutonInscrire, RegistreOpposition } from './composants/RegistreOpposition';

export function DesinscriptionsPage() {
  const [recherche, setRecherche] = useState('');
  const [exportErreur, setExportErreur] = useState<string | null>(null);
  const [exportFait, setExportFait] = useState(false);
  const global = useRegistre('');
  const resume = global.data?.resume;

  const [exportEnCours, setExportEnCours] = useState(false);

  async function exporter() {
    setExportEnCours(true);
    setExportErreur(null);
    setExportFait(false);
    try {
      await exporterRegistre();
      setExportFait(true);
    } catch (e) {
      setExportErreur(messageExport(e, 'L’export n’a pas pu être produit. Réessayez.'));
    } finally {
      setExportEnCours(false);
    }
  }

  return (
    <div>
      <PageHeader
        title="Désinscriptions"
        surTitre="Envoi"
        subtitle={`${resume?.total ?? '…'} oppositions, jamais effacées. Partagées avec le CRM.`}
        actions={
          <>
            <Link to="/envoi/desinscriptions/ecartees" className={`${CLASSE_BOUTON_MOBILE} inline-flex items-center rounded-lg border border-slate-300 px-3 text-sm font-medium`}>Adresses écartées</Link>
            <BoutonInscrire />
            <BoutonImporterListe />
            {/* Le serveur exige les DEUX droits. */}
            <SiDroit droit="gererEspace">
              <Button droit="exporter" variant="secondary" iconLeft={<Download className="h-4 w-4" aria-hidden />} className={CLASSE_BOUTON_MOBILE} loading={exportEnCours} onClick={() => void exporter()}>
                Exporter le registre (preuve)
              </Button>
            </SiDroit>
          </>
        }
      />
      <Annonce message={exportErreur} ton="erreur" />
      <Annonce message={exportFait ? 'Le registre a été téléchargé (fichier CSV).' : null} />
      <div className="space-y-4">
        <PuisJeEcrire />
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <KpiCard label="Oppositions" value={resume?.total ?? '—'} sublabel="jamais effacées" tone="slate" />
          <KpiCard label="Ce mois" value={resume?.ce_mois ?? '—'} sublabel={resume ? `dont ${resume.ce_mois_par_lien} par le lien` : 'par le lien : inconnu'} tone="slate" />
          <KpiCard label="Domaines entiers" value={resume?.domaines_entiers ?? '—'} sublabel={resume ? `${resume.organisations} ${resume.organisations > 1 ? 'organisations entières' : 'organisation entière'}` : 'organisations : inconnu'} tone="slate" />
        </div>
        <RegistreOpposition recherche={recherche} onRecherche={setRecherche} />
      </div>
    </div>
  );
}
