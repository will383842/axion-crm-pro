<?php

namespace App\Crm\FileContact;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * V4-15 — rassemble les faits d'un espace et les soumet à {@see RegleContact}. LECTURE SEULE : aucun état changé,
 * aucune fonction d'appel, de SMS ou d'envoi. Aucun écran ne le consomme encore. Échec fermé : toute erreur ⇒ rien.
 *
 * LA PERSONNE, PAS LA FICHE : refus, tentatives et oppositions se lisent sur le même groupe de fiches, celui de
 * {@see PersonnesReunies} (clé de personne, numéro, adresse, contact relié ; corbeille comprise).
 *
 * AFFAIRE SANS CONTACT (contact principal retiré) : on ne sait plus qui a refusé. Ses tentatives et son refus valent pour
 * l'entreprise et pour tous ses contacts.
 *
 * LECTURE PAR LOTS : ce qui s'écarte sans calcul l'est en SQL, puis on lit jusqu'à remplir les places du jour. `ecartes`
 * ne cite donc que les affaires LUES puis refusées ; rien n'est lu quand la file est fermée ou qu'il n'y a plus de place.
 *
 * V4-25 ne garde que le compteur et la DERNIÈRE tentative d'une affaire : si celle-ci a moins de 30 jours, tout le
 * compteur est compté dans les 30 jours. On peut proposer trop peu, jamais trop.
 *
 * @phpstan-type Affaire array{n: int, jour: bool, refus: bool}
 * @phpstan-type Historique array{affaires: array<int, Affaire>, parGroupe: array<string, array<int, true>>, parSociete: array<int, array<int, true>>, personnes_du_jour: int}
 *
 * @phpstan-import-type Candidat from RegleContact
 */
final class FileContact
{
    private const ETAPES = ['a_contacter', 'contacte'];

    private const LOT = 200;

    /**
     * Formes juridiques INSEE d'une personne morale. Tout le reste (« 1… » entreprise individuelle, « 2… » groupement de
     * personnes, vide, texte libre, code hors nomenclature) est traité comme une personne.
     */
    private const FORME_SOCIETE = '^(3[12]|41|5[1-8]|6[1-59]|7[1-4]|8[1-5]|9[1-3])[0-9]{2}$|^99[07]0$';

    /** Le temps d'une construction. */
    private PersonnesReunies $personnes;

    /** @var array<string, bool> groupe de fiches => opposé, le temps d'une construction */
    private array $jugees = [];

    /** @return array{fermeture: ?string, proposables: list<int>, ecartes: array<int, list<string>>} */
    public function construire(string $workspaceId, ?CarbonImmutable $maintenant = null): array
    {
        $t = $maintenant ?? CarbonImmutable::now('UTC');
        $this->personnes = new PersonnesReunies($workspaceId);
        $this->jugees = [];

        try {
            return WorkspaceContext::run($workspaceId, fn (): array => $this->remplir($workspaceId, $t));
        } catch (Throwable $e) {
            report($e);

            return ['fermeture' => 'illisible', 'proposables' => [], 'ecartes' => []];
        }
    }

    /** @return array{fermeture: ?string, proposables: list<int>, ecartes: array<int, list<string>>} */
    private function remplir(string $workspaceId, CarbonImmutable $t): array
    {
        $reglages = ReglagesFileContact::lire($workspaceId);
        $regle = new RegleContact;
        $fermeture = $regle->fermeture($reglages, $t);
        $proposables = $ecartes = $vues = [];
        if ($fermeture !== null) {
            return ['fermeture' => $fermeture, 'proposables' => [], 'ecartes' => []];
        }

        $historique = $this->historique($workspaceId, $t);
        $dernier = null;
        while ((int) $reglages['plafond_jour'] > $historique['personnes_du_jour'] + count($proposables)) {
            $lignes = $this->lot($workspaceId, $t, $dernier);
            if ($lignes === []) {
                break;
            }
            $dernier = $lignes[count($lignes) - 1];
            $candidats = $this->candidats($workspaceId, $lignes, $historique);
            $r = $regle->evaluer($reglages, $t, $candidats, $historique['personnes_du_jour'] + count($proposables), $vues);
            $cles = array_column($candidats, 'cles', 'id');
            foreach ($r['proposables'] as $id) {
                $proposables[] = $id;
                $vues += array_fill_keys($cles[$id], true);
            }
            $ecartes += $r['ecartes'];
        }

        return ['fermeture' => null, 'proposables' => $proposables, 'ecartes' => $ecartes];
    }

