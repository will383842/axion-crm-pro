/**
 * ENV-UI — compteurs du repli sur l'adresse générale (suivi de campagne). LECTURE SEULE : aucun bouton, aucun envoi.
 * Le serveur envoie `compteurs.repli` ; tant qu'il ne le fait pas (`undefined`), l'écran le dit au lieu d'inventer des zéros.
 */
import { AlertTriangle, Inbox } from 'lucide-react';
import { KpiCard } from '@/components/ui';
import { nombre } from './libelles';

export interface RepliCompteurs {
  /** Interrupteur du repli pour l'espace. */
  actif: boolean;
  inscrits: number;
  envoyes: number;
  reponses: number;
  /** Replis non programmés parce que le plafond du jour était atteint. */
  ecartes_plafond: number;
  plafond_jour: number;
}

const TITRE = 'Messages à l’adresse générale';

const valide = (r: RepliCompteurs) =>
  [r.inscrits, r.envoyes, r.reponses, r.ecartes_plafond, r.plafond_jour].every((n) => Number.isInteger(n) && n >= 0);

function Cadre({ children }: { children: React.ReactNode }) {
  return (
    <section aria-labelledby="titre-repli" className="space-y-3">
      <h2 id="titre-repli" className="text-lg font-bold text-slate-900">{TITRE}</h2>
      {children}
    </section>
  );
}

export function CompteursRepli({ repli }: { repli: RepliCompteurs | null | undefined }) {
  if (repli === undefined || repli === null) {
    // Le serveur ne fournit pas (encore) ces chiffres : simple information, pas une alerte.
    return (
      <Cadre>
        <p role="status" className="rounded-xl bg-slate-50 p-4 text-sm text-slate-700">Les chiffres de l’adresse générale ne sont pas disponibles pour le moment. Les autres compteurs de la page restent justes.</p>
      </Cadre>
    );
  }
  if (!valide(repli)) {
    return (
      <Cadre>
        <div role="alert" className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-slate-800">
          <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" aria-hidden />
          <p>Les chiffres de l’adresse générale ne sont pas disponibles pour le moment. Rien n’est perdu : les autres compteurs de la page restent justes.</p>
        </div>
      </Cadre>
    );
  }
  if (!repli.actif) {
    return (
      <Cadre>
        <p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-700">Le repli est éteint pour cet espace : aucun message n’est prévu à une adresse générale.</p>
      </Cadre>
    );
  }
  if (repli.inscrits === 0 && repli.ecartes_plafond === 0) {
    return (
      <Cadre>
        <div className="flex items-start gap-3 rounded-xl border-2 border-dashed border-slate-200 bg-white p-4 text-sm text-slate-700">
          <Inbox className="mt-0.5 h-5 w-5 shrink-0 text-slate-400" aria-hidden />
          <p>Aucun message de repli dans cette campagne. Ce n’est pas une panne : il n’y en a pas eu besoin.</p>
        </div>
      </Cadre>
    );
  }
  return (
    <Cadre>
      <p className="text-sm text-slate-600">
        Quand on n’a pas l’adresse d’une personne, on écrit une seule fois à l’adresse générale de l’entreprise, {nombre(repli.plafond_jour)} par jour au plus, sans relance.
      </p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div data-testid="repli-inscrits"><KpiCard label="Prévus" value={nombre(repli.inscrits)} sublabel="entreprises à écrire en repli" /></div>
        <div data-testid="repli-envoyes"><KpiCard label="Envoyés" value={nombre(repli.envoyes)} sublabel="déjà partis" /></div>
        <div data-testid="repli-reponses"><KpiCard label="Réponses" value={nombre(repli.reponses)} sublabel="reçues sur ce repli" tone="emerald" /></div>
        <div data-testid="repli-ecartes">
          <KpiCard label="Écartés" value={nombre(repli.ecartes_plafond)} sublabel={`${repli.ecartes_plafond > 1 ? 'écartées' : 'écartée'} : limite du jour atteinte`} tone="slate" />
        </div>
      </div>
    </Cadre>
  );
}
