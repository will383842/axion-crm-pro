import { CalendarCheck, FileText, Globe, Linkedin, Mail, Phone, Youtube, type LucideIcon } from 'lucide-react';
import { adresseDeSite, lienAppel, lienCourriel } from './liens';
import type { Canal, Canaux, Coordonnee } from './types';

const CANAUX: Record<Canal, { mot: string; icone: LucideIcon; absent: string; oppose: string; masque: string }> = {
  site: { mot: 'Site', icone: Globe, absent: 'pas de site', oppose: 'a refusé', masque: 'Site masqué' },
  telephone: { mot: 'Téléphone', icone: Phone, absent: 'pas de téléphone', oppose: 'ne pas appeler', masque: 'Téléphone masqué' },
  email: { mot: 'E-mail', icone: Mail, absent: 'pas d’e-mail', oppose: 'ne pas écrire', masque: 'E-mail masqué' },
  linkedin: { mot: 'LinkedIn', icone: Linkedin, absent: 'pas de LinkedIn', oppose: 'a refusé', masque: 'LinkedIn masqué' },
  youtube: { mot: 'YouTube', icone: Youtube, absent: 'pas de YouTube', oppose: 'a refusé', masque: 'YouTube masqué' },
  page: { mot: 'Page', icone: FileText, absent: 'pas de page', oppose: 'a refusé', masque: 'Page masquée' },
  inscription: { mot: 'Inscription', icone: CalendarCheck, absent: 'pas d’inscription', oppose: 'a refusé', masque: 'Inscription masquée' },
};
const ORDRE: Canal[] = ['site', 'telephone', 'linkedin', 'youtube', 'page', 'inscription', 'email'];
const CASE = 'flex min-h-11 min-w-16 flex-col items-center justify-center gap-0.5 px-1 text-center text-sm';
const OUVERT = `${CASE} rounded-lg font-semibold text-brand-700 hover:bg-brand-50`;

function lien(canal: Canal, valeur: string): string | null {
  if (canal === 'telephone') return lienAppel(valeur);
  return canal === 'email' ? lienCourriel(valeur) : adresseDeSite(valeur);
}

function UnCanal({ canal, c, nom, demander }: { canal: Canal; c: Coordonnee; nom: string; demander: (() => void) | undefined }) {
  const { mot, icone: Icone, ...dits } = CANAUX[canal];
  const dit = <><Icone className="h-5 w-5" aria-hidden />{mot}{c.a_verifier ? <span className="font-normal">à vérifier</span> : null}</>;
  const href = c.etat === 'ouvert' && c.valeur ? lien(canal, c.valeur) : null;
  if (href !== null) {
    const web = href.startsWith('http');
    return <a href={href} className={OUVERT} aria-label={`${mot} de ${nom}`} {...(web ? { target: '_blank', rel: 'noopener noreferrer' } : {})}>{dit}</a>;
  }
  if (c.etat === 'a_demander' && demander) return <button type="button" className={OUVERT} aria-label={`${mot} de ${nom}`} onClick={demander}>{dit}</button>;
  const etat = c.etat === 'absent' || c.etat === 'oppose' || c.etat === 'masque' ? dits[c.etat] : `${mot} à vérifier`;
  return <span className={`${CASE} max-w-24 text-slate-600`}>{etat}</span>;
}

/** Les moyens de joindre une fiche, e-mail en dernier. Une valeur n'est un lien que si le canal est ouvert. */
export function CanauxLigne({ canaux, nom, ordre = ORDRE, demander }: { canaux: Canaux; nom: string; ordre?: Canal[] | undefined; demander?: () => void }) {
  return (
    <div className="flex flex-wrap items-center justify-end gap-1">
      {ordre.map((canal) => {
        const c = canaux[canal];
        return c ? <UnCanal key={canal} canal={canal} c={c} nom={nom} demander={demander} /> : null;
      })}
    </div>
  );
}
