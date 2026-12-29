/**
 * Maquette e-sante : « Contrôle · État · Quoi faire ». Lecture seule, construite sur les champs
 * déjà renvoyés par `GET /envoi/sante` ; chaque contrôle mène à l'écran qui le traite (un seul endroit).
 */
import { Link } from '@tanstack/react-router';
import { Feu, type EtatFeu } from './Feu';

export interface DonneesControles {
  feu: EtatFeu;
  /** Nul : compte pas encore lu. */
  alertes: number | null;
  test_du_matin: { temoins_ok: number; temoins_total: number; etat: EtatFeu };
  domaines: { nom: string; etat: EtatFeu; chauffe?: object | null; listes_noires: number; listes_noires_controlees?: boolean | undefined }[];
}

interface Ligne { nom: string; to: string; hash?: string; etat: EtatFeu; detail: string; action: string }

export function lignesControles(s: DonneesControles): Ligne[] {
  const enChauffe = s.domaines.filter((d) => d.chauffe);
  const listes = s.domaines.reduce((n, d) => n + d.listes_noires, 0);
  const nonControles = s.domaines.filter((d) => d.listes_noires_controlees === false).length;
  const pire = (l: EtatFeu[]): EtatFeu => (l.includes('rouge') ? 'rouge' : l.includes('ambre') ? 'ambre' : l.includes('gris') ? 'gris' : 'vert');
  const etatChauffe = pire(enChauffe.map((d) => d.etat));
  return [
    { nom: 'Feu vert d’envoi', to: '/envoi/sante/feu-vert', etat: s.feu, detail: s.feu === 'vert' ? 'accordé' : 'à vérifier', action: s.feu === 'vert' ? 'Rien' : 'Ouvrir le feu vert' },
    { nom: 'Listes noires', to: '/envoi/domaines', etat: listes > 0 ? 'ambre' : nonControles > 0 ? 'gris' : 'vert', detail: listes > 0 ? `${listes} signalée${listes > 1 ? 's' : ''}` : nonControles > 0 ? `${nonControles} domaine${nonControles > 1 ? 's' : ''} pas encore contrôlé${nonControles > 1 ? 's' : ''}` : 'aucune', action: listes > 0 || nonControles > 0 ? 'Voir les domaines' : 'Rien' },
    { nom: 'Boîtes témoins', to: '/envoi/sante', hash: 'h-temoins', etat: s.test_du_matin.etat, detail: `${s.test_du_matin.temoins_ok} témoin${s.test_du_matin.temoins_ok > 1 ? 's' : ''} sur ${s.test_du_matin.temoins_total} reçus`, action: s.test_du_matin.etat === 'vert' && s.test_du_matin.temoins_ok === s.test_du_matin.temoins_total ? 'Rien' : 'Voir les témoins' },
    { nom: 'Chauffe', to: '/envoi/chauffe', etat: etatChauffe, detail: enChauffe.length === 0 ? 'non calculée : aucun envoi compté' : `${enChauffe.length} domaine${enChauffe.length > 1 ? 's' : ''} en chauffe`, action: etatChauffe === 'rouge' ? 'Traiter la chauffe' : etatChauffe === 'ambre' || etatChauffe === 'gris' ? 'Surveiller la chauffe' : 'Rien' },
    { nom: 'Alertes ouvertes', to: '/envoi/alertes', etat: s.alertes === null ? 'gris' : s.alertes > 0 ? 'ambre' : 'vert', detail: s.alertes === null ? 'non lu' : String(s.alertes), action: s.alertes !== null && s.alertes > 0 ? 'Les traiter' : 'Rien' },
  ];
}

export function TableauControles({ donnees }: { donnees: DonneesControles }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[520px] text-left text-sm">
        <caption className="sr-only">Contrôles de santé : état et quoi faire</caption>
        <thead className="text-xs text-slate-600"><tr><th scope="col" className="py-2 pr-3">Contrôle</th><th scope="col" className="py-2 pr-3">État</th><th scope="col" className="py-2">Quoi faire</th></tr></thead>
        <tbody>
          {lignesControles(donnees).map((l) => (
            <tr key={l.nom} className="border-t border-slate-100">
              <td className="py-2 pr-3"><Link to={l.to} {...(l.hash ? { hash: l.hash } : {})} className="font-medium text-produit hover:underline">{l.nom}</Link></td>
              <td className="py-2 pr-3"><span className="inline-flex flex-wrap items-center gap-2"><Feu etat={l.etat} /><span className="text-xs text-slate-600">{l.detail}</span></span></td>
              <td className="py-2">{l.action === 'Rien' ? l.action : <Link to={l.to} {...(l.hash ? { hash: l.hash } : {})} className="inline-flex min-h-11 items-center font-medium text-produit underline md:min-h-6">{l.action}</Link>}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