    /**
     * Tentatives et refus de TOUTES les affaires de l'espace (ouvertes ou non), rangés par personne.
     *
     * @return Historique
     */
    private function historique(string $workspaceId, CarbonImmutable $t): array
    {
        $affaires = $parGroupe = $parSociete = $vuesDuJour = [];
        $depuis = $t->subDays(30);
        $minuit = self::minuit($t);
        $lignes = array_values(DB::table('deals as d')
            ->leftJoin('contacts as c', static fn ($j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
            ->where('d.workspace_id', $workspaceId)
            ->where(static fn ($q) => $q->whereNotNull('d.derniere_tentative_le')->orWhereNotNull('d.derniere_tentative_resultat'))
            ->orderBy('d.id')
            ->get(['d.id', 'd.company_id', 'c.id as contact_id', 'd.nb_tentatives_contact', 'd.derniere_tentative_le', 'd.derniere_tentative_resultat'])->all());
        $contacts = [];
        foreach ($lignes as $l) {
            if ($l->contact_id === null) {
                $parSociete[(int) $l->company_id][(int) $l->id] = true;
            } else {
                $contacts[] = (int) $l->contact_id;
            }
        }
        $deLaSociete = $this->contactsDesSocietes($workspaceId, array_keys($parSociete));
        $this->personnes->charger(array_merge($contacts, ...$deLaSociete));

        foreach ($lignes as $l) {
            $id = (int) $l->id;
            $le = $l->derniere_tentative_le === null ? null : CarbonImmutable::parse((string) $l->derniere_tentative_le);
            $affaires[$id] = [
                'n' => $le !== null && $le->greaterThanOrEqualTo($depuis) ? max(1, (int) $l->nb_tentatives_contact) : 0,
                'jour' => $le !== null && $le->greaterThanOrEqualTo($minuit),
                'refus' => $l->derniere_tentative_resultat === 'refus', // quel que soit son âge
            ];
            $groupes = array_map($this->personnes->groupe(...), $l->contact_id === null ? $deLaSociete[(int) $l->company_id] ?? [] : [(int) $l->contact_id]);
            foreach ($groupes as $groupe) {
                $parGroupe[$groupe][$id] = true;
            }
            if ($affaires[$id]['jour']) {
                $vuesDuJour[$groupes[0] ?? "s:{$l->company_id}"] = true;
            }
        }
        $duJour = count($vuesDuJour);

        return ['affaires' => $affaires, 'parGroupe' => $parGroupe, 'parSociete' => $parSociete, 'personnes_du_jour' => $duJour];
    }

    /**
     * Tous les contacts de ces entreprises, corbeille comprise.
     *
     * @param  list<int>  $societes
     * @return array<int, list<int>>
     */
    private function contactsDesSocietes(string $workspaceId, array $societes): array
    {
        $contacts = [];
        foreach (array_chunk($societes, 1000) as $lot) {
            foreach (DB::table('contacts')->where('workspace_id', $workspaceId)->whereIn('company_id', $lot)->orderBy('id')->get(['id', 'company_id']) as $c) {
                $contacts[(int) $c->company_id][] = (int) $c->id;
            }
        }

        return $contacts;
    }

    /**
     * Un lot d'affaires ouvertes, les jamais tentées d'abord, après `$dernier`. Écarté ici : tout ce qu'une condition SQL suffit à refuser.
     *
     * @return list<stdClass>
     */
    private function lot(string $workspaceId, CarbonImmutable $t, ?stdClass $dernier): array
    {
        $requete = DB::table('deals as d')
            ->join('companies as s', static fn ($j) => $j->on('s.id', '=', 'd.company_id')->on('s.workspace_id', '=', 'd.workspace_id'))
            ->join('contacts as c', static fn ($j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
            ->where('d.workspace_id', $workspaceId)->where('d.status', 'open')->whereIn('d.etape', self::ETAPES)
            ->whereNull('c.deleted_at')->whereNull('s.deleted_at')->whereNull('s.insee_non_diffusible_le')->whereNull('s.insee_ferme_le')
            ->whereRaw("btrim(COALESCE(c.phone, '')) <> ''")
            ->whereIn('c.legal_basis', RegleContact::BASES_TELEPHONE)
            ->where(static fn ($q) => $q->whereIn('c.legal_basis', RegleContact::BASES_CONSOMMATEUR)->orWhereRaw('s.legal_form ~ ?', [self::FORME_SOCIETE]))
            ->whereRaw("COALESCE(d.derniere_tentative_resultat, '') NOT IN ('refus', 'coordonnee_invalide')")
            ->where(static fn ($q) => $q->whereNull('d.derniere_tentative_le')->orWhere('d.derniere_tentative_le', '<', self::minuit($t)->format('Y-m-d H:i:sP')))
            ->where(static fn ($q) => $q->whereNull('d.prochaine_relance_le')->orWhere('d.prochaine_relance_le', '<=', $t->format('Y-m-d H:i:sP')));
        if ($dernier !== null && $dernier->derniere_tentative_le === null) {
            $requete->where(static fn ($q) => $q->where('d.id', '>', $dernier->id)->orWhereNotNull('d.derniere_tentative_le'));
        } elseif ($dernier !== null) {
            $requete->whereRaw('(d.derniere_tentative_le, d.id) > (?::timestamptz, ?::bigint)', [$dernier->derniere_tentative_le, $dernier->id]);
        }

        return array_values($requete->orderByRaw('d.derniere_tentative_le ASC NULLS FIRST')->orderBy('d.id')->limit(self::LOT)->get([
            'd.id', 'd.company_id', 'd.primary_contact_id', 'd.derniere_tentative_le', 'd.derniere_tentative_resultat', 'd.prochaine_relance_le',
            'c.phone', 'c.legal_basis', 's.siren', 's.legal_form',
        ])->all());
    }

    /**
     * @param  list<stdClass>  $lignes
     * @param  Historique  $historique
     * @return list<Candidat>
     */
    private function candidats(string $workspaceId, array $lignes, array $historique): array
    {
        $this->personnes->charger(array_map(static fn (stdClass $l): int => (int) $l->primary_contact_id, $lignes));
        $opposees = $this->opposees($workspaceId, $lignes);
        $exclus = NePasDemarcher::exclues($workspaceId, array_map(static fn (stdClass $l): string => trim((string) $l->siren), $lignes));
        $candidats = [];
        foreach ($lignes as $l) {
            $groupe = $this->personnes->groupe((int) $l->primary_contact_id);
            $passe = array_intersect_key($historique['affaires'], ($historique['parGroupe'][$groupe] ?? []) + ($historique['parSociete'][(int) $l->company_id] ?? []));
            $candidats[] = [
                'id' => (int) $l->id,
                'cles' => [$groupe],
                'telephone' => (string) $l->phone,
                'base_legale' => $l->legal_basis,
                'comme_personne' => preg_match('/' . self::FORME_SOCIETE . '/D', (string) $l->legal_form) !== 1,
                'opposee' => isset($opposees[(int) $l->id]),
                'exclusions' => isset($exclus[trim((string) $l->siren)]) ? ['ne_pas_demarcher'] : [],
                'tentatives_30j' => array_sum(array_column($passe, 'n')),
                'tentee_aujourdhui' => in_array(true, array_column($passe, 'jour'), true),
                'dernier_resultat' => in_array(true, array_column($passe, 'refus'), true) ? 'refus' : $l->derniere_tentative_resultat,
                'relance_le' => $l->prochaine_relance_le === null ? null : CarbonImmutable::parse((string) $l->prochaine_relance_le),
            ];
        }

        return $candidats;
    }

    /**
     * Les affaires dont la PERSONNE est opposée : une adresse ou un numéro de l'une de ses fiches, une demande d'effacement,
     * une mise à l'écart ; ou dont l'entreprise l'est.
     *
     * @param  list<stdClass>  $lignes
     * @return array<int, true>
     */
    private function opposees(string $workspaceId, array $lignes): array
    {
        $sujets = $numeros = $parGroupe = [];
        foreach ($lignes as $l) {
            $sujets["{$l->id}|siren"] = ['email' => null, 'siren' => $l->siren];
            $parGroupe[$this->personnes->groupe((int) $l->primary_contact_id)][] = (int) $l->id;
        }
        $aJuger = array_values(array_diff(array_map('strval', array_keys($parGroupe)), array_keys($this->jugees)));
        foreach ($aJuger as $n => $groupe) {
            $this->jugees[$groupe] = $this->personnes->ecartee($groupe);
            $numeros[$groupe] = $this->personnes->telephones($groupe);
            foreach ($this->personnes->adresses($groupe) as $i => $adresse) {
                $sujets["g{$n}|{$i}"] = ['email' => $adresse, 'siren' => null];
            }
        }
        $fermes = (new OppositionParCanal)->telephonesOpposes($workspaceId, array_values(array_unique(array_merge([], ...array_values($numeros)))));
        foreach ($numeros as $groupe => $siens) {
            $this->jugees[$groupe] = $this->jugees[$groupe] || array_intersect_key(array_flip($siens), $fermes) !== [];
        }
        $opposees = [];
        foreach (array_chunk($sujets, 1000, true) as $lot) {
            foreach ((new StatutOpposition)->pourLignes($workspaceId, $lot) as $cle => $statut) {
                $sujet = explode('|', (string) $cle)[0];
                if ($statut['opposee'] && $sujet[0] === 'g') {
                    $this->jugees[$aJuger[(int) substr($sujet, 1)]] = true;
                } elseif ($statut['opposee']) {
                    $opposees[(int) $sujet] = true;
                }
            }
        }
        foreach ($parGroupe as $groupe => $ids) {
            $opposees += $this->jugees[$groupe] ? array_fill_keys($ids, true) : [];
        }

        return $opposees;
    }

    /** Le début du jour civil de Paris. */
    private static function minuit(CarbonImmutable $t): CarbonImmutable
    {
        return $t->setTimezone(ReglagesFileContact::FUSEAU)->startOfDay();
    }
}
