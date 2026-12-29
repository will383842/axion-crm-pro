/**
 * Saisie groupée de la réputation (ENV-REPUTATION-N) : jusqu'à 12 domaines relevés dans Google Postmaster ou
 * Microsoft SNDS, enregistrés d'un coup (tout ou rien). Un constat « mauvaise » retient le palier de chauffe ;
 * aucun constat ne lève jamais une pause. Serveur : `POST /envoi/reputation/constats/lot` (propriétaire seul).
 */
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { useState, type FormEvent } from 'react';
import { Button, PageHeader } from '@/components/ui';
import { api } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { NoteProprietaire } from '../composants/NoteProprietaire';
import { OngletsSante } from './OngletsSante';

type Valeur = 'bonne' | 'moyenne' | 'mauvaise' | 'inconnue';
type Source = 'google_postmaster' | 'microsoft_snds';
interface Ligne { ressource: string; reputation: Valeur; preuve: string }

const NOMBRE = 12;
const SOURCES: Record<Source, string> = { google_postmaster: 'Google Postmaster', microsoft_snds: 'Microsoft SNDS' };
const VALEURS: Record<Valeur, string> = { bonne: 'Bonne', moyenne: 'Moyenne', mauvaise: 'Mauvaise', inconnue: 'Inconnue' };
const CLASSE_CHAMP = 'block min-h-11 w-full rounded-lg border border-slate-300 px-2 md:min-h-9 text-base md:text-sm';
/** Sous 768 px, chaque ligne s'empile : l'en-tête de colonne est redit au-dessus de son champ. */
const MOBILE = (libelle: string) => <span aria-hidden className="mb-1 block text-xs text-slate-600 md:hidden">{libelle}</span>;
const vide = (): Ligne => ({ ressource: '', reputation: 'bonne', preuve: '' });
const complete = (l: Ligne) => l.ressource.trim().length >= 3 && l.preuve.trim().length >= 10;
const commencee = (l: Ligne) => l.ressource.trim() !== '' || l.preuve.trim() !== '';

/** Jour de l'utilisateur (AAAA-MM-JJ, heure locale) : toISOString() donnerait le jour UTC, faux entre minuit et 1 h/2 h à Paris. */
function jourLocal(): string {
  const d = new Date();
  const deux = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${deux(d.getMonth() + 1)}-${deux(d.getDate())}`;
}

export function ReputationLotPage() {
  const qc = useQueryClient();
  const [source, setSource] = useState<Source>('google_postmaster');
  const [lignes, setLignes] = useState<Ligne[]>(() => Array.from({ length: NOMBRE }, vide));
  const remplies = lignes.filter(commencee);
  const pret = remplies.length > 0 && remplies.every(complete);
  const saisie = useMutation({
    mutationFn: async () => (await api.post<{ pauses_ouvertes: number }>('/envoi/reputation/constats/lot', {
      constats: remplies.map((l) => ({
        source, ressource_type: 'domaine', ressource: l.ressource.trim(), jour: jourLocal(), reputation: l.reputation, preuve: l.preuve.trim(),
      })),
    })).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['envoi', 'reputation'] }),
  });
  const maj = (i: number, p: Partial<Ligne>) => setLignes((ls) => ls.map((l, k) => (k === i ? { ...l, ...p } : l)));
  const envoyer = (e: FormEvent) => { e.preventDefault(); if (pret) saisie.mutate(); };
  const sansDroit = useMesPermissions().refuse('gererEspace');
  const statut = saisie.isError && isAxiosError(saisie.error) ? saisie.error.response?.status : undefined;

  return (
    <div>
      <PageHeader title="Saisie groupée" surTitre="Envoi" subtitle="Réputation de 12 domaines au plus, relevée dans la console du fournisseur. Elle peut freiner les envois, jamais les libérer." />
      <OngletsSante />
      <NoteProprietaire quoi="Seul le propriétaire de l’espace peut enregistrer un constat." />
      <form onSubmit={envoyer} className="mt-4 space-y-4" aria-label="Saisie groupée de la réputation">
        <label className="block text-sm">Source des constats
          <select className={`${CLASSE_CHAMP} mt-1 max-w-xs`} value={source} onChange={(e) => setSource(e.target.value as Source)}>
            {(Object.keys(SOURCES) as Source[]).map((s) => <option key={s} value={s}>{SOURCES[s]}</option>)}
          </select>
        </label>
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm md:min-w-[640px] max-md:block">
            <caption className="sr-only">Constats à enregistrer</caption>
            <thead className="text-xs text-slate-600 max-md:sr-only"><tr>
              <th scope="col" className="py-2 pr-3">Domaine</th><th scope="col" className="py-2 pr-3">Réputation</th><th scope="col" className="py-2">Ce qui a été lu (10 à 500 caractères, sans adresse e-mail)</th>
            </tr></thead>
            <tbody className="max-md:block">{lignes.map((l, i) => (
              <tr key={i} aria-label={`Ligne ${i + 1}`} className="border-t border-slate-100 align-top max-md:block max-md:py-2">
                <td className="py-2 pr-3 max-md:block max-md:py-1 max-md:pr-0">{MOBILE('Domaine')}<input aria-label={`Domaine ${i + 1}`} className={CLASSE_CHAMP} value={l.ressource} maxLength={253} onChange={(e) => maj(i, { ressource: e.target.value })} /></td>
                <td className="py-2 pr-3 max-md:block max-md:py-1 max-md:pr-0">
                  {MOBILE('Réputation')}
                  <select aria-label={`Réputation du domaine ${i + 1}`} className={CLASSE_CHAMP} value={l.reputation} onChange={(e) => maj(i, { reputation: e.target.value as Valeur })}>
                    {(Object.keys(VALEURS) as Valeur[]).map((v) => <option key={v} value={v}>{VALEURS[v]}</option>)}
                  </select>
                </td>
                <td className="py-2 max-md:block max-md:py-1">{MOBILE('Ce qui a été lu (10 à 500 caractères, sans adresse e-mail)')}<input aria-label={`Ce qui a été lu, domaine ${i + 1}`} className={CLASSE_CHAMP} value={l.preuve} maxLength={500} onChange={(e) => maj(i, { preuve: e.target.value })} /></td>
              </tr>
            ))}</tbody>
          </table>
        </div>
        <Button type="submit" variant="primary" className="min-h-11 md:min-h-9" loading={saisie.isPending} disabled={!pret || sansDroit}>Enregistrer les constats</Button>
        {saisie.isSuccess ? (
          <p role="status" className="text-sm text-emerald-700">
            {saisie.data.pauses_ouvertes > 0
              ? `Constats enregistrés. Le palier de chauffe est retenu (${saisie.data.pauses_ouvertes} ${saisie.data.pauses_ouvertes > 1 ? 'pauses ouvertes' : 'pause ouverte'}) ; seule une personne peut le lever.`
              : 'Constats enregistrés. Aucun constat mauvais : la chauffe n’est pas touchée.'}
          </p>
        ) : null}
        {saisie.isError ? (
          <p role="alert" className="text-sm text-red-700">
            {statut === 403 ? 'Seul le propriétaire peut saisir une réputation.' : statut === 422 ? 'Lot refusé, rien n’est enregistré : vérifiez chaque domaine et chaque preuve (aucune adresse e-mail, pas de doublon).' : 'Enregistrement impossible, rien n’est enregistré. Réessayez dans un instant.'}
          </p>
        ) : null}
      </form>
    </div>
  );
}
