/**
 * Maquette e-sante : « Contrôle · État · Quoi faire ». Lecture seule, construite sur les champs
 * déjà renvoyés par `GET /envoi/sante` ; chaque contrôle mène à l'écran qui le traite (un seul endroit).
 */
import { Link } from '@tanstack/react-router';
import { Feu, type EtatFeu } from './Feu';

export interface DonneesControles {
  feu: EtatFeu;
  alertes: number;
  test_du_matin: { temoins_ok: number; temoins_total: number; etat: EtatFeu };
  domaines: { nom: string; etat: EtatFeu; chauffe?: object | null; listes_noires: number }[];
}

interface Ligne { nom: string; to: string; etat: EtatFeu; detail: string; action: string }

export function lignesControles(s: DonneesControles): Ligne[] {
  const enChauffe = s.domaines.filter((d) => d.chauffe);
  const listes = s.domaines.reduce((n, d) => n + d.listes_noires, 0);
  const pire = (l: EtatFeu[]): EtatFeu => (l.includes('rouge') ? 'rouge' : l.includes('ambre') ? 'ambre' : l.includes('gris') ? 'gris' : 'vert');
  return [
    { nom: 'Feu vert d’envoi', to: '/envoi/sante/feu-vert', etat: s.feu, detail: s.feu === 'vert' ? 'accordé' : 'à vérifier', action: s.feu === 'vert' ? 'Rien' : 'Ouvrir le feu vert' },
    { nom: 'Listes noires', to: '/envoi/domaines', etat: listes > 0 ? 'ambre' : 'vert', detail: listes > 0 ? `${listes} signalée${listes > 1 ? 's' : ''}` : 'aucune', action: listes > 0 ? 'Voir les domaines' : 'Rien' },
    { nom: 'Boîtes témoins', to: '/envoi/sante/chercher', etat: s.test_du_matin.etat, detail: `${s.test_du_matin.temoins_ok} témoins sur ${s.test_du_matin.temoins_total} reçus`, action: s.test_du_matin.etat === 'vert' ? 'Rien' : 'Surveiller' },
    { nom: 'Chauffe', to: '/envoi/chauffe', etat: pire(enChauffe.map((d) => d.etat)), detail: enChauffe.length === 0 ? 'aucun domaine en chauffe' : `${enChauffe.length} domaine${enChauffe.length > 1 ? 's' : ''} en chauffe`, action: 'Voir la chauffe' },
    { nom: 'Alertes ouvertes', to: '/envoi/alertes', etat: s.alertes > 0 ? 'ambre' : 'vert', detail: String(s.alertes), action: s.alertes > 0 ? 'Les traiter' : 'Rien' },
    { nom: 'Inscriptions aux outils', to: '/envoi/sante/inscriptions', etat: 'gris', detail: 'voir le suivi', action: 'Ouvrir' },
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
              <td className="py-2 pr-3"><Link to={l.to} className="font-medium text-produit hover:underline">{l.nom}</Link></td>
              <td className="py-2 pr-3"><span className="inline-flex flex-wrap items-center gap-2"><Feu etat={l.etat} /><span className="text-xs text-slate-600">{l.detail}</span></span></td>
              <td className="py-2">{l.action}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
