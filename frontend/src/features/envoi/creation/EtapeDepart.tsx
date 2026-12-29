/** Étape 3 — Quand et par où ? Départ, fenêtre d'envoi, domaine puis boîtes, plafond. Une campagne part d'un seul domaine. */
import { useEffect, useState } from 'react';
import { Button, Skeleton } from '@/components/ui';
import { Bloc, BoutonRaisonne, CHAMP, Puces } from './composants';
import { useBoites, useContexte, type BoiteChoix } from './api';
import { ajouterJours, dateCourte, FENETRES, jourDeParis, pluriel } from './outils';
import { usePlanPrevu } from './rythme';
import { capacitesDe, DOMAINE_SANS_BOITE, domaineSansBoite, type Saisie } from './saisie';

const MOT_STATUT: Record<BoiteChoix['statut'], string> = {
  prete: 'Prête',
  ralentie: 'Ralentie',
  en_chauffe: 'En chauffe',
  suspendue: 'Suspendue',
  inconnu: 'État inconnu',
};

const domaineDe = (adresse: string): string => adresse.slice(adresse.lastIndexOf('@') + 1).toLowerCase();

export function EtapeDepart({
  saisie,
  modifier,
  restant,
  suite,
  retour,
}: {
  saisie: Saisie;
  /** `proposee` : valeur mise par l'écran, pas saisie par la personne. */
  modifier: (patch: Partial<Saisie>, proposee?: boolean) => void;
  restant: number;
  suite: () => void;
  retour: () => void;
}) {
  const boites = useBoites();
  const contexte = useContexte();
  const liste = boites.data ?? [];
  const capacites = capacitesDe(contexte.data);
  const raison = 'Bientôt : ce réglage n’est pas encore pris en charge par l’envoi.';
  // Un plafond ou des boîtes venus d'un ancien brouillon : regardé à l'ouverture, jamais après un choix fait ici.
  const [plafondLu] = useState(saisie.plafond);
  const retires = (!capacites.boites && saisie.boites.length > 0) || (!capacites.plafond && plafondLu !== 80);

  useEffect(() => {
    if (capacites.ab !== saisie.capacites.ab || capacites.boites !== saisie.capacites.boites || capacites.plafond !== saisie.capacites.plafond) modifier({ capacites }, true);
  }, [capacites.ab, capacites.boites, capacites.plafond]); // eslint-disable-line react-hooks/exhaustive-deps

  // Aucune boîte n'est cochée d'office. Le domaine est celui des boîtes déjà cochées ; sinon celui que la personne a choisi.
  const domaines = [...new Set(liste.map((b) => domaineDe(b.adresse)))].sort();
  const cochesDomaines = [...new Set(liste.filter((b) => saisie.boites.includes(b.id)).map((b) => domaineDe(b.adresse)))];
  const melange = capacites.boites && cochesDomaines.length > 1;
  const domaine = melange ? '' : (cochesDomaines[0] ?? saisie.domaineVoulu);
  const choisirDomaine = (choix: string) => {
    modifier({ domaineVoulu: choix, boites: [], boitesChoisies: true });
  };
  const affichees = capacites.boites ? liste.filter((b) => domaineDe(b.adresse) === domaine) : liste;

  const demain = (): string | null => (contexte.data ? ajouterJours(jourDeParis(new Date(contexte.data.maintenant)), 1) : null);
  const aujourdhui = contexte.data ? jourDeParis(new Date(contexte.data.maintenant)) : undefined;

  const bascule = (id: string, coche: boolean) => {
    const boitesNouvelles = coche ? [...saisie.boites, id] : saisie.boites.filter((x) => x !== id);
    const capacite = liste.filter((b) => boitesNouvelles.includes(b.id)).reduce((n, b) => n + b.quota_jour, 0);
    modifier({ boites: boitesNouvelles, boitesChoisies: true, plafond: capacites.plafond && capacite > 0 ? Math.min(saisie.plafond, capacite) || 1 : saisie.plafond });
  };

  // Capacité des boîtes cochées (à défaut, de toutes) : le serveur refuse au-dessus, l'écran le dit avant l'étape 4.
  const retenues = liste.filter((b) => saisie.boites.includes(b.id));
  const sommeBoites = liste.length === 0 ? null : (retenues.length > 0 ? retenues : liste).reduce((n, b) => n + b.quota_jour, 0);
  // Ce que le serveur dit pouvoir partir aujourd'hui de ces boîtes (domaine, IP, plafonds, chauffe) ; à défaut, la somme des boîtes.
  const rythme = useContexte(capacites.boites ? saisie.boites : []).data?.rythme?.par_jour;
  const capacite = rythme ?? sommeBoites;
  const plafondFautif = !capacites.plafond
    ? null
    : !Number.isInteger(saisie.plafond)
      ? 'Le plafond doit être un nombre entier.'
      : capacite !== null && saisie.plafond > capacite
        ? `Ce plafond dépasse la capacité des boîtes${rythme === undefined ? '' : ' et du domaine aujourd’hui'} : ${capacite} par jour au plus.`
        : null;
  const depart = saisie.depart === 'immediat' ? (aujourdhui ?? '') : saisie.jour;
  // Le plan reste annoncé quand le plafond saisi dépasse le rythme : le plan est déjà borné par le rythme.
  const { parJour, plan } = usePlanPrevu(saisie, restant, (plafondFautif === null || rythme !== undefined) && depart !== '' ? depart : null);
  const jours = plan?.jours ?? 0;
  const fin = plan?.fin ?? null;
  const blocage = boites.isPending
    ? 'Lecture des boîtes d’envoi…'
    : domaineSansBoite(saisie)
      ? DOMAINE_SANS_BOITE
      : saisie.depart === 'programme' && saisie.jour === ''
        ? 'Choisissez d’abord le jour de départ, ou le départ au clic sur « Lancer ».'
        : null;

  return (
    <Bloc titre="Quand et par où ?" mot="Étape 3 sur 5" etiquette="Étape 3">
      <Puces<Saisie['depart']>
        libelle="Départ"
        options={[
          { id: 'immediat', libelle: 'Au clic sur « Lancer »' },
          { id: 'programme', libelle: 'Programmer' },
        ]}
        valeur={saisie.depart}
        onChange={(depart) => { modifier({ depart }); }}
      />

      {saisie.depart === 'programme' ? (
        <div className="mt-4 grid gap-3 sm:grid-cols-2">
          <div>
            <label htmlFor="depart-jour" className="mb-1 block text-xs font-medium text-slate-600">Jour</label>
            <input
              id="depart-jour"
              type="date"
              className={CHAMP}
              value={saisie.jour}
              {...(aujourdhui ? { min: aujourdhui } : {})}
              onChange={(ev) => { modifier({ jour: ev.target.value }); }}
            />
          </div>
          <div>
            <label htmlFor="depart-heure" className="mb-1 block text-xs font-medium text-slate-600">Heure</label>
            <input
              id="depart-heure"
              type="time"
              className={CHAMP}
              value={saisie.heure}
              onChange={(ev) => { modifier({ heure: ev.target.value }); }}
            />
          </div>
          <div className="sm:col-span-2">
            <BoutonRaisonne
              variant="secondary"
              raison={demain() !== null ? null : contexte.isError ? 'L’heure du serveur n’a pas pu être lue : choisissez le jour ci-dessus.' : 'Lecture de l’heure du serveur…'}
              onClick={() => {
                const d = demain();
                if (d !== null) modifier({ depart: 'programme', jour: d, heure: '09:00' });
              }}
            >
              Demain 9:00
            </BoutonRaisonne>
          </div>
        </div>
      ) : (
        <p className="mt-3 text-sm text-slate-600">Après la validation par code e-mail, la campagne est « Programmée, à lancer » : elle part quand vous cliquez « Lancer ».</p>
      )}

      <div className="mt-4 grid gap-3 sm:grid-cols-2">
        <div>
          <label htmlFor="fenetre" className="mb-1 block text-xs font-medium text-slate-600">Fenêtre d’envoi</label>
          <select id="fenetre" className={CHAMP} value={saisie.fenetre} onChange={(ev) => { modifier({ fenetre: ev.target.value as Saisie['fenetre'] }); }}>
            {FENETRES.map((f) => <option key={f.id} value={f.id}>{f.libelle}</option>)}
          </select>
        </div>
        <div>
          <label htmlFor="plafond" className="mb-1 block text-xs font-medium text-slate-600">Plafond de cette campagne</label>
          <input
            id="plafond"
            type="number"
            min={1}
            className={CHAMP}
            value={saisie.plafond}
            disabled={!capacites.plafond}
            aria-describedby={capacites.plafond ? 'plafond-aide' : 'plafond-aide plafond-refus'}
            onChange={(ev) => { modifier({ plafond: Math.max(1, Number(ev.target.value) || 1) }); }}
          />
          <span id="plafond-aide" className="mt-1 block text-xs text-slate-600">par jour, toutes boîtes</span>
          {plafondFautif !== null ? <p role="alert" className="mt-1 text-sm text-amber-800">{plafondFautif}</p> : null}
          {capacites.plafond ? null : <span id="plafond-refus" className="mt-1 block text-sm text-slate-600">{raison}</span>}
        </div>
      </div>

      <h3 className="mb-2 mt-5 text-sm font-semibold text-slate-900">Boîtes d’envoi</h3>
      {capacites.boites ? null : <p id="boites-refus" className="mb-2 text-sm text-slate-600">{raison}</p>}
      {retires ? <p role="status" className="mb-2 text-sm text-slate-600">Réglages retirés : non pris en charge (boîtes ou plafond d’un ancien brouillon).</p> : null}
      <div className="mb-3">
        <label htmlFor="domaine-envoi" className="mb-1 block text-xs font-medium text-slate-600">Domaine d’envoi</label>
        <select
          id="domaine-envoi"
          className={CHAMP}
          value={capacites.boites ? domaine : ''}
          disabled={!capacites.boites}
          aria-describedby="domaine-aide"
          onChange={(ev) => { choisirDomaine(ev.target.value); }}
        >
          <option value="">Aucun choix : l’envoi prend une boîte active au départ</option>
          {domaines.map((d) => <option key={d} value={d}>{d}</option>)}
        </select>
        <span id="domaine-aide" className="mt-1 block text-sm text-slate-600">Une campagne part d’un seul domaine : choisissez-le, puis ses boîtes.</span>
        {melange ? <p role="alert" className="mt-1 text-sm text-amber-800">Des boîtes de plusieurs domaines sont cochées : choisissez un domaine.</p> : null}
      </div>
      {boites.isPending ? (
        <Skeleton className="h-24 w-full" />
      ) : affichees.length === 0 ? null : (
        <ul className="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200">
          {affichees.map((b) => (
            <li key={b.id}>
              <label htmlFor={`boite-${b.id}`} className="flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2">
                <input
                  id={`boite-${b.id}`}
                  type="checkbox"
                  className="h-4 w-4 accent-[var(--color-produit)]"
                  checked={capacites.boites && saisie.boites.includes(b.id)}
                  disabled={!capacites.boites}
                  {...(capacites.boites ? {} : { 'aria-describedby': 'boites-refus' })}
                  onChange={(ev) => { bascule(b.id, ev.target.checked); }}
                />
                <span className="min-w-0 flex-1">
                  <strong className="block break-all text-sm text-slate-900">{b.adresse}</strong>
                  <span className="text-xs text-slate-600">{b.quota_jour} par jour</span>
                </span>
                <span className="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{MOT_STATUT[b.statut]}</span>
              </label>
            </li>
          ))}
        </ul>
      )}

      <dl className="mt-4 grid grid-cols-3 gap-3 text-center">
        <div className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
          <dd className="text-lg font-semibold text-slate-900">{parJour ?? '—'}</dd>
          <dt className="text-xs text-slate-600">par jour au plus</dt>
        </div>
        <div className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
          <dd className="text-lg font-semibold text-slate-900">{jours > 0 ? pluriel(jours, 'jour', 'jours') : '—'}</dd>
          <dt className="text-xs text-slate-600">pour tout envoyer</dt>
        </div>
        <div className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
          <dd className="text-lg font-semibold text-slate-900">{fin ? dateCourte(fin) : '—'}</dd>
          <dt className="text-xs text-slate-600">fin prévue, relances comprises</dt>
        </div>
      </dl>

      <div className="mt-6 flex flex-wrap gap-2">
        <BoutonRaisonne variant="primary" raison={blocage} onClick={suite}>
          Continuer : vérification
        </BoutonRaisonne>
        <Button variant="ghost" onClick={retour}>Retour</Button>
      </div>
    </Bloc>
  );
}
